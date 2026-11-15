<?php

namespace App\Services;

use App\Models\Fine;
use App\Models\FinePayment;
use App\Models\User;
use App\Support\FiscalPeriod;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

/**
 * The Recovery Officer's desk - money, nothing else.
 *
 * Moved out of DashboardController unchanged. It had grown to four
 * hundred lines of figure-building sitting in a method whose only
 * other job was to pick a Blade view, and a second front end (Vue,
 * through Inertia) now needs exactly those figures. A controller that
 * returns a view cannot be called by another controller; a service
 * that returns an array can be called by both.
 */
class RecoveryDashboard
{
    public function __construct(private FineQuery $fines) {}

    /**
     * Everything the recovery desk's screen is made of, as plain data.
     *
     * Two screens read it: the Blade dashboard that has always been
     * here, and the Vue/Inertia one beside it. Handing both the same
     * array is the whole point - a figure can be re-laid-out, but it
     * cannot be re-derived differently by accident, and the pilot
     * cannot quietly disagree with the page it is meant to replace.
     */
    public function build(User $user, string $role, Request $request): array
    {
        if (! Schema::hasTable('fines')) {
            return ['role' => $role, 'empty' => true];
        }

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
        $base = $this->fines->inScope($filters)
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

        /* ---- How old the arrears are ----

           The one question a collections desk is actually run on, and
           the one the status column cannot answer: a fine three days
           past its date and one three years past it are both simply
           "overdue". Money is bucketed by how long it has been owed,
           because that is what decides whether the next step is a
           phone call or a bailiff - and because the shape of this
           chart, more than any total, says whether the desk is
           keeping up.

           Every band is drawn even at nought: "nothing over ninety
           days" is the reading this exists to give, and a band that is
           simply absent cannot give it. */
        $ageingBands = [
            ['label' => 'Not yet due', 'min' => null, 'max' => 0,    'tone' => 'calm'],
            ['label' => '1-30 days',   'min' => 1,    'max' => 30,   'tone' => 'warn'],
            ['label' => '31-60 days',  'min' => 31,   'max' => 60,   'tone' => 'hot'],
            ['label' => '61-90 days',  'min' => 61,   'max' => 90,   'tone' => 'bad'],
            ['label' => 'Over 90 days','min' => 91,   'max' => null, 'tone' => 'worst'],
        ];

        /* Outstanding only - a fine paid in full is not an arrear, and
           counting it here would make a desk that has collected
           everything look like one buried in old debt. */
        $owing = $base->filter(fn ($f) => $f->isPayable() && $f->outstanding() > 0);

        $aged = $owing->map(fn (Fine $f) => [
            /* No due date on record is treated as not yet due: the
               platform cannot say a debt is late without knowing when
               it was owed, and guessing would invent arrears. */
            'days'        => $f->due_date && $f->due_date->isPast()
                                ? (int) $f->due_date->startOfDay()->diffInDays(now()->startOfDay())
                                : 0,
            'outstanding' => $f->outstanding(),
        ]);

        $ageing = collect($ageingBands)->map(function (array $band) use ($aged) {
            $rows = $aged->filter(function ($r) use ($band) {
                if ($band['min'] === null) return $r['days'] <= $band['max'];
                if ($band['max'] === null) return $r['days'] >= $band['min'];

                return $r['days'] >= $band['min'] && $r['days'] <= $band['max'];
            });

            return [
                'label'  => $band['label'],
                'tone'   => $band['tone'],
                'amount' => (float) $rows->sum('outstanding'),
                'count'  => $rows->count(),
            ];
        })->values();

        /* ---- The register by state, as counts rather than money ----

           The totals above are all francs, and francs hide how the
           work is distributed: two fines of six million and one of
           fifty thousand are a different enforcement picture from
           thirty of two hundred thousand. This is that picture. */
        $statusMix = collect([
            ['key' => Fine::PAID,      'label' => 'Settled in full'],
            ['key' => Fine::PART_PAID, 'label' => 'Part paid'],
            ['key' => Fine::CONFIRMED, 'label' => 'Nothing received'],
        ])->map(fn (array $row) => [
            'label'  => $row['label'],
            'key'    => $row['key'],
            'count'  => $base->where('status', $row['key'])->count(),
            'amount' => (float) $base->where('status', $row['key'])->sum('amount'),
        ])->values();

        /* ---- Who owes the most ----

           A dashboard of aggregates tells an officer how the district
           is doing; it does not tell them who to ring on Monday. This
           does. Ranked by what is still outstanding rather than by the
           fine's face value - a six-million fine already paid down to
           fifty thousand is not this week's problem.

           Capped at twelve: a list long enough to plan a week from,
           short enough that it is still a list and not a second
           register. */
        $topDebtors = $owing
            ->sortByDesc(fn (Fine $f) => $f->outstanding())
            ->take(12)
            ->map(fn (Fine $f) => [
                'id'          => $f->id,
                'reference'   => $f->case_reference ?: $f->reference ?: '—',
                'premises'    => $f->entity->name ?? 'Unnamed premises',
                'owner'       => $f->entity->owner ?: null,
                'district'    => $f->entity->district ?? '—',
                'sector'      => $f->entity->sector ?? null,
                'amount'      => (float) $f->amount,
                'paid'        => (float) $f->amount_paid,
                'outstanding' => $f->outstanding(),
                'recovered'   => (float) $f->amount > 0
                                    ? round(100 * (float) $f->amount_paid / (float) $f->amount)
                                    : 0,
                'dueOn'       => $f->due_date?->toDateString(),
                /* Negative days are days still in hand, positive are
                   days late - one signed number the table can sort on
                   and the interface can colour from. */
                'daysLate'    => $f->due_date
                                    ? (int) now()->startOfDay()->diffInDays($f->due_date->startOfDay(), false) * -1
                                    : null,
                'url'         => route('fine.show', $f),
            ])->values();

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

        $trendBase = $this->fines->inScope($trendFilters)
            ->whereIn('status', [Fine::CONFIRMED, Fine::PART_PAID, Fine::PAID]);

        if ($status) {
            $trendBase = $trendBase->where('status', $status);
        }

        /* The time axis is the day the letter carrying the fine was
           issued - the day the premises was told what it owes, and so
           the day the debt was registered. Not when it happened to be
           paid, so "collected" and "unpaid" read as the two outcomes
           of the SAME cohort rather than two unrelated series pulled
           from different date fields; and not when the fine was
           confirmed here, which is a platform event rather than
           anything the owner ever saw. Fine::registeredOn() resolves
           the two registers' versions of that one date - a paper row's
           own issued_on, a platform letter's issued_at - and falls
           back to confirmed_at only where no letter has gone out at
           all.

           The two relations that date resolves through are loaded in
           one pass each here, or the register would be re-queried
           twice per fine. Pure PHP bucketing throughout - DATE_FORMAT()
           is MySQL-only and breaks the SQLite-backed test suite, see
           InspectionStats::monthlyTrend(). */
        $trendBase->loadMissing(['document', 'inspection.documents']);

        /* Dated once, then grouped three ways. registeredOn() walks
           two relations, and calling it again per grouping would walk
           them again for every fine in the register. */
        $dated = $trendBase
            ->map(fn (Fine $f) => [
                'at'        => $f->registeredOn(),
                'collected' => (float) $f->amount_paid,
                'unpaid'    => $f->outstanding(),
            ])
            ->filter(fn ($r) => $r['at'] !== null)
            ->values();

        $sum = fn ($g) => [
            'collected' => (float) $g->sum('collected'),
            'unpaid'    => (float) $g->sum('unpaid'),
        ];

        /* Keyed by the raw "Y-m" first, so the same figures can be read
           back two ways - the flat multi-year list, and one year's
           twelve months, zero-filled, for the year picker - without
           summing anything twice. */
        $monthlyRaw = $dated->groupBy(fn ($r) => $r['at']->format('Y-m'))->map($sum);

        $monthly = $monthlyRaw
            ->map(fn ($row, $key) => array_merge(
                ['label' => Carbon::createFromFormat('Y-m', $key)->format('M Y')], $row
            ))
            ->sortKeys()->values();

        $yearlyTotals = $dated->groupBy(fn ($r) => $r['at']->format('Y'))->map($sum);

        /* 2022 is as far back as this register's own records are
           expected to reach - the picker offers every year since,
           newest first, whether or not any letter happens to have been
           issued in it. The yearly chart itself reads the same range
           in the other direction, oldest first, and zero-filled the
           same way the monthly one is - a year with no letters issued
           is a bar reading zero, not a year silently missing from the
           trend. */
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

        /* ---- Money recorded but not yet made to count ----
           An Assistant Recovery Officer's entries wait on somebody with
           fine.payment.confirm before they settle anything, and until
           they are confirmed the figures above read the fine as unpaid.
           Whoever holds that confirming right is shown how much is
           sitting in that gap and whose desk it came from - a Recovery
           Officer for the whole city, a District Revenue Officer for
           their own district, which is the same reach they may actually
           confirm across. See FinePayment::scopeAwaitingConfirmationBy().

           Narrowed by where, not by when: district/sector/cell apply so
           the chart agrees with the filter bar above it, but the period
           and status filters deliberately do not. This is a worklist of
           what is still waiting, and a payment entered last quarter is
           not less unconfirmed for it - holding it to "This month"
           would hide exactly the oldest items it exists to surface. */
        $canConfirmPayment = $user->can('fine.payment.confirm');

        $awaiting = $canConfirmPayment
            ? FinePayment::awaitingConfirmationBy($user)
                ->with(['fine.entity', 'recorder'])
                ->when($filters['district'] ?? null, fn ($q, $v) => $q->whereHas(
                    'fine.entity', fn ($e) => $e->where('district', $v)))
                ->when($filters['sector'] ?? null, fn ($q, $v) => $q->whereHas(
                    'fine.entity', fn ($e) => $e->where('sector', $v)))
                ->when($filters['cell'] ?? null, fn ($q, $v) => $q->whereHas(
                    'fine.entity', fn ($e) => $e->where('cell', $v)))
                ->get()
            : collect();

        /* Where it was collected. The first reading a city-wide
           Recovery Officer wants - which districts are sitting on
           unconfirmed money - so every district of the city is drawn
           whether or not it has any, the same zero-filling $bySector
           above already does for a district's sectors. A district with
           nothing waiting is the reading this chart exists to give,
           and it cannot be given by a district left out of it.

           Not offered to a district-bound officer at all: it could
           only ever draw the one district they are already looking
           at. See the view's own segmented toggle. */
        $awaitingDistrictTotals = $awaiting
            ->groupBy(fn ($p) => $p->fine->entity->district ?? '—')
            ->map(fn ($g) => [
                'amount' => (float) $g->sum('amount'),
                'count'  => $g->count(),
            ]);

        $awaitingByDistrict = $user->isCityWide()
            ? collect(array_keys(config('kigali')))
                ->map(fn ($name) => array_merge(
                    ['label' => $name, 'amount' => 0.0, 'count' => 0],
                    $awaitingDistrictTotals->get($name, [])
                ))
                /* A payment whose premises has no district on record
                   still has to be somewhere, or the bars stop adding
                   up to the headline figure above them. */
                ->concat($awaitingDistrictTotals->has('—')
                    ? [array_merge(['label' => 'Not recorded'], $awaitingDistrictTotals->get('—'))]
                    : [])
                ->sortByDesc('amount')->values()
            : collect();

        /* Who recorded it. Ranked by amount, highest first, so the bar
           chart reads as a ranking rather than an alphabetical list. */
        $awaitingByOfficer = $awaiting
            ->groupBy(fn ($p) => $p->recorder?->name ?: 'Unknown officer')
            ->map(fn ($g, $name) => [
                'label'  => $name,
                'amount' => (float) $g->sum('amount'),
                'count'  => $g->count(),
            ])
            ->sortByDesc('amount')->values();

        /* How long it has been waiting, from when it was entered rather
           than from the date on the deposit slip - the slip can be
           weeks older than the entry, and what this measures is the
           delay this desk is responsible for. Every band is drawn even
           at nought: "nothing over a fortnight old" is the reading the
           chart exists to give, and it cannot be given by a band that
           is simply absent. */
        $awaitingBands = [
            'Under 3 days'   => fn ($d) => $d < 3,
            '3-7 days'       => fn ($d) => $d >= 3 && $d < 8,
            '8-14 days'      => fn ($d) => $d >= 8 && $d < 15,
            'Over 14 days'   => fn ($d) => $d >= 15,
        ];

        $awaitingAge = $awaiting->map(fn ($p) => [
            'days'   => (int) $p->created_at->startOfDay()->diffInDays(now()->startOfDay()),
            'amount' => (float) $p->amount,
        ]);

        $awaitingByAge = collect($awaitingBands)->map(function ($test, $label) use ($awaitingAge) {
            $rows = $awaitingAge->filter(fn ($r) => $test($r['days']));

            return [
                'label'  => $label,
                'amount' => (float) $rows->sum('amount'),
                'count'  => $rows->count(),
            ];
        })->values();

        /* The oldest entry still waiting, in days - the one figure that
           says whether this is a queue being worked or one being left. */
        $awaitingOldest = (int) ($awaitingAge->max('days') ?? 0);

        $locationLink = fn (array $extra) => route('fine.index', array_filter(
            array_merge($location, $status ? ['status' => $status] : [], $extra)
        ));

        return [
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
            'periodOptions' => FiscalPeriod::options($this->fines->earliestYear()),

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

                /* How many premises carry a fine, rather than how many
                   fines there are. Two fines of six million against
                   one building is a different enforcement picture from
                   two buildings owing three million each, and the
                   count of fines cannot tell them apart. */
                'entities'     => $base->pluck('entity_id')->filter()->unique()->count(),
            ],

            /* The three readings the totals above cannot give: how
               old the arrears are, how the work is distributed by
               state, and who to ring on Monday. */
            'ageing'     => $ageing,
            'statusMix'  => $statusMix,
            'topDebtors' => $topDebtors,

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

            /* Only an officer who may confirm sees any of this - the
               chart, its figures, and the link to the register panel
               where the confirming is actually done. */
            'canConfirmPayment'  => $canConfirmPayment,
            'awaitingTotal'      => (float) $awaiting->sum('amount'),
            'awaitingCount'      => $awaiting->count(),
            'awaitingFines'      => $awaiting->pluck('fine_id')->unique()->count(),
            'awaitingOldest'     => $awaitingOldest,
            'awaitingByDistrict' => $awaitingByDistrict,
            /* Clicking a district bar narrows this dashboard to it,
               through the same district filter the bar at the top of
               the page sets - the period/sector/cell already chosen
               ride along unchanged.

               Built from the request's own path rather than from
               route('dashboard'), because two screens read this: a
               named route would send anyone drilling down on the Vue
               dashboard out to the Blade one, which is a strange thing
               for a bar chart to do. Each screen stays where it is.

               "Not recorded" names premises with no district at all;
               there is no filter for that, so it is left unclickable
               rather than linking to a search for a district of that
               name. */
            'awaitingDistrictUrls' => $awaitingByDistrict->map(function ($r) use ($request) {
                if ($r['label'] === 'Not recorded') {
                    return null;
                }

                $query = array_filter(array_merge($request->query(), ['district' => $r['label']]));

                return $request->url() . ($query ? '?' . http_build_query($query) : '');
            })->values(),
            'awaitingByOfficer'  => $awaitingByOfficer,
            'awaitingByAge'      => $awaitingByAge,
            'awaitingUrl'        => $cardLink([]) . '#awaiting-confirmation',
        ];
    }
}
