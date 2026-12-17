<?php

namespace App\Services;

use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * How promptly the Director of Inspection clears what reaches their desk.
 *
 * The other half of App\Services\InspectorMarks. One handover, two
 * clocks: the moment a report leaves the inspection team for the
 * Director - every officer who attended having signed it, and the
 * letter it travels with having gone up too - the team's clock stops
 * and the Director's starts. Both read the same instant, so neither
 * office can be marked on the other's delay. See
 * Document::handedToDirectorAt(), which states that instant once.
 *
 * What is owed here is the review: reading the report the team sent up
 * and closing it with the Director's own signature, which is the seal.
 * It is owed by one o'clock in the afternoon on the day after the
 * report arrived - work that lands on a Monday afternoon is answered by
 * Tuesday lunchtime. In by then scores 85; after that it loses 10 for
 * every twenty-four hours, down to a floor of nothing.
 *
 * A report sent back to the team for correction is not a review
 * completed and is not scored as one. It is also not held against the
 * Director: returning it voids the signatures it carried, so the team
 * owes its handover afresh, and handedToDirectorAt() then reads the day
 * they hand it up again. Both clocks restart together, which is what
 * returning a report means - see
 * ReportSignatureController::returnForCorrection().
 *
 * A review not yet given is not scored either way, favourable or not,
 * exactly as work still with the team is not scored on the inspector's
 * side. It is counted and shown all the same - waiting, and how much of
 * it is already past one o'clock - because that is the part the
 * Director can still do something about.
 *
 * This is a mark on the desk, not on a login. Both halves of it - the
 * reviews closed and the reports still waiting - are read by district,
 * because an office is covered when its holder is away rather than
 * suspended, and a district's review timeliness is the district's
 * however it was staffed that week.
 *
 * It was attributed by signature at first, and that was wrong in a way
 * only real data showed: on an installation where every seal had been
 * given by an officer covering the desk, the Director's own screen
 * printed no mean mark at all over twenty-three reports waiting on that
 * same desk - one half of it counting the person, the other counting
 * the office. Who gave each review is named on its row instead, which
 * is where that fact belongs: visible, rather than the hidden thing a
 * whole figure turns on.
 *
 * This is timeliness, not judgement. Whether a report should have been
 * sealed or sent back is a different question, and not one a percentage
 * answers.
 */
final class DirectorMarks
{
    /** The mark a review earns given on time - not a perfect 100. */
    public const ON_TIME_MARK = 85;

    /** Lost for every twenty-four hours the review runs past its hour. */
    public const LATE_PENALTY_PER_PERIOD = 10;

    /**
     * The hour of the following day a review is owed by - one in the
     * afternoon, Kigali time.
     *
     * The team's own deadline is 18:00, the hour the unit closes
     * (Assignment::DEADLINE_HOUR). The Director's is the middle of the
     * next day rather than its end, so that a report sealed on time
     * still has an afternoon left in which to travel on up the chain.
     */
    public const REVIEW_HOUR = 13;

    /**
     * How many reviews to read behind one mark.
     *
     * A desk that has been running for years is not asking how it did
     * in 2024, and the figure on an inbox card should not cost a full
     * table scan to print. The most recent reviews, newest first.
     */
    private const WINDOW = 200;

    /**
     * Every Director's standing, for the table on the Monitor screen -
     * one row each, in the order they are given.
     *
     * The counterpart of InspectorMarks::forInspectors(), and read by
     * the same screen: a Senior or Chief Inspector sees how each
     * district's teams are handing work up, and now how promptly the
     * desk above those teams is clearing it. Who may read it is
     * User::supervisesDirectors().
     *
     * @param  Collection<int, User>  $directors
     * @return array<int, array<string, mixed>>
     */
    public static function forDirectors(Collection $directors): array
    {
        return $directors->map(fn (User $d) => self::forDirector($d))->all();
    }

    /**
     * One Director's standing: the figure the card prints, and the two
     * lists it was made from.
     *
     * Both lists come back with it rather than being asked for again,
     * because the card and the screen it opens are the same question
     * read at two depths - and asking twice is how a card comes to
     * disagree with the table underneath it.
     *
     * @return array{
     *   director: User,
     *   reviewed: int, onTime: int, late: int, pct: ?float,
     *   waiting: int, overdue: int, dueNext: ?Carbon,
     *   reviews: Collection, pending: Collection,
     * }
     */
    public static function forDirector(User $director): array
    {
        $reviews = self::reviewsOn($director);
        $pending = self::waitingOn($director);

        $onTime = $reviews->where('periodsLate', 0)->count();

        return [
            'director' => $director,
            'reviewed' => $reviews->count(),
            'onTime'   => $onTime,
            'late'     => $reviews->count() - $onTime,
            'pct'      => $reviews->isEmpty()
                ? null
                : round($reviews->sum('mark') / $reviews->count(), 1),
            'waiting'  => $pending->count(),
            'overdue'  => $pending->where('isOverdue', true)->count(),
            /* The soonest hour still ahead of them. waitingOn() is
               already ordered by it, so the first one not yet past is
               the next one owed. */
            'dueNext'  => $pending->firstWhere('isOverdue', false)['dueBy'] ?? null,
            'reviews'  => $reviews,
            'pending'  => $pending,
        ];
    }

    /**
     * Every review closed on this desk, newest first - the detail
     * behind the figure, so nobody has to take the percentage on
     * faith.
     *
     * Read by district, exactly as waitingOn() below reads what is
     * still owed. The two have to answer the same question or the
     * screen contradicts itself, and it did: the reviews were counted
     * by whose signature closed them while the waiting queue was
     * counted by whose desk they sat on, so a Director whose seals had
     * been given by an officer covering for them met "no mean mark"
     * printed over twenty-three reports waiting on that same desk.
     *
     * The desk is the right reading of the two. A district's review
     * timeliness is the district's however the office was staffed that
     * week - an absent Director's work is covered, not suspended - and
     * who actually gave each review is named on the row rather than
     * being the thing the whole figure silently turns on. See
     * 'reviewer' below, which the screen prints.
     *
     * @return Collection<int, array{
     *   report: Document, arrivedAt: Carbon, decidedAt: Carbon,
     *   dueBy: Carbon, periodsLate: int, mark: int, reviewer: ?string,
     * }>
     */
    public static function reviewsOn(User $director): Collection
    {
        return self::onThisDesk($director)
            ->whereHas('signatures', fn ($q) => $q
                ->whereIn('stage', Document::APPROVAL_STAGES))
            ->orderByDesc('sealed_at')
            ->limit(self::WINDOW)
            ->get()
            ->map(function (Document $report) {
                $arrivedAt = $report->handedToDirectorAt();
                $approval  = self::approval($report);

                /* Neither can be read: a report whose team signatures
                   were rewritten by a migration, or whose approval was
                   set aside after the fact. Left out rather than
                   guessed at - a mark nobody can account for is worse
                   than no mark. */
                if (! $arrivedAt || ! $approval) {
                    return null;
                }

                $decidedAt   = Carbon::parse($approval->signed_at);
                $periodsLate = self::periodsLate($arrivedAt, $decidedAt);

                return [
                    'report'      => $report,
                    'arrivedAt'   => $arrivedAt,
                    'decidedAt'   => $decidedAt,
                    'dueBy'       => self::deadlineFor($arrivedAt),
                    'periodsLate' => $periodsLate,
                    'mark'        => self::mark($periodsLate),
                    'reviewer'    => $approval->signer_name,
                ];
            })
            ->filter()
            ->values();
    }

    /**
     * Reports on this desk the team has handed up and the Director has
     * not yet answered, soonest owed first - which is also longest
     * waiting first, the two being the same order read from either end.
     *
     * Read by district rather than by signature, because nothing has
     * been signed yet: what is waiting is the desk's, and an officer
     * standing in for the office sees the office's queue. It is the
     * same work My Box already lists; what this adds is the hour each
     * one is owed by.
     *
     * @return Collection<int, array{
     *   report: Document, arrivedAt: Carbon, dueBy: Carbon, isOverdue: bool,
     * }>
     */
    public static function waitingOn(User $director): Collection
    {
        return self::onThisDesk($director)
            ->whereNull('sealed_at')
            ->whereDoesntHave('signatures', fn ($q) => $q
                ->whereIn('stage', Document::APPROVAL_STAGES))
            ->get()
            ->map(function (Document $report) {
                $arrivedAt = $report->handedToDirectorAt();

                /* Still with the team - unsigned by one of them, or
                   waiting on the letter it has to travel with. It has
                   not arrived, so there is nothing yet to time. */
                if (! $arrivedAt) {
                    return null;
                }

                $dueBy = self::deadlineFor($arrivedAt);

                return [
                    'report'    => $report,
                    'arrivedAt' => $arrivedAt,
                    'dueBy'     => $dueBy,
                    'isOverdue' => now()->greaterThan($dueBy),
                ];
            })
            ->filter()
            ->sortBy(fn ($row) => $row['dueBy'])
            ->values();
    }

    /**
     * When the review of a report that arrived at this moment is owed -
     * one in the afternoon, Kigali time, on the following day.
     *
     * Built on the city's clock and returned as UTC, because UTC is
     * what the timestamps compared against it are stored in:
     * config/app.php is still UTC, and TableExport::ZONE holds the one
     * statement of which clock Kigali reads. An evening in Kigali is
     * already tomorrow in a UTC column, so a report handed over at
     * half past nine on a Monday night is answered by Tuesday lunchtime
     * and not by Wednesday's.
     *
     * Calendar days, weekends included. The unit's own due dates run on
     * the calendar too (Assignment::deadlineAt()), and a report that sat
     * over a weekend has sat over a weekend however it is counted.
     */
    public static function deadlineFor(Carbon $arrivedAt): Carbon
    {
        return $arrivedAt->copy()
            ->setTimezone(TableExport::ZONE)
            ->addDay()
            ->setTime(self::REVIEW_HOUR, 0)
            ->utc();
    }

    /**
     * One review's own mark: full marks given on time, ten off for
     * every twenty-four hours late, never below nothing.
     */
    public static function mark(int $periodsLate): int
    {
        return max(0, self::ON_TIME_MARK - self::LATE_PENALTY_PER_PERIOD * $periodsLate);
    }

    /**
     * How many twenty-four hour periods the review ran past its hour.
     *
     * Anything in by one o'clock on the following day is on time and
     * loses nothing. Past it the count is by the clock rather than by
     * the calendar - the rule is ten for each twenty-four hours - and
     * never less than one: a review given at 13:30 on the day it was
     * owed is one period late rather than a fraction of one, and the
     * second period does not begin until 13:00 the day after.
     */
    public static function periodsLate(Carbon $arrivedAt, Carbon $decidedAt): int
    {
        $dueBy = self::deadlineFor($arrivedAt);

        if ($decidedAt->lessThanOrEqualTo($dueBy)) {
            return 0;
        }

        return max(1, (int) ceil(abs($dueBy->diffInSeconds($decidedAt)) / 86400));
    }

    /**
     * The signature that closed the review of this report.
     *
     * The approval - given as the approval alone, or as the one
     * signature of an officer who was also on the visit
     * (Document::STAGE_BOTH). On an ordinary report that signature is
     * the seal; on a desk review's report the seal is the Senior
     * Inspector's and this is the Director's verification before it,
     * which is still the whole of what the desk was asked for. See
     * Document::sealingStages().
     *
     * The earliest, where there is more than one: the review was
     * finished the first time it was finished. The signature itself
     * rather than its hour, because the row names who gave it.
     *
     * Read off the signatures the window already loaded, so a hundred
     * reports cost one query here rather than a hundred.
     */
    private static function approval(Document $report): ?\App\Models\DocumentSignature
    {
        return $report->signatures
            ->whereIn('stage', Document::APPROVAL_STAGES)
            ->sortBy('signed_at')
            ->first();
    }

    /**
     * The reports waiting on this desk, before the arrival of each is
     * read - narrowed to the district the office answers for.
     *
     * readsWholeCity() rather than isCityWide(), so an officer standing
     * in for a city office is handed that office's queue rather than an
     * empty one. It is the narrowing Document::scopeAwaitingAction()
     * applies to the same work in My Box, so the card cannot disagree
     * with the queue it sits above.
     *
     * The reviews already given are not narrowed this way: a signature
     * names who gave it, so work a Director closed before they moved
     * desks is still theirs.
     */
    private static function onThisDesk(User $director)
    {
        return self::withWhatTheClocksRead(Document::where('type', 'report'))
            ->when(! $director->readsWholeCity(),
                fn ($q) => $q->where('district_id', $director->district_id));
    }

    /**
     * Everything both clocks are read from, loaded with the window
     * rather than asked for a report at a time.
     *
     * Document::handedToDirectorAt() reads the live signatures and, on a
     * finding that owes one, the letter the report travels with. Both
     * answer off a loaded relation where there is one - see
     * Document::teamSignedAt() and Inspection::accompanyingLetter() - so
     * loading them here is the difference between a handful of queries
     * for a window of two hundred reports and four hundred.
     *
     * The entity comes too, because the detail screen names the
     * premises each review was of.
     */
    private static function withWhatTheClocksRead($query)
    {
        return $query->with([
            'signatures',
            'inspection.entity',
            'inspection.documents',
        ]);
    }
}
