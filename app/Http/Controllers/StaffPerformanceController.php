<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DirectorMarks;
use App\Services\InspectorMarks;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * How the inspectors under a supervisor are keeping to what they were
 * assigned - marked once the report leaves the team for the Director of
 * Inspection, signed and with the letter it travels with, by six in the
 * evening on the due date. See InspectorMarks.
 *
 * Open to whoever already sees the Overview a district's or the city's
 * work from - the same roles DashboardController routes there. Not to
 * an Inspector, who is the one being marked, and not to the Secretary
 * or the Recovery Officer, whose own "inspection.view.all" is about
 * the registry rather than overseeing staff.
 */
class StaffPerformanceController extends Controller
{
    /** The table: one row per inspector, one column per inspection type. */
    public function index(Request $request)
    {
        $user = $this->authoriseSupervisor();

        $filters = [
            'district'  => $request->query('district'),
            'sector'    => $request->query('sector'),
            'inspector' => trim((string) $request->query('inspector', '')),
        ];

        $inspectors = User::role('Inspector')
            ->where('is_active', true)
            ->when(! $user->isCityWide(), fn ($q) => $q->where('district_id', $user->district_id))
            ->when($filters['district'], fn ($q, $v) => $q->whereHas('district', fn ($d) => $d->where('name', $v)))
            ->when($filters['inspector'], fn ($q, $v) => $q->where('name', 'like', "%{$v}%"))
            ->with('district')
            ->orderBy('name')
            ->get();

        /* A sector is not recorded against an inspector, only against
           the premises they visit - so it narrows by whether they hold
           any assignment naming that sector, rather than by a column
           of their own. */
        if ($filters['sector']) {
            $inspectors = $inspectors->filter(fn ($i) => $i->assignments()
                ->whereJsonContains('sectors', $filters['sector'])->exists())->values();
        }

        return view('staff.index', [
            'scopeName' => $user->isCityWide() ? 'All districts' : ($user->district?->name ?? 'Your district'),
            'rows'      => InspectorMarks::forInspectors($inspectors),
            /* And the desk those reports go up to. A Senior or Chief
               Inspector reading how the teams handed work up should see
               how promptly it was then cleared, or they are reading half
               a chain - the half that blames the team for a delay
               above them. Empty for anybody who does not oversee a
               Director, and the panel is not printed. */
            'directors' => $this->directorRows($user, $filters),
            'types'     => $this->liveTypes(),
            'filters'   => $filters,
            'active'    => collect($filters)->filter()->count(),
            'districts' => \App\Models\District::orderBy('name')->get(['id', 'name']),
        ]);
    }

    /**
     * Each Director's review marking, for the panel above the table.
     *
     * Who may read it is User::supervisesDirectors() - the two ranks
     * that task a Director, and the three offices that already read the
     * whole unit here. A Director is not one of them: they read their
     * own marking on their own desk, and another district's Director is
     * a peer rather than a supervisor.
     *
     * The district filter narrows this panel exactly as it narrows the
     * inspectors below it, so choosing Gasabo gives Gasabo's Director
     * over Gasabo's inspectors. The sector and inspector boxes are
     * about fieldwork and a Director does none, so they are left to
     * narrow the table alone rather than emptying this panel on a
     * filter that was never about it.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function directorRows(User $user, array $filters): array
    {
        if (! $user->supervisesDirectors()) {
            return [];
        }

        $directors = User::role('Director of Inspection')
            ->where('is_active', true)
            ->when(! $user->isCityWide(), fn ($q) => $q->where('district_id', $user->district_id))
            ->when($filters['district'], fn ($q, $v) => $q->whereHas('district',
                fn ($d) => $d->where('name', $v)))
            ->with('district')
            ->orderBy('name')
            ->get();

        return DirectorMarks::forDirectors($directors);
    }

    /** Every recordable inspection type, so the table names a column
        for each one whether or not anybody has a mark in it yet. */
    private function liveTypes(): array
    {
        $out = [];

        foreach (config('inspection_types.groups') as $group) {
            foreach ($group['types'] as $code => $type) {
                if ($type['live']) {
                    $out[$code] = $type['name'];
                }
            }
        }

        return $out;
    }

    /** The detail behind one row: every handed-over report that built the mark. */
    public function show(User $inspector, string $type)
    {
        $user = $this->authoriseSupervisor();

        abort_unless($inspector->hasRole('Inspector'), 404);
        abort_unless($user->isCityWide() || $user->district_id === $inspector->district_id, 403,
            'This inspector is outside the district you cover.');

        $mark = InspectorMarks::forInspector($inspector)['byType'][$type] ?? null;

        return view('staff.show', [
            'scopeName' => $user->isCityWide() ? 'All districts' : ($user->district?->name ?? 'Your district'),
            'inspector' => $inspector,
            'typeCode'  => $type,
            'typeName'  => $mark['name'] ?? Str::headline($type),
            'mark'      => $mark,
            'reports'   => InspectorMarks::detailsFor($inspector, $type),
        ]);
    }

    private function authoriseSupervisor(): User
    {
        $user = auth()->user();

        abort_unless($user->supervisesInspectors(), 403,
            'Staff performance is seen by those who supervise inspectors, not by inspectors themselves.');

        return $user;
    }
}
