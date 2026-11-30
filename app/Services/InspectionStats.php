<?php

namespace App\Services;

use App\Models\Entity;
use App\Models\Inspection;
use Illuminate\Support\Facades\DB;

/**
 * Statistics over the platform's own inspection records.
 *
 * Replaces the read-only legacy queries now that inspections are held
 * natively. Everything counts completed inspections only — a draft is
 * an unfinished assessment and would distort compliance figures.
 */
class InspectionStats
{
    
    
    
    /**
     * Premises grouped by sector within a district.
     *
     * The district panel shows districts until one is chosen, then the
     * sectors within it — so the same chart answers "which district is
     * worst" and "where in Gasabo" without becoming two controls.
     */
    public function bySector(array $f = []): array
    {
        $latest = collect($this->latestPerPremises($f));

        if ($latest->isEmpty()) {
            return [];
        }

        return $latest
            ->filter(fn ($p) => filled($p->sector))
            ->groupBy('sector')
            ->map(fn ($rows, $sector) => (object) [
                'name'       => $sector,
                'premises'   => $rows->count(),
                'compliance' => round($rows->avg(fn ($r) => (float) $r->compliance), 1),
            ])
            ->sortBy('compliance')
            ->values()
            ->all();
    }

    /**
     * Premises grouped by district, counted once each.
     *
     * byDistrict() counts inspections; this counts premises, which is
     * what every other figure on the activity dashboards now uses.
     */
    public function districtsByPremises(array $f = []): array
    {
        $latest = collect($this->latestPerPremises($f));

        if ($latest->isEmpty()) {
            return [];
        }

        return $latest
            ->filter(fn ($p) => filled($p->district))
            ->groupBy('district')
            ->map(fn ($rows, $district) => (object) [
                'name'       => $district,
                'premises'   => $rows->count(),
                'compliance' => round($rows->avg(fn ($r) => (float) $r->compliance), 1),
            ])
            ->sortBy('compliance')
            ->values()
            ->all();
    }
    
    /**
     * SQL fragment: did this answer comply?
     *
     * A prohibition item inverts, so "no" is the compliant answer.
     */
    private const COMPLIED = "((ci.is_prohibition = 0 AND ia.status = 'yes')
                            OR (ci.is_prohibition = 1 AND ia.status = 'no'))";

    /**
     * The four compliance bands, as [from, under].
     *
     * Stated once here because three things read them: this query, the
     * map's own colours, and the compliance mix beside it. A band that
     * meant 85 in one place and 84.5 in another would put a premises on
     * the map in a colour the chart had counted elsewhere.
     */
    public const BANDS = [
        'good' => [85, null],
        'fair' => [70, 85],
        'weak' => [50, 70],
        'poor' => [null, 50],
    ];

    /** What each band is called, wherever one has to be named. */
    public const BAND_LABELS = [
        'good' => '85% and above',
        'fair' => '70 to 84%',
        'weak' => '50 to 69%',
        'poor' => 'Below 50%',
    ];

    /** Base query: completed, not deleted, optionally scoped. */
    private function base(array $f = [])
    {
        $q = Inspection::query()
            ->join('entities', 'entities.id', '=', 'inspections.entity_id')
            ->whereNull('inspections.deleted_at')
            ->where('inspections.status', 'completed');

        foreach ([
            'type'     => 'inspections.type_code',
            'district' => 'entities.district',
            'sector'   => 'entities.sector',
            'cell'     => 'entities.cell',
        ] as $key => $column) {
            if (empty($f[$key])) {
                continue;
            }

            /* A list, where the Activity filter's grouped entry stands
               for several types at once - Hygiene Inspection is all six
               chapters of the hygiene instructions. See ActivityFilter. */
            is_array($f[$key])
                ? $q->whereIn($column, $f[$key])
                : $q->where($column, $f[$key]);
        }

        /* Not a type of its own — a construction inspection the officer
           also flagged as standing on a main corridor (see
           on_main_corridor on the construction form). The dashboard's
           "Main Corridor" filter is this flag paired with type:
           construction, not a fourth type_code. */
        if (! empty($f['corridor'])) {
            $q->where('inspections.on_main_corridor', true);
        }

        /* One slice of the compliance mix, as a scope the whole page
           shares rather than a colour the map alone hides. Within it
           "latest" still means the latest inspection in scope, exactly
           as it does once a period is chosen. */
        if (! empty($f['band']) && isset(self::BANDS[$f['band']])) {
            [$from, $under] = self::BANDS[$f['band']];

            if ($from !== null) {
                $q->where('inspections.compliance', '>=', $from);
            }

            if ($under !== null) {
                $q->where('inspections.compliance', '<', $under);
            }
        }

        /* One officer's own field work, rather than everything in an
           area. The same rule My Box and the officer's own tiles read
           by - the work they were on, not the work their account
           happened to type in (see Inspection::scopeForOfficer()) - so
           an officer's dashboard and their My Box can never disagree
           about which visits are theirs. Only applied where a caller
           asks for it, so every existing caller is untouched. */
        if (! empty($f['officer']) && $f['officer'] instanceof \App\Models\User) {
            $q->forOfficer($f['officer']);
        }

        if (! empty($f['upi'])) {
            $q->where('entities.upi', 'like', '%' . $f['upi'] . '%');
        }

        if (! empty($f['from'])) {
            $q->whereDate('inspections.inspection_date', '>=', $f['from']);
        }

        if (! empty($f['to'])) {
            $q->whereDate('inspections.inspection_date', '<=', $f['to']);
        }    

        return $q;
    }
    
    /**
     * The most recent inspection of each premises within the filters.
     *
     * A premises visited three times should count once, judged on where
     * it stands now — not three times, weighted by how often it happened
     * to be revisited.
     */
        public function latestPerPremises(array $f = []): array
    {
        $ids = (clone $this->base($f))->pluck('inspections.id');

        if ($ids->isEmpty()) {
            return [];
        }

        $rows = DB::table(DB::raw('(
                SELECT i.id, i.entity_id, i.compliance, i.inspection_date, i.inspector_name,
                       i.visit_number, i.case_reference, i.type_code,
                       ROW_NUMBER() OVER (
                           PARTITION BY i.entity_id
                           ORDER BY i.inspection_date DESC, i.id DESC
                       ) AS rn
                FROM inspections i
                WHERE i.id IN (' . $ids->implode(',') . ')
            ) AS latest'))
            ->join('entities as e', 'e.id', '=', 'latest.entity_id')
            ->where('latest.rn', 1)
            ->select(
                'latest.id as inspection_id', 'latest.compliance', 'latest.inspection_date',
                'latest.inspector_name', 'latest.visit_number', 'latest.case_reference',
                /* The activity each premises was last seen under, so a map
                   drawn from these rows can be narrowed to one activity
                   without asking the database again. */
                'latest.type_code',
                'e.id as entity_id', 'e.name', 'e.upi', 'e.owner', 'e.telephone', 'e.email',
                'e.district', 'e.sector', 'e.cell', 'e.latitude', 'e.longitude'
            )
            ->orderBy('latest.compliance')
            ->get();

        /* Petrol stations may be sited wrongly — plot size, power line
           clearance, distance from sensitive areas — in which case the
           premises is permanently closed whatever its percentage says.
           Checked once here, against the same items Inspection::band()
           uses on a single inspection's own page, so the dashboard and
           that page can never disagree about which stations qualify. */
        $sitingItems = ($f['type'] ?? null) === 'petrol'
            ? \App\Models\Inspection::PETROL_SITING_ITEMS
            : [];

                $violated = $sitingItems
            ? DB::table('inspection_answers')
                ->whereIn('inspection_id', $rows->pluck('inspection_id'))
                ->whereIn('item_id', $sitingItems)
                ->where('status', 'no')
                ->distinct()
                ->pluck('inspection_id')
                ->flip()
            : collect();

        /* Rows are entity+inspection pairs already; the query joined
           entities in, but did not select zoning — pull it separately
           rather than widen every caller's select just for this. */
        /* Read from entity_zonings, so a premises spanning more than one
           zoning is caught on any of them. This asked entities.zoning,
           which holds only the primary code - a station whose wetland
           zoning was recorded second counted as correctly sited. */
        $wetlandEntities = $sitingItems
            ? DB::table('entities')
                ->whereIn('entities.id', $rows->pluck('entity_id'))
                ->where(function ($q) {
                    $codes = \App\Models\Inspection::PETROL_WETLAND_ZONING_CODES;

                    /* The set, and the primary column beside it. The
                       column is still what a direct write sets, so
                       reading only the table would miss such a
                       premises - see Entity::zoningList(). */
                    $q->whereExists(fn ($e) => $e->selectRaw(1)
                            ->from('entity_zonings')
                            ->whereColumn('entity_zonings.entity_id', 'entities.id')
                            ->whereIn('entity_zonings.code', $codes))
                      ->orWhereIn('entities.zoning', $codes);
                })
                ->pluck('entities.id')
                ->flip()
            : collect();

        return $rows->map(function ($row) use ($violated, $wetlandEntities) {
            $row->has_siting_violation = $violated->has($row->inspection_id)
                || $wetlandEntities->has($row->entity_id);
            return $row;
        })->all();
    }

    /**
     * Checklist criteria scored by premises, not by answer.
     *
     * "Fourteen stations lack a fire extinguisher" is actionable.
     * "Twenty-two answers recorded no" is not, because some of those
     * answers belong to the same station on different visits.
     */
    public function criteriaByPremises(array $f, array $sectionNumbers = []): array
    {
        $latest = collect($this->latestPerPremises($f))->pluck('inspection_id');

        if ($latest->isEmpty()) {
            return [];
        }

        return DB::table('inspection_answers as ia')
            ->join('checklist_items as ci', 'ci.id', '=', 'ia.item_id')
            ->join('checklist_sections as cs', 'cs.id', '=', 'ci.section_id')
            ->whereIn('ia.inspection_id', $latest)
            ->when($sectionNumbers, fn ($q) => $q->whereIn('cs.section_number', $sectionNumbers))
            ->groupBy('ci.id', 'ci.label', 'ci.max_score', 'cs.section_number', 'cs.title',
                      'cs.sort_order', 'ci.sort_order')
            ->selectRaw("ci.id AS item_id,
                         ci.label,
                         ci.max_score,
                         cs.section_number,
                         cs.title AS section_title,
                         SUM(ia.status IN ('yes','no')) AS premises_assessed,
                         SUM(" . self::COMPLIED . ")         AS premises_passed,
                         SUM(ia.status IN ('yes','no') AND NOT " . self::COMPLIED . ")          AS premises_failed,
                         SUM(ia.status = 'na')          AS not_applicable,
                         ROUND(100 * SUM(" . self::COMPLIED . ")
                               / NULLIF(SUM(ia.status IN ('yes','no')), 0)) AS compliance")
            ->orderBy('cs.sort_order')->orderBy('ci.sort_order')
            ->get()->all();
    }

    /** Checklist sections scored by premises. */
    public function sectionsByPremises(array $f = []): array
    {
        $latest = collect($this->latestPerPremises($f))->pluck('inspection_id');

        if ($latest->isEmpty()) {
            return [];
        }

        return DB::table('inspection_answers as ia')
            ->join('checklist_items as ci', 'ci.id', '=', 'ia.item_id')
            ->join('checklist_sections as cs', 'cs.id', '=', 'ci.section_id')
            ->whereIn('ia.inspection_id', $latest)
            ->whereIn('ia.status', ['yes', 'no'])
            ->groupBy('cs.id', 'cs.section_number', 'cs.title', 'cs.sort_order')
            ->selectRaw("cs.section_number, cs.title,
                         ROUND(100 * SUM(CASE WHEN " . self::COMPLIED . " THEN ci.max_score ELSE 0 END)
                               / NULLIF(SUM(ci.max_score), 0)) AS compliance,
                         SUM(ia.status='no') AS failures")
            ->orderBy('compliance')
            ->get()->all();
    }

    /**
     * Siting against operations, by premises.
     * Section numbers come from config so each category can differ.
     */
    public function sitingVsOperationsByPremises(array $f, string $code): array
    {
        $groups = config('inspection_types.section_groups.' . $code, []);
        $rows   = collect($this->sectionsByPremises($f));

        $avg = function (array $keys) use ($rows) {
            $v = $rows->whereIn('section_number', $keys)
                      ->pluck('compliance')->filter(fn ($c) => $c !== null);

            return $v->count() ? (int) round($v->avg()) : 0;
        };

        return [
            'siting'     => $avg($groups['siting'] ?? []),
            'operations' => $avg($groups['operations'] ?? []),
        ];
    }

    /**
     * Why each flagged petrol station is flagged.
     *
     * Per-reason assessed/failed counts, and how many stations fail
     * more than one reason at once. Takes the premises rows rather
     * than filters, because every caller has already resolved them -
     * asking for them again would run latestPerPremises() twice for
     * one screen.
     *
     * Lives here rather than on a controller because two screens now
     * draw it: the petrol category page and the executive dashboard
     * narrowed to petrol. Stated once so the two cannot disagree on
     * what counts as a reason to close a station.
     */
    /** What each siting item is called, wherever one has to be named. */
    public const PETROL_SITING_LABELS = [
        51 => 'Plot size',
        55 => 'Power line clearance',
        56 => 'Distance from sensitive areas',
    ];

    public const PETROL_WETLAND_LABEL = 'Wetland zoning';

    /**
     * Why each station is flagged, station by station.
     *
     * The breakdown below answers "how many fail each ground"; this
     * answers "what is wrong with this one", which is what a list of
     * stations facing closure has to say. Without it a reader is told
     * a station must close and not told why, which is not a finding
     * anybody can act on or defend.
     *
     * Keyed by inspection_id, each value the grounds that visit
     * failed, in the order they are named above - wetland first,
     * because it is a property of the place rather than of the visit.
     */
    public function petrolSitingReasons($premises): array
    {
        $premises = collect($premises);

        if ($premises->isEmpty()) {
            return [];
        }

        $failed = DB::table('inspection_answers')
            ->whereIn('inspection_id', $premises->pluck('inspection_id'))
            ->whereIn('item_id', array_keys(self::PETROL_SITING_LABELS))
            ->where('status', 'no')
            ->select('inspection_id', 'item_id')
            ->get()
            ->groupBy('inspection_id');

        $wetlandEntities = \App\Models\Entity::whereIn('id', $premises->pluck('entity_id'))
            ->whereIn('zoning', \App\Models\Inspection::PETROL_WETLAND_ZONING_CODES)
            ->pluck('id')
            ->all();

        $out = [];

        foreach ($premises as $p) {
            $reasons = [];

            if (in_array($p->entity_id, $wetlandEntities)) {
                $reasons[] = self::PETROL_WETLAND_LABEL;
            }

            foreach ($failed->get($p->inspection_id, collect()) as $row) {
                $reasons[] = self::PETROL_SITING_LABELS[$row->item_id] ?? ('Item ' . $row->item_id);
            }

            if ($reasons) {
                $out[$p->inspection_id] = $reasons;
            }
        }

        return $out;
    }

    public function petrolSitingBreakdown($premises): array
    {
        $premises = collect($premises);

        $wetlandCodes = \App\Models\Inspection::PETROL_WETLAND_ZONING_CODES;

        $itemLabels = self::PETROL_SITING_LABELS;
        $itemColours = [51 => '#B71C1C', 55 => '#E65100', 56 => '#6A1B9A'];

        $answers = DB::table('inspection_answers')
            ->whereIn('inspection_id', $premises->pluck('inspection_id'))
            ->whereIn('item_id', array_keys($itemLabels))
            ->whereIn('status', ['yes', 'no'])
            ->select('inspection_id', 'item_id', 'status')
            ->get()
            ->groupBy('item_id');

        $bars = [];
        $reasonsPerStation = [];

        foreach ($itemLabels as $itemId => $label) {
            $itemAnswers = $answers->get($itemId, collect());
            $assessed    = $itemAnswers->count();
            $failed      = $itemAnswers->where('status', 'no')->count();

            foreach ($itemAnswers->where('status', 'no') as $a) {
                $reasonsPerStation[$a->inspection_id] = ($reasonsPerStation[$a->inspection_id] ?? 0) + 1;
            }

            $bars[] = [
                'label'    => $label,
                'assessed' => $assessed,
                'failed'   => $failed,
                'rate'     => $assessed ? round(100 * $failed / $assessed) : 0,
                'colour'   => $itemColours[$itemId],
            ];
        }

        /* Wetland is not an inspection answer - "assessed" is every
           petrol premises in scope, "failed" is however many are zoned
           this way. One query for the lot: asked per row, this was a
           select per premises on a page that already draws hundreds. */
        $wetlandZoned = \App\Models\Entity::whereIn('id', $premises->pluck('entity_id'))
            ->whereIn('zoning', $wetlandCodes)
            ->pluck('id')
            ->all();

        $wetlandCount = 0;

        foreach ($premises as $p) {
            if (in_array($p->entity_id, $wetlandZoned)) {
                $wetlandCount++;
                $reasonsPerStation[$p->inspection_id] = ($reasonsPerStation[$p->inspection_id] ?? 0) + 1;
            }
        }

        array_unshift($bars, [
            'label'    => self::PETROL_WETLAND_LABEL,
            'assessed' => $premises->count(),
            'failed'   => $wetlandCount,
            'rate'     => $premises->count() ? round(100 * $wetlandCount / $premises->count()) : 0,
            'colour'   => '#1565C0',
        ]);

        $max = max(1, ...array_column($bars, 'failed'));

        foreach ($bars as &$b) {
            $b['pct'] = round(100 * $b['failed'] / $max);
        }
        unset($b);

        /* How many reasons each flagged station fails at once - 1
           through 4. A station appearing here failed at least one
           reason; it cannot fail zero, since that is what "flagged"
           means. */
        $combinations = [1 => 0, 2 => 0, 3 => 0, 4 => 0];

        foreach ($reasonsPerStation as $count) {
            if ($count >= 1 && $count <= 4) {
                $combinations[$count]++;
            }
        }

        return [
            'bars'         => $bars,
            'combinations' => $combinations,
        ];
    }

    public function overview(array $f = []): array
    {
        $rows = (clone $this->base($f))
            ->select('inspections.compliance', 'inspections.entity_id')
            ->get();

        $scores = $rows->pluck('compliance')->map(fn ($v) => (float) $v);

        $dates = (clone $this->base($f))
            ->selectRaw('MIN(inspections.inspection_date) AS first_date, MAX(inspections.inspection_date) AS last_date')
            ->first();

        return [
            'inspections' => $rows->count(),
            'entities'    => $rows->pluck('entity_id')->unique()->count(),
            'first_date'  => $dates->first_date ?? null,
            'last_date'   => $dates->last_date ?? null,
            'mean'        => $scores->count() ? round($scores->avg(), 1) : 0,
            'lowest'      => $scores->count() ? round($scores->min(), 1) : 0,
            'highest'     => $scores->count() ? round($scores->max(), 1) : 0,
            'below70'     => $scores->filter(fn ($v) => $v < 70)->count(),
            'compliant'   => $scores->filter(fn ($v) => $v >= 70)->count(),
            'drafts'      => Inspection::where('status', 'draft')
                                ->when(! empty($f['type']), fn ($q) => $q->where('type_code', $f['type']))
                                ->count(),
        ];
    }

    /** Spread of scores across compliance bands. */
    public function distribution(array $f = []): array
    {
        $scores = (clone $this->base($f))->pluck('inspections.compliance')->map(fn ($v) => (float) $v);

        $bands = ['Below 50%' => 0, '50 to 69%' => 0, '70 to 84%' => 0, '85% and above' => 0];

        foreach ($scores as $s) {
            if ($s < 50)     $bands['Below 50%']++;
            elseif ($s < 70) $bands['50 to 69%']++;
            elseif ($s < 85) $bands['70 to 84%']++;
            else             $bands['85% and above']++;
        }

        return $bands;
    }
/**
     * Every checklist item within a set of sections, with how often it
     * was assessed and how often it failed.
     *
     * Used by the criteria drill-down: an officer sees which specific
     * requirement is failing rather than only that a section scores low.
     */
    public function itemsInSections(array $f, array $sectionNumbers = []): array
    {
        $ids = (clone $this->base($f))->pluck('inspections.id');

        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('inspection_answers as ia')
            ->join('checklist_items as ci', 'ci.id', '=', 'ia.item_id')
            ->join('checklist_sections as cs', 'cs.id', '=', 'ci.section_id')
            ->whereIn('ia.inspection_id', $ids)
            ->when($sectionNumbers, fn ($q) => $q->whereIn('cs.section_number', $sectionNumbers))
            ->groupBy('ci.id', 'ci.label', 'ci.max_score', 'cs.section_number', 'cs.title', 'cs.sort_order', 'ci.sort_order')
            ->selectRaw("ci.id AS item_id,
                         ci.label,
                         ci.max_score,
                         cs.section_number,
                         cs.title AS section_title,
                         SUM(ia.status IN ('yes','no'))  AS assessed,
                         SUM(" . self::COMPLIED . ")          AS passed,
                         SUM(ia.status IN ('yes','no') AND NOT " . self::COMPLIED . ")          AS failed,
                         SUM(ia.status = 'na')           AS not_applicable,
                         ROUND(100 * SUM(" . self::COMPLIED . ")
                               / NULLIF(SUM(ia.status IN ('yes','no')), 0)) AS compliance")
            ->orderBy('cs.sort_order')->orderBy('ci.sort_order')
            ->get()->all();
    }

    /**
     * The premises that failed one particular requirement.
     *
     * This is what an inspector needs before a follow-up round: not a
     * percentage, but the names and addresses to visit.
     */
    public function entitiesFailingItem(array $f, int $itemId, string $status = 'no'): array
    {
        $ids = (clone $this->base($f))->pluck('inspections.id');

        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('inspection_answers as ia')
            ->join('inspections as i', 'i.id', '=', 'ia.inspection_id')
            ->join('entities as e', 'e.id', '=', 'i.entity_id')
            ->whereIn('ia.inspection_id', $ids)
            ->where('ia.item_id', $itemId)
            ->where('ia.status', $status)
            ->select(
                'e.id as entity_id', 'e.name', 'e.upi', 'e.owner', 'e.telephone', 'e.email',
                'e.district', 'e.sector', 'e.cell',
                'i.id as inspection_id', 'i.inspection_date', 'i.compliance',
                'i.inspector_name', 'i.case_reference',
                'ia.comment'
            )
            ->orderBy('i.compliance')
            ->get()->all();
    }

    /** One checklist item, for a page heading. */
    public function item(int $itemId): ?object
    {
        return DB::table('checklist_items as ci')
            ->join('checklist_sections as cs', 'cs.id', '=', 'ci.section_id')
            ->where('ci.id', $itemId)
            ->select('ci.id', 'ci.label', 'ci.max_score',
                     'cs.section_number', 'cs.title as section_title')
            ->first();
    }
    /** Mean compliance and volume by district. */
    public function byDistrict(array $f = []): array
    {
        return (clone $this->base($f))
            ->whereNotNull('entities.district')
            ->where('entities.district', '<>', '')
            ->groupBy('entities.district')
            ->selectRaw('entities.district AS district,
                         COUNT(*) AS inspections,
                         ROUND(AVG(inspections.compliance), 1) AS compliance')
            ->orderByDesc('compliance')
            ->get()->all();
    }

    /**
     * Compliance by checklist section.
     *
     * Weighted by item score, with not-applicable answers excluded from
     * both the earned and the possible total.
     */
    public function bySection(array $f = []): array
    {
        $ids = (clone $this->base($f))->pluck('inspections.id');

        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('inspection_answers as ia')
            ->join('checklist_items as ci', 'ci.id', '=', 'ia.item_id')
            ->join('checklist_sections as cs', 'cs.id', '=', 'ci.section_id')
            ->whereIn('ia.inspection_id', $ids)
            ->whereIn('ia.status', ['yes', 'no'])
            ->groupBy('cs.id', 'cs.section_number', 'cs.title', 'cs.sort_order')
            ->selectRaw("cs.section_number, cs.title,
                         ROUND(100 * SUM(CASE WHEN " . self::COMPLIED . " THEN ci.max_score ELSE 0 END)
                               / NULLIF(SUM(ci.max_score), 0)) AS compliance")
            ->orderBy('compliance')
            ->get()->all();
    }

    /** Requirements failed most often. */
    public function topFailures(array $f = [], int $limit = 10): array
    {
        $ids = (clone $this->base($f))->pluck('inspections.id');

        if ($ids->isEmpty()) {
            return [];
        }

        return DB::table('inspection_answers as ia')
            ->join('checklist_items as ci', 'ci.id', '=', 'ia.item_id')
            ->whereIn('ia.inspection_id', $ids)
            ->whereIn('ia.status', ['yes', 'no'])
            ->groupBy('ci.id', 'ci.label')
            ->selectRaw("ci.label,
                         SUM(ia.status='no') AS failures,
                         COUNT(*) AS assessed,
                         ROUND(100 * SUM(ia.status='no') / COUNT(*)) AS fail_pct")
            ->havingRaw("SUM(ia.status='no') > 0")
            ->orderByDesc('failures')->orderByDesc('fail_pct')
            ->limit($limit)
            ->get()->all();
    }

    /** Lowest-scoring premises, for the follow-up list. */
    public function lowestScoring(array $f = [], int $limit = 8): array
    {
        return (clone $this->base($f))
            ->select(
                'inspections.id', 'inspections.compliance', 'inspections.inspection_date',
                'entities.id as entity_id', 'entities.name', 'entities.district', 'entities.sector'
            )
            ->orderBy('inspections.compliance')
            ->limit($limit)
            ->get()->all();
    }

    /**
     * Every inspection the caller's filters reach, newest first.
     *
     * All of them by default. A list that quietly stopped at its own
     * limit was the worse failure: a reader searching it for a UPI
     * that happens to sit on row 600 is told there is no such
     * premises, and believes it. The true total is still returned
     * beside the rows so a caller that does pass a limit can say what
     * it is holding back.
     *
     * The weight is real - see the panel partials, which carry one
     * table row and one export row apiece - and the lever if a scope
     * ever grows past what a browser will take is the period and the
     * district on the page itself, not a silent cap in here.
     */
    public function inScope(array $f = [], ?int $limit = null): array
    {
        $q = $this->base($f);

        $rows = (clone $q)->select(self::LIST_COLUMNS)
            ->orderByDesc('inspections.inspection_date')
            ->orderByDesc('inspections.id')
            ->when($limit, fn ($q, $n) => $q->limit($n))
            ->get();

        $this->applySitingVerdicts($rows);

        return [
            'total' => (clone $q)->count(),
            'rows'  => $rows->all(),
        ];
    }

    /**
     * The same list, one row per premises instead of one per visit:
     * each premises as it was last seen.
     *
     * Reads latestPerPremises() for which visits those are, so this
     * list and the map drawn beside it can never disagree about what
     * a premises' current standing is.
     */
    public function premisesInScope(array $f = [], ?int $limit = null): array
    {
        $ids = collect($this->latestPerPremises($f))->pluck('inspection_id');

        if ($ids->isEmpty()) {
            return ['total' => 0, 'rows' => []];
        }

        $rows = Inspection::query()
            ->join('entities', 'entities.id', '=', 'inspections.entity_id')
            ->whereIn('inspections.id', $ids)
            ->select(self::LIST_COLUMNS)
            ->orderByDesc('inspections.inspection_date')
            ->orderByDesc('inspections.id')
            ->when($limit, fn ($q, $n) => $q->limit($n))
            ->get();

        $this->applySitingVerdicts($rows);

        return ['total' => $ids->count(), 'rows' => $rows->all()];
    }

    /**
     * The same list again, for a set of inspections already decided
     * on elsewhere.
     *
     * The Summary works out which visits fall under each of its
     * columns itself — that is a question about recorded faults and
     * decisions, not about scope — and then owes the reader the rows
     * behind the figure. Handing the ids here is what lets it draw
     * them in the same panel, with the same columns and the same
     * export, as every other list on the page.
     */
    public function listByIds(array $ids): array
    {
        if (! $ids) {
            return ['total' => 0, 'rows' => []];
        }

        $rows = Inspection::query()
            ->join('entities', 'entities.id', '=', 'inspections.entity_id')
            ->whereIn('inspections.id', $ids)
            ->select(self::LIST_COLUMNS)
            ->orderByDesc('inspections.inspection_date')
            ->orderByDesc('inspections.id')
            ->get();

        $this->applySitingVerdicts($rows);

        return ['total' => count($ids), 'rows' => $rows->all()];
    }

    /**
     * The bare facts the Summary counts its columns from: one row per
     * inspection in scope, carrying its id, its recorded decision, its
     * score and where it stands.
     *
     * Six columns rather than the twenty-odd a list row needs, because
     * nothing here is displayed - these are counted and grouped, and a
     * city-wide year is thousands of them. Which type is asked for
     * overrides whatever the scope already carried, so a Summary table
     * is always the type it is headed with.
     *
     * The stage narrows construction to one of its two checklists.
     * Substructure work is finished and buried before superstructure
     * begins, so a visit is one or the other and never both, and the
     * unit reads the two as separate tables. Null asks for every stage,
     * which is every other type: they have only one.
     */
    public function verdictsInScope(array $f, string $code, ?string $stage = null)
    {
        return $this->base(array_merge($f, ['type' => $code]))
            ->when($stage, fn ($q, $s) => $q->where('inspections.stage', $s))
            ->select(
                'inspections.id', 'inspections.decision', 'inspections.compliance',
                'entities.district', 'entities.sector', 'entities.cell'
            )
            ->get();
    }

    /**
     * How many inspections the scope holds of each activity.
     *
     * One query for every card above the Summary, rather than one query
     * per card: the figure is a plain count of visits, and counting
     * eleven activities separately is eleven round trips for a single
     * GROUP BY. Activities with nothing in scope are simply absent -
     * the caller zero-fills from its own list of what is offered, so a
     * card can read zero rather than disappear.
     */
    public function countsByType(array $f = []): array
    {
        /* The type narrowing is dropped on purpose: the cards are the
           reader's way back out to the other activities, and a row of
           cards that only ever showed the one already chosen would be
           a row of one card. */
        return $this->base(array_diff_key($f, ['type' => null]))
            ->selectRaw('inspections.type_code, COUNT(*) AS n')
            ->groupBy('inspections.type_code')
            ->pluck('n', 'type_code')
            ->all();
    }

    /**
     * Everything a list row shows and everything its export writes.
     *
     * Wider than the table needs on purpose: a spreadsheet is where
     * somebody follows a case up, and a telephone number or a case
     * reference missing from it sends them back to the system to look
     * up what the file should already have told them.
     */
    private const LIST_COLUMNS = [
        'inspections.id', 'inspections.case_reference', 'inspections.compliance',
        'inspections.inspection_date', 'inspections.type_code', 'inspections.inspector_name',
        'inspections.decision', 'inspections.visit_number', 'inspections.status',
        'inspections.earned_score', 'inspections.possible_score',
        'entities.name', 'entities.district', 'entities.sector', 'entities.cell',
        'entities.village', 'entities.upi', 'entities.owner', 'entities.telephone',
        'entities.email', 'entities.zoning', 'entities.latitude', 'entities.longitude',
    ];

    /**
     * The siting question, asked once for a whole set of rows rather
     * than once per row.
     *
     * Inspection::band() and isCompliant() both rest on it, and a list
     * calls both for every row it draws - left to themselves they
     * would run two queries each, five hundred times over. See
     * Inspection::$sitingVerdict.
     */
    private function applySitingVerdicts($rows): void
    {
        $petrol = $rows->where('type_code', 'petrol');

        $violated = $petrol->isNotEmpty()
            ? DB::table('inspection_answers')
                ->whereIn('inspection_id', $petrol->pluck('id'))
                ->whereIn('item_id', Inspection::PETROL_SITING_ITEMS)
                ->where('status', 'no')
                ->distinct()
                ->pluck('inspection_id')
                ->flip()
            : collect();

        foreach ($rows as $row) {
            $row->sitingVerdict = $row->type_code === 'petrol'
                && ($violated->has($row->id)
                    || in_array($row->zoning, Inspection::PETROL_WETLAND_ZONING_CODES, true));
        }
    }

    /** Volume and mean compliance per inspection category. */
    public function byType(): array
    {
        $rows = Inspection::query()
            ->whereNull('deleted_at')->where('status', 'completed')
            ->groupBy('type_code')
            ->selectRaw('type_code, COUNT(*) AS inspections, ROUND(AVG(compliance),1) AS compliance')
            ->get()->keyBy('type_code');

        $out = [];

        foreach (config('inspection_types.groups') as $group) {
            foreach ($group['types'] as $code => $t) {
                if (! $t['live']) {
                    continue;
                }
                $r = $rows->get($code);
                $out[] = (object) [
                    'code'        => $code,
                    'name'        => $t['name'],
                    'inspections' => $r->inspections ?? 0,
                    'compliance'  => $r->compliance ?? null,
                ];
            }
        }

        return $out;
    }

    /** Premises with coordinates, for the map. */
    public function mapped(array $f = []): array
    {
        return (clone $this->base($f))
            ->whereNotNull('entities.latitude')
            ->whereNotNull('entities.longitude')
            ->select(
                'entities.id as entity_id', 'entities.name', 'entities.latitude', 'entities.longitude',
                'entities.district', 'entities.sector',
                'inspections.id as inspection_id', 'inspections.compliance', 'inspections.inspection_date'
            )
            ->orderByDesc('inspections.inspection_date')
            ->get()->unique('entity_id')->values()->all();
    }

    /** Inspection volume by month. */
    public function byMonth(array $f = []): array
    {
        return (clone $this->base($f))
            ->groupByRaw("DATE_FORMAT(inspections.inspection_date, '%Y-%m')")
            ->selectRaw("DATE_FORMAT(inspections.inspection_date, '%Y-%m') AS month, COUNT(*) AS inspections")
            ->orderBy('month')
            ->get()->all();
    }

    /**
     * Volume and mean compliance for each of the last so many months,
     * oldest first, including a month with nothing recorded in it
     * rather than skipping a gap.
     *
     * Grouped in PHP rather than with SQL's own date functions - MySQL's
     * DATE_FORMAT() does not exist on the SQLite connection the test
     * suite runs on, which is exactly how byMonth() above went untested
     * this far. A trend read monthly is never a large result set, so
     * grouping in PHP costs nothing a database could not spare anyway.
     */
    public function monthlyTrend(array $f = [], int $months = 6): array
    {
        $rows = (clone $this->base($f))
            ->select('inspections.inspection_date', 'inspections.compliance')
            ->get();

        $buckets = [];
        for ($i = $months - 1; $i >= 0; $i--) {
            $at  = now()->subMonthsNoOverflow($i);
            $key = $at->format('Y-m');
            $buckets[$key] = ['label' => $at->format('M Y'), 'inspections' => 0, 'total' => 0.0, 'scored' => 0];
        }

        foreach ($rows as $r) {
            $key = substr((string) $r->inspection_date, 0, 7);
            if (! isset($buckets[$key])) {
                continue;
            }
            $buckets[$key]['inspections']++;
            $buckets[$key]['total']  += (float) $r->compliance;
            $buckets[$key]['scored']++;
        }

        return collect($buckets)->map(fn ($b) => (object) [
            'month'       => $b['label'],
            'inspections' => $b['inspections'],
            'compliance'  => $b['scored'] ? round($b['total'] / $b['scored'], 1) : null,
        ])->values()->all();
    }

    /** Distinct locations for the filter selectors. */
    public function locations(array $f = []): array
    {
        $col = fn (string $c) => Entity::query()
            ->when(! empty($f['type']), fn ($q) => $q->where('type_code', $f['type']))
            ->whereNotNull($c)->where($c, '<>', '')
            ->distinct()->orderBy($c)->pluck($c)->all();

        return ['districts' => $col('district'), 'sectors' => $col('sector'), 'cells' => $col('cell')];
    }

    /** Siting versus operational compliance, for petrol stations. */
    public function sitingVsOperations(array $f = []): array
    {
        $siting     = ['1', '2', '3', '4', '5', '13'];
        $operations = ['6', '7', '8', '9', '10', '11', '12', '14', '15'];
        $sections   = $this->bySection($f);

        $avg = function (array $keys) use ($sections) {
            $v = [];
            foreach ($sections as $s) {
                if (in_array($s->section_number, $keys, true) && $s->compliance !== null) {
                    $v[] = (float) $s->compliance;
                }
            }
            return $v ? (int) round(array_sum($v) / count($v)) : 0;
        };

        return ['siting' => $avg($siting), 'operations' => $avg($operations)];
    }

    public static function band(float $pct): string
    {
        if ($pct >= 85) return 'good';
        if ($pct >= 70) return 'fair';
        if ($pct >= 50) return 'weak';
        return 'poor';
    }

    public static function deliberation(float $pct): array
    {
        if ($pct >= 85) return ['Compliant', 'good'];
        if ($pct >= 70) return ['Minor observations', 'fair'];
        if ($pct >= 50) return ['Corrective notice', 'weak'];
        return ['Enforcement action', 'poor'];
    }
    
        /**
     * Premises available for a follow-up.
     *
     * Read from this platform rather than the legacy database: once
     * inspections are being recorded here, a follow-up should attach to
     * the record the officer will actually see.
     *
     * Compliance is taken from the latest inspection, not averaged across
     * visits — a premises that has corrected its faults should show as
     * corrected, not dragged down by the visit that found them.
     */
    public function premisesForFollowUp(string $code, ?string $search = null, int $limit = 15): array
    {
        $q = \App\Models\Entity::query()
            ->where('type_code', $code)
            ->whereNull('deleted_at')
            ->withCount(['inspections' => fn ($i) => $i->where('status', 'completed')])
            ->with(['inspections' => fn ($i) => $i->where('status', 'completed')
                ->latest('inspection_date')->limit(1)]);

        if (filled($search)) {
            $s = '%' . trim($search) . '%';
            $q->where(fn ($w) => $w
                ->where('name', 'like', $s)
                ->orWhere('upi', 'like', $s)
                ->orWhere('owner', 'like', $s)
                ->orWhere('telephone', 'like', $s)
                ->orWhere('email', 'like', $s));
            $limit = 30;
        }

        return $q->orderBy('name')->limit($limit)->get()
            ->map(function ($e) {
                $last = $e->inspections->first();

                return (object) [
                    'entity_id'        => $e->id,
                    'name'             => $e->name,
                    'upi'              => $e->upi,
                    'owner'            => $e->owner,
                    'district'         => $e->district,
                    'sector'           => $e->sector,
                    'telephone'        => $e->telephone,
                    'email'            => $e->email,
                    'inspection_count' => $e->inspections_count,
                    'last_inspection'  => $last?->inspection_date?->format('j M Y'),
                    'compliance'       => $last ? round((float) $last->compliance, 1) : null,
                ];
            })
            ->all();
    }

    /* ==============================================================
       Follow-ups — whether a revisit found the faults corrected
       ============================================================== */

    /**
     * Every return visit in scope, paired with the visit it answers.
     *
     * A follow-up exists to settle one question: did the premises
     * correct what the last visit found? Nothing else on the platform
     * answers it. Compliance per premises reports where a building
     * stands now and is silent about where it stood before anybody
     * wrote to its owner, and a mean over visits cannot tell a
     * building that climbed from 40% to 70% apart from one that slid
     * from 100% to 70%.
     *
     * What counts as a follow-up here is a return visit: a completed
     * inspection of a premises that already had an earlier completed
     * inspection under the same activity. Deliberately not
     * visit_type = 'followup' alone - that flag is set only by the
     * "New Follow-up" button on an inspection's own page, and a second
     * visit recorded from the register instead is still a second visit,
     * with the same before-and-after to report. Which of the two routes
     * was used is kept on each row as $recorded, so a reader can still
     * tell them apart.
     *
     * The baseline is the inspection the follow-up itself names
     * (previous_inspection_id, set by that button), and failing that
     * the latest completed inspection of the same premises and activity
     * before it.
     *
     * One scoping decision worth stating: the filters apply to the
     * follow-up, not to its baseline. The visit that found the faults
     * is by definition earlier, and usually earlier than the quarter
     * being read - scoping both would blank the very comparison this
     * is for.
     */
    public function followUps(array $f = []): array
    {
        $ids = (clone $this->base($f))->pluck('inspections.id');

        if ($ids->isEmpty()) {
            return [];
        }

        $rows = DB::table('inspections as f')
            ->join('entities as e', 'e.id', '=', 'f.entity_id')
            ->whereIn('f.id', $ids)
            ->select(
                'f.id as inspection_id', 'f.entity_id', 'f.type_code', 'f.compliance',
                'f.inspection_date', 'f.inspector_name', 'f.case_reference',
                'f.visit_number', 'f.visit_type', 'f.previous_inspection_id',
                'e.name', 'e.upi', 'e.owner', 'e.telephone',
                'e.district', 'e.sector', 'e.cell'
            )
            ->get();

        if ($rows->isEmpty()) {
            return [];
        }

        /* Every completed visit those premises have had under the same
           activity, unscoped on purpose - see the note above. */
        $history = DB::table('inspections')
            ->whereIn('entity_id', $rows->pluck('entity_id')->unique()->all())
            ->whereIn('type_code', $rows->pluck('type_code')->unique()->all())
            ->whereNull('deleted_at')
            ->where('status', 'completed')
            ->select('id', 'entity_id', 'type_code', 'compliance',
                     'inspection_date', 'visit_type', 'case_reference', 'inspector_name')
            ->get();

        $byId = $history->keyBy('id');

        /* Date order within each premises, so "the visit before this
           one" is simply the last row standing before it. */
        $byPlace = $history
            ->sortBy([['inspection_date', 'asc'], ['id', 'asc']])
            ->groupBy(fn ($r) => $r->entity_id . '|' . $r->type_code);

        $out = [];

        foreach ($rows as $row) {
            $prev = null;

            /* What the follow-up form recorded, where it recorded one.
               A predecessor since deleted is not in $byId, so the
               fallback below answers for it rather than the row
               carrying a baseline nobody can open. */
            if ($row->previous_inspection_id && $byId->has($row->previous_inspection_id)) {
                $prev = $byId[$row->previous_inspection_id];
            }

            if (! $prev) {
                $prev = ($byPlace[$row->entity_id . '|' . $row->type_code] ?? collect())
                    ->filter(fn ($r) => $r->id !== $row->inspection_id
                        && ($r->inspection_date < $row->inspection_date
                            || ($r->inspection_date === $row->inspection_date
                                && $r->id < $row->inspection_id)))
                    ->last();
            }

            /* A premises' first visit answers nothing, so it is not a
               follow-up. */
            if (! $prev) {
                continue;
            }

            $after  = round((float) $row->compliance, 2);
            $before = round((float) $prev->compliance, 2);
            $delta  = round($after - $before, 2);

            $out[] = (object) [
                'inspection_id'  => (int) $row->inspection_id,
                'entity_id'      => (int) $row->entity_id,
                'type_code'      => $row->type_code,
                'name'           => $row->name,
                'upi'            => $row->upi,
                'owner'          => $row->owner,
                'telephone'      => $row->telephone,
                'district'       => $row->district,
                'sector'         => $row->sector,
                'cell'           => $row->cell,

                'date'           => $row->inspection_date,
                'visit_number'   => (int) $row->visit_number,
                'case_reference' => $row->case_reference,
                'inspector_name' => $row->inspector_name,

                /* Recorded through the follow-up form, or a second
                   visit opened from the register. Both are return
                   visits; only the first was filed as one. */
                'recorded'       => $row->visit_type === 'followup',

                'before'         => $before,
                'after'          => $after,
                'delta'          => $delta,
                'baseline_id'    => (int) $prev->id,
                'baseline_date'  => $prev->inspection_date,
                'direction'      => self::movement($delta),
            ];
        }

        /* Newest first, which is the order a reader asks for them in. */
        usort($out, fn ($a, $b) => [$b->date, $b->inspection_id] <=> [$a->date, $a->inspection_id]);

        return $out;
    }

    /**
     * One row per premises that has been revisited: where it started
     * and where it now stands.
     *
     * The visit list answers "what was done"; this answers "which
     * buildings came up and which did not", which is a question about
     * premises and not about visits - a building revisited three times
     * is one building, and its movement is from the visit that found
     * the faults to the last one recorded, not three separate steps.
     *
     * "Where it started" is the baseline of its earliest follow-up in
     * scope, not the earliest inspection on record: if the page is
     * reading this quarter, the comparison a reader is owed is against
     * what stood before the follow-ups they are looking at.
     *
     * Takes the rows followUps() already built rather than asking
     * again - the two must never disagree about what a building did.
     */
    public function followUpMovement(array $followUps): array
    {
        return collect($followUps)
            ->groupBy(fn ($r) => $r->entity_id . '|' . $r->type_code)
            ->map(function ($visits) {
                $ordered = $visits->sortBy([['date', 'asc'], ['inspection_id', 'asc']])->values();
                $first   = $ordered->first();
                $last    = $ordered->last();

                $delta = round($last->after - $first->before, 2);

                return (object) [
                    'entity_id'      => $first->entity_id,
                    'type_code'      => $first->type_code,
                    'name'           => $first->name,
                    'upi'            => $first->upi,
                    'owner'          => $first->owner,
                    'telephone'      => $first->telephone,
                    'district'       => $first->district,
                    'sector'         => $first->sector,
                    'cell'           => $first->cell,

                    'follow_ups'     => $ordered->count(),
                    'before'         => $first->before,
                    'baseline_id'    => $first->baseline_id,
                    'baseline_date'  => $first->baseline_date,

                    'after'          => $last->after,
                    'latest_id'      => $last->inspection_id,
                    'latest_date'    => $last->date,
                    'inspector_name' => $last->inspector_name,

                    'delta'          => $delta,
                    'direction'      => self::movement($delta),
                ];
            })
            /* Biggest gain first, biggest loss last: the buildings that
               responded read at the top, and the ones a letter did
               nothing for are the bottom of the same list rather than a
               second one. */
            ->sortByDesc('delta')
            ->values()
            ->all();
    }

    /**
     * Which way a pair of percentages moved.
     *
     * Compliance is held to two decimal places, so "the same score"
     * has to be a tolerance rather than an equality - a building that
     * scored 66.67 twice did not improve by a hundredth of a point.
     */
    public static function movement(float $delta): string
    {
        if (abs($delta) < 0.01) {
            return 'unchanged';
        }

        return $delta > 0 ? 'improved' : 'declined';
    }

    /**
     * Label, short form and colour for each direction, stated once.
     *
     * The short form is also the value the list's own movement filter
     * matches on, so the pill in a row and the option in the select
     * cannot drift apart - see the follow-up panes.
     */
    public const MOVEMENTS = [
        'improved'  => ['label' => 'Compliance risen',   'short' => 'Risen',     'colour' => '#4CAF50'],
        'unchanged' => ['label' => 'No change',          'short' => 'No change', 'colour' => '#90A4AE'],
        'declined'  => ['label' => 'Compliance reduced', 'short' => 'Reduced',   'colour' => '#E74C3C'],
    ];

    /**
     * What actually changed between two visits, criterion by criterion.
     *
     * A percentage says a building improved; it does not say that the
     * extinguishers were finally fitted and the alarm panel has since
     * stopped working. That is the sentence an officer needs before
     * going back, and the one an owner will argue about - so the
     * follow-up lists carry it.
     *
     * Takes pairs as [key => [earlier inspection id, later one]] and
     * answers under the same keys. Both lists need it over different
     * pairs - a visit against the visit it answers, a building against
     * where it started - so the pairing is the caller's to decide and
     * the comparison is done once here.
     *
     * Three answers come back, not one: what was put right, what was
     * let go, and what still fails at the later visit. The third is a
     * different question from the other two - "what moved" and "what
     * is left to do" are not the same list, and an officer going back
     * needs the second of them.
     *
     * Only scored answers are compared. "Not applicable" is not a
     * finding that was put right or let go, and an unanswered item is
     * not a finding at all.
     *
     * Items are matched by id, and where the two visits were assessed
     * under different checklist versions - which is the ordinary
     * consequence of editing a weight, see ChecklistTemplate - by
     * their wording instead. A criterion whose wording also changed is
     * left out rather than guessed at: there is no honest way to say
     * whether a differently worded requirement is the same one.
     */
    public function answerChanges(array $pairs): array
    {
        if (! $pairs) {
            return [];
        }

        $ids = collect($pairs)->flatten()->filter()->unique()->values();

        $answers = DB::table('inspection_answers as ia')
            ->join('checklist_items as ci', 'ci.id', '=', 'ia.item_id')
            ->whereIn('ia.inspection_id', $ids)
            ->whereIn('ia.status', ['yes', 'no'])
            /* Checklist order, which is the order an inspector read
               them in and the order a report prints them in. */
            ->orderBy('ci.id')
            ->select('ia.inspection_id', 'ia.item_id', 'ia.status',
                     'ci.label', 'ci.item_code', 'ci.is_prohibition')
            ->get()
            ->groupBy('inspection_id');

        $out = [];

        foreach ($pairs as $key => [$fromId, $toId]) {
            $before = $answers->get($fromId) ?? collect();
            $after  = $answers->get($toId) ?? collect();

            /* What still fails at the later visit - the work left to
               do, which is a different question from what moved.
               Taken from that visit alone, so it is answerable even
               where there is nothing to compare against: a premises
               whose first visit scored nothing still has a list of
               what an officer found wrong on the second. */
            $outstanding = $after->reject(fn ($a) => self::complied($a))
                ->pluck('label')->values()->all();

            /* Nothing scored on one side of the pair, and which side
               is the whole of what a reader needs to know.

               This is not a rare case: an inspection where every item
               was marked "not applicable" is completed, carries forty
               answers, and scores nothing at all - possible_score is
               zero, so recalculate() puts compliance at zero too. A
               follow-up then reads as a rise from 0% to whatever it
               scored, against a visit that measured nothing. Naming
               the empty side is what lets somebody see that, and go
               and fix the record rather than believe the rise. */
            if ($before->isEmpty() || $after->isEmpty()) {
                $out[$key] = [
                    'fixed' => [], 'lapsed' => [], 'comparable' => false,
                    'outstanding' => $outstanding,
                    'missing' => match (true) {
                        $before->isEmpty() && $after->isEmpty() => 'both',
                        $before->isEmpty()                      => 'before',
                        default                                 => 'after',
                    },
                ];
                continue;
            }

            $byId   = $before->keyBy('item_id');
            $byWord = $before->keyBy(fn ($a) => self::wording($a->label));

            $fixed = $lapsed = [];

            foreach ($after as $a) {
                $prior = $byId->get($a->item_id) ?? $byWord->get(self::wording($a->label));

                if (! $prior) {
                    continue;
                }

                $now = self::complied($a);

                if (self::complied($prior) === $now) {
                    continue;
                }

                if ($now) {
                    $fixed[] = $a->label;
                } else {
                    $lapsed[] = $a->label;
                }
            }

            $out[$key] = [
                'fixed' => $fixed, 'lapsed' => $lapsed,
                'outstanding' => $outstanding,
                'comparable' => true, 'missing' => null,
            ];
        }

        return $out;
    }

    /**
     * Did this answer comply?
     *
     * The PHP side of the COMPLIED fragment above, and it has to agree
     * with it: a prohibition item asks whether something forbidden is
     * present, so "no" is the compliant answer.
     */
    private static function complied(object $answer): bool
    {
        return $answer->is_prohibition
            ? $answer->status === 'no'
            : $answer->status === 'yes';
    }

    /**
     * A criterion's wording, as an identity.
     *
     * Case and spacing are presentation; the requirement is the words.
     * Used only to pair the same criterion across two checklist
     * versions where the item ids no longer match.
     */
    private static function wording(?string $label): string
    {
        return preg_replace('/\s+/', ' ', mb_strtolower(trim((string) $label)));
    }
}
