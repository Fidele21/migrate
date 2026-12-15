<?php

namespace App\Http\Controllers;

use App\Models\Fine;
use App\Models\FinePayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Penalties.
 *
 * A fine is not proposed by hand. Completing an inspection raises it from
 * the faults recorded, with the amount taken from the sanctions schedule
 * — an officer typing a figure would be exercising a judgement the
 * schedule has already made, and two officers would type different
 * numbers for the same fault.
 *
 * From there, three acts by three people:
 *
 *   The Secretary confirms the fine matches the letter that was served.
 *   A statement of fact, carrying no discretion.
 *
 *   The Chief Inspector, Senior Inspector or Director may reduce or waive
 *   it, between the report being sealed and the letter being signed, with
 *   a reason recorded.
 *
 *   The Recovery Officer records payment, and sees nothing that is not
 *   yet owed.
 */
class FineController extends Controller
{
    /**
     * The fine register.
     *
     * The figures are amounts rather than counts. How many fines are
     * outstanding matters less than how much — "8 pending" tells the
     * Chief Inspector nothing about whether that is two hundred thousand
     * francs or twelve million.
     */
    public function index(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->can('fine.view'), 403);

        $filters = [
            'status'   => $request->query('status'),
            'district' => $request->query('district'),
            'sector'   => $request->query('sector'),
            'cell'     => $request->query('cell'),
            'from'     => $request->query('from'),
            'to'       => $request->query('to'),
            'q'        => trim((string) $request->query('q', '')),
            /* A drill-through from the Recovery dashboard's own stat
               cards - "recoverable" is confirmed, part-paid or paid
               (what that dashboard calls its total); "unpaid" drops
               paid from that; "pending"/"overdue" split "unpaid" by
               whether the due date has passed. None of these are a
               single Fine::STATUS value, so "status" alone cannot
               express them.

               "awaiting" and "ready" split the proposals by whether the
               letter that served them is attached - the only question
               that decides whether a proposal can be confirmed at all,
               and not a status either, since both sides of it are
               Fine::PROPOSED. */
            'scope'    => in_array($request->query('scope'),
                            ['recoverable', 'unpaid', 'pending', 'overdue',
                             'awaiting', 'ready'], true)
                            ? $request->query('scope') : null,
        ];

        /* No eager loads here, and nothing read into PHP that a page of
           the register does not print. This query is measured by the
           figures and then paginated for the list; reading the register
           whole to add up six numbers is what exhausted 128 MB in
           production on a register of some thousands of rows - twice
           over, once for the figures and once for the list, with four
           relations hanging off every row that the list never printed.
           See the aggregates below, and the with() on the page itself. */
        $query = Fine::query()
            /* CASE rather than MySQL's FIELD(): the two order rows
               identically, but CASE also runs on the SQLite connection
               the test suite uses - FIELD() does not exist there at all,
               and this route had never been exercised by a test until
               now to notice. */
            ->orderByRaw("CASE status
                WHEN 'confirmed' THEN 1 WHEN 'part_paid' THEN 2 WHEN 'proposed' THEN 3
                WHEN 'paid' THEN 4 WHEN 'waived' THEN 5 WHEN 'cancelled' THEN 6
                ELSE 7 END")
            ->orderBy('due_date');

        if (! $user->can('inspection.view.all')) {
            $query->where('district_id', $user->district_id);
        }

        /* A proposal is not a debt. The Recovery Officer collects what is
           owed, and a fine not yet confirmed against a served letter is
           owed by nobody — so it does not appear, and does not count
           towards the figures they are working from. */
        if ($this->collectorOnly($user)) {
            $query->whereNotIn('status', [Fine::PROPOSED]);
        }

        if ($filters['district']) {
            $query->whereHas('entity', fn ($q) => $q->where('district', $filters['district']));
        }

        if ($filters['sector']) {
            $query->whereHas('entity', fn ($q) => $q->where('sector', $filters['sector']));
        }

        if ($filters['cell']) {
            $query->whereHas('entity', fn ($q) => $q->where('cell', $filters['cell']));
        }

        if ($filters['from']) {
            $query->whereDate('proposed_at', '>=', $filters['from']);
        }

        if ($filters['to']) {
            $query->whereDate('proposed_at', '<=', $filters['to']);
        }

        if ($filters['q']) {
            $term = $filters['q'];
            $query->where(fn ($w) => $w
                ->where('reference', 'like', "%{$term}%")
                ->orWhereHas('entity', fn ($q) => $q
                    ->where('name', 'like', "%{$term}%")
                    ->orWhere('owner', 'like', "%{$term}%")
                    ->orWhere('upi', 'like', "%{$term}%")
                    ->orWhere('telephone', 'like', "%{$term}%")));
        }

        /* Everything in scope before the status filter: the figures above
           the list describe the whole register, and a filtered total
           sitting under an unfiltered heading would mislead.

           Added up by the database, one row of numbers per slice.
           reorder() drops the display ordering, which an aggregate has
           no use for and which MySQL will not group by. */
        $measure = fn (?\Closure $narrow = null) => tap(clone $query,
                fn ($q) => $narrow ? $narrow($q) : null)
            ->reorder()
            ->toBase()
            ->selectRaw('count(*) as rows_count')
            ->selectRaw('coalesce(sum(amount), 0) as amount')
            ->selectRaw('coalesce(sum(amount_paid), 0) as paid')
            /* GREATEST() is MySQL's; CASE is everyone's, the SQLite
               connection the tests run on included. The figure is
               Fine::outstanding(), which floors at zero so that an
               overpayment cannot show as a negative debt. */
            ->selectRaw('coalesce(sum(case when amount > amount_paid
                                      then amount - amount_paid else 0 end), 0) as owed')
            ->first();

        $payable = [Fine::CONFIRMED, Fine::PART_PAID];

        $ready      = $measure(fn ($q) => $q->where('status', Fine::PROPOSED)->withLetter());
        $awaiting   = $measure(fn ($q) => $q->where('status', Fine::PROPOSED)->withoutLetter());
        $approved   = $measure(fn ($q) => $q->whereIn('status', array_merge($payable, [Fine::PAID])));
        $settled    = $measure(fn ($q) => $q->whereIn('status', [Fine::PAID, Fine::PART_PAID]));
        $everything = $measure();

        $pending = $measure(fn ($q) => $q->whereIn('status', $payable)
            ->where(fn ($w) => $w->whereNull('due_date')->orWhere('due_date', '>=', now())));

        $overdue = $measure(fn ($q) => $q->whereIn('status', $payable)
            ->whereNotNull('due_date')->where('due_date', '<', now()));

        /* How many premises carry a fine, rather than how much. Two
           fines of six million and one of fifty thousand are a
           different enforcement picture from thirty of two hundred
           thousand, and the totals do not show it. */
        $premises = (clone $query)->reorder()->toBase()->distinct()->count('entity_id');

        if ($filters['status']) {
            $query->where('status', $filters['status']);
        }

        $letterScope = in_array($filters['scope'], ['awaiting', 'ready'], true);

        if ($letterScope) {
            /* The same two scopes the cards above are counted with, so
               the list opens exactly the rows the figure claimed. */
            $query->where('status', Fine::PROPOSED);

            $filters['scope'] === 'ready'
                ? $query->withLetter()
                : $query->withoutLetter();
        } elseif ($filters['scope']) {
            /* "unpaid" is Fine::isPayable()'s own set, "recoverable"
               adds paid to it (the dashboard's own total); "pending"
               and "overdue" split "unpaid" exactly as Fine::isOverdue()
               does - whether the due date has passed. Mirrored here
               rather than called, since that method runs per-row in
               PHP and this has to run as SQL. */
            $statuses = [Fine::CONFIRMED, Fine::PART_PAID];
            if ($filters['scope'] === 'recoverable') {
                $statuses[] = Fine::PAID;
            }
            $query->whereIn('status', $statuses);

            if ($filters['scope'] === 'pending') {
                $query->where(fn ($q) => $q->whereNull('due_date')->orWhere('due_date', '>=', now()));
            } elseif ($filters['scope'] === 'overdue') {
                $query->whereNotNull('due_date')->where('due_date', '<', now());
            }
        }

        /* One page of it, and only the relations that page prints: the
           premises the fine is against, and the letter behind its
           reference - see Fine::letterLink(), which reads the fine's
           own document or the inspection's. */
        $fines = $query
            ->with(['entity', 'document', 'inspection.documents'])
            ->paginate(50)
            ->withQueryString();

        return view('fine.index', [
            'fines'   => $fines,
            'filters' => $filters,
            'active'  => collect($filters)->filter()->count(),

            /* A proposal with no letter is not waiting on the Secretary;
               it is waiting on a scan, and cannot be confirmed until one
               arrives (FineImportController::confirmFine() and confirm()
               below both refuse it). Counted together, the figure never
               moved: a register of seventeen hundred rows with no scan
               between them sat under "awaiting confirmation" where
               nothing could in fact be confirmed. Split, "Proposed" is
               the work that can be done today and falls as it is done.

               "Approved" and "outstanding" are two questions as well.
               Outstanding is what is still owed, so a fine paid off has
               left it. Approved is how much the City has levied against
               a letter, which a payment does not undo - so the paid rows
               stay in, and the figure no longer falls every time money
               comes in. Waived and cancelled are in neither: those are
               confirmations withdrawn, not collected. */
            'figures' => [
                'proposed' => (float) $ready->amount,
                'awaiting' => (float) $awaiting->amount,
                'approved' => (float) $approved->amount,
                'paid'     => (float) $everything->paid,
                'pending'  => (float) $pending->owed,
                'overdue'  => (float) $overdue->owed,
                'entities' => $premises,
            ],

            'counts' => [
                'proposed' => (int) $ready->rows_count,
                'awaiting' => (int) $awaiting->rows_count,
                'approved' => (int) $approved->rows_count,
                'paid'     => (int) $settled->rows_count,

                /* Still owed, which is the smaller set - kept apart from
                   'approved' above so the outstanding card counts the
                   rows its own figure is summed from. */
                'outstanding' => (int) $pending->rows_count + (int) $overdue->rows_count,
                'pending'     => (int) $pending->rows_count,
                'overdue'     => (int) $overdue->rows_count,
            ],

            'canConfirm' => $user->can('fine.confirm'),
            'canAdjust'  => $user->can('fine.adjust'),
            'canRecord'  => $user->can('fine.payment.update'),

            /* A proposal is not a debt, and a Recovery Officer only ever
               collects what is owed - the figure is already zero for
               them, see the exclusion above, so the card itself is
               dropped rather than shown permanently empty. */
            'collectorOnly' => $this->collectorOnly($user),

            /* What an Assistant Recovery Officer has recorded but not
               yet made count - held here rather than inside
               $figures/$counts above, which are all about fines,
               because this is a worklist of individual payments
               across however many fines they touch.
               Only an officer who confirms sees it, and only as far
               as they confirm: city-wide for a Recovery Officer, one
               district for a District Revenue Officer. A Sector
               Revenue Officer and the Assistant Recovery Officer who
               recorded these have no confirming rights at all, so
               they see no panel. See
               FinePayment::scopeAwaitingConfirmationBy(). */
            'canConfirmPayment' => $user->can('fine.payment.confirm'),
            'pendingPayments'   => $user->can('fine.payment.confirm')
                ? FinePayment::awaitingConfirmationBy($user)
                    ->with(['fine.entity', 'recorder'])
                    ->orderBy('paid_on')
                    ->get()
                : collect(),
        ]);
    }

    /**
     * Several Assistant Recovery Officer payments confirmed in one
     * action - all of them, or only the ones chosen.
     *
     * One endpoint for both: the index page offers a "select all"
     * checkbox alongside each individual one, so "all" is simply every
     * box left checked rather than a separate action to maintain.
     *
     * "All" means all of the officer's own, which for a District
     * Revenue Officer is their district's. Enforced on the query, not
     * on the ids posted - see below.
     */
    public function confirmPaymentsBulk(Request $request)
    {
        $user = auth()->user();
        abort_unless($user->can('fine.payment.confirm'), 403);

        $data = $request->validate([
            'payment_ids'   => ['required', 'array', 'min:1'],
            'payment_ids.*' => ['integer', 'exists:fine_payments,id'],
        ], [
            'payment_ids.required' => 'Choose at least one payment to confirm.',
        ]);

        /* Scoped rather than merely filtered by id: a District Revenue
           Officer posting an id from another district - a stale page, a
           hand-made request - confirms nothing, the same answer
           confirmPayment() gives for one. */
        $payments = FinePayment::awaitingConfirmationBy($user)
            ->whereIn('id', $data['payment_ids'])
            ->get();

        if ($payments->isEmpty()) {
            return redirect()->route('fine.index')->with('status',
                'Nothing confirmed - those payments are not yours to confirm, '
                . 'or have already been confirmed.');
        }

        DB::transaction(function () use ($payments, $user) {
            foreach ($payments as $payment) {
                $payment->forceFill(['confirmed_by' => $user->id, 'confirmed_at' => now()])->save();
            }

            Fine::whereIn('id', $payments->pluck('fine_id')->unique())
                ->get()
                ->each(fn (Fine $fine) => $fine->refreshSettlement());
        });

        return redirect()->route('fine.index')->with('status',
            $payments->count() . ' ' . \Illuminate\Support\Str::plural('payment', $payments->count()) . ' confirmed.');
    }

    public function show(Fine $fine)
    {
        $user = auth()->user();
        abort_unless($user->can('fine.view'), 403);

        /* Nothing is owed on a proposal, so the officer who collects has
           no business with one. */
        abort_if($fine->status === Fine::PROPOSED && $this->collectorOnly($user), 403,
            'This fine has not been confirmed, so nothing is yet owed on it.');

        $fine->load([
            'entity', 'inspection.faults.fault', 'document',
            'proposer', 'confirmer', 'adjuster', 'payments.recorder',
            'appeals.recorder', 'amendments.actor', 'waiverUploader',
        ]);

        return view('fine.show', [
            'fine'       => $fine,
            'canConfirm' => $user->can('fine.confirm') && $fine->status === Fine::PROPOSED,
            'canAdjust'  => $user->can('fine.adjust')  && $fine->isAdjustable(),
            'canRecord'  => $user->can('fine.payment.update') && $fine->isPayable(),
            'canAppeal'  => $user->can('fine.appeal.record') && $fine->isAppealable(),

            /* The two extra powers over any payment on this fine,
               whoever recorded it - see confirmPayment() and
               editPayment(). Confirming is asked of the fine rather
               than of the permission alone: a District Revenue Officer
               confirms in their own district only, and every payment on
               one fine shares that fine's district, so the answer is
               the same for all of them. */
            'canConfirmPayment' => $user->can('fine.payment.confirm')
                                    && $user->coversDistrict($fine->district_id),
            'canEditPayment'    => $user->can('fine.payment.edit'),

            /* Correcting the fine itself after it was confirmed, or
               removing it - the Senior Inspector's alone, and the only
               way back for a row confirmed with the wrong figure,
               status or premises name. Offered whatever the status: a
               proposal has the import screen's own edit form, but a
               fine raised from an inspection has never had one, and
               the office that may correct a confirmed fine is not
               sensibly refused the easier case. See
               FineOverrideController. */
            'canOverride' => $user->can('fine.override'),

            /* Whether the paid figure on this fine is the sum of
               recorded payments rather than a column off the paper
               register. Where it is, the correction form shows it
               read-only and says where it is corrected instead -
               typing over it would be undone by the next payment
               confirmed or removed. Mirrors
               FineOverrideController::moneyIsDerived(), which is what
               actually enforces it. */
            'paidFromPayments' => $fine->payments->isNotEmpty(),
        ]);
    }

    /**
     * The Secretary confirms the fine matches the letter that issued.
     *
     * A statement of fact rather than a decision: nothing to type,
     * nothing to choose. Only the Secretary knows what actually left the
     * building, which is why the act belongs here — and why it carries no
     * discretion over the amount. That comes from the schedule, and a
     * Secretary typing a different figure would make the schedule
     * advisory.
     */
    public function confirm(Request $request, Fine $fine)
    {
        abort_unless(auth()->user()->can('fine.confirm'), 403);
        abort_unless($fine->status === Fine::PROPOSED, 422, 'This fine has already been decided.');

        /* Nothing becomes owed on a proposal alone, typed or raised from an
           inspection. A letter - the City's own document, or a scan
           attached by hand - is what would be produced if the debt were
           ever disputed, and without one there is nothing to produce.
           The import review screen has refused to confirm a typed fine
           with no scan since it arrived; this is the same question, asked
           here too, so confirming through this form cannot do what
           confirming there already refuses to. */
        if (! $fine->hasLetter()) {
            throw ValidationException::withMessages([
                'decision' => 'This fine has no letter yet - neither a scanned one attached, '
                            . 'nor one drafted from the inspection. Attach the letter, or draft '
                            . 'and sign one, before confirming.',
            ]);
        }

        $data = $request->validate([
            'note' => ['nullable', 'string', 'max:1000'],
        ]);

        $fine->forceFill([
            'status'         => Fine::CONFIRMED,
            'confirmed_by'   => auth()->id(),
            'confirmed_at'   => now(),
            'confirm_note'   => $data['note'] ?? null,
            'reference'      => $fine->reference ?: $this->fineReference($fine),
            'case_reference' => $fine->case_reference ?: $fine->inspection?->case_reference,

            /* Where the letter set no date, thirty days from confirmation.
               A fine with no due date can never be overdue, and would sit
               in the register indefinitely without anyone noticing. */
            'due_date'       => $fine->due_date ?: now()->addDays(30),
        ])->save();

        return redirect()->route('fine.show', $fine)
            ->with('status', 'Fine confirmed against the letter. It is now payable.');
    }

    /**
     * Reducing or waiving a fine.
     *
     * Only between the report being sealed and the letter being signed.
     * Before that the faults themselves can be corrected, which is the
     * proper remedy; after it the figure has been stated to the premises,
     * and changing it would leave the City holding one number and the
     * owner another.
     *
     * A reason is required. A fine reduced without one is
     * indistinguishable from a fine recorded wrongly.
     */
    public function adjust(Request $request, Fine $fine)
    {
        abort_unless(auth()->user()->can('fine.adjust'), 403);

        abort_unless($fine->isAdjustable(), 422,
            $fine->letterSigned()
                ? 'The letter has been signed. The figure it states cannot now be changed.'
                : 'The report must be signed before a fine can be adjusted.');

        $data = $request->validate([
            'decision' => ['required', 'in:reduce,waive,cancel'],
            'amount'   => ['required_if:decision,reduce', 'nullable', 'numeric', 'min:1',
                           'lt:' . ((float) $fine->amount)],
            'reason'   => ['required', 'string', 'min:15', 'max:1000'],
        ], [
            'amount.lt'       => 'An adjustment may only reduce a fine, not raise it.',
            'reason.required' => 'Give the reason. A fine changed without one cannot be explained later.',
            'reason.min'      => 'Give enough detail for the decision to stand on its own.',
        ]);

        $fine->forceFill([
            /* What the schedule set, kept. Without it an adjustment is
               invisible: the fine simply reads as a different number from
               the one its faults produce. */
            'original_amount' => $fine->original_amount ?? $fine->amount,

            'amount'          => $data['decision'] === 'reduce' ? $data['amount'] : $fine->amount,
            'status'          => match ($data['decision']) {
                'reduce' => $fine->status,
                'waive'  => Fine::WAIVED,
                'cancel' => Fine::CANCELLED,
            },
            'adjusted_by'     => auth()->id(),
            'adjusted_at'     => now(),
            'adjust_reason'   => $data['reason'],
        ])->save();

        return redirect()->route('fine.show', $fine)->with('status', match ($data['decision']) {
            'reduce' => 'Fine reduced to FRW ' . number_format((float) $data['amount'], 0) . '.',
            'waive'  => 'Fine waived.',
            'cancel' => 'Fine cancelled.',
        });
    }

    /**
     * A Recovery Officer, a District or Sector Revenue Officer, or an
     * Assistant Recovery Officer records a payment received.
     *
     * The first three stand by their own figure the moment they type
     * it, exactly as this always worked. An Assistant Recovery
     * Officer's entry is not yet trusted the same way: it is saved,
     * but left unconfirmed - confirmPayment() below is what makes it
     * count. See User::needsPaymentConfirmation() and
     * Fine::refreshSettlement().
     */
    public function pay(Request $request, Fine $fine)
    {
        $user = auth()->user();
        abort_unless($user->can('fine.payment.update'), 403);
        abort_unless($fine->isPayable(), 422, 'This fine is not currently payable.');

        $data = $request->validate([
            'amount'    => ['required', 'numeric', 'min:1', 'max:' . $fine->outstanding()],
            'paid_on'   => ['required', 'date', 'before_or_equal:today'],
            'method'    => ['required', 'string', 'max:40'],
            /* The deposit slip / transaction reference - every other
               field here is required too; only the note is optional. */
            'reference' => ['required', 'string', 'max:80'],
            'note'      => ['nullable', 'string', 'max:500'],
        ], [
            'amount.max' => 'That is more than the outstanding balance of FRW '
                            . number_format($fine->outstanding()) . '.',
        ]);

        $needsConfirmation = $user->needsPaymentConfirmation();

        DB::transaction(function () use ($fine, $data, $user, $needsConfirmation) {
            FinePayment::create([
                'fine_id'      => $fine->id,
                'amount'       => $data['amount'],
                'paid_on'      => $data['paid_on'],
                'method'       => $data['method'],
                'reference'    => $data['reference'] ?? null,
                'note'         => $data['note'] ?? null,
                'recorded_by'  => $user->id,
                'confirmed_by' => $needsConfirmation ? null : $user->id,
                'confirmed_at' => $needsConfirmation ? null : now(),
            ]);

            $fine->recorded_by = $user->id;
            $fine->refreshSettlement();
        });

        if ($needsConfirmation) {
            return redirect()->route('fine.show', $fine)->with('status',
                'FRW ' . number_format((float) $data['amount']) . ' recorded, awaiting '
                . 'confirmation by a Recovery Officer before it counts towards what is owed.');
        }

        return redirect()->route('fine.show', $fine)->with('status',
            'FRW ' . number_format((float) $data['amount']) . ' recorded. '
            . ($fine->fresh()->status === Fine::PAID
                ? 'The fine is now settled in full.'
                : 'FRW ' . number_format($fine->fresh()->outstanding()) . ' remains outstanding.'));
    }

    /**
     * A Recovery Officer, or the revenue officer of the fine's own
     * district, reviews an Assistant Recovery Officer's payment and
     * lets it stand as entered.
     *
     * Confirming and editing are deliberately separate: this is for a
     * figure that was already right, so no reason is asked for it the
     * way editPayment() asks when the figure itself is being changed.
     * That separation is also why the district officer holds this and
     * not editPayment() - letting a figure stand is not the same act
     * as overwriting one somebody else recorded.
     */
    public function confirmPayment(Fine $fine, FinePayment $payment)
    {
        abort_unless($payment->fine_id === $fine->id, 404);
        /* Asked of the payment, not of the permission: a District
           Revenue Officer holds the same fine.payment.confirm a
           Recovery Officer does and may use it only on their own
           district's collections. See FinePayment::mayBeConfirmedBy(). */
        abort_unless($payment->mayBeConfirmedBy(auth()->user()), 403);
        abort_unless($payment->isPending(), 422, 'This payment has already been confirmed.');

        $payment->forceFill([
            'confirmed_by' => auth()->id(),
            'confirmed_at' => now(),
        ])->save();

        $fine->refreshSettlement();

        return redirect()->route('fine.show', $fine)
            ->with('status', 'Payment confirmed. It now counts towards what has been collected.');
    }

    /**
     * A Recovery Officer corrects a payment - theirs or anyone else's.
     *
     * Confirms it in the same act, whether it was pending or already
     * confirmed: the Recovery Officer is now the one vouching for the
     * figure. A reason is required whenever it was not their own entry
     * to begin with - what was changed from what somebody else
     * recorded has to be explained, not just overwritten.
     */
    public function editPayment(Request $request, Fine $fine, FinePayment $payment)
    {
        $user = auth()->user();
        abort_unless($user->can('fine.payment.edit'), 403);
        abort_unless($payment->fine_id === $fine->id, 404);

        $ownRecord = (int) $payment->recorded_by === $user->id;

        $otherConfirmed = (float) $fine->payments()
            ->whereNotNull('confirmed_at')
            ->where('id', '!=', $payment->id)
            ->sum('amount');
        $maxAllowed = max(0, (float) $fine->amount - $otherConfirmed);

        $data = $request->validate([
            'amount'    => ['required', 'numeric', 'min:1', 'max:' . $maxAllowed],
            'paid_on'   => ['required', 'date', 'before_or_equal:today'],
            'method'    => ['required', 'string', 'max:40'],
            'reference' => ['required', 'string', 'max:80'],
            'note'      => ['nullable', 'string', 'max:500'],
            'reason'    => [$ownRecord ? 'nullable' : 'required', 'string', 'max:500'],
        ], [
            'amount.max'     => 'That would leave the fine over-collected.',
            'reason.required' => 'Give the reason. Correcting what another officer recorded '
                                . 'cannot be explained later unless it is written down now.',
        ]);

        DB::transaction(function () use ($fine, $payment, $data, $user) {
            $payment->forceFill([
                'amount'       => $data['amount'],
                'paid_on'      => $data['paid_on'],
                'method'       => $data['method'],
                'reference'    => $data['reference'] ?? null,
                'note'         => $data['note'] ?? null,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
                'edited_by'    => $user->id,
                'edited_at'    => now(),
                'edit_reason'  => $data['reason'] ?? null,
            ])->save();

            $fine->refreshSettlement();
        });

        return redirect()->route('fine.show', $fine)->with('status', 'Payment corrected.');
    }

    /**
     * A Recovery Officer removes a payment that should never have
     * counted - typed against the wrong fine, for an amount nobody
     * actually paid, or one of the entries from before a reference
     * number was required. It is soft-deleted rather than gone
     * outright, the same choice Fine itself makes for a cancelled
     * fine: what was recorded and why it was undone stays on record,
     * it simply stops counting. The fine falls back to unpaid or
     * part-paid on its own, through the same refreshSettlement() every
     * other change here goes through.
     */
    public function destroyPayment(Request $request, Fine $fine, FinePayment $payment)
    {
        $user = auth()->user();
        abort_unless($user->can('fine.payment.edit'), 403);
        abort_unless($payment->fine_id === $fine->id, 404);

        $data = $request->validate([
            'reason' => ['required', 'string', 'max:500'],
        ], [
            'reason.required' => 'Give the reason. A payment removed without one cannot be explained later.',
        ]);

        DB::transaction(function () use ($fine, $payment, $data, $user) {
            $payment->forceFill([
                'deleted_by'    => $user->id,
                'delete_reason' => $data['reason'],
            ])->save();

            $payment->delete();

            $fine->refreshSettlement();
        });

        return redirect()->route('fine.show', $fine)->with('status',
            'Payment removed. ' . ($fine->fresh()->outstanding() > 0
                ? 'FRW ' . number_format($fine->fresh()->outstanding()) . ' is now outstanding again.'
                : 'The fine is still settled by its other payments.'));
    }

    /**
     * An officer who collects but does not confirm.
     *
     * Asked twice — for the list and for a single fine — so it is settled
     * in one place rather than written out differently each time.
     */
    private function collectorOnly($user): bool
    {
        return $user->can('fine.payment.update') && ! $user->can('fine.confirm');
    }

    /**
     * A fine belongs to a case.
     *
     * Where the case already has a registry reference it is used, with a
     * suffix so several fines on one case remain distinguishable.
     * Otherwise a standalone number is issued, and it joins the case when
     * the letter is referenced.
     */
    private function fineReference(Fine $fine): string
    {
        $case = $fine->inspection?->case_reference;

        if ($case) {
            $n = Fine::where('inspection_id', $fine->inspection_id)
                     ->whereNotNull('reference')->count() + 1;

            return $n > 1 ? $case . '-F' . $n : $case;
        }

        $n = Fine::whereNotNull('reference')->count() + 1;

        return 'CoK/FINE/' . now()->format('Y') . '/' . str_pad((string) $n, 4, '0', STR_PAD_LEFT);
    }
}