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
 * Creation only, and of the appeal's own facts - what the Director
 * found, which faults still stand and which they are waiving, and
 * whether the decision itself changes. Scoped to the district's Director of Inspection alone
 * - not the officers who found the fault the appeal disputes, and not
 * the broad document.draft pool - because the Director is who the
 * appeal notification actually reached.
 *
 * Every outcome is answered in writing, refusals included: an owner who
 * appealed is written to and told what was found, over the Chief
 * Inspector's signature and the registry's reference, on the same rails
 * as every other letter the unit sends. The outcome chooses which of the
 * standard forms the draft starts from - see config('letters.appeal_bodies')
 * - and is recorded on the appeal rather than read back out of the
 * arithmetic, because an appeal allowed on a point that leaves the figure
 * untouched is still an appeal that was allowed.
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
            'outcomes'    => FineAppeal::OUTCOMES,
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
            'outcome'             => ['required', 'in:' . implode(',', array_keys(FineAppeal::OUTCOMES))],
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
            'outcome.required'    => 'Say what you found: allowed, allowed in part, or refused.',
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

        $this->assertOutcomeAgrees($data['outcome'], $proposedAmount, $data['proposed_decision'] ?? []);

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
                   (see config/letters.php). It holds the standard form
                   for the outcome recorded, which the Director then
                   writes over: a form, not finished wording, and said to
                   be so on its face - the opening paragraph carries the
                   unit's own bracket marking wording the Chief Inspector
                   has not approved, which the drafting and review
                   screens both raise. See responseBody(). */
                'letter_body'       => $this->responseBody($appeal, $fine, $proposedAmount, $data),
                'created_by'        => auth()->id(),
                'current_holder_id' => auth()->id(),
            ]);

            $appeal->update([
                'outcome'              => $data['outcome'],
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
     * An outcome has to be the outcome of something.
     *
     * The two contradictions worth refusing outright, because each would
     * send a letter disagreeing with the register it is drawn from: an
     * appeal recorded as refused that nonetheless reduces the fine, and
     * one recorded as allowed that changes nothing at all. The Director
     * may of course find for the owner on a point and still leave the
     * figure alone - in the register's terms that is a refusal, and the
     * letter says what was found in the Director's own words.
     *
     * @param  array<int, string>  $decision
     */
    private function assertOutcomeAgrees(string $outcome, ?float $proposedAmount, array $decision): void
    {
        $changesSomething = $proposedAmount !== null || $decision !== [];

        abort_if($outcome === FineAppeal::REJECTED && $changesSomething, 422,
            'A refused appeal leaves the fine and the decision exactly as they were '
            . 'served. Either keep every fault and the decision as recorded, or record '
            . 'this as allowed, or allowed in part.');

        abort_if($outcome !== FineAppeal::REJECTED && ! $changesSomething, 422,
            'An appeal recorded as allowed has to change something - the fine, or the '
            . 'decision. If the figure and the decision both stand as served, the appeal '
            . 'was refused, whatever else the letter goes on to explain.');
    }

    /**
     * The draft the Director starts from: the unit's standard form for
     * the outcome they recorded.
     *
     * Three forms, one per outcome, each a whole letter rather than a set
     * of notes - which the Director then edits, exports to Word, works on
     * there and brings back, exactly as with any other letter. What is
     * not left to be retyped is the sentence stating what the figure or
     * the decision became: that has to say the same thing applyOutcome()
     * will write to the register at approval, so the platform composes
     * it. See config('letters.appeal_bodies').
     *
     * The standard wording carries the unit's own bracket saying the
     * Chief Inspector has not approved it - stripped from what prints,
     * raised as a caution on the drafting and review screens. Deleting
     * the bracket is the approval.
     */
    private function responseBody(FineAppeal $appeal, \App\Models\Fine $fine, ?float $proposedAmount, array $data): string
    {
        $outcome    = $data['outcome'];
        $paragraphs = config("letters.appeal_bodies.{$outcome}", []);

        /* No standard form for this outcome - the Director writes from
           nothing rather than from another outcome's wording, on the same
           reasoning LetterTemplates refuses to fall back to another
           premises' form. The grounds are laid out as a note so the box
           is not simply empty. */
        if ($paragraphs === []) {
            return '[Reference - delete before sending] Grounds given: '
                . trim(\Illuminate\Support\Str::limit($appeal->grounds, 240));
        }

        /* Every placeholder the three standard forms use, and nothing
           they do not - see config('letters.appeal_bodies'). The
           premises, its parcel and the day it was inspected were
           missing here, so a letter opened in Word carried a literal
           ":premises" and ":upi" in its first sentence, on City
           stationery, for the Director to notice and retype. The
           inspection is read through the fine, which is where the
           appeal reaches it; a fine typed in from the paper register
           carries none, and those read as an em dash rather than as
           the placeholder's own name. */
        $entity     = $fine->entity;
        $inspection = $fine->inspection;

        $values = [
            ':appeal_date'      => $appeal->filed_on->format('d/m/Y'),
            ':premises'         => $entity?->name ?: '—',
            ':upi'              => $entity?->upiList()[0] ?? ($entity?->upi ?: '—'),
            ':inspection_date'  => $inspection?->inspection_date?->format('d/m/Y') ?: '—',
            ':original_amount'  => number_format((float) $fine->amount),
            ':revised_amount'   => $proposedAmount !== null ? number_format($proposedAmount) : '',
            ':revision'         => $this->revisionSentence(
                $fine, $proposedAmount, $data['proposed_decision'] ?? []
            ),
        ];

        return \App\Services\LetterText::join(array_map(
            fn (string $p) => trim(strtr($p, $values)),
            $paragraphs
        ));
    }

    /**
     * What the figure or the decision actually became, in one sentence.
     *
     * Composed rather than typed, because this is the sentence the owner
     * will hold the City to, and it has to say what the register will say
     * once the letter is approved.
     *
     * @param  array<int, string>  $decision
     */
    private function revisionSentence(\App\Models\Fine $fine, ?float $proposedAmount, array $decision): string
    {
        $was       = number_format((float) $fine->amount);
        $sentences = [];

        if ($proposedAmount !== null && $proposedAmount <= 0.0) {
            $sentences[] = "Ihazabu ry'amafaranga y'u Rwanda {$was} (RWF) "
                . 'ryari ribahawe ryakuweho burundu.';
        } elseif ($proposedAmount !== null) {
            $sentences[] = "Ihazabu ryabahawe ryavuye ku mafaranga y'u Rwanda {$was} (RWF) "
                . "rigera ku mafaranga y'u Rwanda " . number_format($proposedAmount) . ' (RWF).';
        } else {
            $sentences[] = "Ihazabu ry'amafaranga y'u Rwanda {$was} (RWF) rigumaho uko ryari, "
                . 'kandi rigomba kwishyurwa mu gihe cyatanzwe.';
        }

        if ($decision !== []) {
            $labels = collect($decision)
                ->map(fn ($d) => Inspection::DECISIONS[$d]['label'] ?? $d)
                ->implode(', ');

            $sentences[] = "Icyemezo cyafashwe cyahinduwe kiba: {$labels}.";
        }

        return implode(' ', $sentences);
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
