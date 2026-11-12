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
 * A mark is earned once, and only once, a report closes the loop all the
 * way: the inspection was done, the report was written, and the report
 * was signed - sealed. Nothing short of that is marked, because what a
 * Director needs from this screen is not "was the visit made" but "is
 * this finished and can I rely on the paperwork" - and sealed_at is the
 * one fact on the platform that answers that. Work still awaiting a
 * seal is not yet scored either way, favourable or not: the clock on it
 * may belong to a reviewer above the inspector, not to them.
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
 * Sealed on or before the assignment's due date scores 85; sealed after
 * it loses 10 for every day late, down to a floor of nothing. The score
 * shown for a type, and overall, is the mean of every sealed report's
 * own mark.
 */
final class InspectorMarks
{
    /** The mark a report earns sealed exactly on time - not a perfect 100. */
    private const ON_TIME_MARK = 85;

    /** Lost for every day the seal falls after the assignment's due date. */
    private const LATE_PENALTY_PER_DAY = 10;

    /**
     * @return array<int, array{
     *   inspector: User,
     *   byType: array<string, array{name: string, sealed: int, onTime: int, pct: ?float}>,
     *   overall: array{sealed: int, onTime: int, pct: ?float},
     * }>
     */
    public static function forInspectors(Collection $inspectors): array
    {
        return $inspectors->map(fn (User $inspector) => self::forInspector($inspector))->all();
    }

    public static function forInspector(User $inspector): array
    {
        $byType = [];
        $overallSealed = 0;
        $overallOnTime = 0;
        $overallMarks  = 0;

        foreach (self::assignmentsByType($inspector) as $typeCode => $assignments) {
            $sealed = 0;
            $onTime = 0;
            $marks  = 0;

            foreach (self::reportsFor($assignments, $inspector) as $report) {
                $sealed++;
                $marks += self::mark($report['daysLate']);

                if ($report['daysLate'] === 0) {
                    $onTime++;
                }
            }

            $byType[$typeCode] = [
                'name'   => self::typeName($typeCode),
                'sealed' => $sealed,
                'onTime' => $onTime,
                'pct'    => $sealed ? round($marks / $sealed, 1) : null,
            ];

            $overallSealed += $sealed;
            $overallOnTime += $onTime;
            $overallMarks  += $marks;
        }

        return [
            'inspector' => $inspector,
            'byType'    => $byType,
            'overall'   => [
                'sealed' => $overallSealed,
                'onTime' => $overallOnTime,
                'pct'    => $overallSealed ? round($overallMarks / $overallSealed, 1) : null,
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
     *   inspection: Inspection, assignment: Assignment, sealedAt: Carbon,
     *   daysLate: int, mark: int,
     * }>
     */
    public static function detailsFor(User $inspector, string $typeCode): array
    {
        $assignments = self::assignmentsByType($inspector)[$typeCode] ?? collect();

        return self::reportsFor($assignments, $inspector)
            ->sortByDesc(fn ($r) => $r['sealedAt'])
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
     * One sealed report's own mark: full marks sealed on time, ten off
     * for every day late, never below nothing.
     */
    private static function mark(int $daysLate): int
    {
        return max(0, self::ON_TIME_MARK - self::LATE_PENALTY_PER_DAY * $daysLate);
    }

    /**
     * Whole days between the due date and the day a report was sealed -
     * zero for anything sealed on or before it, counted by the calendar
     * day rather than the clock so a seal at 23:58 is not a day early
     * and one at 00:02 the next morning is not two days late.
     */
    private static function daysLate(Carbon $sealedAt, Carbon $dueOn): int
    {
        $sealedDate = $sealedAt->copy()->startOfDay();
        $dueDate    = $dueOn->copy()->startOfDay();

        return $sealedDate->greaterThan($dueDate) ? abs($sealedDate->diffInDays($dueDate)) : 0;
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
     * @param  Collection<int, Assignment>  $assignments
     * @return Collection<int, array{inspection: Inspection, assignment: Assignment, sealedAt: Carbon, daysLate: int, mark: int}>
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
                ->with(['entity', 'documents' => fn ($q) => $q->where('type', 'report')->whereNotNull('sealed_at')])
                ->get()
                ->flatMap(fn ($inspection) => $inspection->documents->map(function ($report) use ($inspection, $assignment) {
                    $daysLate = self::daysLate($report->sealed_at, $assignment->due_on);

                    return [
                        'inspection' => $inspection,
                        'assignment' => $assignment,
                        'sealedAt'   => $report->sealed_at,
                        'daysLate'   => $daysLate,
                        'mark'       => self::mark($daysLate),
                    ];
                }));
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
