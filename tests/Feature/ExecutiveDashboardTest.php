<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Mayors and the DEA: what is owed, what is dangerous, and where
 * it is - the city's own picture, not the checklist a Director works
 * from. See DashboardController::executive().
 */
class ExecutiveDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function mayor(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Lord Mayor');

        return $user->fresh();
    }

    private function dea(string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('DEA');

        return $user->fresh();
    }

    private function officer(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function entity(array $overrides = []): Entity
    {
        return Entity::create(array_merge([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
            'latitude'  => -1.9706,
            'longitude' => 30.1044,
        ], $overrides));
    }

    private function inspection(Entity $entity, array $overrides = []): Inspection
    {
        $officer = $this->officer();

        return Inspection::create(array_merge([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'district_id'     => $entity->district_id,
            'status'          => 'completed',
            'compliance'      => 80,
        ], $overrides));
    }

    private function fine(Entity $entity, array $overrides = []): Fine
    {
        $officer = $this->officer();

        return Fine::create(array_merge([
            'entity_id'   => $entity->id,
            'status'      => Fine::CONFIRMED,
            'amount'      => 500000,
            'amount_paid' => 0,
            'currency'    => 'RWF',
            'reason'      => 'Non-compliance',
            'proposed_by' => $officer->id,
            'proposed_at' => now(),
            'confirmed_by' => $officer->id,
            'confirmed_at' => now(),
            'due_date'    => now()->subDays(5),
        ], $overrides));
    }

    public function test_a_mayor_sees_the_executive_dashboard_city_wide(): void
    {
        $this->inspection($this->entity(['district' => 'Gasabo']));
        $this->inspection($this->entity(['district' => 'Kicukiro']));

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Compliance by activity', $html);
        $this->assertStringContainsString('By district', $html);
        $this->assertStringContainsString('Danger catches', $html);
        $this->assertStringContainsString('Petrol stations', $html);
        $this->assertStringContainsString('What is owed', $html);
    }

    /**
     * The one figure this page must never show: a mean across every
     * activity at once. Occupied buildings and petrol stations are
     * scored against different checklists, so the average of the two
     * describes nothing.
     */
    public function test_no_mean_compliance_is_shown_across_mixed_activities(): void
    {
        $this->inspection($this->entity(), ['type_code' => 'building', 'compliance' => 40]);
        $this->inspection($this->entity(), ['type_code' => 'petrol', 'compliance' => 90]);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        /* Each activity reports its own mean... */
        $this->assertStringContainsString('Compliance by activity', $html);

        /* ...and the headline tiles carry volume and risk instead of an
           average of the two checklists. The percentage tile is the one
           tile carrying a "%" suffix, so its absence is the claim. */
        $this->assertStringNotContainsString('data-suffix="%"', $html);
        $this->assertStringContainsString('<span>Activities with work</span>', $html);
    }

    /** Choosing one activity narrows the whole page, mean included. */
    public function test_choosing_an_activity_narrows_the_page_and_gives_it_a_mean(): void
    {
        $this->inspection($this->entity(['name' => 'A BUILDING']), ['type_code' => 'building', 'compliance' => 40]);
        $this->inspection($this->entity(['name' => 'A STATION']), ['type_code' => 'petrol', 'compliance' => 90]);

        $html = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('<span>Mean compliance</span>', $html);
        $this->assertStringContainsString('A STATION', $html);
        $this->assertStringNotContainsString('A BUILDING', $html);
    }

    /** An activity nobody offers is ignored rather than emptying the city. */
    public function test_an_unknown_activity_falls_back_to_all_of_them(): void
    {
        $this->inspection($this->entity(['name' => 'STILL HERE']));

        $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'invented_activity']))
            ->assertOk()
            ->assertSee('STILL HERE')
            ->assertSee('All activities');
    }

    public function test_the_dea_is_scoped_to_their_own_district(): void
    {
        $this->inspection($this->entity(['name' => 'IN KICUKIRO', 'district' => 'Kicukiro']));
        $this->inspection($this->entity(['name' => 'IN GASABO', 'district' => 'Gasabo']));

        $html = $this->actingAs($this->dea('KICUKIRO'))->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('IN KICUKIRO', $html);
        $this->assertStringNotContainsString('IN GASABO', $html);

        /* Bound to their own district - the district select offered
           to a city-wide viewer is not offered here at all. */
        $this->assertStringNotContainsString('name="district" id="district"><option value="">All districts"', $html);
    }

    public function test_an_overdue_fine_is_counted_and_shown(): void
    {
        $entity = $this->entity();
        $this->inspection($entity);
        $this->fine($entity, ['due_date' => now()->subDays(10)]);

        $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('RWF outstanding')
            ->assertSee('500,000');
    }

    public function test_a_premises_below_fifty_percent_is_a_danger_catch(): void
    {
        $entity = $this->entity(['name' => 'FAILING PLACE']);
        $this->inspection($entity, ['compliance' => 32]);

        $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('FAILING PLACE');
    }

    /** A petrol station sited against the rules is a danger catch whatever its score. */
    public function test_a_petrol_siting_violation_is_caught_regardless_of_score(): void
    {
        $entity     = $this->entity(['name' => 'RISKY FUEL STOP', 'type_code' => 'PETROL']);
        $inspection = $this->inspection($entity, ['type_code' => 'petrol', 'compliance' => 95]);
        $this->givePetrolSitingViolation($inspection);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('RISKY FUEL STOP', $html);
        $this->assertStringContainsString('Siting violations', $html);
    }

    public function test_the_map_marks_a_premises_with_an_outstanding_fine(): void
    {
        $entity = $this->entity();
        $this->inspection($entity);
        $this->fine($entity);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Fine outstanding', $html);
    }

    public function test_an_empty_scope_shows_no_data_rather_than_an_error(): void
    {
        $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Nothing completed in this scope');
    }

    /**
     * A snapshot dashboard holds figures, not rows - the fine behind
     * the "RWF outstanding" total is opened through the Fines register
     * link, not a table embedded in the page.
     */
    public function test_the_fines_figure_links_to_the_register_rather_than_listing_rows(): void
    {
        $entity = $this->entity(['name' => 'FINED PREMISES']);
        $this->inspection($entity);
        $this->fine($entity, ['amount' => 750000, 'reference' => 'PF/9/abc']);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('RWF outstanding')
            ->assertSee(route('fine.index'), false)
            ->getContent();

        $this->assertStringNotContainsString('PF/9/abc', $html);
    }

    /**
     * A fine stands against a premises, and some came off paper with no
     * inspection at all - so narrowing by activity must not quietly
     * drop them from what the city is owed.
     */
    public function test_fines_are_not_narrowed_by_the_chosen_activity(): void
    {
        $entity = $this->entity();
        $this->inspection($entity, ['type_code' => 'building']);
        $this->fine($entity, ['amount' => 640000]);

        $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol']))
            ->assertOk()
            ->assertSee('640,000');
    }

    /* ==============================================================
       More charts, each with its own full view
       ============================================================== */

    /** Every chart on the page offers its own full-view button. */
    public function test_every_chart_offers_a_full_view_button(): void
    {
        $this->inspection($this->entity(['district' => 'Gasabo']));
        $this->inspection($this->entity(['district' => 'Kicukiro']));

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('chart-expand', $html);
        $this->assertStringContainsString('data-chart="cTypes"', $html);
        $this->assertStringContainsString('data-chart="cDistrict"', $html);
        $this->assertStringContainsString('data-chart="cTrend"', $html);

        /* The frame itself appears once, not once per chart - every
           button opens the same shared frame. */
        $this->assertSame(1, substr_count($html, 'id="chart-modal"'));
    }

    public function test_the_trend_chart_covers_the_last_six_months(): void
    {
        $entity = $this->entity();
        $this->inspection($entity, ['inspection_date' => now()->toDateString()]);
        $this->inspection($this->entity(), ['inspection_date' => now()->subMonths(2)->toDateString()]);

        $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Trend')
            ->assertSee('data-chart="cTrend"', false);
    }

    /** Within one district, sectors are broken out and each is clickable. */
    public function test_sectors_appear_once_a_district_is_in_scope(): void
    {
        $this->inspection($this->entity(['district' => 'Kicukiro', 'sector' => 'Gahanga']));
        $this->inspection($this->entity(['district' => 'Kicukiro', 'sector' => 'Niboye']));

        /* City-wide, with no district chosen, sectors are not offered -
           a sector name on its own cannot be placed in one district. */
        $wide = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();
        $this->assertStringNotContainsString('data-chart="cSectors"', $wide);

        /* Narrowed to a district, the sector breakdown appears. */
        $narrow = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['district' => 'Kicukiro']))
            ->assertOk()->getContent();
        $this->assertStringContainsString('data-chart="cSectors"', $narrow);
        $this->assertStringContainsString('Gahanga', $narrow);
        $this->assertStringContainsString('Niboye', $narrow);
    }

    /** The DEA's own, single district offers the same sector breakdown. */
    public function test_the_dea_sees_their_own_sector_breakdown(): void
    {
        $this->inspection($this->entity(['district' => 'Kicukiro', 'sector' => 'Gahanga']));

        $this->actingAs($this->dea('KICUKIRO'))->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-chart="cSectors"', false)
            ->assertSee('Gahanga');
    }

    /**
     * Grouped in PHP, not with MySQL's own DATE_FORMAT() - which does
     * not exist on the SQLite connection this very test runs on. A
     * month with nothing recorded still appears, at zero, rather than
     * leaving a silent gap in the trend.
     */
    public function test_monthly_trend_includes_an_empty_month_and_means_only_its_own_scores(): void
    {
        $this->inspection($this->entity(), ['inspection_date' => now()->toDateString(), 'compliance' => 60]);
        $this->inspection($this->entity(), ['inspection_date' => now()->toDateString(), 'compliance' => 80]);
        // Nothing recorded one month back - that bucket must still appear, at zero.

        $rows = app(\App\Services\InspectionStats::class)->monthlyTrend([], 3);

        $this->assertCount(3, $rows);

        $thisMonth = $rows[2];
        $this->assertSame(now()->format('M Y'), $thisMonth->month);
        $this->assertSame(2, $thisMonth->inspections);
        $this->assertSame(70.0, $thisMonth->compliance);

        $lastMonth = $rows[1];
        $this->assertSame(0, $lastMonth->inspections);
        $this->assertNull($lastMonth->compliance);
    }

    /* ==============================================================
       Outcomes: counts that are comparable precisely because none
       of them is an average
       ============================================================== */

    public function test_outcomes_counts_inspections_compliant_fines_and_closures(): void
    {
        $compliant = $this->entity(['name' => 'COMPLIANT PLACE']);
        $this->inspection($compliant, ['compliance' => 99]);

        $notCompliant = $this->entity(['name' => 'NOT QUITE']);
        $this->inspection($notCompliant, ['compliance' => 80]);

        $fined = $this->entity();
        $this->inspection($fined);
        $this->fine($fined);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Compliant', $html);
        $this->assertStringContainsString('Fines issued', $html);
        $this->assertStringContainsString('Closures', $html);
    }

    /** 98% is the line the rest of the platform already draws for "compliant". */
    public function test_compliant_count_uses_the_ninety_eight_percent_line(): void
    {
        $this->inspection($this->entity(), ['compliance' => 98]);
        $this->inspection($this->entity(), ['compliance' => 97.9]);

        $response = $this->actingAs($this->mayor())->get(route('dashboard'))->assertOk();

        $this->assertSame(1, $response->viewData('outcomes')['compliant']);
    }

    /** A petrol siting violation counts as a permanent closure in the outcomes chart too. */
    public function test_outcomes_counts_a_siting_violation_as_a_closure(): void
    {
        $entity     = $this->entity(['type_code' => 'PETROL']);
        $inspection = $this->inspection($entity, ['type_code' => 'petrol', 'compliance' => 95]);
        $this->givePetrolSitingViolation($inspection);

        $response = $this->actingAs($this->mayor())->get(route('dashboard'))->assertOk();

        $this->assertSame(1, $response->viewData('outcomes')['closures']);
    }

    /* ==============================================================
       Total, paid and unsettled: the one chart that must add up
       ============================================================== */

    public function test_the_composition_chart_shows_total_paid_and_unsettled(): void
    {
        $entity = $this->entity();
        $this->inspection($entity);
        $this->fine($entity, ['amount' => 1000000, 'amount_paid' => 400000, 'status' => Fine::PART_PAID]);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Total, paid and unsettled', $html);
        $this->assertStringContainsString('data-chart="cComposition"', $html);
        $this->assertStringContainsString('1,000,000', $html);
    }

    /** A proposed fine has no settled amount yet, so it is left out of the composition. */
    public function test_a_proposed_fine_does_not_enter_the_composition(): void
    {
        $entity = $this->entity();
        $this->inspection($entity);
        $this->fine($entity, ['amount' => 2000000, 'status' => Fine::PROPOSED]);

        $response = $this->actingAs($this->mayor())->get(route('dashboard'))->assertOk();

        $this->assertSame(0.0, $response->viewData('fines')['composition']['total']);
    }

    /** Total always equals paid plus unsettled - the one identity this chart promises. */
    public function test_composition_total_equals_paid_plus_unsettled(): void
    {
        $a = $this->entity();
        $this->inspection($a);
        $this->fine($a, ['amount' => 1000000, 'amount_paid' => 300000, 'status' => Fine::PART_PAID]);

        $b = $this->entity();
        $this->inspection($b);
        $this->fine($b, ['amount' => 500000, 'amount_paid' => 500000, 'status' => Fine::PAID]);

        $response = $this->actingAs($this->mayor())->get(route('dashboard'))->assertOk();
        $c = $response->viewData('fines')['composition'];

        $this->assertEquals(1500000.0, $c['total']);
        $this->assertEqualsWithDelta($c['paid'] + $c['unsettled'], $c['total'], 0.01);
    }

    /* ==============================================================
       The map: its own full view, and a way back to its own bounds
       ============================================================== */

    public function test_the_map_offers_a_full_view_and_a_recentre_button(): void
    {
        $this->inspection($this->entity());

        $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-chart="cok-map"', false)
            ->assertSee('id="map-recentre"', false);
    }

    private function givePetrolSitingViolation(Inspection $inspection): void
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code' => 'petrol', 'stage' => null, 'name' => 'Petrol checklist',
            'version' => 1, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id' => $templateId, 'section_number' => 1, 'title' => 'Siting',
            'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('checklist_items')->insert([
            'id' => Inspection::PETROL_SITING_ITEMS[0], 'section_id' => $sectionId,
            'item_code' => '1.1', 'label' => 'Siting requirement', 'max_score' => 10,
            'sort_order' => 1, 'allows_na' => true, 'is_prohibition' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('inspection_answers')->insert([
            'inspection_id' => $inspection->id,
            'item_id'       => Inspection::PETROL_SITING_ITEMS[0],
            'status'        => 'no',
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }
}
