<?php

namespace App\Http\Controllers;

use App\Models\RoleDelegation;
use App\Models\User;
use App\Services\DelegationNotifier;
use App\Support\Kigali;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Handing an office over for a period of absence.
 *
 * The request runs from whoever is going away: they choose a colleague,
 * state the period, and the colleague agrees or declines. Nothing takes
 * effect on the asking alone - standing in is real work and carries real
 * liability, so it needs the other person's word.
 *
 * Nobody above either of them is asked. In practice the handover is
 * already written into the leave letter their supervisor approved, and
 * requiring a third signature here would mean the chain stays blocked
 * until a third person happens to log in - which is the problem this is
 * meant to solve. The rank above is told instead.
 */
class RoleDelegationController extends Controller
{
    /**
     * What this account has handed over, and what it has been asked to
     * take on.
     */
    public function index()
    {
        $user = auth()->user();

        return view('delegation.index', [
            'given'     => $user->delegationsGiven()->with('delegate', 'district')->get(),
            'received'  => $user->delegationsReceived()->with('delegator', 'district')->get(),
            'office'    => $user->officeToDelegate(),
            'acting'    => $user->actingDelegation(),
        ]);
    }

    public function create()
    {
        $user = auth()->user();

        $office = $user->officeToDelegate();

        abort_unless($office, 403,
            'Cover is requested by the Director of Inspection, the Senior Inspector '
            . 'and the Chief Inspector only.');

        return view('delegation.create', [
            'office'     => $office,
            'candidates' => $user->standInCandidates(),
            'today'      => Kigali::today()->toDateString(),
        ]);
    }

    public function store(Request $request)
    {
        $user   = auth()->user();
        $office = $user->officeToDelegate();

        abort_unless($office, 403, 'You hold no office that may be covered.');

        $today = Kigali::today()->toDateString();

        $data = $request->validate([
            'delegate_id' => ['required', 'integer', 'exists:users,id'],
            /* Dates are Kigali days, so "today" is Kigali's today. A
               handover may begin today - leave is not always planned in
               advance - but never in the past, which would be authority
               applied backwards over work already done. */
            'starts_on'   => ['required', 'date', 'after_or_equal:' . $today],
            'ends_on'     => ['required', 'date', 'after_or_equal:starts_on'],
            'reason'      => ['required', 'string', 'min:5', 'max:1000'],
        ], [
            'delegate_id.required'     => 'Select the officer to cover for you.',
            'starts_on.after_or_equal' => 'Cover cannot begin in the past.',
            'ends_on.after_or_equal'   => 'The last day cannot fall before the first.',
            'reason.required'          => 'State the reason for the absence.',
        ]);

        $delegate = User::findOrFail($data['delegate_id']);

        $this->assertEligible($user, $delegate, $office);
        $this->assertNoClash($user, $delegate, $office, $data['starts_on'], $data['ends_on']);

        $delegation = RoleDelegation::create([
            'delegator_id' => $user->id,
            'delegate_id'  => $delegate->id,
            'office'       => $office,
            /* Snapshotted, not read back off the account later: if this
               account is moved to another district mid-absence, the
               handover has to stay what the two of them agreed. */
            'district_id'  => $user->district_id,
            'starts_on'    => $data['starts_on'],
            'ends_on'      => $data['ends_on'],
            'status'       => RoleDelegation::REQUESTED,
            'reason'       => $data['reason'],
            'requested_at' => now(),
        ]);

        app(DelegationNotifier::class)->requested($delegation);

        return redirect()->route('delegation.index')
            ->with('status', 'Request sent to ' . $delegate->name
                . '. It takes effect once accepted.');
    }

    /**
     * The colleague's answer.
     *
     * Theirs alone to give - not the asker's, and not an administrator's.
     */
    public function respond(Request $request, RoleDelegation $delegation)
    {
        $user = auth()->user();

        abort_unless($delegation->delegate_id === $user->id, 403,
            'Only the officer asked may answer this request.');

        abort_unless($delegation->status === RoleDelegation::REQUESTED, 422,
            'This request has already been answered.');

        $data = $request->validate([
            'answer' => ['required', Rule::in(['accept', 'decline'])],
            'decline_reason' => ['nullable', 'string', 'max:1000'],
        ]);

        if ($data['answer'] === 'decline') {
            $delegation->forceFill([
                'status'         => RoleDelegation::DECLINED,
                'responded_at'   => now(),
                'decline_reason' => $data['decline_reason'] ?: null,
            ])->save();

            app(DelegationNotifier::class)->answered($delegation);

            return redirect()->route('delegation.index')
                ->with('status', 'Request declined.');
        }

        /* Checked again on acceptance, not only when the request was
           made. Days may have passed, and in them the colleague may have
           agreed to stand in for somebody else over the same dates, or
           another stand-in for this office may have been agreed - either
           of which would leave two people holding one office. */
        $this->assertNoClash(
            $delegation->delegator, $user, $delegation->office,
            $delegation->starts_on->toDateString(), $delegation->ends_on->toDateString(),
            $delegation->id
        );

        $delegation->forceFill([
            'status'       => RoleDelegation::ACCEPTED,
            'responded_at' => now(),
        ])->save();

        app(DelegationNotifier::class)->answered($delegation);

        return redirect()->route('delegation.index')
            ->with('status', 'Accepted. You are acting ' . $delegation->office
                . ' from ' . $delegation->starts_on->format('j M Y')
                . ' to ' . $delegation->ends_on->format('j M Y') . '.');
    }

    /**
     * End a handover before its stated last day.
     *
     * Either party may: the officer back early, or the stand-in who can
     * no longer carry it. The row is kept and marked rather than deleted -
     * documents were approved under it, and the trail that explains them
     * has to survive.
     */
    public function revoke(RoleDelegation $delegation)
    {
        $user = auth()->user();

        abort_unless(
            in_array($user->id, [$delegation->delegator_id, $delegation->delegate_id], true),
            403, 'Only the two officers concerned may end this cover.'
        );

        /* An unanswered request may be withdrawn as well as an agreed
           handover ended, so that a request sent to the wrong colleague
           is not a row nobody can do anything with. Both end the same
           way, since the distinction that matters afterwards is simply
           that it never came into force - which the dates and the
           absence of a response already say. */
        $standing = in_array($delegation->status,
            [RoleDelegation::REQUESTED, RoleDelegation::ACCEPTED], true);

        abort_unless($standing && $delegation->revoked_at === null, 422,
            'This cover has already been declined or ended.');

        $wasRequest = $delegation->status === RoleDelegation::REQUESTED;

        $delegation->forceFill([
            'status'     => RoleDelegation::REVOKED,
            'revoked_at' => now(),
            'revoked_by' => $user->id,
        ])->save();

        app(DelegationNotifier::class)->revoked($delegation, $user);

        return redirect()->route('delegation.index')->with('status', $wasRequest
            ? 'Request withdrawn.'
            : 'Cover ended. ' . $delegation->office . ' returns to '
                . ($delegation->delegator?->name ?? 'its own holder') . '.');
    }

    /* ==============================================================
       Rules
       ============================================================== */

    /**
     * Is this colleague one this officer may ask at all?
     *
     * Asked of the roles rather than of the list the form offered, since
     * a posted delegate_id is whatever the browser sent.
     */
    private function assertEligible(User $delegator, User $delegate, string $office): void
    {
        if ($delegate->id === $delegator->id) {
            throw ValidationException::withMessages([
                'delegate_id' => 'You cannot cover for yourself.',
            ]);
        }

        if (! $delegate->is_active) {
            throw ValidationException::withMessages([
                'delegate_id' => $delegate->name . "'s account is not active.",
            ]);
        }

        if (! $delegate->hasAnyRole(RoleDelegation::STAND_INS[$office])) {
            throw ValidationException::withMessages([
                'delegate_id' => $delegate->name . ' cannot cover ' . $office
                    . '. Eligible: ' . implode(' or ', RoleDelegation::STAND_INS[$office]) . '.',
            ]);
        }

        /* A district office is covered from within its own district. The
           stand-in then needs no reach they do not already have, which
           is the whole reason the pool is drawn that way. */
        if ($delegator->district_id !== null && $delegate->district_id !== $delegator->district_id) {
            throw ValidationException::withMessages([
                'delegate_id' => $delegate->name . ' does not work in this district.',
            ]);
        }

        /* A stand-in cannot pass the office on. Letting them would mean
           authority arriving somewhere by a route nobody agreed to, and
           the officer who handed it over would not know who holds it. */
        if ($delegator->isActing()) {
            throw ValidationException::withMessages([
                'delegate_id' => 'You are acting ' . $delegator->actingOffice()
                    . '. A borrowed office cannot be passed on.',
            ]);
        }
    }

    /**
     * Would this handover collide with one already agreed?
     *
     * Two things must not happen over the same days: one office held by
     * two stand-ins, and one officer standing in for two offices. The
     * first would put two people in a queue the chain gives one owner;
     * the second asks one person to be in two places.
     *
     * Only accepted handovers are counted. An unanswered request is not
     * yet anything, and declining one must not be necessary before a
     * second colleague can be asked.
     */
    private function assertNoClash(
        User $delegator, User $delegate, string $office,
        string $startsOn, string $endsOn, ?int $ignoreId = null
    ): void {
        $overlapping = fn ($query) => $query
            ->standing()
            ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
            /* Two periods overlap unless one ends before the other
               begins. Stated that way round because it is one condition
               rather than the four cases the other way needs. */
            ->whereDate('starts_on', '<=', $endsOn)
            ->whereDate('ends_on', '>=', $startsOn);

        $officeTaken = $overlapping(
            RoleDelegation::query()
                ->where('office', $office)
                ->where('district_id', $delegator->district_id)
        )->with('delegate')->first();

        if ($officeTaken) {
            throw ValidationException::withMessages([
                'starts_on' => $office . ' is already covered by '
                    . ($officeTaken->delegate?->name ?? 'another officer') . ', '
                    . $officeTaken->starts_on->format('j M Y') . ' to '
                    . $officeTaken->ends_on->format('j M Y')
                    . '. End that cover first.',
            ]);
        }

        $personBusy = $overlapping(
            RoleDelegation::query()->where('delegate_id', $delegate->id)
        )->first();

        if ($personBusy) {
            throw ValidationException::withMessages([
                'delegate_id' => $delegate->name . ' is already acting '
                    . $personBusy->office . ', '
                    . $personBusy->starts_on->format('j M Y') . ' to '
                    . $personBusy->ends_on->format('j M Y') . '.',
            ]);
        }

        /* The officer going away must not also be covering for somebody
           else over those days - they would be absent and standing in at
           the same time. */
        $delegatorBusy = $overlapping(
            RoleDelegation::query()->where('delegate_id', $delegator->id)
        )->first();

        if ($delegatorBusy) {
            throw ValidationException::withMessages([
                'starts_on' => 'You are due to act ' . $delegatorBusy->office . ', '
                    . $delegatorBusy->starts_on->format('j M Y') . ' to '
                    . $delegatorBusy->ends_on->format('j M Y')
                    . ', which overlaps these dates.',
            ]);
        }
    }
}
