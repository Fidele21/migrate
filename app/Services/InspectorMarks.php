<?php

namespace App\Services;

use App\Http\Controllers\InspectionTypeController;
use App\Models\Assignment;
use App\Models\Inspection;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * How well an inspector has kept to the assignments they were given.
 *
 * A mark is earned once the inspection was done, the report was written,
 * and the report left the inspection team for the Director of
 * Inspection: every officer who attended having signed it, and - where
 * the findings require something of an owner - the letter saying so
 * having gone up with it. The report and its letter travel together, so
 * the handover is the later of the two. That is the last act the team
 * itself owes, and it is what this screen times; see
 * Document::handedToDirectorAt().
 *
 * It used to be the seal. The seal is the Director's signature, and
 * waiting for it marked an inspector on somebody else's clock: a team
 * that handed everything over on the morning of the due date lost ten
 * marks for every day it then sat on a desk above them, which they
 * could neither sign for nor reasonably chase. What is theirs is doing
 * the work and handing the paperwork up, so that is what is timed.
 * Work still with the team is not scored either way, favourable or
 * not.
 *
 * Which inspections count toward which assignment is asked the way
 * Assignment itself asks it - by type, by officer or team, by date
 * falling inside the assignment's own window, within the area it names.
 * See Assignment::doneBy() and Assignment::done().
 *
 * It is asked of the team that conducted the visit rather than of the
 * one account that recorded it: a report is signed by everyone who was
 * there, and a mark is for having done the work and seen the paperwork
 * through, not for having been the one to press Save. See
 * Inspection::scopeForOfficer(), which settles who conducted an
 * inspection everywhere else on the platform, and reportsFor() below.
 *
 * A mark is timeliness, not quality - compliance and accuracy are a
 * different question, already answered by App\Services\InspectionStats.
 * Handed over by the close of the assignment's due date - six in the
 * evening, Kigali time, see Assignment::deadlineAt() - scores 85; after
 * that it loses 10 for every day late, down to a floor of nothing. The
 * score shown for a type, and overall, is the mean of every handed-over
 * report's own mark.
 */
final class InspectorMarks
{
    /** The mark a report earns handed over on time - not a perfect 100. */
    private const ON_TIME_MARK = 85;

    /** Lost for every day the handover falls after the deadline. */
    private const LATE_PENALTY_PER_DAY = 10;

    /**
     * @return array<int, array{
     *   inspector: User,
     *   byType: array<string, array{name: string, handedOver: int, onTime: int, pct: ?float}>,
     *   overall: array{handedOver: int, onTime: int, pct: ?float},
     * }>
     */
    public static function forInspectors(Collection $inspectors): array
    {
        return $inspectors->map(fn (User $inspector) => self::forInspector($inspector))->all();
    }

    public static function forInspector(User $inspector): array
    {
        $byType = [];
        $overallHandedOver = 0;
        $overallOnTime     = 0;
        $overallMarks      = 0;

        foreach (self::assignmentsByType($inspector) as $typeCode => $assignments) {
            $handedOver = 0;
            $onTime     = 0;
            $marks      = 0;

            foreach (self::reportsFor($assignments, $inspector) as $report) {
                $handedOver++;
                $marks += self::mark($report['daysLate']);

                if ($report['daysLate'] === 0) {
                    $onTime++;
                }
            }

            $byType[$typeCode] = [
                'name'       => self::typeName($typeCode),
                'handedOver' => $handedOver,
                'onTime'     => $onTime,
                'pct'        => $handedOver ? round($marks / $handedOver, 1) : null,
            ];

            $overallHandedOver += $handedOver;
            $overallOnTime     += $onTime;
            $overallMarks      += $marks;
        }

        return [
            'inspector' => $inspector,
            'byType'    => $byType,
            'overall'   => [
                'handedOver' => $overallHandedOver,
                'onTime'     => $overallOnTime,
                'pct'        => $overallHandedOver
                    ? round($overallMarks / $overallHandedOver, 1)
                    : null,
            ],
        ];
    }

    /**
     * Every report that counts toward one inspector's mark in one type -
     * the detail behind the figure shown on the list, so a Director can
     * see exactly which visits were late rather than taking the
     * percentage on faith.
     *
     * @return array<int, array{
     *   inspection: Inspection, assignment: Assignment, handedOverAt: Carbon,
     *   daysLate: int, mark: int,
     * }>
     */
    public static function detailsFor(User $inspector, string $typeCode): array
    {
        $assignments = self::assignmentsByType($inspector)[$typeCode] ?? collect();

        return self::reportsFor($assignments, $inspector)
            ->sortByDesc(fn ($r) => $r['handedOverAt'])
            ->values()
            ->all();
    }

    /** This inspector's own active assignments, grouped by type. */
    private static function assignmentsByType(User $inspector): Collection
    {
        return Assignment::where('status', '!=', Assignment::CANCELLED)
            ->whereHas('members', fn ($q) => $q->where('users.id', $inspector->id))
            ->get()
            ->groupBy('type_code');
    }

    /**
     * One report's own mark: full marks handed over on time, ten off for
     * every day late, never below nothing.
     */
    private static function mark(int $daysLate): int
    {
        return max(0, self::ON_TIME_MARK - self::LATE_PENALTY_PER_DAY * $daysLate);
    }

    /**
     * Whole days between the close of the due date and the day the
     * report reached the Director.
     *
     * The due date closes at six in the evening rather than at midnight;
     * Assignment::deadlineAt() holds that rule and the clock it is read
     * on. Anything in by then is on time and loses nothing.
     *
     * Past it the count is by the calendar day, and never less than one:
     * a handover at 18:30 on the due date is a day late rather than a
     * fraction of one, and one at nine the next morning is a day late
     * too rather than two. The days are counted in Kigali, because an
     * evening in Kigali is already tomorrow nowhere but in a UTC column.
     */
    private static function daysLate(Carbon $handedOverAt, Assignment $assignment): int
    {
        $deadline = $assignment->deadlineAt();

        if ($handedOverAt->lessThanOrEqualTo($deadline)) {
            return 0;
        }

        $handedDay = $handedOverAt->copy()->setTimezone(TableExport::ZONE)->startOfDay();
        $dueDay    = $deadline->copy()->setTimezone(TableExport::ZONE)->startOfDay();

        return max(1, (int) abs($dueDay->diffInDays($handedDay)));
    }

    /**
     * The reports that count toward this inspector across this set of
     * assignments (all of one type) - their own inspections where an
     * assignment is theirs alone, or the whole team's where it is held
     * as a team, credited to every member alike.
     *
     * "Their own" is the team the inspection was conducted by, not the
     * account that typed it in - Inspection::scopeForOfficer(), the same
     * definition the dashboards and listings already use. Two officers
     * who visit a site together sign one report between them, and only
     * one of them saves it; the other was no less there, and had been
     * earning nothing for it.
     *
     * A report the team has not finished - unsigned by one of them, or
     * waiting on the letter it has to travel with - is left out of the
     * figure entirely rather than counted as late: it has not been
     * handed over, so there is nothing yet to time.
     *
     * @param  Collection<int, Assignment>  $assignments
     * @return Collection<int, array{inspection: Inspection, assignment: Assignment, handedOverAt: Carbon, daysLate: int, mark: int}>
     */
    private static function reportsFor(Collection $assignments, User $inspector): Collection
    {
        return $assignments->flatMap(function (Assignment $assignment) use ($inspector) {
            /* Who the work has to have been done by for it to count here.
               A team assignment is credited to every member alike, so any
               member's visit counts for all of them; an assignment held
               alone counts only what its own holder did. */
            $officers = $assignment->sharing === Assignment::TEAM
                ? $assignment->members
                : collect([$inspector]);

            return $assignment->narrowToArea(
                Inspection::where('type_code', $assignment->type_code)
                    ->where('status', 'completed')
                    ->forAnyOfficer($officers)
                    ->whereBetween('inspection_date', [$assignment->starts_on, $assignment->due_on])
            )
                ->with(['entity', 'team', 'documents' => fn ($q) => $q->where('type', 'report')])
                ->get()
                ->flatMap(fn ($inspection) => $inspection->documents
                    ->map(function ($report) use ($inspection, $assignment) {
                        /* The inspection is already in hand, and the
                           handover reads it for the team who had to have
                           signed. Handing it to the report rather than
                           letting the report fetch its own saves loading
                           the inspection, and its team with it, again
                           for every report. */
                        $report->setRelation('inspection', $inspection);

                        $handedOverAt = $report->handedToDirectorAt();

                        if (! $handedOverAt) {
                            return null;
                        }

                        $daysLate = self::daysLate($handedOverAt, $assignment);

                        return [
                            'inspection'   => $inspection,
                            'assignment'   => $assignment,
                            'handedOverAt' => $handedOverAt,
                            'daysLate'     => $daysLate,
                            'mark'         => self::mark($daysLate),
                        ];
                    })
                    ->filter()
                    ->values());
        });
    }

    private static function typeName(string $code): string
    {
        try {
            return InspectionTypeController::resolve($code)['name'];
        } catch (\Throwable $e) {
            return Str::headline($code);
        }
    }
}
