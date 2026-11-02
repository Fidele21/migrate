<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\District;
use App\Models\User;
use App\Services\WorkPlanPdf;
use App\Support\PlanPeriod;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Work Plan: what the unit has undertaken to do over a period, who
 * is doing it, where, and how much of it.
 *
 * The Assignments list answers "what did I give out and what do I
 * hold" - one row per assignment, newest first, a desk's worth of work.
 * The plan answers a different question, and the City of Kigali's
 * offices are the ones who ask it: over this week, or this month, or
 * this quarter, what is the whole city committed to? So it is read by
 * period rather than by owner, and it shows every task at every level
 * of the chain rather than only the ones one officer touched.
 *
 * It is one plain table, sorted, and nothing else - the plan gets
 * printed, signed off and pinned up, and it exports to a spreadsheet
 * and to PDF with the same columns under the same names. A date band
 * over each day's rows was a second place for what the Date column
 * already carries, and cost a third of the page to repeat it.
 *
 * Who sees how much of it is User::workPlanScope():
 *
 *   city     the Lord Mayor, the Vice Mayor, the Chief Inspector and
 *            the Senior Inspector - the whole city's plan, as drawn up
 *            by the Directors of Inspection in every district
 *   district a Director of Inspection, and the DEA who oversees that
 *            district - the plan for their own district
 *   own      an Inspector - the work planned for them to take part in,
 *            and nothing else
 *
 * ---- Counting without counting twice ----
 *
 * A task passed down is the same work twice over: a Director's ten
 * stations and the ten their inspectors were given are one plan, not
 * twenty visits. Both rows are shown, because a reader needs to see
 * where a task came from and who it finally reached, but a row's
 * contribution to the period's total is only what it did NOT pass on -
 * `quantity` less the shares carved out of it. Added up across every
 * level that comes to exactly the field work planned, once.
 */
class WorkPlanController extends Controller
{
    /** How the rows may be ordered, and what each ordering is called. */
    public const SORTS = [
        'date'     => 'Date',
        'officer'  => 'Officer',
        'district' => 'District',
        'activity' => 'Activity',
    ];

    public function index(Request $request)
    {
        [$scope, $period, $filters, $sort, $rows] = $this->plan($request);

        return view('work-plan', [
            'scope'     => $scope,
            'period'    => $period,
            'filters'   => $filters,
            'active'    => collect($filters)->filter()->count(),
            'sort'      => $sort,
            'rows'      => $rows,
            'summary'   => $this->summary($rows),
            'types'     => AssignmentController::assignableTypes(),
            'districts' => District::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /* ==============================================================
       Taking it away: a spreadsheet, or a PDF to sign
       ============================================================== */

    /**
     * The plan exactly as it is on screen - same scope, same period,
     * same filters, same order - as a file.
     *
     * CSV rather than a real workbook, the way the fine register is
     * exported: Excel opens it, the unit can sort and total it, and it
     * needs no dependency on a host where composer cannot be run. The
     * byte order mark matters - without it Excel reads the file as
     * Latin-1 and every Kinyarwanda name with an apostrophe comes out
     * wrong.
     */
    public function export(Request $request, string $format)
    {
        [$scope, $period, $filters, $sort, $rows] = $this->plan($request);

        $stem = 'Work-plan-' . $period->from->format('Y-m-d') . '-to-' . $period->to->format('Y-m-d');

        if ($format === 'pdf') {
            $pdf = app(WorkPlanPdf::class)->build([
                'period'    => $period,
                'scope'     => $scope,
                'filters'   => $filters,
                'sort'      => $sort,
                'rows'      => $rows,
                'summary'   => $this->summary($rows),
                'officer'   => auth()->user(),
            ]);

            return response($pdf, 200, [
                'Content-Type'        => 'application/pdf',
                'Content-Disposition' => 'attachment; filename="' . $stem . '.pdf"',
            ]);
        }

        return $this->csv($rows, $period, $stem . '.csv');
    }

    private function csv($rows, PlanPeriod $period, string $filename): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows, $period) {
            $out = fopen('php://output', 'w');

            /* Excel reads a file without this as Latin-1. */
            fwrite($out, "\xEF\xBB\xBF");

            fputcsv($out, ['Inspection work plan', $period->label, $period->span]);
            fputcsv($out, []);

            /* The same column names the screen and the PDF use, in the
               same order, with the figures those two fold into a single
               cell spelled out one per column - a sheet is sorted and
               totalled, which wants one value in one place. */
            fputcsv($out, [
                'No', 'Start date', 'Due date', 'Days', 'Activity', 'Activity group',
                'Assigned to', 'Roles', 'Location', 'Target', 'Passed further down',
                'Own target', 'Visits recorded', 'Sealed', 'Status',
                'Overdue', 'Planned by', 'Share of', 'Instructions',
            ]);

            foreach ($rows as $n => $row) {
                $a = $row['assignment'];

                fputcsv($out, [
                    $n + 1,
                    $a->starts_on->format('Y-m-d'),
                    $a->due_on->format('Y-m-d'),
                    $row['days'],
                    $row['type']['name'],
                    $row['type']['group'] ?? '',
                    $a->members->pluck('name')->implode('; '),
                    $a->members->map(fn ($m) => $m->roles->pluck('name')->first() ?? '')->implode('; '),
                    $a->areaLabel(),
                    $row['target'],
                    $row['delegated'],
                    $row['ownTarget'],
                    $row['recorded'],
                    $row['sealed'],
                    ucfirst($row['status']),
                    $row['overdue'] ? 'Yes' : 'No',
                    $a->assigner->name ?? '',
                    $a->parent_id ? ($a->parent->assigner->name ?? 'a larger task') : '',
                    (string) $a->instructions,
                ]);
            }

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    /* ==============================================================
       The plan itself - read once, for the screen and for a file alike
       ============================================================== */

    /**
     * Resolve the request into the plan it asks for.
     *
     * @return array{0: string, 1: PlanPeriod, 2: array<string, mixed>,
     *               3: string, 4: \Illuminate\Support\Collection}
     */
    private function plan(Request $request): array
    {
        $user  = auth()->user();
        $scope = $user->workPlanScope();

        abort_unless($scope, 403,
            'Your role has no part in the inspection work plan.');

        $period = PlanPeriod::resolve($request->query('scale'), $request->query('on'));

        $filters = [
            'district' => $scope === 'city' ? $request->query('district') : null,
            'type'     => $request->query('type'),
            'officer'  => trim((string) $request->query('officer', '')),
        ];

        $sort = array_key_exists((string) $request->query('sort'), self::SORTS)
            ? (string) $request->query('sort')
            : 'date';

        $rows = $this->tasksIn($user, $scope, $period, $filters)
            ->map(fn (Assignment $a) => $this->row($a, $user));

        return [$scope, $period, $filters, $sort, $this->ordered($rows, $sort)];
    }

    /**
     * Every task whose own period touches the window being read -
     * including one that began before it or runs past it, since a
     * fortnight's task is part of both weeks it covers.
     */
    private function tasksIn(User $user, string $scope, PlanPeriod $period, array $filters)
    {
        return Assignment::with([
                'members.roles', 'members.district', 'assigner.roles',
                'district', 'districts', 'parent.assigner',

                /* The shares under each task, and the shares under
                   those: planStanding() reads down the chain to credit
                   a task with what its inspectors sealed, and the
                   members of each level to know whose visits count.
                   Two levels deep covers the whole chain as it is
                   actually given out - Chief to Senior to Director to
                   Inspector - rather than leaving each one to be
                   fetched a row at a time. */
                'children.members', 'children.children.members',
            ])
            ->where('status', '!=', Assignment::CANCELLED)
            ->where('starts_on', '<=', $period->to->toDateString())
            ->where('due_on', '>=', $period->from->toDateString())
            ->tap(fn ($q) => $this->narrowToScope($q, $user, $scope))
            ->when($filters['type'], fn ($q, $v) => $q->where('type_code', $v))
            ->when($filters['officer'], fn ($q, $v) => $q->whereHas('members',
                fn ($m) => $m->where('name', 'like', "%{$v}%")))
            ->when($filters['district'], fn ($q, $v) => $q->where(fn ($d) => $d
                ->whereHas('district', fn ($dd) => $dd->where('name', $v))
                ->orWhereHas('districts', fn ($dd) => $dd->where('name', $v))
                ->orWhereHas('members.district', fn ($dd) => $dd->where('name', $v))))
            ->orderBy('starts_on')
            ->orderBy('due_on')
            ->orderBy('type_code')
            ->get();
    }

    /**
     * How much of the plan this reader is shown.
     *
     * A district reader sees a task their district is named in, or one
     * held by an officer of their district - a Director's own tasks
     * carry district_id, but a share passed to a city-wide officer and
     * down again may only be reachable through who holds it. An "own"
     * reader sees a task they are named on, and nothing about the
     * levels above or below it.
     */
    private function narrowToScope($query, User $user, string $scope): void
    {
        if ($scope === 'city') {
            return;
        }

        if ($scope === 'own') {
            $query->whereHas('members', fn ($m) => $m->where('users.id', $user->id));

            return;
        }

        $districtId = $user->district_id;

        $query->where(fn ($q) => $q
            ->where('district_id', $districtId)
            ->orWhereHas('districts', fn ($d) => $d->where('districts.id', $districtId))
            ->orWhereHas('members', fn ($m) => $m->where('users.district_id', $districtId)));
    }

    /**
     * One task as the plan reads it: when, what, who, where, how much,
     * where it came from and where it stands.
     */
    private function row(Assignment $a, User $user): array
    {
        $standing  = $a->planStanding();
        $delegated = (int) $a->children
            ->where('status', '!=', Assignment::CANCELLED)
            ->sum('quantity');

        /* What this row itself puts in the field, once the shares it
           handed on are set aside - see the note on this class. */
        $own = max(0, $a->quantity - $delegated);

        return [
            'assignment' => $a,
            'type'       => InspectionTypeController::resolve($a->type_code),
            'status'     => $standing['status'],
            'sealed'     => $standing['sealed'],
            'recorded'   => $standing['recorded'],

            /* The same two counting this task's own visits alone. A
               row shows the rolled-up figure, because a Director's ten
               are finished when their inspectors finish them; a column
               of figures added down the page uses these, because those
               inspectors' shares are rows on the same page. */
            'ownSealed'   => $standing['ownSealed'],
            'ownRecorded' => $standing['ownRecorded'],
            'overdue'    => $a->isOverdue(),
            'target'     => $a->quantity,
            'delegated'  => $delegated,
            'ownTarget'  => $own,
            'days'       => (int) $a->starts_on->diffInDays($a->due_on) + 1,
            'oneDay'     => $a->starts_on->equalTo($a->due_on),
            'isMine'     => $a->members->contains('id', $user->id),
            'districts'  => $this->districtsOf($a),
            'officers'   => $a->members->pluck('name')->sort()->values()->all(),
        ];
    }

    /**
     * The districts a task actually covers: those it names, or - where
     * it names none - the districts of the officers holding it, since
     * that is where their work will be done.
     */
    private function districtsOf(Assignment $a): array
    {
        $named = $a->districts->pluck('name');

        if ($named->isEmpty() && $a->district) {
            $named = collect([$a->district->name]);
        }

        if ($named->isEmpty()) {
            $named = $a->members->pluck('district.name')->filter();
        }

        return $named->unique()->sort()->values()->all();
    }

    /**
     * Put the rows in the order asked for.
     *
     * Ordering rather than grouping: one row per task, whichever column
     * it is read by, so the table stays a table and a shared task is
     * not listed three times because three officers hold it. Date is
     * the order the plan is worked in and stays the tie-break under
     * every other, so two tasks of the same activity still read
     * earliest first.
     */
    private function ordered($rows, string $sort)
    {
        $byDate = fn ($row) => $row['assignment']->starts_on->toDateString()
                             . $row['assignment']->due_on->toDateString();

        $key = match ($sort) {
            'officer'  => fn ($row) => ($row['officers'][0] ?? 'zzzz') . $byDate($row),
            'district' => fn ($row) => ($row['districts'][0] ?? 'zzzz') . $byDate($row),
            'activity' => fn ($row) => $row['type']['name'] . $byDate($row),
            default    => $byDate,
        };

        return $rows->sortBy($key, SORT_NATURAL | SORT_FLAG_CASE)->values();
    }

    /**
     * The period at a glance. Visits planned is the field total - what
     * the rows do not pass further on - so it does not count a share
     * handed down inside the same window twice.
     */
    private function summary($rows): array
    {
        return [
            'tasks'     => $rows->count(),
            'planned'   => (int) $rows->sum('ownTarget'),
            'sealed'    => (int) $rows->sum('ownSealed'),
            'recorded'  => (int) $rows->sum('ownRecorded'),
            'overdue'   => $rows->where('overdue', true)->count(),
            'officers'  => $rows->flatMap(fn ($r) => $r['assignment']->members->pluck('id'))
                                ->unique()->count(),
            'districts' => $rows->flatMap(fn ($r) => $r['districts'])->unique()->count(),
            'pending'   => $rows->where('status', Assignment::WORK_PENDING)->count(),
        ];
    }
}
