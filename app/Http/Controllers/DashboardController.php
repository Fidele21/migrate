<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use App\Services\InspectionStats;
use App\Services\MyWork;
use App\Support\ComplianceBand;
use App\Support\FiscalPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The dashboard, chosen by role.
 *
 * A Secretary has no use for compliance charts and a Recovery Officer has
 * no use for checklist sections. Each role opens to the work that is
 * theirs, and to nothing that is not.
 *
 * Reporting periods follow the Rwandan government financial year, which
 * runs from 1 July to 30 June.
 */
class DashboardController extends Controller
{
    public function __construct(private InspectionStats $stats) {}

    public function index()
    {
        $user = auth()->user();
        $role = $user->roles->pluck('name')->first() ?? 'Inspector';

        return match ($role) {
            'Secretary'        => $this->secretary($user),
            'Recovery Officer' => $this->recovery($user),
            'Administrator'    => $this->administrator($user),
            // The Mayors and the DEA oversee rather than inspect, so they
            // read the same dashboard as the officers they oversee: the
            // Mayors city-wide like a Chief Inspector, the DEA within its
            // own district like a Director.
            'Chief Inspector',
            'Senior Inspector',
            'Director of Inspection'   => $this->supervisor($user, $role),

            // The Mayors and the DEA answer for the city, or their own
            // district, as a whole - what is owed, what is dangerous,
            // and where it is - rather than the checklist detail a
            // Director works from day to day.
            'Lord Mayor',
            'Vice Mayor',
            'DEA'              => $this->executive($user, $role),
            default            => $this->inspector($user, $role),
        };
    }

    /* ==============================================================
       Inspector — their own field work
       ============================================================== */
    private function inspector(User $user, string $role)
    {
        $request = request();

        /* An Inspector is bound to their own district whatever the URL
           says, the same rule the supervisor dashboard enforces - this
           role's own work never leaves it anyway, but the lock is stated
           rather than assumed. */
        $filters = array_filter([
            'district' => $user->isCityWide() ? $request->query('district') : $user->district?->name,
            'sector'   => $request->query('sector'),
            'cell'     => $request->query('cell'),
            'type'     => $request->query('type'),
            'upi'      => trim((string) $request->query('upi', '')),
            'from'     => $request->query('from'),
            'to'       => $request->query('to'),
        ]);

        /* The lists and the charts below read the same filters, so a chart
           reading one picture cannot disagree with the list sitting next
           to it. See InspectionStats::base(). */
        $scope = $filters;

        /* The work this officer was on, not the work their account typed
           in - the same rule the tiles and My Box use. See
           Inspection::scopeConductedBy. */
        $mine = Inspection::forOfficer($user);

        $filtered = (clone $mine)
            ->when($filters['district'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('district', $v)))
            ->when($filters['sector'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('sector', $v)))
            ->when($filters['cell'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('cell', $v)))
            ->when($filters['type'] ?? null, fn ($q, $v) => $q->where('type_code', $v))
            ->when($filters['upi'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('upi', 'like', "%{$v}%")))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '<=', $v));

        /* Counted through the same queries the tiles now link to, so a tile
           reading 2 cannot open a list of 3. See MyWork. These stay the
           officer's true totals regardless of the filter above - a filter
           narrows the lists and the charts below, not what the tiles
           themselves have always counted. */
        $work = app(MyWork::class);

        return view('dashboard.inspector', [
            'role'     => $role,
            'district' => $user->district?->name,
            'mine' => [
                'drafts'     => $work->count('drafts', $user),
                'completed'  => $work->count('completed', $user),
                'this_month' => $work->count('month', $user),
                'mean'       => round((float) (clone $mine)->where('status', 'completed')->avg('compliance'), 1),
            ],
            'returned' => $work->count('returned', $user),
            'inReview' => $work->count('reviewers', $user),
            'drafts'   => (clone $filtered)->with('entity')->where('status', 'draft')
                                ->orderByDesc('updated_at')->limit(5)->get(),
            'recent'   => (clone $filtered)->with('entity')->where('status', 'completed')
                                ->orderByDesc('inspection_date')->limit(6)->get(),
            'overview'     => $this->stats->overview($scope),
            'distribution' => $this->stats->distribution($scope),
            'failures'     => $this->stats->topFailures($scope, 5),

            'filters'  => array_merge([
                'district' => null, 'sector' => null, 'cell' => null,
                'type' => null, 'upi' => '', 'from' => null, 'to' => null,
            ], $filters),
            'active'   => collect($filters)->except($user->isCityWide() ? [] : ['district'])->filter()->count(),
            'cityWide' => $user->isCityWide(),
            'types'    => $this->liveTypes(),
        ]);
    }

    /* ==============================================================
       Director, Senior and Chief — the Overview across all activities
       ============================================================== */
    private function supervisor(User $user, string $role)
    {
        $request = request();

        /* An activity chosen here opens that activity's own dashboard,
           carrying the location and period with it. There is one
           dashboard per activity, reached either from this filter or
           from the sidebar — never two versions of the same screen. */
        if ($activity = $request->query('activity')) {
            return redirect()->route('type.show', array_merge(
                ['code' => $activity],
                array_filter([
                    'district' => $request->query('district'),
                    'sector'   => $request->query('sector'),
                    'cell'     => $request->query('cell'),
                    'period'   => $request->query('period'),
                    'from'     => $request->query('from'),
                    'to'       => $request->query('to'),
                ])
            ));
        }

        /* A Director is bound to their own district whatever the URL
           says; the scope is enforced here, not in the view. */
        $district = $user->isCityWide()
            ? $request->query('district')
            : $user->district?->name;

        [$from, $to, $periodLabel] = FiscalPeriod::resolve(
            $request->query('period'),
            $request->query('from'),
            $request->query('to')
        );

        $filters = array_filter([
            'district' => $district,
            'sector'   => $request->query('sector'),
            'cell'     => $request->query('cell'),
            'from'     => $from?->toDateString(),
            'to'       => $to?->toDateString(),
        ]);

        /* ---- What is waiting on this person ---- */
        $queue = [];
        /*
        if ($user->can('document.verify.district')) {
            $queue['Awaiting my verification'] =
                $this->docs(fn ($q) => $q->where('status', Document::PENDING_DIRECTOR)
                    ->when(! $user->isCityWide(), fn ($b) => $b->where('district_id', $user->district_id)))->count();
        }
        if ($user->can('document.verify.city')) {
            $queue['Awaiting central verification'] =
                $this->docs(fn ($q) => $q->where('status', Document::PENDING_SENIOR))->count();
        }
        if ($user->can('document.approve')) {
            $queue['Awaiting my signature'] =
                $this->docs(fn ($q) => $q->where('status', Document::PENDING_CHIEF))->count();
        }
        if ($user->can('fine.confirm')) {
            $queue['Fines to confirm'] = $this->fines(fn ($q) => $q->where('status', Fine::PROPOSED))->count();
        } */

        return view('dashboard.supervisor', [
            'role'      => $role,
            'district'  => $user->district?->name,
            'cityWide'  => $user->isCityWide(),
            'scopeName' => $district ?: 'All districts',
            'queue'     => $queue,

            'filters' => [
                'district' => $district,
                'sector'   => $request->query('sector'),
                'cell'     => $request->query('cell'),
                'period'   => $request->query('period'),
                'from'     => $request->query('from'),
                'to'       => $request->query('to'),
            ],
            'periodLabel'   => $periodLabel,
            'periodOptions' => FiscalPeriod::options($this->earliestYear()),
            'activities'    => $this->activityList(),

            'pending' => $this->docs(fn ($q) => $q->with('creator')
                            ->whereIn('status', [Document::PENDING_DIRECTOR,
                                Document::PENDING_SENIOR, Document::PENDING_CHIEF])
                            ->when(! $user->isCityWide(), fn ($b) => $b->where('district_id', $user->district_id))
                            ->orderBy('submitted_at'))->limit(8)->get(),

            'overview'  => $this->stats->overview($filters),
            'byType'    => $this->typeSummary($filters),
            'drafts'    => Inspection::where('status', 'draft')
                            ->when(! $user->isCityWide(), fn ($q) => $q->where('district_id', $user->district_id))
                            ->count(),
        ]);
    }

    /* ==============================================================
       The Mayors and the DEA — the city in view, not the checklist
       ============================================================== */

    /**
     * What is owed, what is dangerous, and where it is.
     *
     * A Director works from the checklist a premises failed; a Mayor or
     * the DEA answers for the district or the city as a whole.
     *
     * One figure is deliberately never shown: a mean compliance across
     * every activity at once. Occupied buildings are scored against one
     * checklist and petrol stations against another, so averaging the
     * two produces a percentage that describes nothing and cannot be
     * acted on. Compliance is reported per activity, and the whole page
     * narrows to one activity when one is chosen.
     */
    private function executive(User $user, string $role)
    {
        $request = request();

        $district = $user->isCityWide()
            ? $request->query('district')
            : $user->district?->name;

        [$from, $to, $periodLabel] = FiscalPeriod::resolve($request->query('period'));

        /* Only an activity that is actually offered can be chosen; a
           stale link naming a retired one falls back to all of them
           rather than reporting an empty city. */
        $liveTypes = $this->liveTypes();
        $type      = $request->query('type');
        $type      = $type && isset($liveTypes[$type]) ? $type : null;

        $filters = array_filter([
            'type'     => $type,
            'district' => $district,
            'sector'   => $request->query('sector'),
            'cell'     => $request->query('cell'),
            'from'     => $from?->toDateString(),
            'to'       => $to?->toDateString(),
        ]);

        /* Each activity on its own terms: its premises, its own mean,
           and how many of them are below half. Asked per type rather
           than once for everything, because a mean across types is not
           a figure anybody can use. */
        $byType = $this->typeBreakdown($filters, $liveTypes);

        $mapped = collect($this->stats->latestPerPremises($filters));

        /* A siting violation is only ever checked for petrol - see
           InspectionStats::latestPerPremises() - so the petrol-only
           pass is asked again here, for its own panel. Skipped where
           the page has been narrowed to some other activity. */
        $petrolInScope = $type === null || $type === 'petrol';

        $petrol = $petrolInScope
            ? collect($this->stats->latestPerPremises(array_merge($filters, ['type' => 'petrol'])))
            : collect();

        $dangerPetrol = $petrol->filter(fn ($r) => $r->has_siting_violation);

        $danger = $mapped->filter(fn ($r) => (float) $r->compliance < 50)
            ->concat($dangerPetrol)
            ->unique('entity_id')
            ->sortBy('compliance')
            ->values();

        /* Money, on one measure throughout: what is still owed. The
           amount a fine was set at, what has been paid against it and
           what remains are three different things, and a chart that
           puts them side by side reads as though they should add up. */
        $fines        = $this->finesInScope($filters);
        $payableFines = $fines->filter(fn ($f) => $f->isPayable());
        $overdueFines = $payableFines->filter(fn ($f) => $f->isOverdue());
        $proposedFines = $fines->where('status', Fine::PROPOSED);

        /* A fine still proposed carries no settled figure yet, and a
           waived or cancelled one is no longer a debt at all - what
           was actually confirmed, paid or part-paid is the only set
           where "total" honestly equals "paid" plus "unsettled". */
        $finalizedFines = $fines->whereIn('status', [Fine::CONFIRMED, Fine::PART_PAID, Fine::PAID]);
        $finalizedTotal = (float) $finalizedFines->sum('amount');
        $finalizedPaid  = (float) $finalizedFines->sum('amount_paid');

        /* One count each, nothing averaged - a visit, a premises
           holding above the compliant line, a fine issued, a station
           closed for good are different kinds of thing, but a plain
           count of each is comparable without pretending they share a
           unit. */
        $compliantCount = $mapped->filter(
            fn ($r) => (float) $r->compliance >= ComplianceBand::COMPLIANT_AT
        )->count();

        $overview = $this->stats->overview($filters);

        return view('dashboard.executive', [
            'role'      => $role,
            'district'  => $district,
            'cityWide'  => $user->isCityWide(),
            'scopeName' => $district ?: 'All districts',

            'filters' => [
                'type'     => $type,
                'district' => $district,
                'sector'   => $request->query('sector'),
                'cell'     => $request->query('cell'),
                'period'   => $request->query('period'),
                'from'     => $request->query('from'),
                'to'       => $request->query('to'),
            ],
            'periodLabel'   => $periodLabel,
            'periodOptions' => FiscalPeriod::options($this->earliestYear()),
            'liveTypes'     => $liveTypes,
            'typeName'      => $type ? $liveTypes[$type] : null,

            'overview'     => $overview,
            'distribution' => $type ? $this->stats->distribution($filters) : [],
            'districts'    => $user->isCityWide() ? $this->stats->byDistrict($filters) : [],
            'byType'       => $byType,
            'failures'     => $type ? $this->stats->topFailures($filters, 6) : [],
            'records'      => $this->stats->lowestScoring($filters, 8),
            'mapped'       => $mapped->values()->all(),
            'monthly'      => $this->stats->monthlyTrend($filters, 6),

            /* Sectors only read cleanly once the page is down to a
               single district - entities give sectors as plain names
               with no district attached, so "Remera" city-wide cannot
               be told apart from a sector of the same name elsewhere. */
            'sectors' => $district ? $this->stats->bySector($filters) : [],

            'petrol' => $petrolInScope ? [
                'count'      => $petrol->count(),
                'compliance' => $petrol->count()
                    ? round($petrol->avg(fn ($r) => (float) $r->compliance), 1)
                    : null,
                'violations' => $dangerPetrol->values(),
            ] : null,

            'danger' => [
                'count' => $danger->count(),
                'list'  => $danger->take(8)->values(),
            ],

            /* The one chart that puts different kinds of thing next to
               each other on purpose, because each is a plain count:
               visits made, premises holding compliant, fines issued,
               stations closed for good. */
            'outcomes' => [
                'inspections' => $overview['inspections'],
                'compliant'   => $compliantCount,
                'fines'       => $fines->count(),
                'closures'    => $dangerPetrol->count(),
            ],

            'fines' => [
                'outstanding'      => (float) $payableFines->sum(fn ($f) => $f->outstanding()),
                'overdue'          => (float) $overdueFines->sum(fn ($f) => $f->outstanding()),
                'collected'        => (float) $fines->sum('amount_paid'),
                'awaiting'         => (float) $proposedFines->sum('amount'),
                'countPayable'     => $payableFines->count(),
                'countOverdue'     => $overdueFines->count(),
                'countAwaiting'    => $proposedFines->count(),

                /* Total, paid and unsettled - the one composition that
                   must add up, so it is drawn as the one chart where
                   that is true: total equals paid plus unsettled. */
                'composition' => [
                    'total'     => $finalizedTotal,
                    'paid'      => $finalizedPaid,
                    'unsettled' => max(0.0, $finalizedTotal - $finalizedPaid),
                ],

                /* Outstanding by district, the same single measure, so
                   the bars and the tile above them agree. */
                'byDistrict' => $payableFines
                    ->groupBy(fn ($f) => $f->entity?->district ?? 'Not recorded')
                    ->map(fn ($g) => [
                        'count' => $g->count(),
                        'sum'   => (float) $g->sum(fn ($f) => $f->outstanding()),
                    ])
                    ->sortByDesc('sum'),

                /* The rows behind the figures. A total nobody can open
                   is a total nobody believes. */
                'rows' => $payableFines
                    ->sortByDesc(fn ($f) => $f->outstanding())
                    ->take(10)->values(),
            ],
        ]);
    }

    /**
     * Each live activity's own figures, within the chosen place and
     * period: premises seen, its own mean compliance, and how many of
     * those premises sit below half.
     *
     * Reads the same latestPerPremises() the rest of the page does, so
     * a row here and the page narrowed to that row cannot disagree.
     */
    private function typeBreakdown(array $filters, array $liveTypes): array
    {
        $out = [];

        foreach ($liveTypes as $code => $name) {
            $rows   = collect($this->stats->latestPerPremises(array_merge($filters, ['type' => $code])));
            $scores = $rows->map(fn ($r) => (float) $r->compliance);

            $out[] = [
                'code'       => $code,
                'name'       => $name,
                'premises'   => $rows->count(),
                'compliance' => $scores->count() ? round($scores->avg(), 1) : null,
                'danger'     => $rows->filter(fn ($r) => (float) $r->compliance < 50
                                    || $r->has_siting_violation)->count(),
            ];
        }

        return $out;
    }

    /**
     * Fines within this dashboard's own district, sector and period.
     *
     * Scoped by the premises the fine stands against, not by activity:
     * a fine is a debt owed on a plot, and the register holds some that
     * came off paper with no inspection behind them at all. Narrowing
     * these by the chosen activity would quietly drop those, and a
     * figure that moves when an unrelated filter is touched is worse
     * than one that stays still.
     */
    private function finesInScope(array $filters)
    {
        if (! Schema::hasTable('fines')) {
            return collect();
        }

        return Fine::with('entity')
            ->when($filters['district'] ?? null,
                fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('district', $v)))
            ->when($filters['sector'] ?? null,
                fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('sector', $v)))
            ->when($filters['cell'] ?? null,
                fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('cell', $v)))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('proposed_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('proposed_at', '<=', $v))
            ->get();
    }

    /* ==============================================================
       Secretary — the registry, nothing else
       ============================================================== */
    private function secretary(User $user)
    {
        $letters = $this->docs(fn ($q) => $q->where('type', 'letter')
            ->whereIn('status', [Document::APPROVED, Document::ISSUED])
            ->orderByDesc('approved_at'))->get();

        return view('dashboard.secretary', [
            'role'       => 'Secretary',
            'awaiting'   => $letters->filter(fn ($l) => blank($l->reference_number)),
            'toPrint'    => $letters->filter(fn ($l) => $l->reference_number && ! $l->printed_at),
            'toScan'     => $letters->filter(fn ($l) => $l->printed_at && ! $l->scan_path),
            'toDispatch' => $letters->filter(fn ($l) => $l->scan_path && ! $l->dispatched_at),
            'issuedMonth'=> $letters->filter(fn ($l) => $l->dispatched_at
                                && $l->dispatched_at->isSameMonth(now()))->count(),
            'issuedTotal'=> $letters->filter(fn ($l) => $l->dispatched_at)->count(),
            'recent'     => $letters->filter(fn ($l) => $l->dispatched_at)->take(8),
            'nextRef'    => $this->lastSerial(),
        ]);
    }

    /* ==============================================================
       Recovery Officer — money, nothing else
       ============================================================== */
    private function recovery(User $user)
    {
        if (! Schema::hasTable('fines')) {
            return view('dashboard.recovery', ['role' => 'Recovery Officer', 'empty' => true]);
        }

        $all     = Fine::with('entity')->get();
        $payable = $all->filter(fn ($f) => $f->isPayable());

        $months = DB::table('fine_payments')
            ->selectRaw("DATE_FORMAT(paid_on, '%Y-%m') AS month, SUM(amount) AS total")
            ->where('paid_on', '>=', now()->subMonths(11)->startOfMonth())
            ->groupBy('month')->orderBy('month')->get();

        return view('dashboard.recovery', [
            'role'  => 'Recovery Officer',
            'empty' => false,
            'summary' => [
                'outstanding' => $payable->sum(fn ($f) => $f->outstanding()),
                'collected'   => (float) $all->sum('amount_paid'),
                'overdue'     => $payable->filter(fn ($f) => $f->isOverdue())->count(),
                'overdue_sum' => $payable->filter(fn ($f) => $f->isOverdue())->sum(fn ($f) => $f->outstanding()),
                'payable'     => $payable->count(),
                'settled'     => $all->where('status', Fine::PAID)->count(),
                'this_month'  => (float) DB::table('fine_payments')
                                    ->whereMonth('paid_on', now()->month)
                                    ->whereYear('paid_on', now()->year)->sum('amount'),
            ],
            'overdue' => $payable->filter(fn ($f) => $f->isOverdue())
                            ->sortBy('due_date')->take(10),
            'dueSoon' => $payable->filter(fn ($f) => ! $f->isOverdue() && $f->due_date
                            && $f->due_date->lte(now()->addDays(14)))->sortBy('due_date')->take(8),
            'months'     => $months,
            'byDistrict' => $payable->groupBy(fn ($f) => $f->entity->district ?? '—')
                            ->map(fn ($g) => ['count' => $g->count(), 'sum' => $g->sum(fn ($f) => $f->outstanding())]),
        ]);
    }

    /* ==============================================================
       Administrator — accounts and the system
       ============================================================== */
    private function administrator(User $user)
    {
        $users = User::with('roles', 'district')->get();

        return view('dashboard.admin', [
            'role'  => 'Administrator',
            'users' => $users,
            'summary' => [
                'total'    => $users->count(),
                'active'   => $users->where('is_active', true)->count(),
                'inactive' => $users->where('is_active', false)->count(),
                'unset'    => $users->where('must_change_password', true)->count(),
                'nosig'    => $users->whereNull('signature_path')->count(),
                'never'    => $users->whereNull('last_login_at')->count(),
            ],
            'byRole' => $users->groupBy(fn ($u) => $u->roles->pluck('name')->first() ?? '— none —')
                            ->map->count()->sortDesc(),
            'byDistrict' => $users->groupBy(fn ($u) => $u->district?->name ?? 'All districts')->map->count(),
            'recent' => $users->sortByDesc('last_login_at')->take(8),
            'stale'  => $users->filter(fn ($u) => $u->is_active
                            && ($u->must_change_password || ! $u->last_login_at))->take(10),
            'counts' => [
                'inspections' => Inspection::count(),
                'documents'   => Schema::hasTable('documents') ? Document::count() : 0,
                'fines'       => Schema::hasTable('fines') ? Fine::count() : 0,
                'entities'    => DB::table('entities')->whereNull('deleted_at')->count(),
            ],
        ]);
    }

    /* ==============================================================
       Helpers
       ============================================================== */

    /** Every recordable inspection type, for a filter's own dropdown. */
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

    /** Every inspection category, grouped as the sidebar groups them. */
    private function activityList(): array
    {
        $out = [];

        foreach (config('inspection_types.groups') as $group) {
            $out[$group['label']] = collect($group['types'])
                ->map(fn ($t, $code) => ['code' => $code, 'name' => $t['name'], 'live' => $t['live']])
                ->values()->all();
        }

        return $out;
    }

    /**
     * Volume and mean compliance per category, within the chosen period
     * and location. InspectionStats::byType() is unfiltered, so the
     * figures are gathered here instead.
     */
    private function typeSummary(array $filters): array
    {
        $out = [];

        foreach (config('inspection_types.groups') as $group) {
            foreach ($group['types'] as $code => $t) {
                /* Premises, not inspections — each judged on its latest
                   visit. Counting inspections here would make the Overview
                   disagree with the dashboard it links to. */
                $rows   = $this->stats->latestPerPremises(array_merge($filters, ['type' => $code]));
                $scores = collect($rows)->pluck('compliance')->map(fn ($v) => (float) $v);

                $out[] = (object) [
                    'code'        => $code,
                    'name'        => $t['name'],
                    'live'        => $t['live'],
                    'inspections' => count($rows),
                    'compliance'  => $scores->count() ? round($scores->avg(), 1) : null,
                ];
            }
        }

        return $out;
    }

    /**
     * The financial year of the earliest inspection, so the period
     * selector offers only years that could hold records.
     */
    private function earliestYear(): int
    {
        $first = Inspection::min('inspection_date');

        return $first
            ? FiscalPeriod::yearOf(Carbon::parse($first))
            : FiscalPeriod::yearOf();
    }

    /**
     * Guards for tables that may not exist yet, so a dashboard does not
     * fail merely because a later migration has not been run.
     */
    private function docs(callable $fn)
    {
        if (! Schema::hasTable('documents')) {
            return Document::whereRaw('1 = 0');
        }
        return $fn(Document::query());
    }

    private function fines(callable $fn)
    {
        if (! Schema::hasTable('fines')) {
            return Fine::whereRaw('1 = 0');
        }
        return $fn(Fine::query());
    }

    /**
     * The last registry number recorded this year, shown to the
     * Secretary as a hint. The registry is kept outside this platform,
     * so the next number cannot be known here.
     */
    private function lastSerial(): ?int
    {
        if (! Schema::hasTable('documents')) {
            return null;
        }

        return Document::whereYear('issued_at', now()->year)->max('serial');
    }
}