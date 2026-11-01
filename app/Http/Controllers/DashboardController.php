<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\District;
use App\Models\Document;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use App\Services\ActivityFilter;
use App\Services\InspectionStats;
use App\Services\MyWork;
use App\Support\ComplianceBand;
use App\Support\FiscalPeriod;
use Carbon\Carbon;
use Illuminate\Support\Collection;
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
    /**
     * Who reads the executive overview.
     *
     * Stated once: index() sends these roles to it and executiveList()
     * lets the same roles open the rows behind its figures. Kept apart,
     * the two drifted into a dashboard whose tiles answered 403.
     */
    public const EXECUTIVE_ROLES = [
        'Lord Mayor', 'Vice Mayor', 'DEA',
        'Chief Inspector', 'Senior Inspector', 'Director of Inspection',
    ];

    public function __construct(private InspectionStats $stats) {}

    public function index()
    {
        $user = auth()->user();
        $role = $user->roles->pluck('name')->first() ?? 'Inspector';

        return match ($role) {
            'Secretary'        => $this->secretary($user),
            // The same desk, narrowed by what the account itself is
            // bound to - city-wide, one district, or one sector. See
            // recovery()'s own $district/$sector resolution.
            'Recovery Officer',
            'District Revenue Officer',
            'Sector Revenue Officer',
            /* Not narrowed by area at all - an Assistant Recovery
               Officer reaches the same city-wide register a Recovery
               Officer does, and recovery() asks nothing about
               district/sector for a role that isn't bound to either.
               What is held back is each payment it records counting
               on its own, not what it can see - see
               User::needsPaymentConfirmation(). */
            'Assistant Recovery Officer' => $this->recovery($user, $role),
            /* Both account-management roles read the same screen;
               administrator() narrows it to one district for the
               district-bound one. Named here rather than left to fall
               through default, which would hand an administrator an
               Inspector's work plan - a page for a role that holds no
               inspection permission at all. */
            'Administrator',
            'District Administrator' => $this->administrator($user),
            // One overview for everyone who oversees rather than
            // inspects - the Mayors and the DEA, and now the three
            // inspection ranks above field work too. The same screen
            // answers all six: what was done, where it stands, what is
            // owed, and where it is. Each account's own bound scope
            // still applies underneath it, so a Director and the DEA
            // see their district and the rest see the city.
            //
            // A reviewer's own pile is not on this screen, so the
            // dashboard carries an Inbox button to it - see $inbox in
            // executive(). The topbar's own My Box button is hidden
            // here (see the page's own style block), and these three
            // roles live in that box.
            'Chief Inspector',
            'Senior Inspector',
            'Director of Inspection',
            'Lord Mayor',
            'Vice Mayor',
            'DEA'              => $this->executive($user, $role),

            // Field work, the same as an Inspector - bound to one
            // sector instead of one district. Named explicitly rather
            // than left to fall through default, so a role meant for
            // one sector is never silently treated as a plain Inspector.
            'Hygiene and Sanitation Officer' => $this->inspector($user, $role),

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

        /* Inspection type offers the hygiene activities under one
           grouped entry as well as singly - seven of a short list
           belonging to one group reads as seven unrelated choices. The
           group's token is not a type_code, so the query filters on the
           activities it stands for while the select keeps the token
           selected. Every other type filters on itself, as before. See
           ActivityFilter. */
        $scopedType = ActivityFilter::isGroup($filters['type'] ?? null)
            ? ActivityFilter::expand($filters['type'])
            : ($filters['type'] ?? null);

        /* The work this officer was on, not the work their account typed
           in - the same rule the tiles and My Box use. See
           Inspection::scopeConductedBy. */
        $mine = Inspection::forOfficer($user);

        $filtered = (clone $mine)
            ->when($filters['district'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('district', $v)))
            ->when($filters['sector'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('sector', $v)))
            ->when($filters['cell'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('cell', $v)))
            ->when($scopedType, fn ($q, $v) => is_array($v)
                ? $q->whereIn('type_code', $v)
                : $q->where('type_code', $v))
            ->when($filters['upi'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('upi', 'like', "%{$v}%")))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '<=', $v));

        /* Counted through the same queries the tiles now link to, so a tile
           reading 2 cannot open a list of 3. See MyWork. These stay the
           officer's true totals regardless of the filter above - a filter
           narrows the lists and the charts below, not what the tiles
           themselves have always counted. */
        $work = app(MyWork::class);

        /* What a Director dispatched to this officer, covering today -
           normally at most one, since an Inspector may not hold two
           different activities over the same dates (see
           AssignmentController::assertNoClashes()). Read here so the
           dashboard can say plainly what today's work is, rather than
           leaving an officer to go find their own assignment. */
        $liveTypes = $this->liveTypes();
        $today     = now()->toDateString();

        $todaysTasks = Assignment::with('assigner')
            ->for($user->id)
            ->active()
            ->whereDate('starts_on', '<=', $today)
            ->whereDate('due_on', '>=', $today)
            ->orderBy('due_on')
            ->get()
            ->map(fn (Assignment $a) => [
                'assignment' => $a,
                'typeName'   => $liveTypes[$a->type_code] ?? $a->type_code,
                'done'       => $a->doneFor($user->id),
                'share'      => $a->shareEach(),
                'progress'   => $a->progressFor($user->id),
            ]);

        /* What this officer has actually produced, the three things
           an inspection visit turns into - counted by kind rather than
           left to a single "completed" figure, so "what have I done"
           is answered on the dashboard itself instead of sending the
           officer to three different lists to add it up by eye. */
        $byType = (clone $mine)->where('status', 'completed')
            ->selectRaw('type_code, COUNT(*) as n, AVG(compliance) as mean')
            ->groupBy('type_code')
            ->get()
            ->map(fn ($row) => [
                'code'       => $row->type_code,
                'name'       => $liveTypes[$row->type_code] ?? \Illuminate\Support\Str::headline($row->type_code),
                'count'      => (int) $row->n,
                'compliance' => round((float) $row->mean, 1),
            ])
            ->sortByDesc('count')
            ->values();

        $docStages = [
            'draft'    => [Document::DRAFT],
            'review'   => [Document::PENDING_DIRECTOR, Document::PENDING_SENIOR, Document::PENDING_CHIEF],
            'returned' => [Document::RETURNED],
            'issued'   => [Document::APPROVED, Document::ISSUED],
        ];

        /* The letter and the report belong to the inspection, not to
           whichever team member happened to click "draft" - a visit
           made with a colleague is still this officer's own work, so
           the document it produced counts here the same way the visit
           itself already does (see Inspection::scopeForOfficer()). */
        $docCounts = function (string $type) use ($user, $docStages) {
            if (! Schema::hasTable('documents')) {
                return collect($docStages)->map(fn () => 0);
            }

            return collect($docStages)->map(
                fn ($statuses) => Document::where('type', $type)
                    ->whereIn('status', $statuses)
                    ->whereHas('inspection', fn ($q) => $q->forOfficer($user))
                    ->count()
            );
        };

        return view('dashboard.inspector', [
            'role'     => $role,
            'district' => $user->district?->name,
            'todaysTasks'    => $todaysTasks,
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

            'byType'  => $byType,
            'letters' => $docCounts('letter'),
            'reports' => $docCounts('report'),

            'filters'  => array_merge([
                'district' => null, 'sector' => null, 'cell' => null,
                'type' => null, 'upi' => '', 'from' => null, 'to' => null,
            ], $filters),
            'active'   => collect($filters)->except($user->isCityWide() ? [] : ['district'])->filter()->count(),
            'cityWide' => $user->isCityWide(),
            'types'    => $liveTypes,

            /* Every hygiene activity, offered together and singly
               under one heading in the type filter. See ActivityFilter. */
            'typeGroups' => ActivityFilter::all(),
            'plainTypes' => ActivityFilter::ungrouped($liveTypes),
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

        [$filters, $liveTypes, $district, $type, $periodLabel, $corridor, $band] = $this->executiveScope($user);

        [$sectorOptions, $cellOptions] = $this->locationOptions($district, $request->query('sector'));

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
                'corridor' => $corridor ? 1 : null,
                'band'     => $band,
                'district' => $district,
                'sector'   => $request->query('sector'),
                'cell'     => $request->query('cell'),
                'period'   => $request->query('period'),
                'from'     => $request->query('from'),
                'to'       => $request->query('to'),
            ],
            /* No preset list here any more - the filter offers a date
               range and nothing else, so the options table (and the
               query behind earliestYear()) is not built for a page
               that would not draw it. */
            'periodLabel'   => $periodLabel,
            'liveTypes'     => $liveTypes,

            /* The Activity row offers every hygiene activity under one
               grouped entry, and each of them beside it once that entry
               is the one in use. See ActivityFilter. */
            'typeGroups'    => ActivityFilter::all(),
            'plainTypes'    => ActivityFilter::ungrouped($liveTypes),
            'activeGroup'   => ActivityFilter::isGroup($type)
                                   ? $type
                                   : ActivityFilter::groupOf($type),

            /* A grouped token is not a type_code, so it is named from
               the group rather than looked up among the types. */
            'typeName'      => $corridor
                                   ? 'Main Corridor'
                                   : ($type ? ($liveTypes[$type] ?? ActivityFilter::label($type)) : null),

            /* The slice of the mix the page is standing on, named for
               the chip that drops it again. */
            'bandName'      => $band ? InspectionStats::BAND_LABELS[$band] : null,

            /* Everything waiting on this person, and why - see
               inboxFor(). A Chief Inspector, Senior Inspector or
               Director reads this screen and works out of My Box, and
               the topbar's own way into it is hidden on this page. */
            'inbox'         => $this->inboxFor($user),

            /* The filter's own two lists. Offered whether or not a
               district has been chosen - see locationOptions(). */
            'sectorOptions' => $sectorOptions,
            'cellOptions'   => $cellOptions,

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

            /* The petrol category's own panels, drawn under the
               executive ones when the page has been narrowed to petrol
               and nothing else - see petrolPanels(). Null for every
               other activity and for the unnarrowed page, which is
               what the view keys the whole section off. */
            'petrolPanels' => $type === 'petrol'
                                  ? $this->petrolPanels($filters, $petrol, $dangerPetrol)
                                  : null,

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
                    /* How many fines the total is made of - an amount
                       alone says nothing about whether it is one large
                       debt or forty small ones. */
                    'count'     => $finalizedFines->count(),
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
     * What the petrol category page shows, for the executive screen.
     *
     * Petrol is the one activity carrying findings no other has: a
     * station can be sited somewhere it may never lawfully operate -
     * a wetland, under a power line, too close to a school - and no
     * operating score redeems that. The category page at
     * /inspection/petrol has always answered it; this puts the same
     * answers under the executive dashboard when petrol is the chosen
     * activity, rather than leaving a reader to go and find a second
     * screen.
     *
     * The figures are the category page's, read through the same
     * InspectionStats methods on the same $filters, so the two screens
     * agree. What differs is only the surround - the executive map and
     * cards, not this page's own.
     *
     * $petrol and $dangerPetrol are passed in rather than resolved
     * again: executive() has already asked for both, and petrol's
     * latestPerPremises() is not a query worth running twice to save
     * two arguments.
     */
    private function petrolPanels(array $filters, Collection $petrol, Collection $dangerPetrol): array
    {
        return [
            /* What each station's visit actually decided, which for
               petrol is not a score band: a station sited where one may
               not operate is a permanent closure whatever it scored, and
               that outcome is reachable no other way. tallyRows() is the
               only counter that honours it - see ComplianceBand.

               The map colours its dots from this same set and the mix
               chart draws these same slices, so the three cannot
               disagree about how many stations must close. */
            'deliberation' => ComplianceBand::tallyRows(
                $petrol,
                fn ($r) => (float) $r->compliance,
                fn ($r) => (bool) ($r->has_siting_violation ?? false)
            ),

            /* Worst first, as the category page orders it: the station
               nearest to compliant is the one whose closure is hardest
               to argue, so it reads last. */
            'stations'  => $dangerPetrol->sortByDesc('compliance')->values(),
            'breakdown' => $this->stats->petrolSitingBreakdown($petrol),

            /* Why each one is flagged, keyed by inspection_id. The
               list of stations facing closure has to say what is
               wrong with each: "this station must close" without a
               ground is not a finding anybody can act on, and it is
               the first thing an owner will contest. */
            'reasons'   => $this->stats->petrolSitingReasons($dangerPetrol),

            /* Criteria, worst first and counted by premises - how many
               stations failed each check, not how many times it was
               failed. */
            'criteria'  => collect($this->stats->criteriaByPremises($filters))
                               ->sortByDesc('premises_failed')
                               ->take(10)
                               ->values(),

            /* The one comparison that carries the argument: a station
               can operate well and still be sited where it must close. */
            'gap'       => $this->stats->sitingVsOperationsByPremises($filters, 'petrol'),

            'sections'  => collect($this->stats->sectionsByPremises($filters))->take(8)->values(),
        ];
    }

    /**
     * What the executive page is currently narrowed to.
     *
     * The dashboard and the panels its tiles open are two requests
     * now, and both have to read the scope the same way - a panel
     * that worked its filters out slightly differently would list
     * rows the figure that opened it never counted.
     */
    private function executiveScope(User $user): array
    {
        $request = request();

        $district = $user->isCityWide()
            ? $request->query('district')
            : $user->district?->name;

        /* FiscalPeriod::resolve() only knows its own named presets - a
           range typed into the filter is carried as its own from/to
           pair instead, the way the recovery desk already carries one.
           Either end on its own is a range too: "since March" and
           "up to March" are both things a reader asks for. */
        if ($request->query('period') === 'custom') {
            $from = $request->query('from') ? Carbon::parse($request->query('from'))->startOfDay() : null;
            $to   = $request->query('to') ? Carbon::parse($request->query('to'))->endOfDay() : null;

            $periodLabel = match (true) {
                $from && $to => $from->format('j M Y') . ' to ' . $to->format('j M Y'),
                (bool) $from => 'Since ' . $from->format('j M Y'),
                (bool) $to   => 'Up to ' . $to->format('j M Y'),
                default      => 'All time',
            };
        } else {
            [$from, $to, $periodLabel] = FiscalPeriod::resolve($request->query('period'));
        }

        /* Only an activity that is actually offered can be chosen; a
           stale link naming a retired one falls back to all of them
           rather than reporting an empty city. */
        $liveTypes = $this->liveTypes();
        $type      = $request->query('type');

        /* The Activity filter carries one grouped entry - Hygiene
           Inspection, standing for every hygiene activity at once: the
           six chapters of the instructions and wastewater management.
           A group token is not a type_code, so what the query filters
           on is the list of codes it expands to, while the token itself
           stays in the URL and decides which button is lit. Every other
           activity is a plain type and filters on itself, exactly as
           before. */
        if (ActivityFilter::isGroup($type)) {
            $scopedType = ActivityFilter::expand($type);
        } elseif ($type && isset($liveTypes[$type])) {
            $scopedType = $type;
        } else {
            $type = $scopedType = null;
        }

        /* Main Corridor is not a type of its own — see the note on
           InspectionStats::base(). Choosing it from the Activity filter
           narrows to construction regardless of what "type" carried. */
        $corridor = $request->boolean('corridor');
        if ($corridor) {
            $type = $scopedType = 'construction';
        }

        /* One slice of the compliance mix, chosen by clicking it. A
           stale or invented band narrows nothing rather than emptying
           the page - see InspectionStats::BANDS. */
        $band = $request->query('band');
        $band = $band && isset(InspectionStats::BANDS[$band]) ? $band : null;

        /* The query's own scope carries the expanded list; the display
           filters the view builds its links from carry the token. */
        $filters = array_filter([
            'type'     => $scopedType,
            'corridor' => $corridor ? 1 : null,
            'band'     => $band,
            'district' => $district,
            'sector'   => $request->query('sector'),
            'cell'     => $request->query('cell'),
            'from'     => $from?->toDateString(),
            'to'       => $to?->toDateString(),
        ]);

        return [$filters, $liveTypes, $district, $type, $periodLabel, $corridor, $band];
    }

    /**
     * The rows behind one of the executive page's figures, fetched
     * when a reader actually asks for them.
     *
     * These lists are whole - every inspection, every premises, every
     * fine the scope holds - and a city-wide year is thousands of
     * rows. Rendered into the page whether or not anybody opened
     * them, three such lists took ten megabytes of markup and over a
     * minute to build. Rendered here, the page costs nothing and the
     * panel costs one request, once, and only the panel a reader
     * actually opened.
     */
    public function executiveList(string $pane)
    {
        $user = auth()->user();
        $role = $user->roles->pluck('name')->first() ?? 'Inspector';

        /* The same roles the executive dashboard itself is for - see
           index(). A panel is the dashboard's own data; it may not
           become a way around who the dashboard is for, and it may
           not fall behind that list either: a role given the
           dashboard and refused its panels gets tiles that open an
           error. */
        abort_unless(in_array($role, self::EXECUTIVE_ROLES, true), 403);

        [$filters, $liveTypes] = $this->executiveScope($user);

        return match ($pane) {
            'inspections' => view('dashboard.partials.list-rows', [
                'rows'       => ($i = $this->stats->inScope($filters))['rows'],
                'total'      => $i['total'],
                'noun'       => 'inspection',
                'exportName' => 'inspections',
                'liveTypes'  => $liveTypes,
            ]),

            'premises' => view('dashboard.partials.list-rows', [
                'rows'       => ($p = $this->stats->premisesInScope($filters))['rows'],
                'total'      => $p['total'],
                'noun'       => 'premises',
                'exportName' => 'premises',
                'liveTypes'  => $liveTypes,
            ]),

            'fines' => view('dashboard.partials.fines-rows', [
                'rows'  => ($f = $this->finesInScope($filters)
                                     ->whereIn('status', [Fine::CONFIRMED, Fine::PART_PAID, Fine::PAID])
                                     ->sortByDesc(fn ($x) => $x->confirmed_at ?? $x->proposed_at)
                                     ->values()),
                'total' => $f->count(),
            ]),

            default => abort(404),
        };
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

            /* The three narrowings a fine can only answer through the
               visit that raised it: which activity it was, whether that
               site stood on a main corridor, and what it scored.
               Imported paper-register fines carry no inspection at all
               (see Fine::$fillable), so any of these three leaves them
               out - which is right. A fine nobody can trace to a petrol
               inspection is not a petrol fine. */
            ->when($filters['type'] ?? null,
                fn ($q, $v) => $q->whereHas('inspection', fn ($i) => $i->where('type_code', $v)))
            ->when($filters['corridor'] ?? null,
                fn ($q) => $q->whereHas('inspection', fn ($i) => $i->where('on_main_corridor', true)))
            ->when($filters['band'] ?? null, function ($q, $v) {
                [$from, $under] = InspectionStats::BANDS[$v] ?? [null, null];

                $q->whereHas('inspection', function ($i) use ($from, $under) {
                    if ($from !== null) {
                        $i->where('compliance', '>=', $from);
                    }

                    if ($under !== null) {
                        $i->where('compliance', '<', $under);
                    }
                });
            })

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
    private function recovery(User $user, string $role)
    {
        if (! Schema::hasTable('fines')) {
            return view('dashboard.recovery', ['role' => $role, 'empty' => true]);
        }

        $request = request();

        $district = $user->isCityWide() ? $request->query('district') : $user->district?->name;

        /* A Sector Revenue Officer is locked to their own sector the
           same way a district-bound account is locked to its district
           - whatever the URL says. Everyone else still chooses one
           through the filter bar, within whichever district applies. */
        $sector = $user->isSectorBound() ? $user->sector : $request->query('sector');

        /* FiscalPeriod::resolve() only knows its own named presets - a
           custom range is carried as its own from/to query pair rather
           than something the preset table could hold. */
        if ($request->query('period') === 'custom') {
            $from = $request->query('from') ? Carbon::parse($request->query('from'))->startOfDay() : null;
            $to   = $request->query('to') ? Carbon::parse($request->query('to'))->endOfDay() : null;
            $periodLabel = 'Custom range';
        } else {
            [$from, $to, $periodLabel] = FiscalPeriod::resolve($request->query('period'));
        }

        $status = $request->query('status');
        $status = in_array($status, [Fine::CONFIRMED, Fine::PART_PAID, Fine::PAID], true) ? $status : null;

        $filters = array_filter([
            'district' => $district,
            'sector'   => $sector,
            'cell'     => $request->query('cell'),
            'from'     => $from?->toDateString(),
            'to'       => $to?->toDateString(),
        ]);

        /* A proposal is not a debt, and a waived or cancelled fine is no
           longer one either - this dashboard works the set that was
           actually confirmed, in part or in full, same rule already
           applied to this role's register and export. The status
           filter, when set, narrows further to one sub-status within
           that same confirmed set. See FineController::collectorOnly(). */
        $base = $this->finesInScope($filters)
            ->whereIn('status', [Fine::CONFIRMED, Fine::PART_PAID, Fine::PAID]);

        if ($status) {
            $base = $base->where('status', $status);
        }

        $totalFine   = (float) $base->sum('amount');
        $totalPaid   = (float) $base->sum('amount_paid');
        $totalUnpaid = max(0.0, $totalFine - $totalPaid);

        $overdueFines = $base->filter(fn ($f) => $f->isOverdue());
        $pendingFines = $base->filter(fn ($f) => $f->isPayable() && ! $f->isOverdue());

        $overdueSum = (float) $overdueFines->sum(fn ($f) => $f->outstanding());
        $pendingSum = (float) $pendingFines->sum(fn ($f) => $f->outstanding());

        $pct = fn ($n) => $totalFine > 0 ? round(100 * $n / $totalFine, 2) : 0;

        /* Both charts carry collected AND unpaid side by side, not
           collected alone - a district that has collected a lot can
           still be owed more than one that has collected little, and a
           bar showing only one half of that invites the wrong read.
           Ranked by the total a location is confirmed for (collected
           plus unpaid), highest first, so the stack reads as a ranking. */
        $byDistrict = $base->groupBy(fn ($f) => $f->entity->district ?? '—')
            ->map(fn ($g, $k) => [
                'label'     => $k,
                'collected' => (float) $g->sum('amount_paid'),
                'unpaid'    => (float) $g->sum(fn ($f) => $f->outstanding()),
                'count'     => $g->count(),
            ])
            ->sortByDesc(fn ($r) => $r['collected'] + $r['unpaid'])->values();

        $sectorTotals = $base->filter(fn ($f) => $f->entity?->sector)
            ->groupBy(fn ($f) => $f->entity->sector)
            ->map(fn ($g) => [
                'collected' => (float) $g->sum('amount_paid'),
                'unpaid'    => (float) $g->sum(fn ($f) => $f->outstanding()),
                'count'     => $g->count(),
            ]);

        /* Within one district, every one of its sectors is listed, not
           only the ones that happen to already have a fine - a sector
           with nothing recovered is exactly the kind of gap this chart
           exists to show, and it cannot show up by being left out. */
        $districtSectors = $district ? array_keys(config('kigali')[$district] ?? []) : [];

        $bySector = $districtSectors
            ? collect($districtSectors)->map(fn ($name) => array_merge(
                ['label' => $name, 'collected' => 0.0, 'unpaid' => 0.0, 'count' => 0],
                $sectorTotals->get($name, [])
            ))
            : $sectorTotals->map(fn ($row, $name) => array_merge(['label' => $name], $row))->values();

        $bySector = $bySector->sortByDesc(fn ($r) => $r['collected'] + $r['unpaid'])->values();

        /* A Sector Revenue Officer already can't see any sector but
           their own - zero-filling $bySector's usual siblings would
           draw every OTHER sector in the district as a false "nothing
           recovered" rather than "not this account's to see". Their
           own location chart drills one level narrower instead: their
           one sector (exactly like $byDistrict already reads as "my
           one district" for any district-bound role, with no siblings
           drawn), toggling down into every cell of it, zero-filled the
           same way $bySector already zero-fills a district's sectors. */
        if ($user->isSectorBound()) {
            $locationPrimary   = $sectorTotals->map(fn ($row, $name) => array_merge(['label' => $name], $row))->values();
            $primaryParam      = 'sector';

            $cellTotals = $base->filter(fn ($f) => $f->entity?->cell)
                ->groupBy(fn ($f) => $f->entity->cell)
                ->map(fn ($g) => [
                    'collected' => (float) $g->sum('amount_paid'),
                    'unpaid'    => (float) $g->sum(fn ($f) => $f->outstanding()),
                    'count'     => $g->count(),
                ]);

            /* One level deeper than $districtSectors above: a sector's
               own entry in config('kigali') is already a plain list of
               cell names (not a sector-name-keyed map), so the names
               are its values, not its keys. */
            $sectorCells = config('kigali')[$district][$sector] ?? [];

            $locationSecondary = $sectorCells
                ? collect($sectorCells)->map(fn ($name) => array_merge(
                    ['label' => $name, 'collected' => 0.0, 'unpaid' => 0.0, 'count' => 0],
                    $cellTotals->get($name, [])
                ))
                : $cellTotals->map(fn ($row, $name) => array_merge(['label' => $name], $row))->values();

            $locationSecondary = $locationSecondary->sortByDesc(fn ($r) => $r['collected'] + $r['unpaid'])->values();
            $secondaryParam = 'cell';
        } else {
            $locationPrimary   = $byDistrict;
            $primaryParam      = 'district';
            $locationSecondary = $bySector; // already sorted above
            $secondaryParam    = 'sector';
        }

        /* The trend chart tells its own story across time, so it is not
           narrowed by the page's own time filter the way everything
           else is - choosing "This month" above should not collapse
           the one chart meant to show the months around it down to a
           single bar. District/sector/cell/status still apply; only
           the date range does not. */
        $trendFilters = array_filter([
            'district' => $filters['district'] ?? null,
            'sector'   => $filters['sector'] ?? null,
            'cell'     => $filters['cell'] ?? null,
        ]);

        $trendBase = $this->finesInScope($trendFilters)
            ->whereIn('status', [Fine::CONFIRMED, Fine::PART_PAID, Fine::PAID]);

        if ($status) {
            $trendBase = $trendBase->where('status', $status);
        }

        /* The time axis is when a fine was confirmed - when it became a
           debt - not when it happened to be paid, so "collected" and
           "unpaid" read as the two outcomes of the SAME cohort rather
           than two unrelated series pulled from different date fields.
           Pure PHP bucketing throughout - DATE_FORMAT() is MySQL-only
           and breaks the SQLite-backed test suite, see
           InspectionStats::monthlyTrend(). */
        $confirmed = $trendBase->filter(fn ($f) => $f->confirmed_at);

        /* Keyed by the raw "Y-m" first, so the same figures can be read
           back two ways - the flat multi-year list, and one year's
           twelve months, zero-filled, for the year picker - without
           summing anything twice. */
        $monthlyRaw = $confirmed->groupBy(fn ($f) => $f->confirmed_at->format('Y-m'))
            ->map(fn ($g) => [
                'collected' => (float) $g->sum('amount_paid'),
                'unpaid'    => (float) $g->sum(fn ($f) => $f->outstanding()),
            ]);

        $monthly = $monthlyRaw
            ->map(fn ($row, $key) => array_merge(
                ['label' => Carbon::createFromFormat('Y-m', $key)->format('M Y')], $row
            ))
            ->sortKeys()->values();

        $yearlyTotals = $confirmed->groupBy(fn ($f) => $f->confirmed_at->format('Y'))
            ->map(fn ($g) => [
                'collected' => (float) $g->sum('amount_paid'),
                'unpaid'    => (float) $g->sum(fn ($f) => $f->outstanding()),
            ]);

        /* 2022 is as far back as this register's own records are
           expected to reach - the picker offers every year since,
           newest first, whether or not that year happens to hold a
           confirmed fine yet. The yearly chart itself reads the same
           range in the other direction, oldest first, and zero-filled
           the same way the monthly one is - a year that has nothing
           confirmed yet is a bar reading zero, not a year silently
           missing from the trend. */
        $yearOptions = range((int) now()->format('Y'), 2022);

        $yearly = collect($yearOptions)->sort()->values()
            ->map(fn ($y) => array_merge(
                ['label' => (string) $y],
                $yearlyTotals->get($y, ['collected' => 0.0, 'unpaid' => 0.0])
            ));

        $monthlyByYear = collect($yearOptions)->mapWithKeys(function ($year) use ($monthlyRaw) {
            $months = [];
            for ($m = 1; $m <= 12; $m++) {
                $key = sprintf('%04d-%02d', $year, $m);
                $months[] = array_merge(
                    ['label' => Carbon::create($year, $m, 1)->format('M')],
                    $monthlyRaw->get($key, ['collected' => 0.0, 'unpaid' => 0.0])
                );
            }

            return [$year => $months];
        });

        /* A figure nobody can open is a figure nobody can act on - each
           card names the Fine Register's own scope/status for exactly
           the set it totals, so the officer lands on the same rows the
           number was built from, not an approximation of them. */
        $location = array_filter([
            'district' => $filters['district'] ?? null,
            'sector'   => $filters['sector'] ?? null,
            'cell'     => $filters['cell'] ?? null,
            'from'     => $filters['from'] ?? null,
            'to'       => $filters['to'] ?? null,
        ]);

        $cardLink = fn (array $extra) => route('fine.index', array_merge($location, $extra));

        $locationLink = fn (array $extra) => route('fine.index', array_filter(
            array_merge($location, $status ? ['status' => $status] : [], $extra)
        ));

        return view('dashboard.recovery', [
            'role'         => $role,
            'empty'        => false,
            'cityWide'     => $user->isCityWide(),
            'sectorLocked' => $user->isSectorBound(),
            'district'     => $district,
            'sector'       => $sector,

            'filters' => [
                'district' => $district,
                'sector'   => $sector,
                'cell'     => $request->query('cell'),
                'status'   => $status,
                'period'   => $request->query('period'),
                'from'     => $request->query('from'),
                'to'       => $request->query('to'),
            ],
            'periodLabel'   => $periodLabel,
            'periodOptions' => FiscalPeriod::options($this->earliestYear()),

            'stats' => [
                'total'        => $totalFine,
                'count'        => $base->count(),
                'paid'         => $totalPaid,
                'paidPct'      => $pct($totalPaid),
                'paidCount'    => $base->where('status', Fine::PAID)->count(),
                'unpaid'       => $totalUnpaid,
                'unpaidPct'    => $pct($totalUnpaid),
                'pending'      => $pendingSum,
                'pendingPct'   => $pct($pendingSum),
                'pendingCount' => $pendingFines->count(),
                'overdue'      => $overdueSum,
                'overduePct'   => $pct($overdueSum),
                'overdueCount' => $overdueFines->count(),
            ],

            'links' => [
                'recoverable' => $cardLink(['scope' => 'recoverable']),
                'paid'        => $cardLink(['status' => Fine::PAID]),
                'unpaid'      => $cardLink(['scope' => 'unpaid']),
                'pending'     => $cardLink(['scope' => 'pending']),
                'overdue'     => $cardLink(['scope' => 'overdue']),
            ],

            /* District/Sector for everyone else; Sector/Cell for a
               Sector Revenue Officer, who has no use for a district
               toggle that can only ever show the one district they are
               already locked to. See the isSectorBound() branch above. */
            'primaryLabel'      => ucfirst($primaryParam),
            'secondaryLabel'    => ucfirst($secondaryParam),
            'locationPrimary'   => $locationPrimary,
            'locationSecondary' => $locationSecondary,
            /* The "—" bucket names entities with no district on record at
               all - there is no register filter for "unset", so it is
               left unclickable rather than linking to a search for the
               literal dash. */
            'locationPrimaryUrls'   => $locationPrimary->map(
                fn ($r) => $r['label'] === '—' ? null : $locationLink([$primaryParam => $r['label']])
            )->values(),
            'locationSecondaryUrls' => $locationSecondary->map(
                fn ($r) => $locationLink([$secondaryParam => $r['label']])
            )->values(),
            'monthly'        => $monthly,
            'yearly'         => $yearly,
            'monthlyByYear'  => $monthlyByYear,
            'yearOptions'    => $yearOptions,

            'dueSoon' => $pendingFines->filter(fn ($f) => $f->due_date && $f->due_date->lte(now()->addDays(14)))
                            ->sortBy('due_date')->take(8)->values(),
        ]);
    }

    /* ==============================================================
       Administrator — accounts and the system
       ============================================================== */
    private function administrator(User $user)
    {
        /* A District Administrator reads the same screen over its own
           district alone - the same narrowing UserController applies to
           the account list this page links into. Without it the figures
           here would count accounts the list itself refuses to show,
           and every tile would open a page whose total disagreed with
           the one that sent them there. */
        $ownDistrictOnly = $user->administersOwnDistrictOnly();

        $users = User::with('roles', 'district')
            ->when($ownDistrictOnly, fn ($q) => $q->where('district_id', $user->district_id))
            ->get();

        /* Every figure and row on this page opens the account list
           already narrowed to it, so "14 Inspectors" is something an
           administrator can act on, not just read. */
        $link = fn (array $extra) => route('users.index', $extra);

        return view('dashboard.admin', [
            'role'  => $ownDistrictOnly ? 'District Administrator' : 'Administrator',
            'users' => $users,
            'summary' => [
                'total'    => $users->count(),
                'active'   => $users->where('is_active', true)->count(),
                'inactive' => $users->where('is_active', false)->count(),
                'unset'    => $users->where('must_change_password', true)->count(),
                'nosig'    => $users->whereNull('signature_path')->count(),
                'never'    => $users->whereNull('last_login_at')->count(),
            ],
            'links' => [
                'all'      => $link([]),
                'active'   => $link(['status' => 'active']),
                'inactive' => $link(['status' => 'inactive']),
                'unset'    => $link(['status' => 'pending']),
            ],
            'byRole' => $users->groupBy(fn ($u) => $u->roles->pluck('name')->first() ?? '— none —')
                            ->map->count()->sortDesc()
                            ->map(fn ($n, $role) => [
                                'count' => $n,
                                /* No role at all is not something the list's own
                                   role filter can select - nothing to open. */
                                'url'   => $role === '— none —' ? null : $link(['role' => $role]),
                            ]),
            'byDistrict' => (function () use ($users, $link) {
                $districtIds = District::pluck('id', 'name');

                return $users->groupBy(fn ($u) => $u->district?->name ?? 'All districts')
                    ->map->count()
                    ->map(fn ($n, $name) => [
                        'count' => $n,
                        'url'   => $link(['district_id' => $name === 'All districts' ? 'none' : $districtIds[$name]]),
                    ]);
            })(),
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

    /**
     * What is waiting on this person, and why.
     *
     * The topbar's own My Box button carries a badge per reason (see
     * AppServiceProvider), but this page hides that button to keep the
     * header clear - so the Inbox button here has to answer for all of
     * them, or it reports nothing while the box holds work. Counting
     * only the review pile was exactly that: an executive with two
     * assignments outstanding saw an empty Inbox.
     *
     * Every reason is cheap on its own: each runs over a list that is
     * short by its nature - what is at a review stage, what is owed a
     * signature, what came back, what was assigned and not done.
     */
    private function inboxFor(User $user): array
    {
        $reasons = [];

        if (Schema::hasTable('documents')) {
            /* At a stage this person answers for - see
               Document::scopeAwaitingAction(). */
            $review = Document::awaitingAction($user)->pluck('id');

            /* Owed this person's signature, which is a different
               question from the stage a document sits at. */
            $signing = Document::where('type', 'report')
                ->where('signature_stage', 'pending_signatures')
                ->whereNull('sealed_at')
                ->with('inspection.team', 'signatures')
                ->get()
                ->filter(fn ($d) => $d->awaitingSignatureFrom($user))
                ->pluck('id');

            /* A report can sit at a review stage and owe this person a
               signature at once. It is one thing to open, so it counts
               once - a button that double-counts is a button nobody
               trusts twice. */
            $documents = $review->merge($signing)->unique()->count();

            if ($documents) {
                $reasons['to review or sign'] = $documents;
            }

            $returned = Document::where('created_by', $user->id)
                ->where('status', Document::RETURNED)
                ->count();

            if ($returned) {
                $reasons['returned for revision'] = $returned;
            }
        }

        if (Schema::hasTable('assignments')) {
            $open = AssignmentController::openCountFor($user);

            if ($open) {
                $reasons['assigned and not yet done'] = $open;
            }
        }

        if (Schema::hasTable('fine_appeals')) {
            $appeals = \App\Models\FineAppeal::where('status', \App\Models\FineAppeal::OPEN)
                ->whereNull('response_document_id')
                ->get()
                ->filter(fn ($a) => $a->mayBeDraftedBy($user))
                ->count();

            if ($appeals) {
                $reasons['awaiting your response'] = $appeals;
            }
        }

        return ['total' => array_sum($reasons), 'reasons' => $reasons];
    }

    /**
     * The sectors and cells a filter may offer, given what is already
     * chosen.
     *
     * Neither list waits for a district. An executive who knows the
     * sector they want should not have to remember which district it
     * sits in first - so with no district chosen the lists are the
     * whole city's, deduplicated by name. Two districts can hold a
     * sector of the same name and entities record a sector as a plain
     * name, so such a choice matches both; that is stated here rather
     * than hidden, and is the price of not forcing the district.
     */
    private function locationOptions(?string $district, ?string $sector): array
    {
        $kigali = config('kigali');

        $inScope = $district && isset($kigali[$district])
            ? [$district => $kigali[$district]]
            : $kigali;

        $sectors = [];
        $cells   = [];

        foreach ($inScope as $sectorsOfDistrict) {
            foreach ($sectorsOfDistrict as $name => $cellsOfSector) {
                $sectors[$name] = true;

                if ($sector && $name !== $sector) {
                    continue;
                }

                foreach ($cellsOfSector as $cell) {
                    $cells[$cell] = true;
                }
            }
        }

        $sectors = array_keys($sectors);
        $cells   = array_keys($cells);

        sort($sectors);
        sort($cells);

        return [$sectors, $cells];
    }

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