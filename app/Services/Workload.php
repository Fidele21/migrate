<?php

namespace App\Services;

use App\Http\Controllers\AssignmentController;
use App\Models\Document;
use App\Models\FineAppeal;
use App\Models\Inspection;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * What is waiting on one person, counted once.
 *
 * Three screens asked this question and three screens answered it
 * differently. A Director of Inspection saw "My Box 20" in the topbar,
 * "Inbox 42" on the dashboard, and thirty-three rows when they opened
 * My Box itself - three numbers for one desk, none of them wrong on its
 * own terms and no two of them agreeing:
 *
 *   the topbar counted reports owed a signature and nothing else, so
 *   every document sitting at a review stage was missing from it
 *
 *   the dashboard counted documents, so a report and the letter it is
 *   sealed with counted twice - they are two rows in the table and one
 *   piece of work
 *
 *   My Box counted the rows it drew, which is the right answer, and was
 *   the only place that knew the pairing rule
 *
 * A badge that disagrees with the page it opens is worse than no badge,
 * because the first thing it teaches is not to trust it. So the
 * question is asked here and nowhere else, and the three read the same
 * answer. The unit is a piece of work, not a document: a report shown
 * with its letter is one thing to open and is counted once.
 *
 * This also owns the queries themselves rather than only the counting.
 * Counting in one place and listing in another is how the two came
 * apart to begin with: the pairing rule lived in the controller that
 * drew the table, so nothing else could see it.
 */
class Workload
{
    /**
     * Everything on this person's desk, in the shape My Box draws it.
     *
     * The optional closures are My Box's own filter bar - district,
     * sector, cell, UPI, type, date. The badges pass none, because a
     * badge reports the whole desk; what a reader has narrowed their
     * page to is not what is outstanding.
     *
     * @param  null|callable  $onDocument  narrows a document query
     * @param  null|callable  $onInspection  narrows an inspection query
     * @return array{
     *     toSign: Collection,
     *     awaiting: Collection,
     *     lettersOwed: Collection,
     *     returned: Collection
     * }
     */
    public function desk(User $user, ?callable $onDocument = null, ?callable $onInspection = null): array
    {
        if (! Schema::hasTable('documents')) {
            return [
                'toSign'      => collect(),
                'awaiting'    => collect(),
                'lettersOwed' => collect(),
                'returned'    => collect(),
            ];
        }

        $awaiting = $this->awaitingReview($user, $onDocument);
        $toSign   = $this->awaitingSignature($user, $onDocument, $awaiting);

        /* The letters that moved into those pairs come out of the
           review queue, so one piece of work is counted and listed
           once. Only the ones that actually paired: a letter whose
           report this person does not sign is theirs to verify on its
           own, and stays. */
        $paired = $toSign->where('letterIsMine', true)->pluck('letter.id');

        if ($paired->isNotEmpty()) {
            $awaiting = $awaiting->reject(fn (Document $d) => $paired->contains($d->id))->values();
        }

        return [
            'toSign'      => $toSign,
            'awaiting'    => $awaiting,
            'lettersOwed' => $this->awaitingTheirLetter($user, $onInspection),
            'returned'    => $this->returnedToDrafter($user, $onDocument),
        ];
    }

    /**
     * The one summary every badge reads.
     *
     * Named by reason rather than given as a bare total, because a
     * number that says only "something" does not say whether it is
     * worth opening. The dashboard's Inbox button already named its
     * reasons; the topbar now names the same ones.
     *
     * @return array{total: int, reasons: array<string, int>}
     */
    public function summaryFor(User $user): array
    {
        $desk    = $this->desk($user);
        $reasons = [];

        /* A report to sign and a document to verify are both "a thing
           on your desk that somebody else is waiting on", which is why
           they are one reason and not two. */
        $toAct = $desk['toSign']->count() + $desk['awaiting']->count();

        if ($toAct) {
            $reasons['to review or sign'] = $toAct;
        }

        if ($n = $desk['lettersOwed']->count()) {
            $reasons['a letter to write'] = $n;
        }

        if ($n = $desk['returned']->count()) {
            $reasons['returned for revision'] = $n;
        }

        if (Schema::hasTable('assignments')) {
            if ($n = AssignmentController::openCountFor($user)) {
                $reasons['assigned and not yet done'] = $n;
            }
        }

        if (Schema::hasTable('fine_appeals')) {
            $n = FineAppeal::where('status', FineAppeal::OPEN)
                ->whereNull('response_document_id')
                ->get()
                ->filter(fn (FineAppeal $a) => $a->mayBeDraftedBy($user))
                ->count();

            if ($n) {
                $reasons['awaiting your response'] = $n;
            }
        }

        return ['total' => array_sum($reasons), 'reasons' => $reasons];
    }

    /* ==============================================================
       The queues themselves
       ============================================================== */

    /**
     * Reports this person can sign today, each with its letter.
     *
     * Filtered in PHP rather than SQL because whether the signature is
     * owed depends on every officer having signed first and on the
     * letter having arrived, which are rules rather than columns - see
     * Document::awaitingSignatureFrom(). The inspection's documents are
     * eager-loaded for the second of those: it asks each inspection for
     * the letter accompanying it, one query a row otherwise.
     *
     * The premises' zonings come down with it because the queue prints
     * them, and because the siting question behind the decision column
     * reads them - Entity::zoningList() goes to the table otherwise,
     * once a row.
     *
     * @return Collection<int, array{report: Document, letter: ?Document, letterIsMine: bool, since: mixed}>
     */
    private function awaitingSignature(User $user, ?callable $onDocument, Collection $awaiting): Collection
    {
        $awaitingIds = $awaiting->pluck('id');

        return Document::where('type', 'report')
            ->where('signature_stage', 'pending_signatures')
            ->whereNull('sealed_at')
            ->when($onDocument, fn ($q) => $q->tap($onDocument))
            ->with('inspection.entity.zonings', 'inspection.team', 'inspection.documents', 'signatures')
            ->get()
            ->filter(fn (Document $d) => $d->awaitingSignatureFrom($user))
            ->values()
            ->map(function (Document $report) use ($awaitingIds) {
                $letter = $report->inspection?->accompanyingLetter();

                return [
                    'report'       => $report,
                    'letter'       => $letter,
                    'letterIsMine' => $letter !== null && $awaitingIds->contains($letter->id),
                    /* How long this has been somebody's to act on.
                       handedToDirectorAt() is the moment the report -
                       with its letter, where one is owed - actually
                       arrived on the approving desk. It is null while
                       the team is still signing, and then the wait
                       began when the report was opened for signature. */
                    'since' => $report->handedToDirectorAt() ?? $report->signatures_opened_at,
                ];
            });
    }

    /** Documents at a stage this person answers for - see Document::scopeAwaitingAction(). */
    private function awaitingReview(User $user, ?callable $onDocument): Collection
    {
        return Document::with(['creator', 'inspection.entity'])
            ->awaitingAction($user)
            ->when($onDocument, fn ($q) => $q->tap($onDocument))
            ->orderBy('submitted_at')
            ->get();
    }

    /**
     * Their own reports, finished by the team and waiting on a letter.
     *
     * Scoped to the officers who conducted the visit, and not to the
     * district's Director as well. A Director may still raise a letter
     * nobody got round to writing - Inspection::letterMayBeDraftedBy()
     * allows it from the inspection itself - but putting every such
     * case on their desk would move the wall rather than take it down.
     *
     * @return Collection<int, array{inspection: Inspection, letter: ?Document, since: mixed}>
     */
    private function awaitingTheirLetter(User $user, ?callable $onInspection): Collection
    {
        return Inspection::with('entity.zonings', 'documents')
            ->forOfficer($user)
            ->where('status', 'completed')
            ->whereHas('documents', fn ($q) => $q->where('type', 'report')->whereNull('sealed_at'))
            ->when($onInspection, fn ($q) => $q->tap($onInspection))
            ->orderByDesc('inspection_date')
            ->get()
            ->filter(fn (Inspection $i) => $i->reportSignedByTeam() && $i->sealRefusal() !== null)
            ->values()
            ->map(fn (Inspection $i) => [
                'inspection' => $i,
                'letter'     => $i->accompanyingLetter(),
                /* The wait began when the last officer signed: that is
                   the moment the letter became the only thing left, and
                   so the moment this started being late. */
                'since' => $i->report()?->teamSignedAt(),
            ]);
    }

    /**
     * Documents a reviewer actually sent back to this person.
     *
     * Returned means returned. Their own unfinished drafts are not
     * this: a letter begun that morning is not a rejection, and
     * reporting it as one teaches an officer to close the panel
     * without reading it - with a letter the Director really did send
     * back sitting in the same list.
     *
     * Two shapes of the same thing. A letter carries it as a status,
     * because a letter is reviewed in stages and RETURNED is one of
     * them. A report cannot: it is signed rather than reviewed, so a
     * report sent back leaves the signing chain instead - no stage
     * open, and returned_at saying why it has none. See
     * Document::isReturnedForCorrection(), which is that pair of
     * conditions, and ReportSignatureController::returnForCorrection().
     */
    private function returnedToDrafter(User $user, ?callable $onDocument): Collection
    {
        return Document::with(['inspection.entity', 'transitionLog.actor'])
            ->where('created_by', $user->id)
            ->where(fn ($q) => $q
                ->where('status', Document::RETURNED)
                ->orWhere(fn ($report) => $report
                    ->whereNotNull('returned_at')
                    ->whereNull('signature_stage')
                    ->whereNull('sealed_at')))
            ->when($onDocument, fn ($q) => $q->tap($onDocument))
            ->orderByDesc('updated_at')
            ->get();
    }
}
