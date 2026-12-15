<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\DocumentTransition;
use App\Models\Inspection;
use App\Models\User;
use App\Services\LetterFile;
use App\Services\LetterTemplates;
use App\Services\LetterText;
use App\Services\SignatureNotifier;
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
 *
 * The Director sees both unsigned. A letter is drafted once the officers
 * who conducted the inspection have signed their report, not once the
 * Director has sealed it, so the two reach that desk together: the
 * Director seals the report and verifies the letter raised on it. The
 * seal is what lets the letter go further - see assertReportIsSealed().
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
            /* Whether this officer holds the next stage as well as this
               one, and so passes both in one act - which the button has
               to say before it is pressed. Worked out here rather than in
               the template because it is a question about authority. */
            'carries'    => $letter->collapsesStagesFor(auth()->user()),
            'actingAs'   => auth()->user()->actingOffice(),
        ]);
    }

    /** Send a draft to the district Director, with its report. */
    public function submit(Request $request, Document $letter)
    {
        $this->authorise($letter, Document::PENDING_DIRECTOR);
        $this->assertHasWording($letter);

        $report = $this->reportFor($letter);

        /* A letter states findings; the report evidences them. Sending
           one without the other asks the recipient to accept an
           assertion without its basis.

           What is asked for is the team's signatures, not the seal. The
           seal used to be required here, which is no longer possible:
           the report cannot seal until this letter has reached the
           Director (Inspection::sealRefusal()), so requiring the seal
           before the letter could be sent would leave each waiting on
           the other and neither able to move. The seal is asked for one
           step later instead - when the letter leaves the Director's
           desk, see advance() - which keeps the rule that nothing is
           transmitted on an unsealed report.

           Asked before the move, not after. It used to be checked after
           the letter had already been moved and the transition written,
           so a refusal left the letter sitting at the Director with a
           422 on the screen. */
        if ($letter->type === 'letter' && $letter->inspection_id) {
            abort_unless($report, 422,
                'This letter has no inspection report behind it. A letter states findings '
                . 'and the report is what evidences them, so one has to be drawn up and '
                . 'signed before the letter is sent on.');

            abort_unless($report->teamHasSigned(), 422,
                'Every officer who conducted this inspection must sign the report before '
                . 'the letter is sent on. The two travel together: the Director seals the '
                . 'report and verifies the letter it carries.');
        }

        $this->move($letter, Document::PENDING_DIRECTOR, $request->input('comment'));

        /* The Director was not told when the team finished signing,
           because they could not seal without this letter. They are told
           now that both are on their desk. */
        if ($report && ! $report->isSealed()) {
            app(SignatureNotifier::class)->afterSigning(
                $report, auth()->user(), collect(), $this->approvers($report)
            );
        }

        return redirect()->route('letter.show', $letter)
            ->with('status', 'Letter submitted to the Director of Inspection for verification, '
                . 'with the report it rests on.');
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

        /* Leaving the Director's desk. This is where the seal is now
           asked for: the Director has the report and the letter in front
           of them, and passing the letter on without having sealed the
           report would send it up the chain resting on findings the City
           has not adopted. */
        if ($next === Document::PENDING_SENIOR) {
            $this->assertReportIsSealed($letter);
        }

        /* Where one officer holds consecutive stages - a Senior Inspector
           standing in for an absent Chief, who holds both
           document.verify.city and document.approve - the whole run is
           one act rather than two clicks that would read as two
           independent reviews. Document::reviewPathFor() explains why.

           The path is empty for a submission and for an issue, neither
           of which is a review stage, and those fall through to the plain
           single move below exactly as before. */
        $path = $letter->reviewPathFor(auth()->user());

        // The approval freezes the letter, so it has its own method.
        if ($path !== [] && end($path) === Document::APPROVED) {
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
        /* The path is the authorisation. It walks the chain from where
           the letter actually sits, asking the same three questions
           DocumentPolicy asks of every hop - legal move, permission
           held, district covered - so a letter reached from an earlier
           stage by an officer holding both is authorised for every stage
           it passes, and one reached by an officer holding none is
           refused. authorise() could not serve here: it asks only
           whether APPROVED is legal from the current status, which for a
           letter still sitting at pending_senior it is not. */
        $path = $letter->reviewPathFor(auth()->user());

        abort_unless($path !== [] && end($path) === Document::APPROVED, 403,
            'You cannot approve this letter.');

        $this->assertHasWording($letter);
        $this->assertReportIsSealed($letter);

        DB::transaction(function () use ($letter, $request, $path) {
            $this->carry($letter, $path, $request->input('comment'), false);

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

    /**
     * The report this letter rests on, if it rests on one.
     *
     * An appeal response carries the inspection of the fine it answers
     * but is not raised from its findings, so it is not held to them;
     * only an enforcement letter is.
     */
    private function reportFor(Document $letter): ?Document
    {
        if ($letter->type !== 'letter' || ! $letter->inspection_id) {
            return null;
        }

        return Document::where('inspection_id', $letter->inspection_id)
            ->where('type', 'report')
            ->latest('id')
            ->first();
    }

    /**
     * Nothing is transmitted on a report the City has not closed.
     *
     * Asked where the letter leaves the Director and again at approval,
     * which are the two points past which it is no longer in the hands
     * of anybody who can seal the report.
     */
    private function assertReportIsSealed(Document $letter): void
    {
        $report = $this->reportFor($letter);

        if (! $report) {
            return;
        }

        abort_unless($report->isSealed(), 422,
            'The inspection report has not been sealed. The Director signs the report and '
            . 'verifies this letter together - seal the report on the inspection page, then '
            . 'send the letter on.');

        abort_unless($report->sealIntact(), 422,
            'The report has changed since it was signed. It must be re-signed before this '
            . 'letter goes any further.');
    }

    /** Those who may seal this report once the officers have signed. */
    private function approvers(Document $report): \Illuminate\Support\Collection
    {
        return User::where('is_active', true)
            ->get()
            ->filter(fn (User $u) => $u->can('report.approve')
                                     && $u->coversDistrict($report->district_id))
            ->values();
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
     * Carry a letter through a run of stages as one act.
     *
     * A row per stage, because the letter really did pass each of them
     * and the trail has to show which authority carried it through each -
     * for a Senior Inspector standing in for the Chief, that is their own
     * office at one stage and a borrowed one at the next. Writing a
     * single row from pending_senior to approved would lose that, and
     * document_transitions is insert-only precisely so that what it says
     * cannot be tidied up later.
     *
     * The officer's own comment belongs to the act, so it goes on the
     * first row; the rows after it say instead that the same officer
     * carried the letter on in the same act, so nobody reading the log
     * later mistakes a collapsed run for two separate reviews.
     */
    private function carry(Document $letter, array $path, ?string $comment, bool $save = true): void
    {
        $user   = auth()->user();
        $office = $user->actingOffice();

        foreach (array_values($path) as $i => $to) {
            $this->move($letter, $to, $i === 0 ? $comment : sprintf(
                'Carried on in the same act by %s%s.',
                $user->name,
                $office ? ', standing in for the ' . $office : ''
            ), false);
        }

        if ($save) {
            $letter->save();
        }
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
            /* Names the borrowed office as well as the officer's own,
               where this particular move used one. Asked of the move's
               own permission - read before the status changes, so it is
               the permission this hop actually required - because a
               collapsed run uses the officer's own office at one stage
               and a lent one at the next. See User::roleForRecord(). */
            'actor_role'  => $user->roleForRecord($letter->permissionFor($to)),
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

        $holder = $query->value('id');

        /* The officer who holds the office, even while they are away.
           ------------------------------------------------------------
           Work not yet verified or approved stays theirs. A handover
           lends the authority to act on it - that is Gate::after, and
           the queue it fills is Document::scopeAwaitingAction(), which
           reads the status and the reader's permissions and never this
           column. So a stand-in finds the letter whatever is written
           here, and writing their name here would not help them find it.

           What it would do is give away a piece of work for good. The
           handover lapses on its own at midnight on its last day, and a
           letter still unsigned would be left recorded against an
           Inspector who no longer holds the authority, while the
           returning Director's own unfinished work no longer says it is
           theirs. The office keeps its work; only the acting is lent.

           The stand-in stands here in one case only: an office with no
           active holder at all, where there is nobody else to name. */
        return $holder
            ?? \App\Models\RoleDelegation::standInFor($role, $letter->district_id);
    }
}
