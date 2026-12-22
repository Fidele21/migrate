<?php

namespace App\Http\Controllers;

use App\Http\Middleware\VerifiedPremisesOwner;
use App\Models\OwnerInvitation;
use App\Models\OwnerInvitationEvent;
use App\Models\OwnerResponse;
use App\Services\OwnerFindings;
use App\Services\OwnerInvitations;
use App\Services\OwnerSelfAssessment;
use App\Support\Kigali;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The premises owner's portal. No account, no sign-in, no session with us
 * until a code comes back.
 *
 * Reached by a token on an emailed link, the same shape of thing
 * ReportVerificationController already serves to whoever holds a sealed
 * report. The difference, and it is the whole reason this file is more
 * careful than that one: verification only ever reads, and this writes.
 *
 * WHAT AN OWNER CAN DO HERE. Work down the inspection's own checklist,
 * answering Yes, No or Not applicable against each requirement the way an
 * inspector does on a follow-up visit; say what they have done; answer any
 * fault recorded against them; write a covering statement; save a draft;
 * and submit once. That is the complete list.
 *
 * They upload nothing. Evidence of the state of a premises is recorded by
 * the officer who stood in front of it - see the
 * evidence_on_a_premises_is_the_inspectors_to_upload migration.
 *
 * AND IT IS NOT A VISIT. The answers go to owner_responses and are scored
 * there, as a self-assessment. Nothing here writes inspection_answers and
 * nothing here creates an inspections row: a visit is something an
 * inspector carried out, and only an inspector records one. What this
 * produces is what the owner says about themselves, which an inspector
 * then goes and checks.
 *
 * WHAT AN OWNER CANNOT DO, STRUCTURALLY. Change a requirement, a score, an
 * inspector's observation, a decision, a fault, an amount, or anything
 * else on the City's record. Not because this controller checks before
 * allowing it - because nothing here writes to those tables at all. The
 * only model this file saves is OwnerResponse, and the checklist reaches
 * the template as plain arrays from OwnerFindings, which hands out no
 * writable model. An owner cannot override a finding for the same reason
 * they cannot delete a district: there is no code that would do it.
 *
 * WHERE THE AUTHORISATION ACTUALLY IS. Not in this file, mostly. The
 * token resolves to exactly one invitation and that invitation names its
 * own inspection and premises; every read below starts from
 * $this->invitation($request), which is the row the middleware already
 * resolved and re-checked. No method here takes an inspection id, an
 * entity id or a response id from the request and looks it up. The posted
 * answer keys are matched against this inspection's own checklist before
 * anything is written. That is what makes an IDOR here not a bug that was
 * prevented but a request that has nowhere to go.
 *
 * RATE LIMITING is on the routes - see routes/web.php - because it has to
 * apply to requests this controller never gets to run for.
 */
class OwnerPortalController extends Controller
{
    public function __construct(
        private OwnerInvitations $invitations,
        private OwnerFindings $findings,
        private OwnerSelfAssessment $assessment,
    ) {
    }

    /* ==============================================================
       Getting in
       ============================================================== */

    /**
     * The landing screen: who we think you are, and a code on its way.
     *
     * Outside the verified middleware, so it resolves the token itself.
     * Shows the premises name and nothing else about the inspection -
     * enough for the holder to know the link is about them and not enough
     * to be worth holding the link for on its own.
     */
    public function open(string $token, Request $request)
    {
        $invitation = $this->resolve($token);

        /* One event for the first open, not one per refresh - see
           OwnerInvitation::markOpened(). Eleven identical lines would bury
           the attempt that matters. */
        if ($invitation->markOpened()) {
            $invitation->record(OwnerInvitationEvent::OPENED);
        }

        /* Already verified and still inside the session's window: skip
           the code. Asking an owner to verify again because they pressed
           back is how a form gets abandoned. */
        if ($this->sessionIsOpenFor($request, $invitation, $token)) {
            return redirect()->route('owner.portal.respond', ['token' => $token]);
        }

        /* The mark goes to the landing screen too, because this is where
           a submission lands - see the redirect at the end of submit().
           Computed only once there is something to compute from, so an
           unopened invitation does not run the sum. */
        $assessment = $invitation->isSubmitted()
            ? $this->assessment->for($invitation)
            : null;

        return view('portal.verify', [
            'invitation' => $invitation,
            'token'      => $token,
            'assessment' => $assessment,
            'representative' => $this->assessment->isRepresentative($assessment),
            /* Masked, because this page is reachable by anybody holding
               the link and the address is the second factor. Showing it in
               full would hand a forwarded link its own answer. */
            'maskedEmail' => $this->mask($invitation->email),
            'codeSent'    => $invitation->otp_hash !== null
                             && ! $invitation->otp_expires_at?->isPast(),
            'locked'      => $invitation->otpIsLocked(),
        ]);
    }

    /**
     * Send a code to the registered address.
     *
     * The address is never taken from the request. The owner does not type
     * it, cannot change it, and is only shown a masked form of it: the
     * code goes to owner_invitations.email as an officer recorded it. A
     * portal that let the visitor nominate where to send the code would be
     * a portal with one factor and a longer form.
     */
    public function sendCode(string $token, Request $request)
    {
        $invitation = $this->resolve($token);

        abort_unless($invitation->mayBeRead(), 403);

        if ($invitation->otpIsLocked()) {
            /* Locked means locked, and asking for a fresh code must not be
               the way around it - issuing one resets the attempt counter.
               The owner waits for the officer, which is the correct
               outcome when five wrong codes have been typed. */
            $invitation->record(OwnerInvitationEvent::OTP_LOCKED);

            return back()->withErrors(['code' =>
                'Too many incorrect codes have been entered for this invitation. '
                . 'For your protection it has been locked. Please reply to the invitation '
                . 'email and the Inspection Unit will issue a new one.']);
        }

        if (! $this->invitations->sendOtp($invitation)) {
            return back()->with('status',
                'A code was sent a moment ago. Please check your inbox, including the spam '
                . 'folder, before asking for another.');
        }

        return back()->with('status',
            'A code has been sent to ' . $this->mask($invitation->email)
            . '. It expires in ' . config('owner_portal.otp.ttl_minutes', 10) . ' minutes.');
    }

    /**
     * Check the code, and open the session on success.
     *
     * The session id is regenerated before anything is remembered against
     * it. A session handed to the visitor before they proved anything must
     * not be the session that now proves it - that is session fixation,
     * and it matters more here than on a login form, because the attacker
     * in this scenario is whoever forwarded the link and they can set the
     * victim's session themselves.
     */
    public function verify(string $token, Request $request)
    {
        $invitation = $this->resolve($token);

        abort_unless($invitation->mayBeRead(), 403);

        $data = $request->validate([
            'code' => ['required', 'string', 'digits:' . (int) config('owner_portal.otp.length', 6)],
        ], [
            'code.digits' => 'The code is '
                           . (int) config('owner_portal.otp.length', 6) . ' digits.',
        ]);

        if (! $invitation->verifyOtp($data['code'])) {
            $invitation->record(
                $invitation->otpIsLocked()
                    ? OwnerInvitationEvent::OTP_LOCKED
                    : OwnerInvitationEvent::OTP_FAILED,
                OwnerInvitationEvent::OWNER,
                null,
                ['attempt' => $invitation->otp_attempts],
            );

            throw ValidationException::withMessages(['code' => $invitation->otpIsLocked()
                ? 'That code was wrong, and too many have now been tried. This invitation is '
                  . 'locked. Please reply to the invitation email and the Inspection Unit will '
                  . 'issue a new one.'
                : 'That code is wrong or has expired. '
                  . ($invitation->otp_attempts >= 3
                        ? 'You have '
                          . max(0, (int) config('owner_portal.otp.max_attempts', 5)
                                   - $invitation->otp_attempts)
                          . ' attempts left before this invitation locks.'
                        : 'Check the most recent email and try again.'),
            ]);
        }

        $request->session()->regenerate();

        VerifiedPremisesOwner::remember($request, $invitation, $token);

        $invitation->record(OwnerInvitationEvent::OTP_VERIFIED);

        return redirect()->route('owner.portal.respond', ['token' => $token]);
    }

    /* ==============================================================
       The portal itself
       ============================================================== */

    /**
     * The checklist, the owner's answers so far, and where they have got
     * to.
     *
     * The mark is handed to the view on every load, not only after
     * submitting: an owner working down seventy requirements should be
     * able to watch the figure move, which is most of what makes the
     * exercise worth doing. It is labelled a self-assessment throughout -
     * see OwnerSelfAssessment on why that wording is not decoration.
     */
    public function respond(Request $request)
    {
        $invitation = $this->invitation($request);

        $invitation->load([
            'entity', 'inspection.inspector', 'inspection.answers',
            'inspection.template.sections.items', 'responses.item',
        ]);

        $assessment = $this->assessment->for($invitation);

        return view('portal.respond', [
            'invitation' => $invitation,
            'token'      => $request->route('token'),
            'checklist'  => $this->findings->checklist($invitation->inspection),
            'faults'     => $this->findings->faults($invitation->inspection),
            'answers'    => $this->findings->responsesByKey($invitation),
            'overall'    => $this->findings->overall($invitation),
            'progress'   => $this->findings->progress($invitation),
            'assessment' => $assessment,
            'representative' => $this->assessment->isRepresentative($assessment),
            'claims'     => OwnerResponse::CLAIMS,
            'readOnly'   => ! $invitation->mayAcceptWork(),
            'closed'     => $invitation->closedReason(),

            /* Requirements a refused submission has just sent back, so the
               page can mark each one and list them. Flashed by submit();
               empty on an ordinary visit. Read here rather than in the
               template so that the view has no reason to touch the
               session at all. */
            'missing'    => collect(session('missing', []))->flip(),
        ]);
    }

    /**
     * Save the draft.
     *
     * Everything the form posts is validated against the findings this
     * invitation actually carries, not against whatever keys arrived. A
     * response posted for a finding on somebody else's inspection does not
     * fail an authorisation check - it is simply not in $permitted, and is
     * dropped without comment, because there is nothing to tell an honest
     * owner and nothing worth confirming to anybody else.
     */
    public function save(Request $request)
    {
        $invitation = $this->invitation($request);

        $this->refuseIfClosed($invitation);

        $this->writeResponses($invitation, $this->validatedAnswers($request, $invitation));

        $invitation->record(OwnerInvitationEvent::DRAFT_SAVED, OwnerInvitationEvent::OWNER, null, [
            'answered' => $this->findings->progress($invitation->fresh()->load('responses'))['answered'],
        ]);

        return redirect()->route('owner.portal.respond', ['token' => $request->route('token')])
            ->with('status', 'Your draft has been saved. It has not been submitted yet — '
                . 'you can come back to it until ' . $invitation->deadlineLabel() . '.');
    }

    /**
     * Submit, formally.
     *
     * The step that matters, and the one that cannot be undone from this
     * side.
     *
     * EVERY REQUIREMENT HAS TO BE ANSWERED. A self-assessment built from a
     * checklist filled in halfway is not a self-assessment of the
     * premises - it is a percentage of whatever the owner felt like
     * answering, and an inspector reading "100%" cannot tell which of the
     * two they have been handed. So the whole checklist is mandatory, and
     * this is where that is enforced; the page's own warning is a
     * courtesy in front of it and never the control.
     *
     * WHAT THEY TYPED IS SAVED BEFORE ANYTHING IS REFUSED. An owner who
     * has worked down sixty-eight of seventy requirements and pressed
     * Submit must not be handed their form back empty. The draft is
     * written first, every time, and the refusal comes after it - so the
     * worst case is a trip back to the page with the gaps marked, rather
     * than an afternoon's work lost to a validation rule.
     *
     * Then three things happen together, in one transaction: the covering
     * statement is written, the invitation is marked submitted, and the
     * audit line is recorded. A submission that saved the answers and
     * failed to mark the invitation would leave an owner who had answered
     * being chased by a reminder; the reverse would lose their work and
     * tell them it arrived.
     *
     * The verified session is closed on the way out. There is nothing
     * further to do, the response is readable again by following the link,
     * and leaving an open session behind on a shared machine serves
     * nobody.
     */
    public function submit(Request $request)
    {
        $invitation = $this->invitation($request);

        $this->refuseIfClosed($invitation);

        $answers = $this->validatedAnswers($request, $invitation);

        /* Written before anything below can refuse. See the docblock: the
           owner's work is never the price of a rule they broke. */
        $this->writeResponses($invitation, $answers);

        $overall = trim((string) $request->input('overall_explanation'));

        /* Both complaints at once. Sending somebody back for the missing
           requirements, and then back again for the statement, is two
           round trips for one form. */
        $missing = $this->findings->unanswered($invitation->fresh()->load('responses.item'));
        $errors  = [];

        if ($missing->isNotEmpty()) {
            $errors['answers'] = $missing->count() === 1
                ? 'One requirement is still unanswered. Every requirement has to be '
                  . 'answered before you can submit - it is marked below.'
                : $missing->count() . ' requirements are still unanswered. Every requirement '
                  . 'has to be answered before you can submit - they are marked below.';
        }

        /* A covering statement is required. Not as bureaucracy: a
           submission with nothing written is indistinguishable from an
           accident, and an inspector reading it cannot tell whether the
           business answered or mis-clicked. */
        if ($overall === '') {
            $errors['overall_explanation'] =
                'Please write a short covering statement before submitting. One or two '
                . 'sentences on what you have done about this inspection is enough.';
        }

        if ($errors) {
            $invitation->record(OwnerInvitationEvent::DRAFT_SAVED, OwnerInvitationEvent::OWNER,
                null, ['saved_on_an_incomplete_submission' => true,
                       'unanswered' => $missing->count()]);

            /* The gaps travel back with the redirect so the page can mark
               each one and list them. Keys only: the page resolves them
               against the checklist it renders anyway, and a session
               carrying the wording of seventy requirements is a session
               cookie nobody needs.

               Named explicitly rather than back(). back() reads the
               referer, which a form post normally carries and which a
               proxy, a privacy extension or a referrer policy may strip -
               and this page sets `referrer: no-referrer` itself, for the
               good reason that the URL is the credential. Sending the
               owner to "wherever you came from" when the answer is
               "nowhere" would land them on the sign-in page of a platform
               they have no account on. */
            return redirect()
                ->route('owner.portal.respond', ['token' => $request->route('token')])
                ->withErrors($errors)
                ->with('missing', $missing->pluck('key')->all())
                ->withInput();
        }

        DB::transaction(function () use ($invitation, $answers, $overall) {
            $invitation->responses()->updateOrCreate(
                [
                    'subject_type' => OwnerResponse::SUBJECT_OVERALL,
                    'subject_id'   => null,
                ],
                [
                    'inspection_id' => $invitation->inspection_id,
                    'explanation'   => $overall,
                ],
            );

            /* Re-read inside the transaction and with a row lock, then
               checked again. Two submissions racing - the owner double-
               clicking, or submitting from a phone and a laptop at once -
               would otherwise both pass the guard above and both write a
               submitted_at, and the second would overwrite the first's
               timestamp with a later one. The lock makes the second wait
               and the re-check makes it refuse. */
            $fresh = OwnerInvitation::whereKey($invitation->id)->lockForUpdate()->first();

            abort_unless($fresh?->mayAcceptWork(), 409,
                'This response has already been submitted.');

            $fresh->forceFill([
                'submitted_at' => now(),
                'status'       => OwnerInvitation::SUBMITTED,
            ])->save();

            $invitation->setRawAttributes($fresh->getAttributes(), true);

            /* The mark is recorded with the submission, not only
               displayed. What the business claimed about itself on the day
               it answered is part of the record - an inspector arriving
               six weeks later to find 62% where the owner self-assessed
               at 97% is looking at the single most useful line in this
               table, and it must not be something that gets recalculated
               out from under them if a checklist is later amended. */
            $mark = $this->assessment->for($invitation);

            $invitation->record(OwnerInvitationEvent::SUBMITTED, OwnerInvitationEvent::OWNER, null, [
                'answered'        => count($answers),
                'self_assessment' => $mark ? $mark['percentage'] . '%' : null,
                'band'            => $mark['band']['label'] ?? null,
                'items_answered'  => $mark ? $mark['answered'] . ' of ' . $mark['total'] : null,
            ]);
        });

        /* Outside the transaction: a mail server that is down must not
           roll back a submission the owner has been told was received. */
        $this->invitations->notifySubmission($invitation->fresh()->load('responses'));

        VerifiedPremisesOwner::forget($request);

        return redirect()->route('owner.portal.open', ['token' => $request->route('token')])
            ->with('submitted', true);
    }

    /**
     * Ask for more time.
     *
     * Recorded and sent to the officers who may decide it. The deadline
     * does not move because it was asked about - a period a business can
     * extend by asking is not a period.
     */
    public function requestExtension(Request $request)
    {
        $invitation = $this->invitation($request);

        abort_unless($invitation->mayRequestExtension(), 422,
            $invitation->hasOpenExtensionRequest()
                ? 'You have already asked for more time. The Inspection Unit will reply to you.'
                : 'More time can no longer be requested on this invitation.');

        $data = $request->validate([
            'days'   => ['required', 'integer', 'min:1',
                         'max:' . (int) config('owner_portal.extension.max_days', 30)],
            'reason' => ['required', 'string', 'min:10', 'max:300'],
        ], [
            'reason.required' => 'Please say why you need more time. An officer has to decide, '
                               . 'and they can only do that on what you tell them.',
            'days.max'        => 'The most that can be asked for at once is '
                               . (int) config('owner_portal.extension.max_days', 30) . ' days.',
        ]);

        $this->invitations->requestExtension($invitation, (int) $data['days'], $data['reason']);

        return back()->with('status',
            'Your request has been sent to the Inspection Unit. Until it is answered, the '
            . 'original date of ' . $invitation->deadlineLabel() . ' still applies — please '
            . 'carry on with your response in the meantime.');
    }

    /* ==============================================================
       Writing the owner's answers
       ============================================================== */

    /**
     * The posted answers, reduced to the findings this invitation carries.
     *
     * The gate that makes every write below safe. `answers` arrives as an
     * array keyed "answer:41" or "fault:7"; only keys that appear in this
     * invitation's own findings survive, so the subject of every row
     * written is one this invitation was issued about. Nothing is looked
     * up by an id from the request.
     *
     * @return array<string, array>
     */
    private function validatedAnswers(Request $request, OwnerInvitation $invitation): array
    {
        $request->validate([
            'answers'               => ['nullable', 'array'],
            /* A checklist requirement, answered the way an inspector
               answers it. */
            'answers.*.status'      => ['nullable', Rule::in(['yes', 'no', 'na'])],
            /* A fault, which carries no weight and is answered by
               agreeing with it or contesting it. */
            'answers.*.compliance'  => ['nullable', Rule::in(array_keys(OwnerResponse::CLAIMS))],
            'answers.*.explanation' => ['nullable', 'string', 'max:4000'],
            'answers.*.expected_by' => ['nullable', 'date', 'after_or_equal:today',
                                       'before:' . Kigali::today()->addYears(2)->toDateString()],
            'overall_explanation'   => ['nullable', 'string', 'max:8000'],
        ], [
            'answers.*.explanation.max' => 'One of your comments is longer than this form '
                                         . 'accepts. Please shorten it.',
            'answers.*.expected_by.after_or_equal' => 'A date for completing work cannot be in '
                                                    . 'the past.',
        ]);

        /* Every requirement on this inspection's own checklist, and every
           fault recorded at the visit, keyed as the form keys them. A
           posted key that is not in here names something this invitation
           was not issued about. */
        $permitted = $this->findings->answerable($invitation->inspection);

        $kept = [];

        foreach ((array) $request->input('answers', []) as $key => $posted) {
            /* Not one of this invitation's own. Dropped in silence: there
               is nothing to tell an honest owner, whose form cannot have
               produced this, and nothing worth confirming to anybody who
               sent it deliberately. */
            if (! isset($permitted[$key]) || ! is_array($posted)) {
                continue;
            }

            $isItem = $permitted[$key]['subject_type'] === OwnerResponse::SUBJECT_ITEM;

            /* The two vocabularies do not cross. A status posted against a
               fault, or a claim posted against a checklist requirement, is
               discarded rather than stored somewhere it would later be
               read as the other thing - and it is the only way a mark
               could be inflated by a field the form never offered. */
            $status     = $isItem ? ($posted['status'] ?? null) : null;
            $compliance = $isItem ? null : ($posted['compliance'] ?? null);

            $kept[$key] = $permitted[$key] + [
                'status'      => $status,
                'compliance'  => $compliance,
                'explanation' => isset($posted['explanation'])
                                    ? trim((string) $posted['explanation']) ?: null
                                    : null,
                /* A date only means anything against work in progress on a
                   fault. Kept off everything else so a stale value left in
                   the form by a changed answer does not travel with it. */
                'expected_by' => $compliance === OwnerResponse::IN_PROGRESS
                                    ? ($posted['expected_by'] ?? null) ?: null
                                    : null,
            ];
        }

        return $kept;
    }

    /**
     * Write them, one row per requirement or fault.
     *
     * updateOrCreate against the unique key, so a replayed submission
     * cannot leave two answers to one requirement - the database refuses it
     * and this turns it into an update.
     *
     * A row with nothing in it is deleted rather than saved. The form posts
     * a field for every requirement on the page, and a seventy-item
     * checklist answered to item forty would otherwise leave thirty empty
     * rows behind - which the progress count and the mark would both have
     * to learn to ignore.
     */
    private function writeResponses(OwnerInvitation $invitation, array $answers): void
    {
        DB::transaction(function () use ($invitation, $answers) {
            foreach ($answers as $answer) {
                $key = [
                    'subject_type' => $answer['subject_type'],
                    'subject_id'   => $answer['subject_id'],
                ];

                $isEmpty = $answer['status'] === null
                        && $answer['compliance'] === null
                        && $answer['explanation'] === null
                        && $answer['expected_by'] === null;

                if ($isEmpty) {
                    $invitation->responses()->where($key)->delete();

                    continue;
                }

                $invitation->responses()->updateOrCreate($key, [
                    'inspection_id' => $invitation->inspection_id,
                    'status'        => $answer['status'],
                    'compliance'    => $answer['compliance'],
                    'explanation'   => $answer['explanation'],
                    'expected_by'   => $answer['expected_by'],
                ]);
            }
        });
    }

    /* ==============================================================
       Shared ground
       ============================================================== */

    /**
     * The invitation the middleware resolved for this request.
     *
     * Never re-resolved from the URL. Two lookups of the same credential
     * in one request is two places for the rules to differ, and the second
     * one is always the one somebody forgets to guard.
     */
    private function invitation(Request $request): OwnerInvitation
    {
        $invitation = $request->attributes->get('ownerInvitation');

        /* Reached without the middleware, which can only be a routing
           mistake - and is the kind that would otherwise present as an
           unauthenticated portal rather than as an error. */
        abort_unless($invitation instanceof OwnerInvitation, 500,
            'The owner portal was reached without its guard.');

        return $invitation;
    }

    /** For the screens outside the middleware, which hold no resolved row. */
    private function resolve(string $token): OwnerInvitation
    {
        return OwnerInvitation::byToken($token) ?? abort(404);
    }

    /**
     * Refuse a write against a closed invitation.
     *
     * The server's own check, independent of anything the page decided.
     * The portal hides the Submit button past the deadline; a hidden
     * button is a courtesy and never a control, and the request can be
     * replayed from a tab that was open before midnight.
     */
    private function refuseIfClosed(OwnerInvitation $invitation): void
    {
        abort_unless($invitation->mayAcceptWork(), 403,
            $invitation->closedReason() ?? 'This invitation can no longer be used.');
    }

    private function sessionIsOpenFor(Request $request, OwnerInvitation $invitation, string $token): bool
    {
        $slot = $request->session()->get(VerifiedPremisesOwner::SESSION_KEY);

        return is_array($slot)
            && (int) ($slot['invitation'] ?? 0) === (int) $invitation->id
            && hash_equals((string) ($slot['token'] ?? ''), OwnerInvitation::hashToken($token))
            && (int) ($slot['at'] ?? 0) + ((int) config('owner_portal.otp.session_minutes', 120) * 60)
               > now()->getTimestamp()
            && $invitation->verified_at !== null;
    }

    /**
     * An address, shown as little of it as is still recognisable.
     *
     * The landing page is reachable by anybody holding the link, and the
     * address is the second factor: printing it in full would hand a
     * forwarded link its own answer. "jean@kigali.rw" becomes
     * "j•••@kigali.rw" - enough for the owner to recognise their own
     * inbox, not enough to be told where to look.
     */
    private function mask(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        $shown = mb_substr($local, 0, 1);

        return $shown . str_repeat('•', max(2, min(6, mb_strlen($local) - 1)))
             . ($domain === '' ? '' : '@' . $domain);
    }
}
