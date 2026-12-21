<?php

namespace App\Http\Controllers;

use App\Models\Inspection;
use App\Models\OwnerInvitation;
use App\Models\User;
use App\Services\OwnerFindings;
use App\Services\OwnerInvitations;
use App\Support\Kigali;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * The officer's side of a premises owner invitation.
 *
 * Issuing one, listing what has been issued, withdrawing one, and
 * answering a request for more time. Reading what comes back is
 * OwnerResponseReviewController - a different question, answered by a
 * different set of officers, and deliberately not here.
 *
 * WHO MAY ISSUE. owner.invite, held by the Chief Inspector, the Senior
 * Inspector and the Director of Inspection. An invitation is an email
 * leaving the building under the City's name carrying a working key to an
 * inspection file; that is not a field officer's decision to take alone.
 *
 * AND WHOSE INSPECTIONS. The permission settles whether an officer
 * invites at all; it does not settle which premises they may invite about.
 * A Director of Inspection holds one district, and inviting a business in
 * another district to answer a report they have no part in is exactly the
 * kind of thing a city-wide permission grant accidentally allows. So the
 * district scope is asked separately, with the same rule the inspection
 * lists use.
 */
class OwnerInvitationController extends Controller
{
    public function __construct(
        private OwnerInvitations $invitations,
        private OwnerFindings $findings,
    ) {
    }

    /**
     * The invitations an officer may see, newest first.
     *
     * Scoped the same way the inspection lists are, because an invitation
     * is about an inspection and it would be odd for the two to disagree
     * about who may look.
     */
    public function index(Request $request)
    {
        $user = $request->user();

        abort_unless($this->maySeeAnyInvitation($user), 403,
            'You do not take part in the premises owner response process.');

        $invitations = OwnerInvitation::with(['entity', 'inspection', 'createdBy'])
            ->withCount('responses')
            ->visibleTo($user)
            ->when($request->query('show') === 'open',
                fn ($q) => $q->live())
            ->when($request->query('show') === 'to-review',
                fn ($q) => $q->awaitingReview())
            ->orderByDesc('created_at')
            ->paginate(25)
            ->withQueryString();

        return view('owner.invitations', [
            'invitations' => $invitations,
            'show'        => $request->query('show', 'all'),
            /* Counted here rather than in the view: a Blade template that
               runs its own aggregate queries is a template that runs them
               again on the next page of results. */
            'awaiting'    => OwnerInvitation::visibleTo($user)->awaitingReview()->count(),
        ]);
    }

    /** The form: who to invite, and by when. */
    public function create(Inspection $inspection, Request $request)
    {
        $this->authorizeIssuing($inspection, $request->user());

        $inspection->load([
            'entity', 'answers', 'template.sections.items', 'faults.fault',
        ]);

        return view('owner.invite', [
            'inspection' => $inspection,
            'entity'     => $inspection->entity,
            /* How much is being asked of the business: the whole checklist
               now, not only its failures, because the owner answers all of
               it to earn a mark. An officer about to give a fortnight for
               seventy requirements should be able to see that is what they
               are doing. */
            'workload'   => $this->findings->workload($inspection),
            /* Whether the owner will get a mark at all. A desk review and
               a construction inspection are not scored - see
               Inspection::scoreIsMeaningful() - and the form says so,
               rather than promising a figure that will never appear. */
            'scored'     => $inspection->scoreIsMeaningful(),
            'existing'   => $inspection->ownerInvitations()
                                ->with('createdBy')->orderByDesc('created_at')->get(),
            'defaultDays' => (int) config('owner_portal.response_days.default', 14),
        ]);
    }

    /**
     * Issue it.
     *
     * The deadline is validated as a number of days rather than taken as a
     * date from the form. A date arrives in the server's timezone, which is
     * UTC, and "the 30th" typed in Kigali between midnight and two in the
     * morning is the 29th here - see App\Support\Kigali. Days from today
     * cannot be ambiguous that way, and the bounds are config's.
     */
    public function store(Inspection $inspection, Request $request)
    {
        $officer = $request->user();

        $this->authorizeIssuing($inspection, $officer);

        $bounds = config('owner_portal.response_days');

        /* `email` and deliberately not `email:rfc,dns`. The DNS check
           catches a mistyped domain, which is a real thing to catch - and
           it does it by resolving a name at the moment an officer presses
           Send. On a network where DNS is slow or the resolver is behind
           a proxy, that turns a typo check into a reason a correct address
           is refused, and the officer has no way to tell the two apart.
           The invitation that bounces is recoverable; the one that could
           not be issued at all gets abandoned. */
        $data = $request->validate([
            'email' => ['required', 'email', 'max:180'],
            'recipient_name' => ['nullable', 'string', 'max:160'],
            'recipient_role' => ['nullable', 'string',
                                 Rule::in(['Owner', 'Property manager', 'Authorised representative'])],
            'days' => ['required', 'integer',
                       'min:' . (int) $bounds['minimum'], 'max:' . (int) $bounds['maximum']],
        ], [
            'email.email' => 'That does not look like an address mail can be delivered to. '
                           . 'An invitation that bounces is an owner who was never asked.',
            'days.min'    => 'A premises owner needs at least ' . (int) $bounds['minimum']
                           . ' days to work through the checklist and answer.',
            'days.max'    => 'The longest response period this platform issues is '
                           . (int) $bounds['maximum'] . ' days.',
        ]);

        /* An inspection still in draft has no settled findings to answer.
           Inviting an owner to respond to a visit the officer has not
           finished recording would show them items that are about to
           change, and invite them to explain findings that may be
           withdrawn before anybody reads the explanation. */
        abort_if($inspection->isDraft(), 422,
            'This inspection is still a draft. Complete it before inviting the premises owner '
            . 'to respond, so that what they answer is what was actually found.');

        /* One live invitation per premises at a time. A business holding
           two working links to the same inspection can submit against one
           and find the other still asking; and revoking one would leave
           the other alive, which is precisely the failure a revocation is
           supposed to prevent. */
        $open = $inspection->ownerInvitations()->live()->first();

        if ($open) {
            /* Inside the branch rather than as abort_if's third argument:
               that argument is built before the condition is evaluated, so
               a message naming $open would be assembled out of nulls on
               every successful issue - harmless, and the kind of thing
               that becomes a null dereference the moment somebody adds a
               method call to it. */
            abort(422, 'This inspection already has an open invitation to ' . $open->email
                . ', due ' . $open->deadlineLabel() . '. Withdraw it before issuing another.');
        }

        $invitation = $this->invitations->issue(
            inspection:    $inspection,
            officer:       $officer,
            email:         $data['email'],
            respondsBy:    Kigali::today()->addDays((int) $data['days'])->endOfDay(),
            recipientName: $data['recipient_name'] ?? null,
            recipientRole: $data['recipient_role'] ?? null,
        );

        return redirect()->route('owner.review', $invitation->id)
            ->with('status', 'Invitation sent to ' . $invitation->email
                . '. They have until ' . $invitation->deadlineLabel() . ' to respond.');
    }

    /**
     * Withdraw an invitation.
     *
     * Takes a written reason, which is the rule everywhere on this
     * platform that something already issued is undone - see
     * letter.amend and fine.override for the same requirement. A
     * withdrawal with no reason is a withdrawal nobody can account for
     * when the owner asks why their link stopped working.
     */
    public function revoke(OwnerInvitation $invitation, Request $request)
    {
        $officer = $request->user();

        $this->authorizeIssuing($invitation->inspection, $officer);

        abort_if($invitation->isRevoked(), 422, 'This invitation has already been withdrawn.');

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:10', 'max:300'],
        ], [
            'reason.required' => 'Say why this invitation is being withdrawn. It is kept with '
                               . 'your name against it, and the owner may ask.',
            'reason.min'      => 'Please give a reason somebody reading this in a year can '
                               . 'understand.',
        ]);

        $this->invitations->revoke($invitation, $officer, $data['reason']);

        return back()->with('status',
            'The invitation has been withdrawn. The link stopped working immediately, '
            . 'including for anyone who had the page open.');
    }

    /**
     * Answer an owner's request for more time.
     *
     * Never automatic, and the officer may grant fewer days than were
     * asked for: reading "I need three months" and answering "you have two
     * weeks" is a grant, not a refusal, and the form says so.
     */
    public function extend(OwnerInvitation $invitation, Request $request)
    {
        $officer = $request->user();

        $this->authorizeIssuing($invitation->inspection, $officer);

        abort_unless($invitation->hasOpenExtensionRequest(), 422,
            'There is no outstanding request for more time on this invitation.');

        $data = $request->validate([
            'outcome' => ['required', Rule::in(['granted', 'refused'])],
            'days'    => ['required_if:outcome,granted', 'nullable', 'integer', 'min:1',
                          'max:' . (int) config('owner_portal.extension.max_days', 30)],
            'note'    => ['nullable', 'string', 'max:300'],
        ]);

        $granted = $data['outcome'] === 'granted';

        $this->invitations->decideExtension(
            invitation: $invitation,
            officer:    $officer,
            granted:    $granted,
            days:       $granted ? (int) $data['days'] : null,
            note:       $data['note'] ?? null,
        );

        return back()->with('status', $granted
            ? 'Granted. The owner now has until ' . $invitation->fresh()->deadlineLabel() . '.'
            : 'Refused. The original deadline stands.');
    }

    /* ==============================================================
       Who may do any of this
       ============================================================== */

    /**
     * May this officer invite an owner about this inspection?
     *
     * Both halves, always. The permission is the office; the district is
     * the premises. Holding owner.invite city-wide is what a Chief
     * Inspector holds and is not what a Director of Inspection holds, and
     * the difference has to be asked here rather than assumed from the
     * grant.
     */
    private function authorizeIssuing(?Inspection $inspection, User $officer): void
    {
        abort_if($inspection === null, 404);

        abort_unless($officer->can('owner.invite'), 403,
            'Inviting a premises owner to respond is held by the Chief Inspector, '
            . 'the Senior Inspector and the Director of Inspection.');

        abort_unless($this->coversInspection($officer, $inspection), 403,
            'You may only invite owners of premises in the districts you cover.');
    }

    /**
     * The district rule, asked where it is stated.
     *
     * OwnerInvitation::readableBy() holds it, in the same place as the
     * query form the listing uses, so the screen and the list cannot come
     * to differ. Asked here of an invitation that may not exist yet -
     * issuing is about an inspection - so a throwaway row carries the
     * inspection to the rule rather than the rule being restated for the
     * inspection alone.
     */
    private function coversInspection(User $officer, Inspection $inspection): bool
    {
        return (new OwnerInvitation)->setRelation('inspection', $inspection)
                                    ->readableBy($officer);
    }

    /**
     * May this officer see the invitation list at all?
     *
     * Wider than issuing. An inspector who conducted the visit reads the
     * responses to it - see OwnerResponseReviewController for why - so
     * they need the list those responses are reached from.
     */
    private function maySeeAnyInvitation(User $officer): bool
    {
        return $officer->is_active && (
            $officer->can('owner.invite')
            || $officer->can('inspection.view.all')
            || $officer->can('inspection.view.district')
            || $officer->can('inspection.view.own')
        );
    }
}
