<?php

namespace App\Http\Controllers;

use App\Models\Fine;
use App\Models\FineAmendment;
use App\Models\FinePayment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The Senior Inspector corrects a fine that has already been confirmed.
 *
 * Every other route into a fine is deliberately one-way. The Secretary
 * confirms that the figure matches the letter and may then change
 * nothing. An adjustment (FineController::adjust()) may only ever reduce,
 * and only between the report being sealed and the letter being signed.
 * The import screen's own edit form locks the moment a row is confirmed.
 * Those rules are right for the acts they govern.
 *
 * They left one thing with no remedy at all. Seventeen hundred rows were
 * typed out of paper books and confirmed in batches, and a confirmed row
 * with the premises name misspelt, the paid figure wrong, or a status
 * that was never true had nowhere to go: not an adjustment, which cannot
 * raise a figure or touch a name, and not a re-load, which would take
 * the whole register with it. The practical answer was to leave wrong
 * numbers standing, which is the worst of the options.
 *
 * So this exists, and it is narrow in who rather than in what. It can
 * change the amount in either direction, the paid amount and the status;
 * it reaches a fine already settled in full as readily as an unpaid one,
 * putting it back to part paid, to unpaid, or to a proposal; it can
 * change the premises name, the dates and the reference; and it can
 * delete a fine. What holds it is that fine.override belongs to the
 * Senior Inspector alone - not the Secretary who confirms, not the Chief
 * Inspector, not the five other offices that may adjust - and that
 * nothing here happens without a written reason and a row in
 * fine_amendments naming who did it.
 *
 * Two things follow from reaching that far.
 *
 * The paid figure is a derived column: Fine::refreshSettlement() sums the
 * payments recorded against a fine, so a figure merely typed over it
 * would be silently undone the next time any payment on that fine was
 * confirmed, corrected or removed. Rather than refuse the correction, the
 * ledger is brought into line with it - see reconcileLedger(), which
 * reverses the entries that no longer hold and restates what the Senior
 * Inspector says was received, so the figure on the fine and the entries
 * behind it can never drift apart.
 *
 * And waiving takes the signed letter that waived it. Every other
 * correction here restates what was already true; a waiver gives money
 * away, and the City has to be able to produce the paper that did it. See
 * waiverLetter().
 */
class FineOverrideController extends Controller
{
    /**
     * The statuses a correction may set, in the order the form offers
     * them, labelled as the register labels them - 'confirmed' reads as
     * "Unpaid" everywhere a fine's status is shown.
     */
    public const STATUSES = [
        Fine::PROPOSED  => 'Proposal - not yet owed',
        Fine::CONFIRMED => 'Unpaid - confirmed and owed',
        Fine::PART_PAID => 'Part paid',
        Fine::PAID      => 'Paid in full',
        Fine::WAIVED    => 'Waived',
        Fine::CANCELLED => 'Cancelled',
    ];

    /**
     * How large a waiver letter may be, as the office asked for it.
     *
     * Generous on purpose - a waiver can be a thick bundle scanned at
     * whatever resolution the machine was left on, and a correction
     * refused over a file size is a correction that does not happen.
     *
     * The real ceiling is the server's, not this: PHP refuses an upload
     * over upload_max_filesize, and the request over post_max_size,
     * before Laravel ever validates it. Both have to allow this figure
     * for it to mean anything - see the note in the view.
     */
    public const WAIVER_MAX_MB = 500;
    public const WAIVER_MAX_KB = self::WAIVER_MAX_MB * 1024;

    /**
     * Correct the fine.
     *
     * One form and one act: the figures, the details, the premises name
     * and the status all move together, under one reason, because they
     * are usually wrong together - a row typed from the wrong line of a
     * paper book has the wrong name and the wrong amount, and making
     * that two corrections with two reasons describes the morning
     * rather than the mistake.
     */
    public function update(Request $request, Fine $fine)
    {
        $user = auth()->user();
        abort_unless($user->can('fine.override'), 403);

        $fine->load('entity');

        $data = $request->validate([
            'status'            => ['required', 'in:' . implode(',', array_keys(self::STATUSES))],
            'amount'            => ['required', 'numeric', 'min:1', 'max:9999999999'],
            'amount_paid'       => ['required', 'numeric', 'min:0', 'max:9999999999'],
            /* The signed letter that waives the fine. Required only for
               that one status, and only where the fine does not already
               carry one - see waiverLetter(). */
            'waiver'            => ['nullable', 'file', 'max:' . self::WAIVER_MAX_KB,
                                    'mimes:pdf,jpg,jpeg,png,tif,tiff'],
            'premises_name'     => ['required', 'string', 'max:255'],
            'premises_owner'    => ['nullable', 'string', 'max:255'],
            'faults'            => ['required', 'string', 'max:2000'],
            'legal_basis'       => ['nullable', 'string', 'max:255'],
            'case_reference'    => ['nullable', 'string', 'max:60'],
            'building_category' => ['nullable', 'string', 'max:40'],
            'issued_on'         => ['nullable', 'date'],
            'inspected_on'      => ['nullable', 'date'],
            'due_date'          => ['nullable', 'date'],
            'removal_ordered'   => ['nullable', 'boolean'],
            'reason'            => ['required', 'string', 'min:15', 'max:1000'],
        ], [
            'amount.min'      => 'A fine of nothing is a waiver. Set the status to Waived instead.',
            'faults.required' => 'The fine has to say what it is for.',
            'reason.required' => 'Give the reason. A confirmed fine changed without one cannot be '
                               . 'explained later.',
            'reason.min'      => 'Give enough detail for the correction to stand on its own.',
            'waiver.max'      => 'That file is larger than ' . self::WAIVER_MAX_MB . ' MB.',
            'waiver.mimes'    => 'Attach the waiver as a PDF or a scanned image.',
        ]);

        $amount = round((float) $data['amount'], 2);
        $status = $data['status'];

        /* Both refused before anything is written, so a correction is
           applied whole or not at all. */
        $paid    = $this->paidFor($fine, $status, $amount, round((float) $data['amount_paid'], 2));
        $waiving = $this->waiverLetter($request, $fine, $status);

        $entity = $fine->entity;

        /* What the fine said before, field by field, against what the
           form is asking it to say. Captured as strings because that is
           what the record keeps and what the page shows - and because
           comparing a Carbon date to a typed one any other way turns
           every save into a correction of nothing. */
        $before = $this->snapshot($fine, $entity);

        $reversed = 0;

        DB::transaction(function () use ($fine, $entity, $data, $amount, $paid, $status, $before,
                                         $user, $waiving, &$reversed) {
            /* First, because it decides what the paid column may say: the
               entries behind the old figure are reversed and the new one
               restated, so nothing recorded later can contradict it. */
            $reversed = $this->reconcileLedger($fine, $paid['amount_paid'], $data['reason'], $user);

            if ($entity) {
                $entity->forceFill([
                    'name'  => $data['premises_name'],
                    'owner' => ($data['premises_owner'] ?? null) ?: null,
                ])->save();
            }

            $fine->forceFill([
                /* What the schedule set, kept, exactly as an adjustment
                   keeps it - otherwise a corrected figure simply reads
                   as a different number from the one its faults
                   produce, and nobody later can tell which it was. */
                'original_amount'   => $fine->original_amount ?? $fine->amount,

                'amount'            => $amount,
                'amount_paid'       => $paid['amount_paid'],
                'status'            => $status,
                'settled_at'        => $paid['settled_at'],
                'reason'            => $data['faults'],
                /* ?? null before ?: null, because validate() returns
                   only the keys the request actually carried: a
                   nullable field left out of the form is an absent key
                   here, not an empty one. */
                'legal_basis'       => ($data['legal_basis'] ?? null) ?: null,
                'case_reference'    => ($data['case_reference'] ?? null) ?: null,
                'building_category' => ($data['building_category'] ?? null) ?: null,
                'issued_on'         => ($data['issued_on'] ?? null) ?: null,
                'inspected_on'      => ($data['inspected_on'] ?? null) ?: null,
                'due_date'          => ($data['due_date'] ?? null) ?: null,
                'removal_ordered'   => request()->boolean('removal_ordered'),
            ]);

            /* Back to a proposal: a proposal is owed by nobody, so it
               carries no confirmation. Leaving confirmed_by behind
               would leave a fine that is a proposal and was confirmed
               by a named officer at a named time, which is not a state
               that means anything. The reference stays - it is already
               quoted on the letter that went out, and reissuing a
               different one on re-confirmation would give one premises
               two numbers for one decision. */
            if ($status === Fine::PROPOSED) {
                $fine->forceFill([
                    'confirmed_by' => null,
                    'confirmed_at' => null,
                ]);
            }

            /* The letter that waived it, where one came with this
               correction. Stored only now, inside the transaction that
               carries the waiver itself, so a validation failure further
               up leaves no orphan file on the disk. */
            if ($waiving) {
                $this->storeWaiver($waiving, $fine, $user);
            }

            $fine->save();

            $this->recordChanges($fine, $before, $this->snapshot($fine->fresh(), $entity?->fresh()),
                $data['reason'], $user);
        });

        return redirect()->route('fine.show', $fine)->with('status',
            match ($status) {
                Fine::PROPOSED => 'Fine corrected and sent back to being a proposal. Nothing is owed '
                                . 'on it until it is confirmed again.',
                Fine::PAID     => 'Fine corrected. It now reads as settled in full.',
                Fine::WAIVED   => 'Fine waived, with the letter attached. Nothing further is owed on it.',
                default        => 'Fine corrected. The change is on the record.',
            }
            . ($reversed > 0
                ? ' ' . $reversed . ' ' . Str::plural('payment', $reversed) . ' recorded against it '
                . 'no longer held and have been reversed, with the same reason.'
                : ''));
    }

    /**
     * Show the letter that waived a fine to somebody entitled to see it.
     *
     * fine.view, not fine.override: the Recovery Officer who would
     * otherwise be chasing this money is exactly who needs to read why
     * they are not. Inline rather than as a download, as the served
     * letter is - it is being read, not filed.
     */
    public function waiver(Fine $fine)
    {
        abort_unless(auth()->user()->can('fine.view'), 403);

        abort_unless($fine->hasWaiverLetter(), 404);
        abort_unless(Storage::disk('local')->exists($fine->waiver_path), 404,
            'The waiver letter is recorded but the file is missing from storage.');

        $name = $fine->waiver_name ?: 'waiver';

        return Storage::disk('local')->response($fine->waiver_path, $name,
            ['Content-Disposition' => 'inline; filename="' . addslashes($name) . '"']);
    }

    /**
     * Delete a fine outright.
     *
     * Soft-deleted, the same choice FineController::destroyPayment()
     * makes and for the same reason: what was recorded and why it was
     * undone stays retrievable, it simply stops counting anywhere - the
     * register, the arrears totals, the dashboards. The correction row
     * carries what the fine was worth when it went, so the removal is
     * not merely a row that stopped appearing.
     *
     * Payments recorded against it are left where they are rather than
     * being quietly destroyed on the way past. If money came in on a
     * fine that should never have existed, that is a question for the
     * recovery officers and not something a delete should answer by
     * itself - which is why the page says so before this is reached.
     */
    public function destroy(Request $request, Fine $fine)
    {
        $user = auth()->user();
        abort_unless($user->can('fine.override'), 403);

        $data = $request->validate([
            'reason' => ['required', 'string', 'min:15', 'max:1000'],
        ], [
            'reason.required' => 'Give the reason. A fine deleted without one cannot be explained later.',
            'reason.min'      => 'Give enough detail for the deletion to stand on its own.',
        ]);

        $description = trim(sprintf('%s - FRW %s, %s%s',
            $fine->reference ?: 'no reference',
            number_format((float) $fine->amount),
            $this->statusLabel($fine->status),
            (float) $fine->amount_paid > 0
                ? ', FRW ' . number_format((float) $fine->amount_paid) . ' paid'
                : ''));

        DB::transaction(function () use ($fine, $data, $user, $description) {
            $this->record($fine, FineAmendment::DELETED, $description, null, $data['reason'], $user);

            $fine->delete();
        });

        return redirect()->route('fine.index')->with('status',
            'Fine ' . ($fine->reference ?: $fine->id) . ' deleted. It no longer counts anywhere in '
            . 'the register, and what it was worth is on the record.');
    }

    /**
     * What the fine has been paid, after this correction.
     *
     * One answer for every fine, however it was collected. A row typed
     * off the paper books has no payment entries at all and its paid
     * column is the only record there is; a fine collected here has
     * entries behind it, which reconcileLedger() then brings into line
     * with whatever is decided here. Either way the figure the Senior
     * Inspector states is the figure, including on a fine already
     * settled in full.
     *
     * The status chosen and the figure typed have to agree, and two of
     * the three money statuses say what the figure is on their own:
     * "Paid in full" is the whole amount and "Unpaid" is nothing, so
     * those are taken from the status rather than asked for twice and
     * then checked against each other. Only "Part paid" needs the
     * figure, and then it has to be a part - neither nothing nor all of
     * it, each of which is one of the other two statuses.
     */
    private function paidFor(Fine $fine, string $status, float $amount, float $typed): array
    {
        if ($typed > $amount + 0.001) {
            throw ValidationException::withMessages([
                'amount_paid' => 'More cannot have been paid than was charged.',
            ]);
        }

        return match ($status) {
            Fine::PAID      => ['amount_paid' => $amount, 'settled_at' => $fine->settled_at ?? now()],
            Fine::CONFIRMED => ['amount_paid' => 0.0,     'settled_at' => null],
            Fine::PROPOSED  => ['amount_paid' => 0.0,     'settled_at' => null],
            Fine::PART_PAID => $this->partPaid($fine, $amount, $typed),

            /* Waived or cancelled: nothing further is owed, whatever had
               already come in, so what was received stays as recorded
               and the fine is settled as of now. */
            default         => ['amount_paid' => $typed, 'settled_at' => $fine->settled_at ?? now()],
        };
    }

    /**
     * Make the payment entries say what the correction says.
     *
     * amount_paid is a derived column: Fine::refreshSettlement() sums
     * the confirmed payments on a fine and writes the total. So a
     * figure typed over it would hold only until the next time any
     * payment on that fine was confirmed, corrected or removed, at
     * which point it would silently revert - the register showing one
     * number this week and another the next, with nothing to say which
     * was meant. Refusing the correction was the first answer to that
     * and the wrong one: the fines that most need correcting are the
     * ones somebody has already been marked as having paid.
     *
     * So the entries are brought into line instead. Where the figure
     * now stated differs from what the entries add up to, every entry
     * on the fine is reversed - soft-deleted, carrying who reversed it
     * and the correction's own reason, exactly as
     * FineController::destroyPayment() does, so the bank, the slip
     * reference and the date of each stay on the record - and what the
     * Senior Inspector says was received is restated as one confirmed
     * entry in their name, naming what it replaced. The sum behind the
     * column then matches the column, and refreshSettlement() can run
     * as often as it likes without moving it.
     *
     * Pending entries go too. An Assistant Recovery Officer's entry is
     * not yet counted, but it would be the moment a Recovery Officer
     * confirmed it, which would undo this correction a week later.
     *
     * Nothing happens at all where the figure is unchanged - the
     * ordinary case, a correction to a name or a date - so an untouched
     * ledger is never disturbed.
     *
     * @return int how many entries were reversed
     */
    private function reconcileLedger(Fine $fine, float $paid, string $reason, $user): int
    {
        $entries = $fine->payments()->get();

        if ($entries->isEmpty()) {
            return 0;
        }

        $counted = (float) $entries->whereNotNull('confirmed_at')->sum('amount');

        if (abs($counted - $paid) <= 0.001) {
            return 0;
        }

        $replaced = $entries
            ->map(fn (FinePayment $p) => trim(($p->method ?: 'payment') . ' ' . $p->reference)
                                       . ' of FRW ' . number_format((float) $p->amount))
            ->implode('; ');

        foreach ($entries as $entry) {
            $entry->forceFill([
                'deleted_by'    => $user->id,
                'delete_reason' => 'Reversed by a correction to the fine - ' . $reason,
            ])->save();

            $entry->delete();
        }

        if ($paid > 0.001) {
            FinePayment::create([
                'fine_id'      => $fine->id,
                'amount'       => $paid,
                'paid_on'      => now()->toDateString(),
                'method'       => 'Correction',
                'reference'    => $fine->reference ?: ('FINE-' . $fine->id),
                'note'         => 'Restated by a correction to the fine - ' . $reason
                                . ' (replacing: ' . $replaced . ')',
                'recorded_by'  => $user->id,
                'confirmed_by' => $user->id,
                'confirmed_at' => now(),
            ]);
        }

        return $entries->count();
    }

    /**
     * The signed letter that waives a fine, where one is being waived.
     *
     * The one correction here that has to carry a document. Every other
     * restates what was already true - the name was misspelt, the paid
     * figure came off the wrong line - and the written reason stands
     * behind it. Waiving gives money away: somebody signed something
     * saying a business no longer owes what the register says it owes,
     * and if that is ever questioned the answer has to be a letter, not
     * a note in a database.
     *
     * Not asked twice. A fine already carrying a waiver letter - waived
     * once already, now being corrected again - keeps the one on file,
     * and a fresh upload replaces it.
     *
     * @return \Illuminate\Http\UploadedFile|null the file to store, if any
     */
    private function waiverLetter(Request $request, Fine $fine, string $status)
    {
        if ($request->hasFile('waiver')) {
            return $request->file('waiver');
        }

        if ($status === Fine::WAIVED && ! $fine->hasWaiverLetter()) {
            throw ValidationException::withMessages([
                'waiver' => 'Attach the signed letter that waives this fine. A waiver gives up '
                          . 'money the register says is owed, and the reason alone is not what '
                          . 'the City would be asked to produce.',
            ]);
        }

        return null;
    }

    /**
     * Keep the waiver letter, on the private disk the served letters
     * are on - it names a business and what it was accused of.
     *
     * The file it replaces is deleted only once the new path is on the
     * model, the same order FineImportController::attachEvidence()
     * uses: a failed upload must never leave the fine pointing at a
     * file that is gone.
     */
    private function storeWaiver($file, Fine $fine, $user): void
    {
        $previous = $fine->waiver_path;

        $fine->forceFill([
            'waiver_path'        => $file->store('fine-waivers', 'local'),
            'waiver_name'        => $file->getClientOriginalName(),
            'waiver_uploaded_at' => now(),
            'waiver_uploaded_by' => $user->id,
        ]);

        if ($previous && $previous !== $fine->waiver_path) {
            Storage::disk('local')->delete($previous);
        }
    }

    private function partPaid(Fine $fine, float $amount, float $typed): array
    {
        if ($typed <= 0.001) {
            throw ValidationException::withMessages([
                'amount_paid' => 'Part paid means something was received. Enter what was paid, or '
                               . 'set the status to Unpaid.',
            ]);
        }

        if ($typed + 0.001 >= $amount) {
            throw ValidationException::withMessages([
                'amount_paid' => 'That is the whole fine. Set the status to Paid in full instead.',
            ]);
        }

        return ['amount_paid' => $typed, 'settled_at' => null];
    }

    /**
     * What the fine and its premises say, as the record keeps it.
     *
     * Taken before and after the save and compared key by key, so a row
     * is written for what actually changed and for nothing else: a
     * Senior Inspector who opened the form to fix a name does not leave
     * eleven corrections behind that all say the field is what it was.
     */
    private function snapshot(Fine $fine, $entity): array
    {
        return [
            'amount'            => number_format((float) $fine->amount, 2, '.', ''),
            'amount_paid'       => number_format((float) $fine->amount_paid, 2, '.', ''),
            'status'            => $this->statusLabel($fine->status),
            'due_date'          => $fine->due_date?->toDateString(),
            'issued_on'         => $fine->issued_on?->toDateString(),
            'inspected_on'      => $fine->inspected_on?->toDateString(),
            'reason'            => $fine->reason,
            'legal_basis'       => $fine->legal_basis,
            'case_reference'    => $fine->case_reference,
            'building_category' => $fine->building_category,
            'removal_ordered'   => $fine->removal_ordered ? 'Ordered' : 'Not ordered',
            'premises_name'     => $entity?->name,
            'premises_owner'    => $entity?->owner,
            /* The file name rather than the path: the record is read by
               a person, and the stored path is a hash nobody recognises. */
            'waiver_letter'     => $fine->waiver_name,
        ];
    }

    private function recordChanges(Fine $fine, array $before, array $after, string $reason, $user): void
    {
        foreach ($after as $field => $new) {
            $old = $before[$field] ?? null;

            if ((string) $old === (string) $new) {
                continue;
            }

            $this->record($fine, $field, $old, $new, $reason, $user);
        }
    }

    private function record(Fine $fine, string $field, ?string $old, ?string $new,
                            string $reason, $user): void
    {
        FineAmendment::create([
            'fine_id'    => $fine->id,
            'field'      => $field,
            'old_value'  => $old,
            'new_value'  => $new,
            'reason'     => $reason,
            'actor_id'   => $user->id,
            'actor_role' => $user->roles->pluck('name')->first() ?? 'Senior Inspector',
            'ip_address' => request()->ip(),
        ]);
    }

    /**
     * A status in the register's own words - 'confirmed' reads as
     * "Unpaid" on every screen that shows one, and a record that said
     * "confirmed" where the page says "Unpaid" would read as a
     * different fact.
     */
    private function statusLabel(string $status): string
    {
        return $status === Fine::CONFIRMED ? 'Unpaid' : Str::headline($status);
    }
}
