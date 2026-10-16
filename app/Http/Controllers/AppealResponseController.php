<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Fault;
use App\Models\FineAppeal;
use App\Models\Inspection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Starting the response to an appeal.
 *
 * Creation only, and of the appeal's own facts - which faults still
 * stand and which the Director is waiving, and whether the decision
 * itself changes. Scoped to the district's Director of Inspection alone
 * - not the officers who found the fault the appeal disputes, and not
 * the broad document.draft pool - because the Director is who the
 * appeal notification actually reached.
 *
 * The wording is not taken here. Once the response document exists it
 * is an ordinary Document, drafted, reviewed, exported to Word, edited
 * there and imported back, verified and approved through the City's
 * normal letter screens and routes, unchanged - see LetterController
 * and LetterWorkflowController. A fine's figure or an inspection's
 * decision change only once that document reaches Document::APPROVED -
 * see LetterWorkflowController::approve() and FineAppeal::applyOutcome().
 */
class AppealResponseController extends Controller
{
    public function create(FineAppeal $appeal)
    {
        /* Already started: there is nothing left to ask here, and the
           letter itself - wording, review, export - is the ordinary
           screen every other letter uses, which re-asks its own
           authority on arrival. Checked before assertMayDraft(), which
           answers "may a NEW draft be started" - false precisely once
           response_document_id is set, which would otherwise refuse the
           Director a letter they themselves already started. */
        if ($appeal->response_document_id) {
            return redirect()->route('letter.edit', $appeal->response_document_id);
        }

        $this->assertMayDraft($appeal);

        $appeal->load('fine.entity', 'fine.inspection.faults.fault');

        $inspection = $appeal->fine->inspection;
        $faults     = $inspection?->faults ?? collect();
        $others     = $this->otherFaultsFor($inspection);

        return view('appeal.response-create', [
            'appeal'      => $appeal,
            'hasSchedule' => $faults->isNotEmpty() || $others->isNotEmpty(),
            'faults'      => $faults,
            'others'      => $others,
            'decisions'   => Inspection::DECISIONS,
        ]);
    }

    /**
     * Every fault in the schedule not already on the inspection, each
     * with the amount it would carry if checked - so the appeal can
     * correct a fault the visit characterised wrongly, not only drop
     * one.
     *
     * Silently excludes a fault whose sanction depends on a scope this
     * screen has no way to ask for (a road class, a protected area) -
     * every other one here resolves from the inspection's own recorded
     * building category alone, the same figure the original fault
     * recording used.
     *
     * @return \Illuminate\Support\Collection<int, object{fault: Fault, amount: float}>
     */
    private function otherFaultsFor(?Inspection $inspection): \Illuminate\Support\Collection
    {
        $schedule = Fault::scheduleFor($inspection?->type_code);

        if (! $schedule) {
            return collect();
        }

        $recordedIds = $inspection->faults->pluck('fault_id')->all();

        return Fault::forType($schedule)->with('sanctions')
            ->whereNotIn('id', $recordedIds)
            ->get()
            ->map(fn (Fault $f) => (object) [
                'fault'  => $f,
                'amount' => $f->sanctionFor($inspection->building_category)?->amount,
            ])
            ->filter(fn ($row) => $row->amount !== null)
            ->values();
    }

    public function store(Request $request, FineAppeal $appeal)
    {
        $this->assertMayDraft($appeal);

        abort_if($appeal->response_document_id, 422, 'A response has already been started for this appeal.');

        $fine       = $appeal->fine;
        $inspection = $fine->inspection;

        $recordedFaults = $inspection?->faults ?? collect();
        $otherFaults    = $this->otherFaultsFor($inspection);

        /* Whether there is anything to check or uncheck at all - a
           recorded fault, or another in the catalogue the schedule can
           still price. Not merely whether the inspection type ever
           carries a schedule: an installation whose fault catalogue has
           not been loaded yet has a type that is capable of it and
           nothing actually in reach, and must fall back to the typed
           figure exactly as an inspection with no schedule at all does. */
        $hasSchedule   = $recordedFaults->isNotEmpty() || $otherFaults->isNotEmpty();
        $recordedIds   = $recordedFaults->pluck('id')->all();
        $otherFaultIds = $otherFaults->pluck('fault.id')->all();

        $data = $request->validate([
            'proposal_reason'     => ['nullable', 'string', 'max:2000'],
            'kept_fault_ids'      => ['nullable', 'array'],
            'kept_fault_ids.*'    => ['integer', 'in:' . (implode(',', $recordedIds) ?: '0')],
            'added_fault_ids'     => ['nullable', 'array'],
            'added_fault_ids.*'   => ['integer', 'in:' . (implode(',', $otherFaultIds) ?: '0')],
            /* Asked only where there is no schedule to check faults
               against at all - a fine typed in by hand, or loaded from
               the paper register, against an inspection type that keeps
               none. Where one exists, the faults checked decide the
               figure; this is never read alongside them. */
            'proposed_amount'     => ! $hasSchedule
                ? ['nullable', 'numeric', 'min:0', 'lte:' . (float) $fine->amount]
                : ['prohibited'],
            'proposed_decision'   => ['nullable', 'array'],
            'proposed_decision.*' => ['in:' . implode(',', array_keys(Inspection::DECISIONS))],
        ], [
            'proposed_amount.lte' => 'A response may only reduce the fine, not raise it.',
        ]);

        /* The revised figure, from what the Director checked - never
           typed where there is a schedule to check it against instead.
           Null, not zero, where nothing changes: applyOutcome() reads a
           null proposed_amount as "the fine stands", and a figure that
           merely happens to equal the one already on record must read
           exactly the same way. */
        $proposedAmount = $hasSchedule
            ? $this->amountFor($inspection->faults, $data['kept_fault_ids'] ?? [])
                + $this->addedAmountFor($inspection, $data['added_fault_ids'] ?? [])
            : ($data['proposed_amount'] ?? null);

        abort_if($hasSchedule && $proposedAmount > (float) $fine->amount, 422,
            'A response may only reduce the fine, not raise it.');

        if ($proposedAmount !== null && round($proposedAmount, 2) === round((float) $fine->amount, 2)) {
            $proposedAmount = null;
        }

        $document = DB::transaction(function () use ($data, $appeal, $fine, $proposedAmount) {
            $document = Document::create([
                'type'              => 'appeal_response',
                'letter_type'       => 'appeal_response',
                'status'            => Document::DRAFT,
                'inspection_id'     => $fine->inspection_id,
                'district_id'       => $appeal->district_id,
                'title'             => $fine->entity->name,
                'subject'           => config('letters.types.appeal_response.subject'),
                'salutation'        => 'company',
                /* Never blank - a blank letter_body would make
                   LetterText::sourceOf() fall back to the clause
                   assembly, and appeal_response has deliberately none
                   (see config/letters.php) - but not finished wording
                   either. What is already on record (the grounds, the
                   figure this changes to or confirms) is laid out for
                   the Director to write from and then delete, on the
                   same reasoning the rest of this screen follows: no
                   sentence here is put in the Director's name that the
                   Director did not write. */
                'letter_body'       => $this->startingDraft($appeal, $fine, $proposedAmount, $data),
                'created_by'        => auth()->id(),
                'current_holder_id' => auth()->id(),
            ]);

            $appeal->update([
                'response_document_id' => $document->id,
                'proposed_amount'      => $proposedAmount,
                'proposed_decision'    => $data['proposed_decision'] ?? null,
                'proposal_reason'      => $data['proposal_reason'] ?? null,
            ]);

            return $document;
        });

        return redirect()->route('letter.edit', $document)
            ->with('status', 'Response started. Write the letter, then review and submit it '
                           . 'exactly as any other.');
    }

    /**
     * A reference to write from, not a letter to send as it stands.
     *
     * Lines the facts already on record so the Director is not starting
     * from an empty box - the grounds the owner actually gave, and the
     * figure this response changes to or confirms - each marked plainly
     * as a note rather than a sentence, so leaving one in by accident
     * reads as what it is rather than as finished wording.
     */
    private function startingDraft(FineAppeal $appeal, \App\Models\Fine $fine, ?float $proposedAmount, array $data): string
    {
        $lines   = ['Bwana/Madamu,', ''];
        $grounds = trim(\Illuminate\Support\Str::limit($appeal->grounds, 240));

        $lines[] = "[Reference - delete before sending]";
        $lines[] = "Grounds given: {$grounds}";
        $lines[] = $proposedAmount !== null
            ? 'Revised amount: ' . number_format($proposedAmount) . ' RWF (was '
                . number_format((float) $fine->amount) . ' RWF)'
            : 'Amount: unchanged at ' . number_format((float) $fine->amount) . ' RWF';

        if (! empty($data['proposed_decision'])) {
            $labels = collect($data['proposed_decision'])
                ->map(fn ($d) => Inspection::DECISIONS[$d]['label'] ?? $d)->implode(', ');
            $lines[] = "Revised decision: {$labels}";
        }

        if (! empty($data['proposal_reason'])) {
            $lines[] = 'Reason: ' . trim(\Illuminate\Support\Str::limit($data['proposal_reason'], 240));
        }

        $lines[] = '';

        return implode("\n", $lines);
    }

    /** The sum of the faults the Director kept - what the appeal reduces the fine to. */
    private function amountFor(\Illuminate\Support\Collection $faults, array $keptIds): float
    {
        return (float) $faults->whereIn('id', array_map('intval', $keptIds))->sum('amount');
    }

    /** The sum of whichever other faults the Director checked, at the schedule's own sanction. */
    private function addedAmountFor(?Inspection $inspection, array $addedIds): float
    {
        if ($addedIds === [] || ! $inspection) {
            return 0.0;
        }

        return $this->otherFaultsFor($inspection)
            ->whereIn('fault.id', array_map('intval', $addedIds))
            ->sum('amount');
    }

    private function assertMayDraft(FineAppeal $appeal): void
    {
        abort_unless($appeal->mayBeDraftedBy(auth()->user()), 403,
            'This response may only be drafted by the Director of Inspection '
            . 'for the district the fine falls in.');
    }
}
