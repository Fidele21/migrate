<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentTransition;
use App\Models\Inspection;
use App\Services\LetterFile;
use App\Services\LetterTemplates;
use App\Services\LetterText;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Moving a letter through the approval chain.
 *
 * Inspector drafts and submits, the Director of the district verifies,
 * the Senior Inspector verifies centrally, the Chief Inspector approves
 * and freezes it for print - signed by hand once printed, not here. Any
 * reviewer may return it, with a written reason.
 *
 * Every movement is written to document_transitions, which is insert
 * only. The letter always carries its inspection report, so a reviewer
 * sees the findings the letter rests on rather than the letter alone.
 */
class LetterWorkflowController extends Controller
{
    /** The review screen: letter and its report, side by side. */
    public function review(Document $letter)
    {
        abort_unless(auth()->user()->can('view', $letter), 403);

        $inspection = Inspection::with([
            'entity.upis', 'template.sections.items', 'answers.item', 'team', 'photos', 'inspector',
        ])->findOrFail($letter->inspection_id);

        return view('letter.review', [
            'letter'     => $letter->load(['transitionLog.actor', 'signatures.signer', 'creator']),
            'inspection' => $inspection,
            'answers'    => $inspection->answers->keyBy('item_id'),
            'next'       => $this->nextStage($letter),
            'canAct'     => $this->canAct($letter),
            'canReturn'  => auth()->user()->can('transition', [$letter, Document::RETURNED]),
        ]);
    }

    /** Send a draft to the district Director. */
    public function submit(Request $request, Document $letter)
    {
        $this->authorise($letter, Document::PENDING_DIRECTOR);
        $this->assertHasWording($letter);

        $this->move($letter, Document::PENDING_DIRECTOR, $request->input('comment'));

        /* A letter states findings; the report evidences them. Sending
           one without the other asks the recipient to accept an assertion
           without its basis. */
        $report = Document::where('inspection_id', $letter->inspection_id)
            ->where('type', 'report')
            ->latest('id')->first();

        abort_unless($report && $report->isSealed(), 422,
            'The inspection report must be signed by the team and the Director before this letter can be transmitted.');

        abort_unless($report->sealIntact(), 422,
            'The report has changed since it was signed. It must be re-signed before transmission.');
        return redirect()->route('letter.show', $letter)
            ->with('status', 'Letter submitted to the Director of Inspection for verification.');
    }

    /** Verify and pass to the next stage. */
    public function advance(Request $request, Document $letter)
    {
        $next = $this->nextStage($letter);

        if (! $next) {
            throw ValidationException::withMessages([
                'letter' => 'This letter has no further stage.',
            ]);
        }

        $this->authorise($letter, $next);

        // The Chief Inspector's approval is a signature, not merely a move.
        if ($next === Document::APPROVED) {
            return $this->approve($request, $letter);
        }

        $this->move($letter, $next, $request->input('comment'));

        return redirect()->route('letter.show', $letter)
            ->with('status', 'Letter verified and passed to the next stage.');
    }

    /**
     * Chief Inspector: approve and freeze.
     *
     * Approving is a plain move to the next stage, the same as the
     * Director's or the Senior Inspector's verification - not a
     * signature. A letter is signed by hand once it is printed, so
     * nothing here asks for a password or a certificate the way a
     * report's closing signature does; approving only records who
     * approved it and when, in the transition log every move already
     * writes to. See LetterBody::signatory(), which reads that log for
     * the name a letter prints, now that no signature carries it.
     */
    public function approve(Request $request, Document $letter)
    {
        $this->authorise($letter, Document::APPROVED);
        $this->assertHasWording($letter);

        DB::transaction(function () use ($letter, $request) {
            $this->move($letter, Document::APPROVED, $request->input('comment'), false);

            $letter->forceFill([
                'approved_at'  => now(),
                'content_hash' => $letter->computeHash(),
            ])->save();

            /* The one point a FineAppeal's proposed amount/decision
               becomes real - see FineAppeal::applyOutcome(). Everything
               before this moment (drafting, submitting, verification)
               leaves the fine and the inspection exactly as they stood. */
            if ($letter->type === 'appeal_response') {
                \App\Models\FineAppeal::where('response_document_id', $letter->id)
                    ->first()?->applyOutcome(auth()->user());
            }
        });

        return redirect()->route('letter.show', $letter)
            ->with('status', 'Letter approved. It is now frozen and ready for the registry.');
    }

    /** Send back to the drafting inspector with a reason. */
    public function returnForRevision(Request $request, Document $letter)
    {
        $this->authorise($letter, Document::RETURNED);

        $data = $request->validate([
            'comment' => ['required', 'string', 'min:10', 'max:2000'],
        ], [
            'comment.required' => 'A reason is required when returning a letter.',
            'comment.min'      => 'Please give the inspector enough detail to act on.',
        ]);

        $this->move($letter, Document::RETURNED, $data['comment']);

        $letter->forceFill(['current_holder_id' => $letter->created_by])->save();

        return redirect()->route('letter.show', $letter)
            ->with('status', 'Letter returned to ' . ($letter->creator?->name ?? 'the drafter') . ' for revision.');
    }

    /** Mark as served on the owner. */
    public function issue(Request $request, Document $letter)
    {
        $this->authorise($letter, Document::ISSUED);

        $this->move($letter, Document::ISSUED, $request->input('comment'), false);
        $letter->forceFill(['issued_at' => now()])->save();

        return redirect()->route('letter.show', $letter)
            ->with('status', 'Letter recorded as issued.');
    }

    /* ============================================================== */

    /**
     * Refuse to move a letter forward with nothing anyone actually
     * wrote in it.
     *
     * A letter reaching Approved this way could never afterwards be
     * printed or exported either - LetterTemplates::refusalFor() blocks
     * exactly this case at download - except that once approved a
     * letter is frozen (Document::isFrozen()), with no "return it"
     * step back to the officer who could still have written it. Caught
     * here instead, at the two points that matter: when it first
     * leaves the officer's hands, and again at approval, since a
     * reviewer's own edit can clear stored wording back to nothing via
     * "Restore the approved wording" (LetterController::bodyFrom()).
     */
    private function assertHasWording(Document $letter): void
    {
        /* The exact pair LetterController::word() and
           LetterTemplateController::download() already gate the export
           itself on: an approved form or an allowed clause assembly
           (refusalFor() answers both at once), an imported file, or
           the officer's own stored wording. Reconstructing only the
           first two from hasFor()/isImported() would miss the allowed
           clause-rendered state (RENDERED, not READY) and refuse a
           letter that could legitimately be sent and printed. */
        $hasWording = LetterFile::isImported($letter)
            || LetterTemplates::refusalFor($letter) === null
            || LetterText::isEdited($letter);

        abort_unless($hasWording, 422,
            'This letter has no wording yet - nothing has been written and saved, and there is no '
            . 'approved form to fill for this inspection type. Write the letter, or import a Word '
            . 'file, before sending it on.');
    }

    /** The stage this letter would move to next. */
    private function nextStage(Document $letter): ?string
    {
        return match ($letter->status) {
            Document::DRAFT, Document::RETURNED => Document::PENDING_DIRECTOR,
            Document::PENDING_DIRECTOR          => Document::PENDING_SENIOR,
            Document::PENDING_SENIOR            => Document::PENDING_CHIEF,
            Document::PENDING_CHIEF             => Document::APPROVED,
            Document::APPROVED                  => Document::ISSUED,
            default                             => null,
        };
    }

    /** May the signed-in user move this letter forward right now? */
    private function canAct(Document $letter): bool
    {
        $next = $this->nextStage($letter);

        return $next !== null && auth()->user()->can('transition', [$letter, $next]);
    }

    private function authorise(Document $letter, string $to): void
    {
        abort_unless(auth()->user()->can('transition', [$letter, $to]), 403,
            'You cannot move this letter to that stage.');
    }

    /**
     * Record the move. The transition row is written first so that the
     * trail exists even if a later step fails.
     */
    private function move(Document $letter, string $to, ?string $comment, bool $save = true): void
    {
        $user = auth()->user();
        $from = $letter->status;

        DocumentTransition::create([
            'document_id' => $letter->id,
            'from_status' => $from,
            'to_status'   => $to,
            'actor_id'    => $user->id,
            'actor_role'  => $user->roles->pluck('name')->first() ?? '—',
            'comment'     => $comment,
            'ip_address'  => request()->ip(),
        ]);

        $letter->status = $to;

        if ($to === Document::PENDING_DIRECTOR && ! $letter->submitted_at) {
            $letter->submitted_at = now();
        }

        $letter->current_holder_id = $this->holderFor($letter, $to);

        if ($save) {
            $letter->save();
        }
    }

    /** Whose desk the letter lands on. */
    private function holderFor(Document $letter, string $status): ?int
    {
        $role = match ($status) {
            Document::PENDING_DIRECTOR => 'Director of Inspection',
            Document::PENDING_SENIOR   => 'Senior Inspector',
            Document::PENDING_CHIEF    => 'Chief Inspector',
            Document::APPROVED         => 'Secretary',
            default                    => null,
        };

        if ($role === null) {
            return $letter->created_by;
        }

        $query = \App\Models\User::role($role)->where('is_active', true);

        if ($role === 'Director of Inspection') {
            $query->where('district_id', $letter->district_id);
        }

        return $query->value('id');
    }
}
