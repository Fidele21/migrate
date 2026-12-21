<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\Inspection;
use App\Models\User;
use App\Services\TypeSummary;
use Database\Seeders\BuildingChecklistV2Seeder;
use Database\Seeders\ConstructionChecklistSeeder;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\FaultScheduleSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Summary — the unit's own summary sheet on screen: a card per
 * activity, then one table per inspection type, each read through its
 * own named findings and broken down by place.
 *
 * What is asserted here is the one thing the panel exists for: that a
 * figure and the list it opens are the same set. The unit works from
 * these counts — "thirty-one without permit" becomes thirty-one site
 * visits — so a number that does not match its own rows is worse than
 * no number at all.
 *
 * See TypeSummary and dashboard/partials/summary-panel.
 */
class ExecutiveSummaryPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FaultScheduleSeeder::class);
    }

    private function mayor(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Lord Mayor');

        return $user->fresh();
    }

    private function site(string $name, string $district = 'Gasabo', string $sector = 'Remera'): Entity
    {
        return Entity::create([
            'type_code' => 'BUILDING',
            'name'      => $name,
            'district'  => $district,
            'sector'    => $sector,
            'cell'      => $sector . ' Centre',
            'latitude'  => -1.9706,
            'longitude' => 30.1044,
        ]);
    }

    /**
     * One completed inspection, with whatever faults, failed checklist
     * questions and decision it is to carry.
     */
    private function visit(Entity $site, float $compliance, array $options = []): Inspection
    {
        $officer = User::factory()->create(['is_active' => true]);
        $officer->assignRole('Inspector');

        $inspection = Inspection::create(array_merge([
            'entity_id'       => $site->id,
            'type_code'       => 'construction',
            'stage'           => 'superstructure',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'district_id'     => District::where('name', $site->district)->value('id'),
            'status'          => 'completed',
            'compliance'      => $compliance,
            'decision'        => $options['decision'] ?? null,
        ], $options['overrides'] ?? []));

        foreach ($options['faults'] ?? [] as $code) {
            DB::table('inspection_faults')->insert([
                'inspection_id' => $inspection->id,
                'fault_id'      => Fault::where('type_code', 'construction')
                                        ->where('code', $code)->value('id'),
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        /* A failed checklist question, by the code the seeder publishes
           it under - which is what TypeSummary matches on, never the
           item's database id. */
        foreach ($options['failed'] ?? [] as $itemCode) {
            DB::table('inspection_answers')->insert([
                'inspection_id' => $inspection->id,
                'item_id'       => $this->itemId($inspection->type_code, $itemCode),
                'status'        => 'no',
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        foreach ($options['answered'] ?? [] as $itemCode) {
            DB::table('inspection_answers')->insert([
                'inspection_id' => $inspection->id,
                'item_id'       => $this->itemId($inspection->type_code, $itemCode),
                'status'        => 'yes',
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        foreach ($options['na'] ?? [] as $itemCode) {
            DB::table('inspection_answers')->insert([
                'inspection_id' => $inspection->id,
                'item_id'       => $this->itemId($inspection->type_code, $itemCode),
                'status'        => 'na',
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        return $inspection;
    }

    private function itemId(string $type, string $itemCode): int
    {
        return DB::table('checklist_items')
            ->join('checklist_sections', 'checklist_sections.id', '=', 'checklist_items.section_id')
            ->join('checklist_templates', 'checklist_templates.id', '=', 'checklist_sections.template_id')
            ->where('checklist_templates.type_code', $type)
            ->where('checklist_items.item_code', $itemCode)
            ->value('checklist_items.id');
    }

    private function table(array $query = [], string $key = 'construction_super'): array
    {
        $this->actingAs($this->mayor());

        return app(TypeSummary::class)->table($query, $key);
    }

    /** One row of a table, by its place; null is the "All" row. */
    private function row(array $table, ?string $place = null): array
    {
        return collect($table['rows'])->firstWhere('place', $place);
    }

    private function figure(array $table, string $column, ?string $place = null): int
    {
        return collect($this->row($table, $place)['figures'])->firstWhere('name', $column)['count'];
    }

    /** The Summary panel as the frame fetches it. */
    private function panel(array $query = []): string
    {
        return $this->actingAs($this->mayor())
            ->get(route('dashboard.list', ['pane' => 'summary-panel'] + $query))
            ->assertOk()->getContent();
    }

    /* ==============================================================
       The tile and the shell
       ============================================================== */

    public function test_the_tile_is_named_summary_and_opens_a_fetched_panel(): void
    {
        $this->visit($this->site('A SITE'), 60);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('<span>Summary</span>', $html);

        /* Named plainly. "The Summary" read as a proper noun on a row of
           tiles whose every other label is the thing it counts. */
        $this->assertStringNotContainsString('<span>The Summary</span>', $html);
        $this->assertStringContainsString('data-chart="list-summary"', $html);
        $this->assertStringContainsString(
            'data-src="' . route('dashboard.list', ['pane' => 'summary-panel']), $html
        );

        /* The name it used to carry is gone, not merely joined. */
        $this->assertStringNotContainsString('Activities with work', $html);
        $this->assertStringNotContainsString('id="list-activities"', $html);

        /* And the panel's own weight is not carried by the page: the
           shell is empty until somebody asks for it. */
        $this->assertStringNotContainsString('Ongoing construction (Superstructure)', $html);
    }

    /* ==============================================================
       The sheet itself
       ============================================================== */

    /** Every table of the unit's sheet, under the unit's own headings. */
    public function test_the_panel_carries_every_table_of_the_summary_sheet(): void
    {
        $this->visit($this->site('A SITE'), 60);

        $panel = $this->panel();

        foreach ([
            'Ongoing construction (Superstructure)',
            'Occupied Building',
            'Petrol Station',
            'Desk Review',
            'Foundation Inspection (Substructure)',
        ] as $heading) {
            $this->assertStringContainsString($heading, $panel);
        }
    }

    /** The construction table's columns, in the unit's own words. */
    public function test_the_construction_table_carries_the_columns_the_sheet_asks_for(): void
    {
        $this->visit($this->site('A SITE'), 60);

        $panel = $this->panel();

        foreach ([
            'Total Inspection', 'Comply', 'Non Comply', 'Expired Permit', 'Without permit',
            'Without foundation Inspection', 'Deviation', 'No Insurance',
            'Without occupation permit', 'Without contractor or supervisor',
            'Removal (full or partially)',
        ] as $column) {
            $this->assertStringContainsString($column, $panel);
        }
    }

    /** And the building table's, which are its own and not construction's. */
    public function test_the_building_table_carries_its_own_columns(): void
    {
        $this->visit($this->site('A BUILDING'), 60,
            ['overrides' => ['type_code' => 'building', 'stage' => null]]);

        $panel = $this->panel();

        foreach ([
            'No Electrical Certificate', 'No Lightning Arrester',
            'Incompliance with fire safety', 'Incompliance with security',
            'With Elevator', 'Incompliance PWDs facilities',
        ] as $column) {
            $this->assertStringContainsString($column, $panel);
        }
    }

    /**
     * The two construction stages are two tables, never one. Foundation
     * work is finished and buried before superstructure begins, so a
     * visit is one or the other and the unit reads them apart.
     */
    public function test_the_two_construction_stages_are_counted_apart(): void
    {
        $this->visit($this->site('SUPER A'), 60);
        $this->visit($this->site('SUPER B'), 60);
        $this->visit($this->site('SUB A'), 60, ['overrides' => ['stage' => 'substructure']]);

        $this->assertSame(2, $this->table()['total']);
        $this->assertSame(1, $this->table([], 'construction_sub')['total']);
    }

    /* ==============================================================
       What each column counts
       ============================================================== */

    /**
     * Each named finding on the construction table is counted from the
     * fault recorded against the visit, not from the checklist mark. A
     * site scoring badly on "permit valid and not expired" has not been
     * found to be building on an expired permit; fault 10 is the City
     * saying so.
     */
    public function test_each_construction_column_counts_the_faults_it_stands_for(): void
    {
        $this->visit($this->site('EXPIRED'), 60, ['faults' => ['10']]);
        $this->visit($this->site('NO PERMIT'), 60, ['faults' => ['1']]);
        $this->visit($this->site('NO PERMIT TOO'), 60, ['faults' => ['3']]);
        $this->visit($this->site('NO FOUNDATION'), 60, ['faults' => ['4']]);
        $this->visit($this->site('DEVIATED'), 60, ['faults' => ['13']]);
        $this->visit($this->site('UNINSURED'), 60, ['faults' => ['16']]);
        $this->visit($this->site('OCCUPIED'), 60, ['faults' => ['5']]);
        $this->visit($this->site('NOBODY IN CHARGE'), 60, ['faults' => ['9']]);
        $this->visit($this->site('CLEAN'), 99);

        $table = $this->table();

        $this->assertSame(9, $table['total']);
        $this->assertSame(1, $this->figure($table, 'expired_permit'));
        $this->assertSame(2, $this->figure($table, 'without_permit'));
        $this->assertSame(1, $this->figure($table, 'without_foundation'));
        $this->assertSame(1, $this->figure($table, 'deviation'));
        $this->assertSame(1, $this->figure($table, 'no_insurance'));
        $this->assertSame(1, $this->figure($table, 'without_occupation'));
        $this->assertSame(1, $this->figure($table, 'without_contractor'));
    }

    /**
     * The building and petrol columns mostly have no fault to read:
     * there is no contravention in the schedule for a missing lightning
     * arrester, and the checklist asks about one directly. Those
     * columns count the question the premises failed, matched by the
     * code its seeder publishes rather than by the item's database id —
     * a checklist is re-seeded as it is revised, which gives every
     * question a new id while its code stays put.
     */
    public function test_building_columns_count_the_checklist_questions_they_name(): void
    {
        $this->seed(BuildingChecklistV2Seeder::class);

        $building = ['overrides' => ['type_code' => 'building', 'stage' => null]];

        $this->visit($this->site('NO EARTH'), 60, $building + ['failed' => ['3.2']]);
        $this->visit($this->site('NO CERT'), 60, $building + ['failed' => ['3.1']]);
        $this->visit($this->site('NO PWD'), 60, $building + ['failed' => ['2.17']]);
        $this->visit($this->site('FINE BUILDING'), 99, $building);

        $table = $this->table([], 'building');

        $this->assertSame(4, $table['total']);
        $this->assertSame(1, $this->figure($table, 'no_lightning'));
        $this->assertSame(1, $this->figure($table, 'no_electrical_cert'));
        $this->assertSame(1, $this->figure($table, 'pwd'));
    }

    /**
     * "With Elevator" is a property of the building, not a failing. The
     * lift questions are answered where there is a lift and marked not
     * applicable where there is not, so "answered at all" is the
     * question "does this building have one".
     */
    public function test_with_elevator_counts_the_buildings_that_have_one(): void
    {
        $this->seed(BuildingChecklistV2Seeder::class);

        $building = ['overrides' => ['type_code' => 'building', 'stage' => null]];

        $this->visit($this->site('HAS A LIFT'), 90, $building + ['answered' => ['3.5', '3.6']]);
        $this->visit($this->site('LIFT, AND IT FAILED'), 90, $building + ['failed' => ['3.5']]);
        $this->visit($this->site('NO LIFT'), 90, $building + ['na' => ['3.5', '3.6']]);

        $this->assertSame(2, $this->figure($this->table([], 'building'), 'with_elevator'));
    }

    /**
     * A column standing for several sources counts the premises once.
     * Three ways of starting without a permit are one question to the
     * reader of this row.
     */
    public function test_a_premises_flagged_twice_in_one_column_is_counted_once(): void
    {
        $this->visit($this->site('TWICE FLAGGED'), 60, ['faults' => ['1', '2', '3']]);

        $this->assertSame(1, $this->figure($this->table(), 'without_permit'));
    }

    /**
     * Where a column names both a fault and a checklist question, a
     * premises caught by either is counted, and counted once.
     */
    public function test_a_column_naming_both_sources_counts_either_once(): void
    {
        $this->seed(BuildingChecklistV2Seeder::class);

        $building = ['overrides' => ['type_code' => 'building', 'stage' => null]];

        $this->visit($this->site('BY FAULT'), 60, $building + ['faults' => ['14']]);
        $this->visit($this->site('BY CHECKLIST'), 60, $building + ['failed' => ['2.1']]);
        $this->visit($this->site('BY BOTH'), 60, $building + ['faults' => ['14'], 'failed' => ['2.1']]);
        $this->visit($this->site('BY NEITHER'), 99, $building);

        $this->assertSame(3, $this->figure($this->table([], 'building'), 'fire_safety'));
    }

    /* ==============================================================
       The verdict columns
       ============================================================== */

    /**
     * Comply and Non Comply partition the scope: they add to the total
     * and nothing is in both. Comply is Inspection::isCompliant()
     * exactly — the team's decision where they made one, the score
     * where they did not — so the panel and the inspection record can
     * never disagree about a single visit.
     */
    public function test_comply_and_non_comply_partition_the_total(): void
    {
        $this->visit($this->site('BY SCORE'), 99);
        $this->visit($this->site('BY SCORE TOO'), 97.9);
        $this->visit($this->site('DECIDED COMPLIANT'), 40, ['decision' => [Inspection::DECISION_COMPLIANT]]);

        /* Compliant must stand alone: chosen alongside a fine, it is
           not a compliant premises. */
        $this->visit($this->site('COMPLIANT AND FINED'), 99, [
            'decision' => [Inspection::DECISION_COMPLIANT, Inspection::DECISION_FINE],
        ]);

        $table = $this->table();

        $this->assertSame(4, $table['total']);
        $this->assertSame(2, $this->figure($table, 'comply'));
        $this->assertSame(2, $this->figure($table, 'not_comply'));
        $this->assertSame(
            $table['total'],
            $this->figure($table, 'comply') + $this->figure($table, 'not_comply')
        );
    }

    /**
     * Foundation work is the one table read three ways. Nothing in the
     * platform records "partially", so it is taken from the score
     * against the thresholds the rest of the platform already
     * enforces — and the three still add to the total.
     */
    public function test_the_substructure_table_splits_three_ways_and_still_adds_up(): void
    {
        $sub = ['overrides' => ['stage' => 'substructure']];

        $this->visit($this->site('COMPLIANT'), 99, $sub);
        $this->visit($this->site('MIDDLING'), 70, $sub);
        $this->visit($this->site('JUST ABOVE HALF'), 50, $sub);
        $this->visit($this->site('BELOW HALF'), 49.9, $sub);
        $this->visit($this->site('DECIDED REMOVAL'), 80,
            $sub + ['decision' => [Inspection::DECISION_REMOVAL]]);

        $table = $this->table([], 'construction_sub');

        $this->assertSame(5, $table['total']);
        $this->assertSame(1, $this->figure($table, 'comply'));
        $this->assertSame(2, $this->figure($table, 'partial'));

        /* Below half, and the one decided for removal whatever it
           scored. */
        $this->assertSame(2, $this->figure($table, 'not_comply'));

        $this->assertSame($table['total'],
            $this->figure($table, 'comply')
            + $this->figure($table, 'partial')
            + $this->figure($table, 'not_comply'));
    }

    /** Removal is the decision the team recorded, however it was reached. */
    public function test_removal_counts_the_recorded_decision(): void
    {
        $this->visit($this->site('TO BE REMOVED'), 30, [
            'decision' => [Inspection::DECISION_FINE, Inspection::DECISION_REMOVAL],
        ]);
        $this->visit($this->site('FINED ONLY'), 30, ['decision' => [Inspection::DECISION_FINE]]);

        $this->assertSame(1, $this->figure($this->table(), 'removal'));
    }

    /* ==============================================================
       Place, and the filters
       ============================================================== */

    /**
     * A row per place, with "All" above them. City-wide the places are
     * districts; inside one district they are its sectors — a reader
     * who has narrowed to Gasabo is not asking to be shown Gasabo on
     * one line, they are asking what is happening inside it.
     */
    public function test_the_rows_are_places_and_follow_how_far_the_page_is_narrowed(): void
    {
        $this->visit($this->site('IN GASABO', 'Gasabo', 'Remera'), 60, ['faults' => ['1']]);
        $this->visit($this->site('IN GASABO TOO', 'Gasabo', 'Kimironko'), 99);
        $this->visit($this->site('IN KICUKIRO', 'Kicukiro', 'Gahanga'), 60, ['faults' => ['1']]);

        $city = $this->table();

        $this->assertSame('District', $city['levelLabel']);
        $this->assertSame(['All', 'Gasabo', 'Kicukiro'], collect($city['rows'])->pluck('label')->all());

        /* The "All" row is the whole scope, and each place row only
           its own. */
        $this->assertSame(3, $this->figure($city, 'total'));
        $this->assertSame(2, $this->figure($city, 'total', 'Gasabo'));
        $this->assertSame(1, $this->figure($city, 'without_permit', 'Gasabo'));
        $this->assertSame(1, $this->figure($city, 'total', 'Kicukiro'));

        /* Narrowed to one district, the rows become its sectors. */
        $gasabo = $this->table(['district' => 'Gasabo']);

        $this->assertSame('Sector', $gasabo['levelLabel']);
        $this->assertSame(['All', 'Kimironko', 'Remera'], collect($gasabo['rows'])->pluck('label')->all());
        $this->assertSame(2, $this->figure($gasabo, 'total'));
    }

    /**
     * The scope the panel is read under is the scope the figures are
     * counted under — a draft is not an inspection, and neither is a
     * deleted one, one outside the district, or one outside the dates.
     */
    public function test_the_figures_answer_to_every_filter(): void
    {
        $this->visit($this->site('GASABO SITE', 'Gasabo'), 60, ['faults' => ['1']]);
        $this->visit($this->site('KICUKIRO SITE', 'Kicukiro'), 60, ['faults' => ['1']]);
        $this->visit($this->site('LAST YEAR', 'Gasabo'), 60, [
            'overrides' => ['inspection_date' => now()->subYear()->toDateString()],
        ]);
        $this->visit($this->site('STILL A DRAFT'), 60, ['overrides' => ['status' => 'draft']]);
        $this->visit($this->site('DELETED'), 60)->delete();

        $this->assertSame(3, $this->table()['total']);
        $this->assertSame(2, $this->table(['district' => 'Gasabo'])['total']);
        $this->assertSame(1, $this->table(['sector' => 'Remera', 'district' => 'Kicukiro'])['total']);
        $this->assertSame(2, $this->table(['from' => now()->subMonth()->toDateString()])['total']);
    }

    /** The filter row offers every scope the panel answers to. */
    public function test_the_panel_carries_its_own_filter_row(): void
    {
        $this->visit($this->site('A SITE'), 60);

        $panel = $this->panel();

        foreach (['name="type"', 'name="district"', 'name="sector"',
                  'name="cell"', 'name="from"', 'name="to"'] as $control) {
            $this->assertStringContainsString($control, $panel);
        }

        /* And it re-fetches itself rather than reloading the page. */
        $this->assertStringContainsString(
            'data-src="' . route('dashboard.list', ['pane' => 'summary-panel']), $panel
        );
    }

    /* ==============================================================
       The cards
       ============================================================== */

    /**
     * A card per activity, counting visits, read before any one type's
     * findings. An activity with nothing in scope still gets a card
     * reading zero — leaving it out makes a reader wonder whether it
     * was asked.
     */
    public function test_every_activity_gets_a_card_counting_its_visits(): void
    {
        $this->visit($this->site('SITE ONE'), 60);
        $this->visit($this->site('SITE TWO'), 60);
        $this->visit($this->site('A BUILDING'), 60,
            ['overrides' => ['type_code' => 'building', 'stage' => null]]);

        $cards = collect(app(TypeSummary::class)->cards([], [
            'construction' => 'Ongoing Construction',
            'building'     => 'Occupied Building',
            'petrol'       => 'Petrol Station',
        ]))->keyBy('code');

        $this->assertSame(2, $cards['construction']['count']);
        $this->assertSame(1, $cards['building']['count']);
        $this->assertSame(0, $cards['petrol']['count']);

        $panel = $this->panel();
        $this->assertStringContainsString('Every activity', $panel);
        $this->assertStringContainsString('class="sum-card', $panel);
    }

    /**
     * The cards count every activity whatever the panel is narrowed to:
     * they are the reader's way back out, and a row of cards showing
     * only the activity already chosen would be a row of one card.
     */
    public function test_the_cards_still_count_every_activity_when_one_is_chosen(): void
    {
        $this->visit($this->site('A SITE'), 60);
        $this->visit($this->site('A BUILDING'), 60,
            ['overrides' => ['type_code' => 'building', 'stage' => null]]);

        $cards = collect(app(TypeSummary::class)->cards(
            ['type' => 'construction'],
            ['construction' => 'Ongoing Construction', 'building' => 'Occupied Building']
        ))->keyBy('code');

        $this->assertSame(1, $cards['construction']['count']);
        $this->assertSame(1, $cards['building']['count']);
    }

    /** Narrowed to an activity, only that activity's tables are drawn. */
    public function test_choosing_an_activity_narrows_the_tables_to_it(): void
    {
        $this->visit($this->site('A SITE'), 60);

        /* Asserted on the table markers rather than on the headings:
           the cards above still name every activity, because they are
           the way back out to the others. */
        $panel = $this->panel(['type' => 'building']);

        $this->assertStringContainsString('data-table="building"', $panel);
        $this->assertStringNotContainsString('data-table="construction_super"', $panel);

        /* Construction has two tables and both are its own. */
        $construction = $this->panel(['type' => 'construction']);

        $this->assertStringContainsString('data-table="construction_super"', $construction);
        $this->assertStringContainsString('data-table="construction_sub"', $construction);
        $this->assertStringNotContainsString('data-table="petrol"', $construction);
    }

    /* ==============================================================
       Opening a figure
       ============================================================== */

    /** The point of the whole panel: every figure opens exactly the rows it counted. */
    public function test_every_figure_opens_exactly_the_rows_it_counted(): void
    {
        $this->visit($this->site('EXPIRED SITE', 'Gasabo'), 60, ['faults' => ['10']]);
        $this->visit($this->site('UNPERMITTED SITE', 'Gasabo'), 44, ['faults' => ['1', '16']]);
        $this->visit($this->site('CLEAN SITE', 'Kicukiro'), 99);

        $table = $this->table();

        foreach ($table['columns'] as $col) {
            foreach ([null, 'Gasabo', 'Kicukiro'] as $place) {
                $rows = $this->actingAs($this->mayor())
                    ->get(route('dashboard.list', array_filter([
                        'pane'  => 'summary',
                        'for'   => 'construction_super',
                        'col'   => $col['name'],
                        'place' => $place,
                    ])))
                    ->assertOk()
                    ->getContent();

                $this->assertSame(
                    $this->figure($table, $col['name'], $place),
                    substr_count($rows, '<tr class="rowclick"'),
                    $col['label'] . ' at ' . ($place ?? 'All')
                        . ' opened a list that does not match its own figure'
                );
            }
        }

        /* And the rows are the right ones, not merely the right number. */
        $expired = $this->actingAs($this->mayor())
            ->get(route('dashboard.list', [
                'pane' => 'summary', 'for' => 'construction_super', 'col' => 'expired_permit',
            ]))->assertOk()->getContent();

        $this->assertStringContainsString('EXPIRED SITE', $expired);
        $this->assertStringNotContainsString('UNPERMITTED SITE', $expired);
    }

    /** A figure that counted nothing is a zero, not a link to an empty panel. */
    public function test_a_column_with_nothing_in_it_is_not_offered_as_a_link(): void
    {
        $this->visit($this->site('A CLEAN SITE'), 99);

        $panel = $this->panel();

        $this->assertStringContainsString('<span class="sum-nil">0</span>', $panel);
    }

    /**
     * An invented table or column is a 404 and not an empty list. A
     * figure that opens nothing is a bug, and the panel has to say so
     * for it to be found.
     */
    public function test_an_unknown_table_or_column_is_not_served(): void
    {
        foreach ([
            ['for' => 'construction_super', 'col' => 'invented'],
            ['for' => 'no_such_table',      'col' => 'total'],
            ['for' => 'construction_super'],
            [],
        ] as $query) {
            $this->actingAs($this->mayor())
                ->get(route('dashboard.list', ['pane' => 'summary'] + $query))
                ->assertNotFound();
        }
    }

    /**
     * The panel is the dashboard's own data and may not become a way
     * around who the dashboard is for.
     */
    public function test_an_officer_may_not_open_the_summary(): void
    {
        $officer = User::factory()->create(['is_active' => true]);
        $officer->assignRole('Inspector');

        foreach (['summary-panel', 'summary'] as $pane) {
            $this->actingAs($officer)
                ->get(route('dashboard.list', [
                    'pane' => $pane, 'for' => 'construction_super', 'col' => 'total',
                ]))
                ->assertForbidden();
        }
    }

    /* ==============================================================
       Taking it away
       ============================================================== */

    /**
     * The whole sheet as one file, each table under its own heading.
     * No two tables share a set of columns, so they cannot be stacked
     * into one — and five downloads to collate by hand is not an
     * export.
     */
    public function test_the_summary_exports_as_one_file_of_several_tables(): void
    {
        $payload = [
            'title'    => 'Inspection Summary',
            'note'     => 'All districts',
            'sections' => [
                [
                    'heading' => 'Ongoing construction (Superstructure)',
                    'cols'    => ['District', 'Total Inspection', 'Comply'],
                    'rows'    => [['All', '4', ['t' => '1', 'c' => 'good']]],
                ],
                [
                    'heading' => 'Occupied Building',
                    'cols'    => ['District', 'Total Inspection', 'With Elevator'],
                    'rows'    => [['All', '2', '1']],
                ],
            ],
        ];

        foreach (['excel', 'word', 'pdf'] as $format) {
            $response = $this->actingAs($this->mayor())
                ->post(route('dashboard.export', ['format' => $format]), $payload)
                ->assertOk();

            $this->assertNotSame('', $response->getContent(),
                'the ' . $format . ' export came back empty');
        }

        /* The spreadsheet is the one whose contents can be read back
           plainly - both headings and both tables are in it. */
        $csv = $this->actingAs($this->mayor())
            ->post(route('dashboard.export', ['format' => 'excel']), $payload)
            ->getContent();

        $this->assertStringContainsString('Ongoing construction (Superstructure)', $csv);
        $this->assertStringContainsString('Occupied Building', $csv);
        $this->assertStringContainsString('With Elevator', $csv);
    }

    /** A single-table panel still exports exactly as it always did. */
    public function test_a_plain_list_still_exports_as_one_table(): void
    {
        $csv = $this->actingAs($this->mayor())
            ->post(route('dashboard.export', ['format' => 'excel']), [
                'title' => 'Inspections',
                'cols'  => ['Case reference', 'Premises'],
                'rows'  => [['COK/001', 'A SITE']],
            ])
            ->assertOk()->getContent();

        $this->assertStringContainsString('Case reference', $csv);
        $this->assertStringContainsString('A SITE', $csv);
    }
}
