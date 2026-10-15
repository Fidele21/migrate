<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\FineAppeal;
use App\Models\Inspection;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Drafting the response to an appeal.
 *
 * Creation only. Scoped to the district's Director of Inspection alone
 * - not the officers who found the fault the appeal disputes, and not
 * the broad document.draft pool - because the Director is who the
 * appeal notification actually reached. Once the response document
 * exists it is an ordinary Document: editing its wording, submitting
 * it, and every verification and approval step is the City's normal
 * letter screens and routes, unchanged - see LetterController and
 * LetterWorkflowController. The Senior Inspector verifies it and the
 * Chief Inspector approves it exactly as any other letter's own
 * document.verify.city and document.approve stages. A fine's figure or
 * an inspection's decision change only once that document reaches
 * Document::APPROVED - see LetterWorkflowController::approve() and
 * FineAppeal::applyOutcome().
 */
class AppealResponseController extends Controller
{
    public function create(FineAppeal $appeal)
    {
        $this->assertMayDraft($appeal);

        return view('appeal.response-create', [
            'appeal'    => $appeal->load('fine.entity', 'fine.inspection'),
            'decisions' => Inspection::DECISIONS,
        ]);
    }

    public function store(Request $request, FineAppeal $appeal)
    {
        $this->assertMayDraft($appeal);

        $fine = $appeal->fine;

        $data = $request->validate([
            'letter_body'       => ['required', 'string', 'max:40000'],
            'proposal_reason'   => ['nullable', 'string', 'max:2000'],
            'proposed_amount'   => ['nullable', 'numeric', 'min:0', 'lte:' . (float) $fine->amount],
            'proposed_decision' => ['nullable', 'array'],
            'proposed_decision.*' => ['in:' . implode(',', array_keys(Inspection::DECISIONS))],
        ], [
            'proposed_amount.lte' => 'A response may only reduce the fine, not raise it.',
        ]);

        $document = DB::transaction(function () use ($data, $appeal, $fine) {
            $document = Document::create([
                'type'              => 'appeal_response',
                'letter_type'       => 'appeal_response',
                'status'            => Document::DRAFT,
                'inspection_id'     => $fine->inspection_id,
                'district_id'       => $appeal->district_id,
                'title'             => $fine->entity->name,
                'letter_body'       => $data['letter_body'],
                'created_by'        => auth()->id(),
                'current_holder_id' => auth()->id(),
            ]);

            $appeal->update([
                'response_document_id' => $document->id,
                'proposed_amount'      => $data['proposed_amount'] ?? null,
                'proposed_decision'    => $data['proposed_decision'] ?? null,
                'proposal_reason'      => $data['proposal_reason'] ?? null,
            ]);

            return $document;
        });

        return redirect()->route('letter.show', $document)
            ->with('status', 'Response drafted. Submit it to the Director of '
                           . 'Inspection to carry it forward.');
    }

    private function assertMayDraft(FineAppeal $appeal): void
    {
        abort_unless($appeal->mayBeDraftedBy(auth()->user()), 403,
            'This response may only be drafted by the Director of Inspection '
            . 'for the district the fine falls in.');
    }
}
