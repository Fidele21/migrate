<?php

namespace App\Http\Controllers;

use App\Models\Assignment;
use App\Models\District;
use App\Models\Document;
use App\Models\Fine;
use App\Models\FinePayment;
use App\Models\Inspection;
use App\Models\User;
use App\Services\ActivityFilter;
use App\Services\FollowUpsDue;
use App\Services\FineQuery;
use App\Services\InspectionStats;
use App\Services\InspectorMarks;
use App\Services\MyWork;
use App\Services\OscRegister;
use App\Services\RecoveryDashboard;
use App\Services\TableExport;
use App\Services\TypeSummary;
use App\Support\ComplianceBand;
use App\Support\Finding;
use App\Support\FiscalPeriod;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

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

    public function __construct(
        private InspectionStats $stats,
        private TypeSummary $summary,
        private FineQuery $fineQuery,
        private RecoveryDashboard $recoveryDashboard,
        /* What the One Stop Center's portal reads. The executive
           dashboard draws that same screen when it is narrowed to Desk
           Review, from this same service, so a desk review counted on
           one page and counted on the other is the same desk review -
           see deskReviewPanels(). */
        private OscRegister $osc,
    ) {}

    public function index()
    {
        $user = auth()->user();
        $role = $user->roles->pluck('name')->first() ?? 'Inspector';

        return match ($role) {
            /* One registry desk read as figures, for both secretariats
               - secretary() narrows every count to the district the
               account keeps, exactly as the desk those figures open
               does. Named here rather than left to fall through
               default, which would hand a secretary an Inspector's work
               plan. */
            'Secretary',
            'District Secretary' => $this->secretary($user),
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

            /* The One Stop Center's four offices open on their own
               portal, which is a whole screen of its own rather than a
               seventh variant of this one - the Center's figures are
               permits given and files answered, and none of the
               dashboards here counts either. Sent there rather than
               rebuilt here, so the portal has one definition and
               /osc is the address an officer can bookmark. See
               OscController and the osc.* permissions. */
            'Chief of Urban Planning',
            'Director of OSC',
            'OSC Team Leader',
            'OSC Officer'      => redirect()->route('osc.index'),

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
           rather than assumed.

           A Hygiene and Sanitation Officer is narrower still: bound to
           one sector within that district (see User::isSectorBound(),
           which the recovery desk already reads this way). The lock
           belongs on the query and not only on the disabled selector
           below it - a select nobody can touch is still a sector
           anybody can type into the URL. */
        $filters = array_filter([
            'district' => $user->isCityWide() ? $request->query('district') : $user->district?->name,
            'sector'   => $user->isSectorBound() ? $user->sector : $request->query('sector'),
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

        /* Counted through the same queries the tiles link to, so a tile
           reading 2 cannot open a list of 3. See MyWork. These are the
           officer's own totals and are deliberately NOT narrowed by the
           filter line: a filter narrows what the page lists - the map,
           the worklist, the trend - not what has actually happened. */
        $work = app(MyWork::class);

        $liveTypes = $this->liveTypes();

        /* ---------- Everything assigned to this officer ----------
           Read once, in full, and sliced afterwards rather than asked
           for twice: the card at the top of the page wants whatever
           covers today, and the plan below it wants all of them. Each
           row's standing comes from one planStanding() call, because
           Assignment::standing(), isMet() and isOverdue() each ask the
           same recursive question again and a page that called all
           three would ask it three times over per task. */
        $today = now()->startOfDay();

        $assignments = Assignment::with(['assigner', 'district', 'districts', 'members', 'children'])
            ->for($user->id)
            ->active()
            ->orderBy('due_on')
            ->get()
            ->map(function (Assignment $a) use ($user, $liveTypes, $today) {
                $standing = $a->planStanding();
                $share    = $a->shareEach();

                /* This officer's own share and what is sealed against
                   it, not the whole task's - the page is "where do I
                   stand". The two are the same figure for work held as
                   a team, where everyone is credited with the whole of
                   it, and different for work held individually, where
                   each officer answers for their own share alone. See
                   Assignment::sealedFor(), which splits exactly the way
                   progressFor() does. Comparing the whole task's sealed
                   count against one holder's share would read "25 of
                   10" on a thirty-station job split three ways. */
                $sealed = $a->sealedFor($user->id);
                $met    = $share > 0 && $sealed >= $share;

                return [
                    'assignment' => $a,
                    'typeName'   => $liveTypes[$a->type_code] ?? Str::headline($a->type_code),
                    'done'       => $a->doneFor($user->id),
                    'share'      => $share,
                    'progress'   => $a->progressFor($user->id),

                    /* Sealed is the only figure a target is actually
                       judged against - see Assignment::sealedCount().
                       Recorded says how much has been begun at all,
                       which is what tells a task sitting at nothing
                       apart from one waiting on a reviewer. Recorded
                       stays the whole task's count, which is what the
                       stage beside it describes. */
                    'sealed'     => $sealed,
                    'recorded'   => $standing['recorded'],
                    'stage'      => $standing['status'],
                    'met'        => $met,
                    'overdue'    => ! $met && $a->due_on->lt($today),
                    'daysLeft'   => (int) $today->diffInDays($a->due_on, false),

                    /* Covering today, which is what the card at the top
                       of the page answers. Normally at most one, since
                       an officer may not hold two activities over the
                       same dates - see AssignmentController::assertNoClashes(). */
                    'today'      => $a->starts_on->lte($today) && $a->due_on->gte($today),
                ];
            });

        $todaysTasks = $assignments->where('today', true)->values();

        /* Where this officer stands against everything they hold: the
           targets added up, what is sealed against them, and how many
           tasks have run past their date. One line, so "am I on top of
           my work" is answered without reading the list underneath. */
        $planTarget = (int) $assignments->sum(fn ($t) => $t['share']);
        $planSealed = (int) $assignments->sum(fn ($t) => min($t['sealed'], $t['share']));

        $plan = [
            'tasks'    => $assignments->count(),
            'target'   => $planTarget,
            'sealed'   => $planSealed,
            'recorded' => (int) $assignments->sum('recorded'),
            'met'      => $assignments->where('met', true)->count(),
            'overdue'  => $assignments->where('overdue', true)->count(),
            'progress' => $planTarget > 0
                ? round(100 * min($planSealed, $planTarget) / $planTarget, 1)
                : 0.0,
        ];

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

        /* ---------- The map ----------
           The same map the executive overview carries, narrowed to what
           this role may read: the officer's own district, and never the
           whole city unless the account itself is city-wide. Two sets
           come down together and one panel on the map switches between
           them, because both questions are real - "where is my own
           work" and "what else stands in my district" - and neither is
           worth a second page load.

           $mapFilters is the page's own filter line with the officer's
           district forced back in, so an account bound to a district
           cannot be handed another one's premises by a query string. */
        $mapFilters = array_merge($filters, [
            'district' => $user->isCityWide()
                ? ($filters['district'] ?? null)
                : $user->district?->name,
            'sector'   => $user->isSectorBound()
                ? $user->sector
                : ($filters['sector'] ?? null),
            'type'     => $scopedType,
        ]);

        $areaLatest = collect($this->stats->latestPerPremises($mapFilters));
        $mineLatest = collect($this->stats->latestPerPremises(
            array_merge($mapFilters, ['officer' => $user])
        ));

        $mineEntityIds = $mineLatest->pluck('entity_id')->flip();

        /* Tagged rather than fetched twice: the map holds one set of
           markers and the panel on it hides the ones that are not this
           officer's own, which costs no request and cannot drift from
           the count beside it. */
        $mapped = $areaLatest->map(function ($row) use ($mineEntityIds) {
            $row->mine = $mineEntityIds->has($row->entity_id) ? 1 : 0;

            return $row;
        })->values();

        /* A fine still owed against a premises, so a dot on the map can
           say so - the same note the executive map carries. */
        $finedEntityIds = Schema::hasTable('fines')
            ? Fine::query()
                ->when($mapFilters['district'] ?? null,
                    fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('district', $v)))
                ->get()
                ->filter(fn ($f) => $f->isPayable())
                ->pluck('entity_id')
                ->unique()
                ->values()
                ->all()
            : [];

        /* What "completed" actually means for each kind of paper, as
           its own figure rather than read off the stage breakdown.

           A letter is finished when it has been issued. A report is
           finished when it has been SEALED - not when it reaches
           approved, which is the last review stage and not the end of
           anything: nothing is settled until the Director has signed,
           which is the same rule the work plan is judged by (see
           Assignment::sealedCount()). sealed_at is the one fact on the
           platform that answers it. */
        $lettersIssued = Schema::hasTable('documents')
            ? Document::where('type', 'letter')
                ->whereIn('status', [Document::APPROVED, Document::ISSUED])
                ->whereHas('inspection', fn ($q) => $q->forOfficer($user))
                ->count()
            : 0;

        $reportsSealed = Schema::hasTable('documents')
            ? Document::where('type', 'report')
                ->whereNotNull('sealed_at')
                ->whereHas('inspection', fn ($q) => $q->forOfficer($user))
                ->count()
            : 0;

        /* ---------- What this officer has done ----------
           The board the page leads with. Output, not activity: visits
           that reached completed, the premises they covered, and the
           two things a visit turns into counted where each of them is
           actually finished. Unfiltered on purpose - these are the
           officer's own totals, and the filter line below narrows what
           is listed rather than what has happened. */
        $output = [
            'inspections' => $work->count('completed', $user),
            'month'       => $work->count('month', $user),
            'premises'    => (clone $mine)->where('status', 'completed')
                                 ->distinct()->count('entity_id'),
            'letters'     => $lettersIssued,
            'reports'     => $reportsSealed,
        ];

        /* What the officer's own completed work is actually made of,
           activity by activity. The chart beside the trend reads this;
           the mean is deliberately not carried with it - a mean across
           activities that score on completely different things is not
           a figure anybody can use, and the one overall mean the page
           does report sits in the indicator row. */
        $byType = (clone $mine)
            ->where('status', 'completed')
            ->when($filters['district'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('district', $v)))
            ->when($filters['sector'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('sector', $v)))
            ->when($filters['cell'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('cell', $v)))
            ->when($scopedType, fn ($q, $v) => is_array($v)
                ? $q->whereIn('type_code', $v)
                : $q->where('type_code', $v))
            ->when($filters['upi'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('upi', 'like', "%{$v}%")))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '<=', $v))
            ->selectRaw('type_code, COUNT(*) as n')
            ->groupBy('type_code')
            ->get()
            ->map(fn ($row) => [
                'name'  => $liveTypes[$row->type_code] ?? Str::headline($row->type_code),
                'count' => (int) $row->n,
            ])
            ->sortByDesc('count')
            ->values();

        /* ---------- Money raised by this officer's own visits ----------
           Fines are the enforcement end of an inspection, and an
           officer is entitled to see what came of theirs - but only of
           THEIRS. A fine is traced back through the inspection it was
           raised on (see Inspection::scopeForOfficer()), so a paper
           register fine with no inspection behind it is correctly
           absent: nobody can say whose visit it followed.

           The three figures are the same ones the executive overview
           reports, and composed the same way, so the two pages cannot
           disagree about what "owed" means:

             - settled: confirmed, part-paid or paid. A proposed fine
               carries no agreed amount yet and a waived or cancelled
               one is no longer a debt, so neither enters the total.
             - paid: what has actually come in against those.
             - owed: the remainder, and how much of it is past its date. */
        $myFines = Schema::hasTable('fines')
            ? Fine::query()
                ->whereHas('inspection', fn ($q) => $q->forOfficer($user))
                ->when($mapFilters['district'] ?? null,
                    fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('district', $v)))
                ->when($mapFilters['sector'] ?? null,
                    fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('sector', $v)))
                ->get()
            : collect();

        $settled = $myFines->whereIn('status', [Fine::CONFIRMED, Fine::PART_PAID, Fine::PAID]);
        $payable = $myFines->filter(fn (Fine $f) => $f->isPayable());

        $fines = [
            'raised'  => $myFines->count(),
            'total'   => (float) $settled->sum('amount'),
            'paid'    => (float) $settled->sum('amount_paid'),
            'owed'    => (float) $payable->sum(fn (Fine $f) => $f->outstanding()),
            'overdue' => $payable->filter(fn (Fine $f) => $f->isOverdue())->count(),
        ];

        /* ---------- What still owes a return trip ----------
           Worked out from what the record already says rather than from
           a flag anybody sets - a letter deadline that has passed, a
           follow-up date written on the visit, or a score short of the
           line with nobody having been back. See FollowUpsDue, which
           also states why a colleague's return visit discharges it. */
        $followUpRows = FollowUpsDue::forOfficer($user, $mapFilters);

        return view('dashboard.inspector', [
            'district'  => $user->district?->name,

            /* Named as narrowly as the account actually is, because the
               map's own panel says "all in <here>" and an officer
               confined to one sector should not be told they are
               looking at a district. */
            'scopeName' => collect([
                $user->isSectorBound() ? $user->sector : null,
                $user->district?->name,
            ])->filter()->implode(', ') ?: 'All districts',

            'sector'       => $user->sector,
            'sectorLocked' => $user->isSectorBound(),

            'todaysTasks' => $todaysTasks,
            'plan'        => $plan,

            'mine' => [
                'drafts'     => $work->count('drafts', $user),
                'completed'  => $work->count('completed', $user),
                'this_month' => $work->count('month', $user),
                'mean'       => round((float) (clone $mine)->where('status', 'completed')->avg('compliance'), 1),
            ],
            'returned' => $work->count('returned', $user),
            'inReview' => $work->count('reviewers', $user),
            'letters' => $docCounts('letter'),
            'reports' => $docCounts('report'),

            /* The officer's own six months - how much they did, month
               by month. Narrowed by the filter line, like everything
               below it. */
            'monthly' => $this->stats->monthlyTrend(
                array_merge($mapFilters, ['officer' => $user]), 6
            ),

            /* The same completed work split the other way: by activity
               rather than by month. Two readings of one figure, which
               is why they sit one above the other - "how much" and "of
               what". Narrowed by the same filter line, so choosing one
               activity leaves one bar, which is correct rather than
               broken.

               Counted here rather than through InspectionStats because
               that service counts premises and visits across the city;
               this is one officer's own visits, which is what
               Inspection::scopeForOfficer() answers. */
            'byType' => $byType,

            /* How well this officer has kept to the dates they were
               given - the same mark a Director reads about them on the
               staff screen, shown to the officer themselves rather than
               only to the office above them. See InspectorMarks. */
            'marks' => InspectorMarks::forInspector($user)['overall'],

            'mapped'         => $mapped->all(),
            'mineCount'      => $mineLatest->count(),
            'areaCount'      => $areaLatest->count(),
            'finedEntityIds' => $finedEntityIds,

            /* What the officer has finished, and what is still owed. */
            'output'         => $output,
            'fines'          => $fines,
            'followUps'      => $followUpRows->take(12),
            'followUpTally'  => FollowUpsDue::tally($followUpRows),

            'filters'  => array_merge([
                'district' => null, 'sector' => null, 'cell' => null,
                'type' => null, 'upi' => '', 'from' => null, 'to' => null,
            ], $filters),
            'active'   => collect($filters)
                              ->except(array_filter([
                                  $user->isCityWide() ? null : 'district',
                                  $user->isSectorBound() ? 'sector' : null,
                              ]))
                              ->filter()->count(),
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

            /* Occupied buildings, where a revisit is the whole point of
               the exercise: the City writes to an owner and goes back
               to see whether anything was done. Drawn when the page is
               narrowed to that activity, the way petrol's own panels
               are - see followUpPanels(). Nothing in it is specific to
               buildings should another activity want the same reading;
               it is keyed here because this is where the question is
               asked. */
            'followUpPanels' => $type === 'building'
                                  ? $this->followUpPanels($filters, $periodLabel)
                                  : null,

            /* Desk reviews, which are not an inspection of a place at
               all. Narrowed to them, the panels above answer the wrong
               questions - there is no premises to score, no mean to
               take and no fine to chase; what the office asks of a desk
               review is how many files were read, how many held up and
               what became of the rest. The One Stop Center's own
               dashboard already answers exactly that, so this screen
               draws that one rather than a second version of it. See
               deskReviewPanels() and osc/partials/dashboard.blade.php.

               Null for every other activity and for the unnarrowed
               page, which is what the view keys the whole screen off. */
            'deskReviewPanels' => $type === 'desk_review'
                                  ? $this->deskReviewPanels($filters)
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
     * The One Stop Center's dashboard, for the executive screen.
     *
     * Every figure, chart and pin on it is asked of OscRegister - the
     * same service the Center's own portal reads - so the two screens
     * cannot come to disagree about what a desk review is or how many of
     * them there are. Nothing is recounted here.
     *
     * The narrowing is carried across rather than re-read: this page's
     * district, sector, cell and date window are four of the words the
     * register already narrows by, under those same four names. What it
     * does not carry - a permit kind, a building category, a zoning, an
     * issue - the executive filter does not offer, so those go null
     * rather than being invented for a screen with no control for them.
     *
     * The register's own date window means the day a review was carried
     * out, which is what this page's period means too.
     */
    private function deskReviewPanels(array $filters): array
    {
        $f = $this->oscFilters($filters);

        return [
            'filters'    => $f,
            'figures'    => $this->osc->figures($f),
            'outcomes'   => $this->osc->outcomeMix($f),
            'trend'      => $this->osc->monthlyTrend($f),
            'map'        => $this->osc->mapPoints($f),
            'oldest'     => $this->osc->oldestOwed($f),
            'standings'  => OscRegister::STANDINGS,

            /* The issue strand is not drawn on this screen - neither the
               parcels tile nor the bars that break it down by district.
               What is outstanding on a plot is the Center's own work and
               the Center's own register answers it; an executive reading
               the city's desk reviews is asking what the Unit decided,
               not which parcels carry an unsettled fine. Handed over
               empty rather than left undefined, because the shared panel
               reads it to decide whether the map takes the whole width. */
            'byDistrict' => collect(),
        ];
    }

    /**
     * This page's narrowing, in the words the Center's register uses.
     *
     * Its own method because two callers need it and only one of them
     * wants the dashboard: the panel behind a tile asks for the rows
     * under the same scope the figure was counted under, and running
     * every chart's query to get at the filter array would be a dozen
     * queries to build a list of five words.
     *
     * Every key the register accepts is named, including the ones this
     * page cannot narrow by, so a filter added there shows up here as a
     * missing key rather than as a screen quietly ignoring it.
     */
    private function oscFilters(array $filters): array
    {
        return [
            'q'        => null,
            'district' => $filters['district'] ?? null,
            'sector'   => $filters['sector'] ?? null,
            'cell'     => $filters['cell'] ?? null,
            'from'     => $filters['from'] ?? null,
            'to'       => $filters['to'] ?? null,
            'category' => null,
            'zoning'   => null,
            'kind'     => null,
            'validity' => null,
            'issue'    => null,
        ];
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
     * What the follow-ups achieved, for the occupied-building page.
     *
     * The rest of the dashboard reports where premises stand. This
     * reports whether going back changed anything - which is the only
     * measure of whether the letters, the improvement notices and the
     * fines are working at all. A city whose mean compliance is flat
     * because every building is holding still is a different city from
     * one whose mean is flat because half rose and half fell, and no
     * figure already on this page can tell the two apart.
     *
     * Counted by premises, not by visit: "forty buildings improved" is
     * a sentence about buildings, and a building revisited three times
     * must not be three of them. The visits are still listed in full -
     * see followUps() - because "what follow-up work was done" is a
     * fair question with a different answer.
     */
    private function followUpPanels(array $filters, string $periodLabel): array
    {
        $visits   = collect($this->stats->followUps($filters));
        $premises = collect($this->stats->followUpMovement($visits->all()));

        /* What actually changed, criterion by criterion - the sentence
           a percentage cannot say. Asked over two different pairings,
           because the two lists compare different things: a visit
           against the visit it answered, and a building against where
           it started. Attached to the rows rather than handed to the
           views as a second map to look things up in. */
        $this->attachChanges($visits, fn ($v) => [$v->baseline_id, $v->inspection_id],
                             fn ($v) => $v->inspection_id);

        $this->attachChanges($premises, fn ($r) => [$r->baseline_id, $r->latest_id],
                             fn ($r) => $r->entity_id . '|' . $r->type_code);

        /* "From 1 July 2026 to 4 November 2026", which is what a
           reader needs on a printed page - the filter's own label
           where the dates are a named period rather than a range. */
        $period = match (true) {
            ! empty($filters['from']) && ! empty($filters['to']) =>
                'From ' . $this->day($filters['from']) . ' to ' . $this->day($filters['to']),
            ! empty($filters['from']) => 'From ' . $this->day($filters['from']),
            ! empty($filters['to'])   => 'Up to ' . $this->day($filters['to']),
            default                   => $periodLabel ?: 'All time',
        };

        $byWay = $premises->groupBy('direction');

        /* One entry per direction whether or not anything moved that
           way: the bar and the key beside it are read as a whole, and a
           missing row reads as a missing measurement rather than as a
           zero. */
        $mix = [];

        foreach (InspectionStats::MOVEMENTS as $key => $m) {
            $rows = $byWay[$key] ?? collect();

            $mix[$key] = $m + [
                'count' => $rows->count(),
                /* Mean size of the move, which is the figure that says
                   whether "rose" means a point and a half or thirty. */
                'mean'  => $rows->count()
                               ? round($rows->avg(fn ($r) => abs($r->delta)), 1)
                               : null,
            ];
        }

        $risen = ($byWay['improved'] ?? collect())->values();

        /* Everything that did not rise, as one list: a building that
           fell and one that did not budge are both buildings the
           follow-up failed to move, and that is the question being
           asked. Worst first, so the ones that went backwards read at
           the top of it. */
        $stalled = ($byWay['declined'] ?? collect())
            ->concat($byWay['unchanged'] ?? collect())
            ->sortBy('delta')
            ->values();

        return [
            /* Three lists, one shape. They differ only in which rows
               they hold - every follow-up visit, the buildings that
               came up, the buildings that did not - so they are drawn
               by one partial and exported through one set of columns.
               See listRow(). */
            'visits'   => $visits->map(fn ($v) => $this->listRow($v, true))->values(),
            'risen'    => $risen->map(fn ($r) => $this->listRow($r, false))->values(),
            'stalled'  => $stalled->map(fn ($r) => $this->listRow($r, false))->values(),

            'premises' => $premises,
            'mix'      => $mix,

            /* Named on the document itself, because a printed list
               that does not say what period it covers is a list
               nobody can file. */
            'period'   => $period,

            /* The two means, kept apart. Averaging a thirty-point gain
               against a thirty-point fall reports nothing happened. */
            'gained'   => $risen->count() ? round($risen->avg('delta'), 1) : null,
            'lost'     => ($d = $byWay['declined'] ?? collect())->count()
                              ? round(abs($d->avg('delta')), 1)
                              : null,
        ];
    }

    /** A date as a reader writes it. */
    private function day(?string $date): string
    {
        return $date ? Carbon::parse($date)->format('j F Y') : '';
    }

    /**
     * One row of a follow-up list, in the shape all three of them
     * share.
     *
     * The lists were eleven columns wide, four of which held one word
     * each - building, UPI, district, sector - and two of which held
     * whole paragraphs. Printed, that is a page nobody can read. So
     * everything identifying the premises is gathered into one cell
     * and the six that remain are the six a reader actually works
     * from: who and where, where it stood, where it stands, which way
     * it moved, what was done, and what is left.
     *
     * $perVisit says which kind of row this is. A visit knows its own
     * number and compares against the visit it answered; a building
     * counts how many times it has been seen and compares against
     * where it started. Everything past that is the same, which is
     * why one partial draws all three lists and one set of columns
     * exports them.
     */
    private function listRow(object $r, bool $perVisit): object
    {
        return (object) [
            /* What the panel's filters and its export key rows by. A
               visit is identified by its inspection, a building by
               itself. */
            'key'       => $perVisit ? $r->inspection_id : $r->entity_id,
            'open_id'   => $perVisit ? $r->inspection_id : $r->latest_id,

            'name'      => $r->name,
            'upi'       => $r->upi,
            'owner'     => $r->owner,
            'telephone' => $r->telephone,
            'district'  => $r->district,
            'sector'    => $r->sector,
            'cell'      => $r->cell,

            /* How many times this premises has been inspected. On a
               visit row that is the number of the visit itself; on a
               building row, the follow-ups plus the one they answer. */
            'frequency' => $perVisit ? (int) $r->visit_number : (int) $r->follow_ups + 1,

            /* Recorded through the follow-up form, or opened from the
               register - a visit row's own note, and nothing a
               building row can say. */
            'recorded'  => $perVisit ? (bool) $r->recorded : null,

            'before_id'   => $r->baseline_id,
            'before'      => $r->before,
            'before_date' => $r->baseline_date,

            'after'       => $r->after,
            'after_date'  => $perVisit ? $r->date : $r->latest_date,

            'direction'   => $r->direction,
            'delta'       => $r->delta,

            'changes'     => $r->changes,
        ];
    }

    /**
     * Hang each row's own list of changed criteria on it.
     *
     * $pair says which two inspections that row compares and $key under
     * what name to find the answer again, because the two follow-up
     * lists differ in both: one row is a visit, the other a building.
     * One query covers whichever set it is handed - see
     * InspectionStats::answerChanges().
     */
    private function attachChanges(Collection $rows, callable $pair, callable $key): void
    {
        if ($rows->isEmpty()) {
            return;
        }

        $changes = $this->stats->answerChanges(
            $rows->mapWithKeys(fn ($r) => [$key($r) => $pair($r)])->all()
        );

        foreach ($rows as $row) {
            $c = $changes[$key($row)] ?? ['comparable' => false, 'missing' => 'both',
                                          'fixed' => [], 'lapsed' => [], 'outstanding' => []];

            /* Written out once, here, rather than once for the screen
               and again for each file: the cell, the PDF and the Word
               document all read these lines, so they cannot come to
               describe the same building differently.

               Two readings, because they answer two questions an
               officer asks separately - what the follow-up moved, and
               what is still to be done. */
            $row->changes = $c + [
                'lines' => $this->changeLines($c),
                'rest'  => $this->outstandingLines($c),
            ];
        }
    }

    /**
     * What is still to comply, as lines anybody can read.
     *
     * The other column says what moved; this says what is left, which
     * is the question an officer asks on the way back out - and the
     * one an owner is answering to. It is taken from the later visit
     * alone, so it is still answerable where there was nothing to
     * compare against: a premises whose first inspection scored
     * nothing still has a list of what was found wrong on the second.
     *
     * A criterion that lapsed appears here too. It is still failing,
     * and a list of outstanding work that left out the things that
     * went backwards would be the wrong list to hand anybody.
     *
     * @return list<array{kind: string, tone: ?string, text: string}>
     */
    private function outstandingLines(array $changes): array
    {
        $labels = $changes['outstanding'] ?? [];

        if (! $labels) {
            return [[
                'kind' => 'note', 'tone' => 'good',
                'text' => 'Nothing outstanding - every criterion scored at the last inspection complied',
            ]];
        }

        $lines = [[
            'kind' => 'caption', 'tone' => 'bad',
            'text' => 'Still to comply - ' . count($labels) . ' '
                    . (count($labels) === 1 ? 'criterion' : 'criteria'),
        ]];

        foreach (array_values($labels) as $i => $label) {
            $lines[] = [
                'kind' => 'item', 'tone' => 'bad',
                'text' => ($i + 1) . '. ' . Finding::pending($label),
            ];
        }

        return $lines;
    }

    /**
     * What changed, as lines anybody can read without being told how.
     *
     * An arrow against a checklist question does not say what happened
     * to it - the reader has to work out that up means the item now
     * passes, and a reader who has to work anything out will get it
     * wrong eventually. So each group is introduced by a line that
     * states it outright, and the criteria follow underneath: "Put
     * right - 3 now pass", then the three of them.
     *
     * Each line carries a tone rather than a colour, so the screen and
     * the exported files colour it from one table - see
     * TableExport::TONES.
     *
     * @return list<array{kind: string, tone: ?string, text: string}>
     */
    private function changeLines(array $changes): array
    {
        /* Nothing to compare, and which side is empty. Commonly an
           inspection where every item was marked not applicable: it is
           completed, carries a full set of answers, and scores 0%
           because nothing was measured - so a follow-up against it
           reads as a rise that never happened. */
        if (! ($changes['comparable'] ?? false)) {
            return [[
                'kind' => 'note',
                'tone' => 'warn',
                'text' => match ($changes['missing'] ?? 'both') {
                    'before' => 'Nothing to compare - the earlier visit scored nothing,'
                              . ' so the movement is measured against a visit that measured nothing',
                    'after'  => 'Nothing to compare - the later visit scored nothing',
                    default  => 'Nothing to compare - neither visit scored anything',
                },
            ]];
        }

        if (! $changes['fixed'] && ! $changes['lapsed']) {
            return [[
                'kind' => 'note',
                'tone' => null,
                'text' => 'No criterion changed - every item scored the same answer at both visits',
            ]];
        }

        $lines = [];

        /* What was put right is said as a statement of what is now
           there; what lapsed is said as the work it has become. Both
           read as findings rather than as the questions an inspector
           was asked on the day - see App\Support\Finding. */
        foreach ([
            ['fixed',  'good', 'Put right', 'now passes', 'now pass', 'met'],
            ['lapsed', 'bad',  'Lapsed',    'now fails',  'now fail', 'pending'],
        ] as [$set, $tone, $heading, $one, $many, $voice]) {
            $labels = $changes[$set];

            if (! $labels) {
                continue;
            }

            $lines[] = [
                'kind' => 'caption', 'tone' => $tone,
                'text' => $heading . ' - ' . count($labels) . ' '
                        . (count($labels) === 1 ? $one : $many),
            ];

            foreach (array_values($labels) as $i => $label) {
                $lines[] = [
                    'kind' => 'item', 'tone' => $tone,
                    'text' => ($i + 1) . '. ' . Finding::$voice($label),
                ];
            }
        }

        return $lines;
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
                'exportName' => 'Inspections',
                'liveTypes'  => $liveTypes,
            ]),

            'premises' => view('dashboard.partials.list-rows', [
                'rows'       => ($p = $this->stats->premisesInScope($filters))['rows'],
                'total'      => $p['total'],
                'noun'       => 'premises',
                'exportName' => 'Premises',
                'liveTypes'  => $liveTypes,
            ]),

            /* The desk reviews behind one of the Desk Review screen's
               two added tiles - every project read, or the ones that
               complied.

               Asked of OscRegister and not of the inspection scope,
               because those tiles count the register's own reviews:
               sealed, finished and carrying a finding. The scope here
               holds every desk_review inspection, drafts included, so a
               list drawn from it would open more rows than the tile
               above it counted - which is the one thing a figure on this
               page may never do. See OscRegister::reviewedQuery(), which
               is the very query each figure was counted with.

               Rendered through the same list every other panel uses, so
               the columns, the filters and the export are the page's and
               not this panel's own. An unknown outcome is read as "all"
               rather than refused: a stale link should open the register,
               not an error. */
            'desk-reviews' => (function () use ($filters, $liveTypes) {
                $outcome = request()->query('outcome');
                $outcome = in_array($outcome, ['compliant', 'incompliant'], true)
                               ? $outcome
                               : null;

                $list = $this->stats->listByIds(
                    $this->osc->reviewedIds($this->oscFilters($filters), $outcome)
                );

                return view('dashboard.partials.list-rows', [
                    'rows'       => $list['rows'],
                    'total'      => $list['total'],
                    'noun'       => 'desk review',
                    'exportName' => $outcome
                                        ? 'Desk reviews - ' . $outcome
                                        : 'Desk reviews',
                    'liveTypes'  => $liveTypes,
                ]);
            })(),

            /* The Summary itself: the cards, the filter row and every
               table under it.

               Fetched rather than drawn with the page, and re-fetched
               whenever its own filters change - which is what lets the
               panel carry filters at all. Narrowing five tables of
               eleven columns each cannot be done in the browser from
               the figures already rendered: a count is not a set, and
               there is nothing on the page to re-count. So the panel
               asks again, and because executiveScope() reads the query
               string the same way the page itself does, the filter row
               needs no plumbing of its own - it sends the same
               parameters the page's own filter sends. */
            'summary-panel' => view('dashboard.partials.summary-panel', [
                'cards'       => $this->summary->cards($filters, $liveTypes),
                'tables'      => $this->summary->tables($filters),
                'level'       => TypeSummary::level($filters)[1],
                'filters'     => $this->summaryFilters(),
                'liveTypes'   => $liveTypes,
                'districts'   => District::orderBy('name')->pluck('name')->all(),
                'places'      => $this->locationOptions(
                                     $filters['district'] ?? null,
                                     request()->query('sector')
                                 ),
                'cityWide'    => $user->isCityWide(),
                'scopeName'   => ($filters['district'] ?? null) ?: 'All districts',
                'periodLabel' => $this->executiveScope($user)[4],
            ]),

            /* One figure of one Summary table - the visits behind
               "Expired Permit" in Gasabo, say. Which table, column and
               row are asked for in the query string rather than in the
               path, because the panel is one shell the page re-points
               at whichever figure was clicked; see the Summary's own
               script.

               An unknown table or column is a 404 and not an empty
               list: a figure that opens nothing is a bug, and saying
               so is how it gets found. */
            'summary' => (function () use ($filters, $liveTypes) {
                $key    = request()->query('for', '');
                $column = request()->query('col', '');
                $place  = request()->query('place') ?: null;

                abort_unless(TypeSummary::columnLabel($key, $column) !== null, 404);

                $set = $this->summary->rows($filters, $key, $column, $place);

                return view('dashboard.partials.list-rows', [
                    'rows'       => $set['rows'],
                    'total'      => $set['total'],
                    'noun'       => 'inspection',
                    'exportName' => TypeSummary::tableLabel($key)
                                        . ' - ' . TypeSummary::columnLabel($key, $column)
                                        . ($place ? ' - ' . $place : ''),
                    'liveTypes'  => $liveTypes,
                ]);
            })(),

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
     * What the Summary's own filter row should show as chosen.
     *
     * Read straight off the query string rather than out of the
     * resolved scope, because the two are not the same thing: the
     * resolved scope has already expanded a grouped activity into its
     * member codes and substituted a bound officer's own district for
     * one they did not choose. The row has to show what was picked, or
     * a reader cannot tell what to clear.
     */
    private function summaryFilters(): array
    {
        $request = request();

        return [
            'type'     => $request->query('type'),
            'district' => $request->query('district'),
            'sector'   => $request->query('sector'),
            'cell'     => $request->query('cell'),
            'from'     => $request->query('from'),
            'to'       => $request->query('to'),
        ];
    }

    /**
     * One of the dashboard's panels, as a file.
     *
     * The rows come up from the panel rather than out of a fresh query,
     * and that is the point: a reader narrows a list by district and by
     * movement, then takes away what they are looking at. A server-side
     * re-query would not know what they had narrowed it to and would
     * hand them a different list under the same name.
     *
     * Which means the rows arrive from the browser, so they are treated
     * as what they are - text somebody posted. Nothing is looked up or
     * trusted: the strings are written into a sheet, a table and a
     * document, and the only thing enforced is that there are not too
     * many of them to hold in memory. Any figure here is the reader's
     * own copy of what the screen showed them; the record itself is
     * still only ever read from the database, by everything else.
     */
    public function exportPane(\Illuminate\Http\Request $request, string $format, TableExport $export)
    {
        $user = $request->user();
        $role = $user->roles->pluck('name')->first() ?? 'Inspector';

        /* The same roles the panels themselves are for - see
           executiveList(). A file is not a way round who may read the
           figures in it. */
        abort_unless(in_array($role, self::EXECUTIVE_ROLES, true), 403);
        abort_unless(isset(TableExport::FORMATS[$format]), 404);

        /* One table, or several under their own headings. A list panel
           posts the first shape and the Summary the second - it is five
           tables and no two of them share a set of columns, so they
           cannot be stacked into one. Both arrive as sections below, so
           there is one path through here rather than two. */
        $data = $request->validate([
            'title'  => ['required', 'string', 'max:160'],
            'note'   => ['nullable', 'string', 'max:300'],

            'cols'   => ['required_without:sections', 'array', 'min:1', 'max:40'],
            'cols.*' => ['nullable', 'string', 'max:120'],
            /* Capped rather than streamed: the whole table is held in
               memory to be written, and a reader who wants more than
               this wants the register, not a panel. The browser is
               told as much - see the panel script. */
            'rows'   => ['required_without:sections', 'array', 'max:5000'],
            'rows.*' => ['array', 'max:40'],

            'sections'           => ['required_without:cols', 'array', 'max:12'],
            'sections.*.heading' => ['nullable', 'string', 'max:160'],
            'sections.*.cols'    => ['required', 'array', 'min:1', 'max:40'],
            'sections.*.cols.*'  => ['nullable', 'string', 'max:120'],
            'sections.*.rows'    => ['present', 'array', 'max:5000'],
            'sections.*.rows.*'  => ['array', 'max:40'],
        ]);

        $posted = $data['sections'] ?? [[
            'heading' => null,
            'cols'    => $data['cols'],
            'rows'    => $data['rows'],
        ]];

        /* Every cell to the one shape the three writers understand -
           a list of lines, each with a tone or none - rather than
           three writers each guessing at what arrived. A cell comes
           up either as a plain string, or as {t, c} for one toned
           line, or as {p: [{t, c}, ...]} for several: the "what
           changed" column is a handful of criteria, each its own
           colour, and flattening it into one string on the way out
           would lose the distinction the column exists for. */
        $sections = array_map(fn (array $s) => [
            'heading' => $s['heading'] ?? null,
            'cols'    => array_map(fn ($c) => (string) $c, array_values($s['cols'])),
            'rows'    => array_map(
                fn ($row) => array_map($this->exportCell(...), array_values($row)),
                array_values($s['rows'] ?? [])
            ),
        ], array_values($posted));

        $spec     = TableExport::FORMATS[$format];
        $contents = $export->buildSections(
            $format,
            $data['title'],
            $data['note'] ?? '',
            $sections
        );

        $stem = \Illuminate\Support\Str::slug($data['title']) . '-' . now()->format('Y-m-d');

        return response($contents, 200, [
            'Content-Type'        => $spec['mime'],
            'Content-Disposition' => 'attachment; filename="' . $stem . '.' . $spec['extension'] . '"',
        ]);
    }

    /**
     * One posted cell, as the writers want it.
     *
     * Everything that arrives is somebody's text, so nothing here
     * trusts it: a tone that is not one the platform has is dropped
     * rather than passed through to be written into a document, and
     * anything that is not a string or a list of them becomes an
     * empty line.
     *
     * @return array{lines: list<array{text: string, tone: ?string, kind: string}>}
     */
    private function exportCell(mixed $cell): array
    {
        if (! is_array($cell)) {
            return ['lines' => [['text' => $this->exportText($cell),
                                 'tone' => null, 'kind' => 'item']]];
        }

        /* Several lines, each its own colour - the "what changed"
           column. Capped, because a cell is a cell: a building that
           put forty things right is a row, not a page. */
        $parts = is_array($cell['p'] ?? null)
            ? array_slice($cell['p'], 0, 40)
            : [$cell];

        $lines = [];

        foreach ($parts as $part) {
            $tone = is_array($part) ? ($part['c'] ?? null) : null;
            $kind = is_array($part) ? ($part['k'] ?? null) : null;

            $lines[] = [
                'text' => $this->exportText(is_array($part) ? ($part['t'] ?? '') : $part),
                'tone' => is_string($tone) && isset(TableExport::TONES[$tone]) ? $tone : null,
                /* What the line is, so a file can emphasise a heading
                   the way the screen does and leave the criteria under
                   it plain. Anything else is read as an ordinary
                   line. */
                'kind' => in_array($kind, ['caption', 'note', 'field'], true) ? $kind : 'item',
            ];
        }

        /* A blank line among real ones is a blank line in the file -
           the "Inspection 2" cell carries a second line only where
           there is something to say on it. One empty cell stays
           empty, which is a cell and not a blank line. */
        $lines = array_values(array_filter($lines, fn ($l) => $l['text'] !== '')) ?: $lines;

        return ['lines' => $lines ?: [['text' => '', 'tone' => null, 'kind' => 'item']]];
    }

    /** A posted value as text, and anything else as nothing. */
    private function exportText(mixed $value): string
    {
        return is_scalar($value) || $value === null ? (string) $value : '';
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

    /** @see \App\Services\FineQuery::inScope() - moved there so the
     *  Vue recovery dashboard can ask the register the same question. */
    private function finesInScope(array $filters)
    {
        return $this->fineQuery->inScope($filters);
    }

    /* ==============================================================
       Secretary — the registry, nothing else
       ============================================================== */
    /**
     * The Secretary's desk, read as figures.
     *
     * The stages are Document::REGISTRY_STAGES and nothing else - this
     * screen used to carry its own copy of them, in an older order where
     * the reference came before the printing, so a letter printed but
     * not yet referenced was counted twice here (as awaiting a reference
     * and again as awaiting its scan) and the dashboard's totals
     * disagreed with the registry's own. Counted in SQL rather than by
     * loading every approved letter in the city and filtering it.
     *
     * Every figure on the page opens the queue it counted, at the
     * registry stage it belongs to, so a number is something to act on
     * rather than only to read.
     */
    private function secretary(User $user)
    {
        /* One district's letters for a district secretary, the city's
           for the City of Kigali's own - the same single question
           SecretaryController::keepsWholeRegistry() asks of the same
           permission, so a figure here and the queue it opens cannot
           disagree about whose letters they are. */
        $registry = $user->can('inspection.view.all')
            ? fn () => Document::inTheRegistry()
            : fn () => Document::inTheRegistry()->where(fn ($w) => $w
                ->where('district_id', $user->district_id)
                ->orWhere(fn ($legacy) => $legacy
                    ->whereNull('district_id')
                    ->whereHas('inspection', fn ($i) => $i->where('district_id', $user->district_id))));

        $counts = collect(Document::REGISTRY_STAGES)
            ->map(fn ($label, $stage) => $registry()->atRegistryStage($stage)->count());

        /* The queue in hand, oldest first: what has been waiting longest
           is what is most overdue, which a list ordered newest-first
           hides at the bottom. Approval is the clock - it is the moment
           the letter became the Secretary's to handle. */
        $waiting = $registry()
            ->whereNotNull('approved_at')
            /* A letter the record calls issued is not waiting on
               anybody, whether or not it was this desk that sent it -
               the same rule Document::registryStage() reads by. Without
               it the queue was headed by letters served months ago. */
            ->where('status', '!=', Document::ISSUED)
            /* whereNull alone, with no '' arm beside it: dispatched_at is
               a TIMESTAMP column and the one thing it can never honestly
               hold is a blank string. Document::scopeAtRegistryStage()
               names this column in its own $temporal list for exactly
               that reason - under MySQL's STRICT_TRANS_TABLES, comparing
               a TIMESTAMP to '' is error 1525, "Incorrect TIMESTAMP
               value". This hand-written copy of that rule had kept the
               arm, and MySQL had been letting it pass by never reaching
               it: `dispatched_at IS NULL OR dispatched_at = ''` only
               evaluates the second half for a row where the first is
               false, and on the plan this query used there was no such
               row. Narrowing it to one district changed the plan, the
               comparison was reached, and the Secretary's dashboard
               stopped opening at all. */
            ->whereNull('dispatched_at')
            ->with('inspection.entity')
            ->orderBy('approved_at')
            ->limit(6)
            ->get();

        /* The day a letter actually went out, wherever that was
           recorded: dispatched_at where this desk sent it, issued_at
           where it went out by the reviewer's own hand. Counted and
           ordered through the one expression, or every letter issued
           outside the registry falls out of the month and year figures
           and off the "last issued" list - which is how those three
           came to read nought beside a register of hundreds.

           BETWEEN on a date range rather than YEAR(), which MySQL has
           and SQLite does not; the tests run on SQLite. */
        $wentOut = 'COALESCE(dispatched_at, issued_at)';

        return view('dashboard.secretary', [
            'role'        => $user->roles->pluck('name')->first() ?? 'Secretary',
            'stages'      => Document::REGISTRY_STAGES,
            'counts'      => $counts,
            'pending'     => $counts->except('issued')->sum(),
            'waiting'     => $waiting,
            'issuedMonth' => $registry()->atRegistryStage('issued')
                ->whereRaw("{$wentOut} BETWEEN ? AND ?",
                    [now()->startOfMonth(), now()->endOfMonth()])->count(),
            'issuedYear'  => $registry()->atRegistryStage('issued')
                ->whereRaw("{$wentOut} BETWEEN ? AND ?",
                    [now()->startOfYear(), now()->endOfYear()])->count(),
            'recent'      => $registry()->atRegistryStage('issued')
                ->with('inspection.entity')
                ->orderByRaw("{$wentOut} DESC")->limit(6)->get(),
            'nextRef'     => $this->lastSerial(),
        ]);
    }

    /* ==============================================================
       Recovery Officer — money, nothing else
       ============================================================== */
    private function recovery(User $user, string $role)
    {
        return view('dashboard.recovery',
            $this->recoveryDashboard->build($user, $role, request()));
    }

    /**
     * The same Blade recovery desk, reached at its own address rather
     * than through index() above - the Lord Mayor and the Vice Mayor
     * have no way there otherwise, since their own dashboard route
     * answers to executive() instead. Every role recovery() already
     * serves reaches this screen at '/'; this route exists only
     * because those two do not.
     *
     * Read-only in exactly the way the rest of their reach already is:
     * neither holds fine.payment.confirm, so canConfirmPayment is
     * false and the page swaps its one worklist panel for a chart
     * instead of hiding a button nobody could press. See
     * dashboard/recovery.blade.php and User::isCityMayor().
     */
    public function recoveryDesk()
    {
        $user = auth()->user();

        abort_unless($user->isCityMayor() && $user->can('fine.view'), 403);

        $role = $user->roles->pluck('name')->first() ?? 'Lord Mayor';

        return view('dashboard.recovery',
            $this->recoveryDashboard->build($user, $role, request()));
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
        /* One definition, read by three screens. This counted
           documents, so a report and the letter it is sealed with
           counted twice - two rows in a table, one piece of work - and
           the topbar counted only signatures, so everything at a review
           stage was missing from it. The three disagreed on the same
           desk. See App\Services\Workload. */
        return app(\App\Services\Workload::class)->summaryFor($user);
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

    /** @see \App\Services\FineQuery::earliestYear() */
    private function earliestYear(): int
    {
        return $this->fineQuery->earliestYear();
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