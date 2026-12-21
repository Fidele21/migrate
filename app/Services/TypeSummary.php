<?php

namespace App\Services;

use App\Models\Inspection;
use App\Support\ComplianceBand;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Summary — each inspection type read through its own named
 * findings, broken down by place.
 *
 * The dashboard's other panels read every activity through the measures
 * all of them share: visits made, mean compliance, how many sit below
 * half. That is as far as a shared measure can go, and it is not what
 * the unit asks of a visit. There the questions are named ones — how
 * many sites are building on an expired permit, how many buildings have
 * no lightning arrester, how many stations sit on too small a plot —
 * and each is a count somebody has to be able to open and work from.
 *
 * So each type gets its own columns, declared in TABLES below, and
 * nothing else in this class knows what any of them are. Adding a type,
 * or a column to one, is an entry there and nowhere else.
 *
 * The shape is the unit's own summary sheet: one table per inspection
 * type, a row per place, a column per finding.
 *
 * Where a figure comes from
 * -------------------------
 * A column declares one of three sources, and may declare more than
 * one — a premises flagged by either is counted once.
 *
 *  'verdict'  The inspection's own standing. 'comply' is
 *             Inspection::isCompliant() exactly — the team's recorded
 *             decision where they made one, the score where they did
 *             not — so this panel and the inspection record can never
 *             disagree about a single visit.
 *
 *  'faults'   Named contraventions from the administrative sanctions
 *             schedule in the Urban Planning Code, recorded against the
 *             inspection by code (see FaultScheduleSeeder). A fault is
 *             not a checklist answer: "Construction permit valid and
 *             not expired" scored 0 of 6 is a mark, while fault 10 is
 *             the City stating that works continued after the permit
 *             expired.
 *
 *  'items'    Checklist questions the premises failed, by item code.
 *             Most of the building and petrol columns can only come
 *             from here — there is no fault in the schedule for a
 *             missing lightning arrester, and the checklist asks about
 *             one directly.
 *
 *  'present'  Checklist questions that were answered at all rather than
 *             marked not applicable. This counts a property of the
 *             premises, not a failing — whether it has a lift.
 *
 *  'osc'      What the One Stop Center did with the file afterwards,
 *             asked of OscRegister under the same scope — 'reviewed',
 *             'revoked' or 'modified'. The only source here that is
 *             not a fact the Unit recorded on the inspection: a permit
 *             is cancelled or amended at the Center's counter, days
 *             after the review was sealed, and nothing on the
 *             inspection row says so. Asked of the register rather
 *             than recounted, so this panel and the Center's own
 *             review list cannot come to disagree — the same reason
 *             the executive screen's desk tiles read it. Only the
 *             desk review table declares it, so for every other type
 *             the register is never asked.
 *
 * Only the verdict columns partition a table. The named findings
 * overlap on purpose and are not meant to add up: a site on an expired
 * permit with no insurance is counted under both, and under Not Comply
 * as well.
 */
class TypeSummary
{
    public function __construct(
        private InspectionStats $stats,
        /* Read by the desk review table alone, and only for the three
           columns the Center answers — see the 'osc' source above. */
        private OscRegister $osc,
    ) {}

    /**
     * The tables the Summary draws, in the order it draws them.
     *
     * Taken from the unit's own Summary sheet. Two of them are the one
     * construction type read at its two stages — substructure work is
     * finished and buried before superstructure begins, so the two are
     * never assessed on one visit and never belong in one table.
     *
     * Fault codes are the schedule's own, as FaultScheduleSeeder
     * publishes them. Item codes are the checklist's own, as each type's
     * seeder publishes them. Both are matched on the code and not on the
     * wording, so the unit may reword a fault or a question without
     * silently emptying a column here.
     */
    public const TABLES = [

        'construction_super' => [
            'label' => 'Ongoing construction (Superstructure)',
            'type'  => 'construction',
            'stage' => 'superstructure',
            'columns' => [
                'total'      => ['label' => 'Total Inspection', 'tone' => 'total', 'verdict' => 'all'],
                'comply'     => ['label' => 'Comply',     'tone' => 'good', 'verdict' => 'comply'],
                'not_comply' => ['label' => 'Non Comply', 'tone' => 'bad',  'verdict' => 'not_comply'],

                'expired_permit' => [
                    'label'  => 'Expired Permit',
                    'faults' => ['10'],
                    'note'   => 'Works continued after the building permit expired.',
                ],
                'without_permit' => [
                    /* 1 and 2 are a new development started without one,
                       complying and not complying; 3 is rehabilitation
                       started without one. A site flagged with two of
                       them is still one site. */
                    'label'  => 'Without permit',
                    'faults' => ['1', '2', '3'],
                    'note'   => 'Development started without a building permit.',
                ],
                'without_foundation' => [
                    'label'  => 'Without foundation Inspection',
                    'faults' => ['4'],
                    'note'   => 'Built on without requesting the mandatory foundation inspection.',
                ],
                'deviation' => [
                    'label'  => 'Deviation',
                    'faults' => ['13'],
                    'items'  => ['1.4'],
                    'note'   => 'The works do not follow the approved building plans.',
                ],
                'no_insurance' => [
                    /* 16 is the site uninsured while building, 17 the
                       premises uninsured once in use. Both are "no
                       insurance" to the reader of this row. */
                    'label'  => 'No Insurance',
                    'faults' => ['16', '17'],
                    'items'  => ['8.4'],
                    'note'   => 'No insurance in force for the works or for the premises in use.',
                ],

                /* The Summary sheet leaves this column's heading blank.
                   Named from the unit's own first sketch of this table,
                   where "without occupation permits" stood in exactly
                   this position, between insurance and contractor. */
                'without_occupation' => [
                    'label'  => 'Without occupation permit',
                    'faults' => ['5'],
                    'note'   => 'The building is occupied without an occupation permit.',
                ],

                'without_contractor' => [
                    /* 8 is no certified architect or engineer, 9 no
                       contractor and supervisor - the same gap in who
                       is answerable for the works. */
                    'label'  => 'Without contractor or supervisor',
                    'faults' => ['8', '9'],
                    'items'  => ['8.2', '8.3'],
                    'note'   => 'No registered contractor, supervisor or certified professional on the works.',
                ],
                'removal' => [
                    'label'   => 'Removal (full or partially)',
                    'tone'    => 'bad',
                    'verdict' => 'removal',
                    'note'    => 'The team decided the structure or works must be removed.',
                ],
            ],
        ],

        'building' => [
            'label' => 'Occupied Building',
            'type'  => 'building',
            'stage' => null,
            'columns' => [
                'total'      => ['label' => 'Total Inspection', 'tone' => 'total', 'verdict' => 'all'],
                'comply'     => ['label' => 'Comply',     'tone' => 'good', 'verdict' => 'comply'],
                'not_comply' => ['label' => 'Non Comply', 'tone' => 'bad',  'verdict' => 'not_comply'],

                'without_occupation' => [
                    'label'  => 'Without occupation permit',
                    'faults' => ['5'],
                    'items'  => ['1.2'],
                    'note'   => 'No valid occupation permit held.',
                ],
                'no_electrical_cert' => [
                    'label' => 'No Electrical Certificate',
                    'items' => ['3.1'],
                    'note'  => 'No certificate that the electrical installation meets the applicable norms.',
                ],
                'no_lightning' => [
                    'label' => 'No Lightning Arrester',
                    'items' => ['3.2'],
                    'note'  => 'No lightning protection installed, or none tested in the last six months.',
                ],
                'fire_safety' => [
                    /* Both sources: fault 14 is the City's formal
                       finding, the section 2 questions are what the
                       inspector saw. A building caught by either is
                       counted, once. */
                    'label'  => 'Incompliance with fire safety',
                    'faults' => ['14'],
                    'items'  => ['2.1', '2.2', '2.3', '2.4', '2.5', '2.6', '2.7', '2.8', '2.9',
                                 '2.10', '2.11', '2.12', '2.13', '2.14', '2.15', '2.16', '2.20', '2.21'],
                    'note'   => 'Fire-safety equipment, signage or access not in compliance.',
                ],
                'security' => [
                    'label'  => 'Incompliance with security',
                    'faults' => ['15'],
                    'items'  => ['2.18', '2.19', '2.22'],
                    'note'   => 'CCTV, screening or trained security staff not in compliance.',
                ],
                'no_insurance' => [
                    'label'  => 'No Insurance',
                    'faults' => ['17', '16'],
                    'items'  => ['1.3'],
                    'note'   => 'No valid building insurance in place.',
                ],
                'with_elevator' => [
                    /* Not a failing - a property of the building. The
                       lift questions are answered where there is a lift
                       and marked not applicable where there is not, so
                       "answered at all" is the question "does this
                       building have one". */
                    'label'   => 'With Elevator',
                    'tone'    => 'flat',
                    'present' => ['3.5', '3.6', '3.7', '3.8', '3.9'],
                    'note'    => 'The building has a lift - the lift questions were answered rather than '
                               . 'marked not applicable.',
                ],
                'pwd' => [
                    'label' => 'Incompliance PWDs facilities',
                    'items' => ['2.17'],
                    'note'  => 'PWD facilities, signs or accessible pathways not adequately provided.',
                ],
            ],
        ],

        'petrol' => [
            'label' => 'Petrol Station',
            'type'  => 'petrol',
            'stage' => null,
            'columns' => [
                'total'      => ['label' => 'Total Inspection', 'tone' => 'total', 'verdict' => 'all'],
                'comply'     => ['label' => 'Comply',     'tone' => 'good', 'verdict' => 'comply'],
                'not_comply' => ['label' => 'Non Comply', 'tone' => 'bad',  'verdict' => 'not_comply'],

                'without_occupation' => [
                    'label'  => 'Without occupation permit',
                    'faults' => ['5'],
                    'items'  => ['occupation_permit_p'],
                    'note'   => 'No occupation permit held.',
                ],
                'no_electrical_cert' => [
                    'label' => 'No Electrical Certificate',
                    'items' => ['certified_electrician'],
                    'note'  => 'Electrical installation not carried out by a certified practitioner.',
                ],
                'no_lightning' => [
                    'label' => 'No Lightning Arrester',
                    'items' => ['lightning_protection'],
                    'note'  => 'No lightning protection system installed.',
                ],
                'fire_safety' => [
                    'label'  => 'Incompliance with fire safety',
                    'faults' => ['14'],
                    'items'  => ['fire_hydrant_45', 'extinguishers_set', 'hose_reel_functional',
                                 'dry_sand_shovels', 'smoke_detectors_p', 'fire_alarm_p',
                                 'evacuation_plan_p', 'assembly_point', 'emergency_hotline',
                                 'water_reserve_30', 'water_pump_8bar', 'first_aid_kit_p'],
                    'note'   => 'Firefighting equipment, water reserve or evacuation provision not in compliance.',
                ],
                'security' => [
                    'label'  => 'Incompliance with security',
                    'faults' => ['15'],
                    'items'  => ['cctv_camera_p', 'trained_security_staff'],
                    'note'   => 'CCTV or trained security staff not in compliance.',
                ],
                'no_insurance' => [
                    'label'  => 'No Insurance',
                    'faults' => ['17', '16'],
                    'items'  => ['valid_insurance'],
                    'note'   => 'No valid insurance held.',
                ],
                'plot_size' => [
                    'label' => 'Incompliance with plot size',
                    'items' => ['plot_size_compliant'],
                    'note'  => 'Plot below the minimum area the regulations set for the facility.',
                ],
                'pwd' => [
                    /* The petrol checklist asks about PWD provision
                       inside its sanitary facilities question - a
                       designated toilet for persons with disabilities -
                       and nowhere else. */
                    'label' => 'Incompliance PWDs facilities',
                    'items' => ['sanitary_facilities'],
                    'note'  => 'Sanitary facilities, including the designated PWD toilet, not provided as required.',
                ],
            ],
        ],

        'desk_review' => [
            'label' => 'Desk Review',
            'type'  => 'desk_review',
            'stage' => null,
            'columns' => [
                'total'      => ['label' => 'Total Inspection', 'tone' => 'total', 'verdict' => 'all'],
                'comply'     => ['label' => 'Comply',     'tone' => 'good', 'verdict' => 'comply'],
                'not_comply' => ['label' => 'Non Comply', 'tone' => 'bad',  'verdict' => 'not_comply'],

                /* The three columns the One Stop Center answers rather
                   than the Unit: a desk review is read at the Unit's
                   desk and then acted on at the Center's counter, and
                   what became of the file afterwards is not a finding
                   recorded on the inspection at all. See the 'osc'
                   source at the head of this file, and OscRegister.

                   Labelled in the register's own words - the same ones
                   OscRegister::STANDINGS prints on the Center's review
                   list - so a figure read here and the tab it belongs
                   to on that list are plainly the same set. */
                'reviewed' => [
                    'label' => 'Reviewed',
                    'tone'  => 'flat',
                    'osc'   => 'reviewed',
                    'note'  => 'Read, sealed, and carrying a finding - the reviews the '
                             . 'One Stop Center may act on. Never more than the total beside '
                             . 'it, which counts drafts as well.',
                ],
                'revoked' => [
                    'label' => 'Revoked Permit',
                    'tone'  => 'bad',
                    'osc'   => 'revoked',
                    'note'  => 'Found wanting, and the One Stop Center cancelled the permit.',
                ],
                'modified' => [
                    'label' => 'Modification',
                    'tone'  => 'warn',
                    'osc'   => 'modified',
                    'note'  => 'Found wanting, and the One Stop Center required the permit '
                             . 'be amended.',
                ],
            ],
        ],

        'construction_sub' => [
            'label' => 'Foundation Inspection (Substructure)',
            'type'  => 'construction',
            'stage' => 'substructure',
            'columns' => [
                'total'   => ['label' => 'Total Inspection', 'tone' => 'total', 'verdict' => 'all'],
                'comply'  => ['label' => 'Comply',  'tone' => 'good', 'verdict' => 'comply'],

                /* The one table the unit reads three ways rather than
                   two. Nothing in the platform records "partially", so
                   it is taken from the score against the thresholds the
                   rest of the platform already enforces - see
                   ComplianceBand. Which makes this table's Non Comply
                   narrower than the others': there it is everything
                   short of compliant, here it is only what fell below
                   half. The three still add to the total. */
                'partial' => [
                    'label'   => 'Partially Comply',
                    'tone'    => 'warn',
                    'verdict' => 'partial',
                    'note'    => 'Scored between 50% and 98% - corrective action required, '
                               . 'but not work that falls below half.',
                ],
                'not_comply' => [
                    'label'   => 'Non Comply',
                    'tone'    => 'bad',
                    'verdict' => 'partial_not_comply',
                    'note'    => 'Scored below half, or decided for removal, suspension or closure.',
                ],
            ],
        ],
    ];

    /**
     * The place each table is broken down by, which follows how far the
     * page has already been narrowed.
     *
     * City-wide the rows are districts; inside one district they are its
     * sectors; inside one sector, its cells. A reader who has narrowed
     * to Gasabo is not asking to be shown Gasabo on one line - they are
     * asking what is happening inside it.
     */
    public static function level(array $filters): array
    {
        return match (true) {
            ! empty($filters['cell'])     => ['cell',     'Cell'],
            ! empty($filters['sector'])   => ['cell',     'Cell'],
            ! empty($filters['district']) => ['sector',   'Sector'],
            default                       => ['district', 'District'],
        };
    }

    /** Whether a table is declared under this key. */
    public static function has(?string $key): bool
    {
        return $key !== null && isset(self::TABLES[$key]);
    }

    /**
     * The tables to draw under the scope being read.
     *
     * Narrowed to an activity, only the tables of that activity are
     * drawn - both construction stages where construction is the one
     * chosen. A grouped token (Hygiene Inspection standing for its six
     * chapters) reaches here as the list of codes it expands to, and
     * is treated as the several types it is.
     */
    public static function inScope(string|array|null $type): array
    {
        if ($type === null || $type === '') {
            return array_keys(self::TABLES);
        }

        $types = (array) $type;

        return array_keys(array_filter(
            self::TABLES,
            fn (array $t) => in_array($t['type'], $types, true)
        ));
    }

    /** A column's full title, for the panel it opens and the file it exports. */
    public static function columnLabel(string $key, string $column): ?string
    {
        return self::TABLES[$key]['columns'][$column]['label'] ?? null;
    }

    /** A table's own title. */
    public static function tableLabel(string $key): ?string
    {
        return self::TABLES[$key]['label'] ?? null;
    }

    /**
     * One table: a row per place, a figure per column, every figure
     * carrying the rows behind it.
     *
     * Returns null for a key with nothing declared, so a caller may ask
     * about any of them without checking first.
     */
    public function table(array $filters, string $key): ?array
    {
        if (! self::has($key)) {
            return null;
        }

        $spec            = self::TABLES[$key];
        [$level, $title] = self::level($filters);

        $marked = $this->mark($filters, $key);

        /* Every place the scope actually holds, in alphabetical order,
           with "All" above them as the line the reader reads first.
           A place with no inspection in scope is not drawn: a table of
           thirty empty sector rows hides the three that matter. */
        $places = $marked->pluck($level)
            ->map(fn ($p) => $p ?: 'Not recorded')
            ->unique()->sort()->values();

        $rows = collect([null])->concat($places)
            ->map(fn ($place) => $this->row($spec, $marked, $level, $place))
            ->all();

        return [
            'key'        => $key,
            'label'      => $spec['label'],
            'level'      => $level,
            'levelLabel' => $title,
            'total'      => $marked->count(),
            'columns'    => collect($spec['columns'])
                ->map(fn (array $col, string $name) => $col + [
                    'name' => $name,
                    'tone' => $col['tone'] ?? 'plain',
                ])
                ->values()->all(),
            'rows'       => $rows,
        ];
    }

    /** Every table the scope holds, drawn in declaration order. */
    public function tables(array $filters, ?array $keys = null): array
    {
        return collect($keys ?? self::inScope($filters['type'] ?? null))
            ->map(fn ($key) => $this->table($filters, $key))
            ->filter()
            ->values()
            ->all();
    }

    /**
     * A plain count per activity, for the cards above the tables.
     *
     * Every live activity is offered, including those with no table of
     * their own and those with nothing in scope: a card reading zero is
     * the answer to "how much hygiene work was done this quarter", and
     * leaving it out makes the reader wonder whether it was asked.
     */
    public function cards(array $filters, array $liveTypes): array
    {
        $counts = $this->stats->countsByType($filters);

        return collect($liveTypes)
            ->map(fn ($name, $code) => [
                'code'  => $code,
                'name'  => $name,
                'count' => (int) ($counts[$code] ?? 0),
                /* Which table this card belongs to, where it has one -
                   the card is then a way into it. Construction has two,
                   and the card opens the first. */
                'table' => collect(self::TABLES)
                    ->search(fn ($t) => $t['type'] === $code) ?: null,
            ])
            ->sortByDesc('count')
            ->values()
            ->all();
    }

    /**
     * One column's inspections, as the list panel draws them.
     *
     * Read through the same marking the figure was counted from, so a
     * number and the list it opens can never disagree - which is the
     * whole reason the figure is a link at all. `$place` narrows it to
     * one row of the table; null is the "All" row.
     */
    public function rows(array $filters, string $key, string $column, ?string $place = null): array
    {
        if (! isset(self::TABLES[$key]['columns'][$column])) {
            return ['total' => 0, 'rows' => []];
        }

        [$level] = self::level($filters);

        $ids = $this->mark($filters, $key)
            ->filter(fn ($r) => $this->inRow($r, $level, $place) && ! empty($r->in[$column]))
            ->pluck('id')
            ->all();

        return $this->stats->listByIds($ids);
    }

    /* ==============================================================
       Working the figures out
       ============================================================== */

    /**
     * Every inspection the table covers, each marked with the columns
     * it falls under.
     *
     * Three queries at most, whatever the number of columns: the
     * scope's own verdicts, the faults recorded across it, and the
     * checklist answers behind it. The columns are then sorted out in
     * memory, because a column is a question about a set of codes and
     * asking that twelve times over in SQL would be twelve round trips
     * for an answer already in hand.
     */
    private function mark(array $filters, string $key): Collection
    {
        $spec = self::TABLES[$key];
        $cols = $spec['columns'];

        $rows = $this->stats->verdictsInScope($filters, $spec['type'], $spec['stage']);

        if ($rows->isEmpty()) {
            return $rows;
        }

        $ids    = $rows->pluck('id');
        $faults = $this->needs($cols, 'faults') ? $this->faultsHeld($ids) : collect();
        $failed = $this->needs($cols, 'items')   ? $this->answers($spec['type'], $ids, 'failed')  : collect();
        $asked  = $this->needs($cols, 'present') ? $this->answers($spec['type'], $ids, 'present') : collect();
        $center = $this->needs($cols, 'osc')     ? $this->centerStandings($filters, $cols)        : [];

        foreach ($rows as $row) {
            $decisions = $this->decisionsOf($row);
            $score     = (float) $row->compliance;

            /* Compliant must stand alone - it means nothing else
               applies - which is exactly what Inspection::isCompliant()
               says, read here off the raw row. */
            $comply = $decisions
                ? $decisions === [Inspection::DECISION_COMPLIANT]
                : ComplianceBand::isCompliant($score);

            /* The three-way split, for the one table that asks for it.
               A decision for removal, suspension or closure is the
               bottom band whatever the mark; otherwise the score
               decides, against the platform's own thresholds. */
            $severe = (bool) array_intersect($decisions, [
                Inspection::DECISION_REMOVAL,
                Inspection::DECISION_TEMPORARY_CLOSURE,
                Inspection::DECISION_PERMANENT_CLOSURE,
            ]);

            $held = [
                'faults'  => $faults[$row->id] ?? [],
                'items'   => $failed[$row->id] ?? [],
                'present' => $asked[$row->id] ?? [],
            ];

            $in = [];

            foreach ($cols as $name => $col) {
                /* Answered by the Center rather than by the verdict,
                   the faults or the checklist: the review either is in
                   the set the register handed back or it is not. Asked
                   first, because such a column declares no verdict and
                   would otherwise fall to the named-finding default and
                   read false on every row. */
                if (isset($col['osc'])) {
                    $in[$name] = isset($center[$col['osc']][$row->id]);
                    continue;
                }

                $in[$name] = match ($col['verdict'] ?? null) {
                    'all'        => true,
                    'comply'     => $comply,
                    'not_comply' => ! $comply,
                    'partial'    => ! $comply && ! $severe && $score >= 50,
                    'partial_not_comply' => ! $comply && ($severe || $score < 50),
                    'removal'    => in_array(Inspection::DECISION_REMOVAL, $decisions, true),

                    /* A named finding: flagged by any of the sources
                       the column declares, and counted once however
                       many of them caught it. */
                    default => (bool) (
                        array_intersect($col['faults']  ?? [], $held['faults'])
                        ?: array_intersect($col['items']   ?? [], $held['items'])
                        ?: array_intersect($col['present'] ?? [], $held['present'])
                    ),
                };
            }

            $row->in = $in;
        }

        return $rows;
    }

    /** Whether any column of this table reads a given source. */
    private function needs(array $columns, string $source): bool
    {
        return collect($columns)->contains(fn ($col) => ! empty($col[$source]));
    }

    /**
     * What the One Stop Center made of these files, as a set of
     * inspection ids per standing.
     *
     * Asked of OscRegister with the very queries the Center's own
     * screens count with — reviewedQuery() for "read at all",
     * standingQuery() for the two the counter decided — so a figure
     * here, the executive screen's desk tiles and the register's own
     * tabs are one query asked three times rather than three
     * definitions kept in step.
     *
     * The scope is handed over in the register's own words. Its four
     * are four of this page's: district, sector, cell and the date
     * window, which both sides read as the day the review was carried
     * out. Every other key the register accepts is named and passed
     * null, so a filter added there surfaces here as a missing key
     * rather than as a panel quietly ignoring it — the same bargain
     * DashboardController::oscFilters() strikes.
     *
     * Flipped to id-keyed arrays because the marking asks about one
     * row at a time: in_array() across a city-wide register would be a
     * linear scan per row per column.
     *
     * One query per standing the table actually declares, and none at
     * all for a table declaring none.
     *
     * @return array<string, array<int, int>>
     */
    private function centerStandings(array $filters, array $cols): array
    {
        $f = [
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

        return collect($cols)
            ->pluck('osc')
            ->filter()
            ->unique()
            ->mapWithKeys(fn (string $standing) => [
                $standing => array_flip(
                    $standing === 'reviewed'
                        ? $this->osc->reviewedIds($f)
                        : $this->osc->standingQuery($f, $standing)
                                    ->pluck('inspections.id')->all()
                ),
            ])
            ->all();
    }

    /** One row of a table: its place, and a figure per column. */
    private function row(array $spec, Collection $marked, string $level, ?string $place): array
    {
        $here = $marked->filter(fn ($r) => $this->inRow($r, $level, $place));

        return [
            'place'   => $place,
            'label'   => $place ?? 'All',
            'isAll'   => $place === null,
            'figures' => collect($spec['columns'])
                ->map(fn (array $col, string $name) => [
                    'name'  => $name,
                    'count' => $here->filter(fn ($r) => ! empty($r->in[$name]))->count(),
                    'tone'  => $col['tone'] ?? 'plain',
                ])
                ->values()->all(),
        ];
    }

    /** Whether one inspection belongs on a given row; null is "All". */
    private function inRow(object $row, string $level, ?string $place): bool
    {
        return $place === null || ($row->{$level} ?: 'Not recorded') === $place;
    }

    /** Fault codes recorded against each inspection in a set. */
    private function faultsHeld(Collection $ids): Collection
    {
        return DB::table('inspection_faults')
            ->join('faults', 'faults.id', '=', 'inspection_faults.fault_id')
            ->whereIn('inspection_faults.inspection_id', $ids)
            ->select('inspection_faults.inspection_id', 'faults.code')
            ->get()
            ->groupBy('inspection_id')
            ->map(fn ($g) => $g->pluck('code')->unique()->all());
    }

    /**
     * Checklist item codes each inspection failed, or was asked at all.
     *
     * Resolved by item code within the type's own templates rather than
     * by the item's database id: a checklist is re-seeded as it is
     * revised, which gives every question a new id while its code and
     * its meaning stay put. Matching on the id would quietly empty a
     * column the next time a checklist is published.
     *
     * 'failed'  the question was answered no.
     * 'present' the question was answered either way - that is, it was
     *           not marked not applicable, and not left blank.
     */
    private function answers(string $type, Collection $ids, string $mode): Collection
    {
        $items = DB::table('checklist_items')
            ->join('checklist_sections', 'checklist_sections.id', '=', 'checklist_items.section_id')
            ->join('checklist_templates', 'checklist_templates.id', '=', 'checklist_sections.template_id')
            ->where('checklist_templates.type_code', $type)
            ->pluck('checklist_items.item_code', 'checklist_items.id');

        if ($items->isEmpty()) {
            return collect();
        }

        return DB::table('inspection_answers')
            ->whereIn('inspection_id', $ids)
            ->whereIn('item_id', $items->keys())
            ->when($mode === 'failed',
                fn ($q) => $q->where('status', 'no'),
                fn ($q) => $q->whereIn('status', ['yes', 'no']))
            ->select('inspection_id', 'item_id')
            ->get()
            ->groupBy('inspection_id')
            ->map(fn ($g) => $g->pluck('item_id')
                               ->map(fn ($id) => $items[$id] ?? null)
                               ->filter()->unique()->all());
    }

    /**
     * The decision codes recorded against one inspection.
     *
     * Inspection::decisions() itself, kept to a few lines rather than
     * called, because these rows carry a handful of columns and not an
     * inspection's worth of them - see verdictsInScope(). The cast has
     * already decoded the column; a raw string is accepted too, so this
     * still reads a row fetched any other way.
     *
     * Anything that is not a decision the platform knows is dropped,
     * exactly as decisions() drops it - a stale code must not quietly
     * count as a verdict.
     */
    private function decisionsOf(object $row): array
    {
        $held = $row->decision ?? [];

        if (is_string($held)) {
            $held = json_decode($held, true);
        }

        return collect(is_array($held) ? $held : [])
            ->filter(fn ($d) => is_string($d) && isset(Inspection::DECISIONS[$d]))
            ->values()
            ->all();
    }
}
