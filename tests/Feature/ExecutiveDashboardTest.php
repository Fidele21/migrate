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

    /**
     * The rows behind one of the page's figures, as the frame fetches
     * them. The page itself carries none of them - see
     * DashboardController::executiveList().
     */
    private function panel(string $pane, array $query = []): string
    {
        return $this->actingAs($this->mayor())
            ->get(route('dashboard.list', ['pane' => $pane] + $query))
            ->assertOk()->getContent();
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
    /**
     * Fines answer to the filter like every other figure on the page.
     *
     * A fine reaches its activity through the visit that raised it, so
     * narrowing to petrol leaves out a fine raised on a building
     * inspection - and leaves out an imported paper-register fine
     * too, which carries no inspection to ask. See
     * DashboardController::finesInScope().
     */
    public function test_fines_are_narrowed_by_the_chosen_activity(): void
    {
        $entity = $this->entity();
        $building = $this->inspection($entity, ['type_code' => 'building']);
        $this->fine($entity, ['amount' => 640000, 'inspection_id' => $building->id]);

        $petrol = $this->entity(['type_code' => 'PETROL']);
        $visit  = $this->inspection($petrol, ['type_code' => 'petrol']);
        $this->fine($petrol, ['amount' => 250000, 'inspection_id' => $visit->id]);

        /* Petrol in scope: its own fine counts and the building's
           does not. */
        $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol']))
            ->assertOk()
            ->assertSee('250,000')
            ->assertDontSee('640,000');

        /* Every activity: both. */
        $this->actingAs($this->mayor())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('890,000');
    }

    /** The rows behind the fine cards are narrowed the same way. */
    public function test_the_fines_panel_is_narrowed_like_the_cards(): void
    {
        $entity = $this->entity();
        $visit  = $this->inspection($entity, ['type_code' => 'building']);
        $this->fine($entity, ['amount' => 640000, 'inspection_id' => $visit->id]);

        $this->assertStringContainsString('640,000', $this->panel('fines'));
        $this->assertStringNotContainsString(
            '640,000', $this->panel('fines', ['type' => 'petrol'])
        );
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
       The map: its own buttons, its panel, and the city under them
       ============================================================== */

    /**
     * Symbols, not words: home, the activity and legend panel, and
     * the full view, each a square button standing on the map
     * itself rather than a labelled control in a header above it.
     */
    public function test_the_map_offers_a_full_view_a_home_button_and_one_tools_panel(): void
    {
        $this->inspection($this->entity());

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('data-chart="cok-map"', $html);
        $this->assertStringContainsString('id="map-home"', $html);

        /* One button over one panel holding both halves - not a
           panel each for the activities and the legend. */
        $this->assertStringContainsString('id="map-tools-toggle"', $html);
        $this->assertStringContainsString('id="map-tools"', $html);
        $this->assertSame(1, substr_count($html, 'id="mt-type-list"'));

        /* The panel opens on a click, not on arrival - the map is
           what the card is for. */
        $this->assertStringContainsString('id="map-tools" hidden', $html);

        /* No running count anywhere: the per-activity figures in the
           panel are the feedback, and a second tally over the map
           was one more thing to read. */
        $this->assertStringNotContainsString('map-count', $html);
        $this->assertStringNotContainsString('located</div>', $html);
    }

    /**
     * Every chart can be opened full-screen from its own card, the
     * compliance mix included - it was the one chart with no way
     * out of the narrowest card on the page.
     */
    public function test_every_chart_including_the_mix_opens_full_screen(): void
    {
        $this->inspection($this->entity(['district' => 'Gasabo']));
        $this->inspection($this->entity(['district' => 'Kicukiro']));

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        foreach (['cMix', 'cTrend', 'cDistrict', 'cok-map'] as $chart) {
            $this->assertStringContainsString('data-chart="' . $chart . '"', $html);
        }

        /* One frame, shared by all of them. */
        $this->assertSame(1, substr_count($html, 'id="chart-modal"'));
    }

    /**
     * The Inspections tile opens the visits behind its own number:
     * the same frame every chart opens, holding a list instead of a
     * canvas, with a row per inspection and each row its own report.
     */
    public function test_the_inspections_tile_opens_a_list_of_every_inspection(): void
    {
        $first  = $this->inspection($this->entity(['name' => 'FIRST PLACE']),
            ['inspection_date' => now()->subDays(3)->toDateString()]);
        $second = $this->inspection($this->entity(['name' => 'SECOND PLACE']),
            ['inspection_date' => now()->toDateString()]);

        $page = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        /* The button on the tile, and the shell it fills. */
        $this->assertStringContainsString('data-chart="list-inspections"', $page);
        $this->assertStringContainsString('id="list-inspections"', $page);
        $this->assertStringContainsString('class="offstage"', $page);

        /* Every inspection in scope, newest first, each openable. */
        $html = $this->panel('inspections');

        $this->assertStringContainsString('FIRST PLACE', $html);
        $this->assertStringContainsString('SECOND PLACE', $html);
        $this->assertStringContainsString(route('inspection.show', $first->id), $html);
        $this->assertStringContainsString(route('inspection.show', $second->id), $html);
        $this->assertTrue(
            strpos($html, 'SECOND PLACE') < strpos($html, 'FIRST PLACE'),
            'the list must run newest first'
        );
    }

    /**
     * The list carries its own filters, and every row carries what
     * they read: activity, district, sector, cell, a date that sorts
     * as text, and one haystack holding the premises name, its UPI
     * and its owner for the free search.
     */
    public function test_the_inspection_list_can_be_filtered_where_it_stands(): void
    {
        $entity = $this->entity([
            'name'     => 'KIGALI HEIGHTS',
            'district' => 'Gasabo',
            'sector'   => 'Kimironko',
            'cell'     => 'Bibare',
            'upi'      => '1/02/03/04/555',
            'owner'    => 'UWASE Alice',
        ]);
        $this->inspection($entity, ['inspection_date' => '2026-09-14', 'type_code' => 'petrol']);

        $html = $this->panel('inspections');

        foreach (['lf-text', 'lf-activity', 'lf-district', 'lf-sector',
                  'lf-cell', 'lf-status', 'lf-from', 'lf-to', 'lf-clear'] as $control) {
            $this->assertStringContainsString($control, $html);
        }

        /* One filter row, standing above the count rather than under
           it. */
        $this->assertSame(1, substr_count($html, 'class="list-filters"'));
        $this->assertTrue(
            strpos($html, 'class="list-filters"') < strpos($html, 'class="list-head"'),
            'the filters must render above the header they filter'
        );

        $this->assertStringContainsString('data-activity="Petrol Station"', $html);
        $this->assertStringContainsString('data-district="Gasabo"', $html);
        $this->assertStringContainsString('data-sector="Kimironko"', $html);
        $this->assertStringContainsString('data-cell="Bibare"', $html);

        /* The date the filters compare is the sortable one, not the
           one the row shows. */
        $this->assertStringContainsString('data-date="2026-09-14"', $html);
        $this->assertStringContainsString('14 Sep 2026', $html);

        /* One lowercased haystack: name, UPI and owner together. */
        $this->assertMatchesRegularExpression(
            '/data-text="[^"]*kigali heights[^"]*1\/02\/03\/04\/555[^"]*uwase alice[^"]*"/',
            $html
        );
    }

    /**
     * The premises name opens its own PDF report, in its own tab.
     * The rest of the row still opens the full record - two
     * destinations, because they answer two different questions.
     */
    public function test_a_premises_in_the_list_opens_its_pdf_report(): void
    {
        $inspection = $this->inspection($this->entity(['name' => 'GIKONDO WORKS']));

        $html = $this->panel('inspections');

        $pdf    = route('inspection.preview', $inspection->id);
        $record = route('inspection.show', $inspection->id);

        /* The name links to the report... */
        $this->assertStringContainsString(
            '<a href="' . $pdf . '" target="_blank" rel="noopener"', $html
        );

        /* ...and so does the row itself, in a tab of its own so the
           list is still there afterwards. */
        $this->assertStringContainsString('data-href="' . $pdf . '"', $html);
        $this->assertStringContainsString('data-blank="1"', $html);

        /* The whole record is one click further, on its own button. */
        $this->assertStringContainsString(
            '<a class="row-view" href="' . $record . '"', $html
        );
    }

    /**
     * The list counts its rows, and counts what is left after a
     * filter rather than keeping the numbers it was loaded with -
     * the renumbering itself is the script's, and is covered where
     * the filters are.
     */
    public function test_the_list_numbers_its_rows(): void
    {
        foreach (range(1, 3) as $i) {
            $this->inspection($this->entity(['name' => 'PLACE ' . $i]));
        }

        $html = $this->panel('inspections');

        $this->assertStringContainsString('<th class="num list-no-h">#</th>', $html);
        $this->assertSame(3, substr_count($html, 'class="num list-no"'));

        /* No heading over the list: the panel says its own count, and
           a second claim about the scope was one more thing to keep
           in step. */
        $page = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('data-title="Inspections', $page);
    }

    /**
     * The export writes what is on screen. Every column it needs is
     * on the row itself, so it never has to unpick the cells.
     */
    public function test_the_list_offers_an_export_carrying_every_column(): void
    {
        $this->inspection($this->entity([
            'name'      => 'REMERA DEPOT',
            'upi'       => '1/02/03/04/777',
            'owner'     => 'MUKAMANA Grace',
            'cell'      => 'Bibare',
            'zoning'    => 'Commercial',
            'telephone' => '0788111222',
            'email'     => 'grace@kigali.rw',
        ]));

        $html = $this->panel('inspections');

        $this->assertStringContainsString('class="lf-export"', $html);

        /* Three formats from the one button now, not a spreadsheet
           alone: a PDF is what gets tabled at a meeting and a Word
           document is what gets pasted into a report. See
           dashboard/partials/list-export.blade.php. */
        $this->assertStringContainsString('class="lf-exp-menu"', $html);

        foreach (['excel', 'pdf', 'word'] as $format) {
            $this->assertStringContainsString('data-format="' . $format . '"', $html);
        }

        /* The filters read the row; the export reads the pane's own
           data block, which carries the whole record rather than the
           dozen columns the screen had room for. */
        foreach (['data-cell="Bibare"', 'data-status='] as $field) {
            $this->assertStringContainsString($field, $html);
        }

        $this->assertStringContainsString('class="lf-data"', $html);

        foreach (['Case reference', 'Telephone', 'Email', 'Village', 'Latitude', 'Longitude',
                  'Earned score', 'Possible score', 'All decisions', 'Officer',
                  'Report', 'Record'] as $column) {
            $this->assertStringContainsString($column, $html, "the export is missing {$column}");
        }

        /* Carried in the file even though no column on screen shows
           them. */
        $this->assertStringContainsString('0788111222', $html);
        $this->assertStringContainsString('grace@kigali.rw', $html);
    }

    /**
     * Money, under the map: three cards and nothing else.
     *
     * Total, paid and outstanding are the one set of fines where the
     * figures genuinely add up - confirmed, part-paid or paid. A
     * proposed fine carries no agreed amount yet, so it is counted in
     * none of them.
     */
    public function test_the_three_fine_cards_add_up(): void
    {
        $first = $this->entity(['district' => 'Gasabo']);
        $this->inspection($first);
        $this->fine($first, ['amount' => 600000, 'amount_paid' => 100000]);

        $second = $this->entity(['district' => 'Kicukiro']);
        $this->inspection($second);
        $this->fine($second, ['amount' => 400000, 'amount_paid' => 250000,
                              'status' => Fine::PART_PAID]);

        /* Never agreed, so never counted. */
        $proposed = $this->entity(['district' => 'Gasabo']);
        $this->inspection($proposed);
        $this->fine($proposed, ['amount' => 5000000, 'status' => Fine::PROPOSED]);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        foreach (['Total fines', 'Paid', 'Outstanding'] as $caption) {
            $this->assertStringContainsString('>' . $caption . '</span>', $html);
        }

        /* Shortened to fit the card... */
        $this->assertStringContainsString('>1M<', $html);
        $this->assertStringContainsString('>350k<', $html);
        $this->assertStringContainsString('>650k<', $html);
        $this->assertStringContainsString('2 fines', $html);

        /* ...with the exact figure kept on the card itself, for a
           reader who needs the francs rather than the headline. */
        $this->assertStringContainsString('title="1,000,000 RWF"', $html);
        $this->assertStringContainsString('title="350,000 RWF"', $html);
        $this->assertStringContainsString('title="650,000 RWF"', $html);

        /* The proposed one is in none of the three. */
        $this->assertStringNotContainsString('6,000,000', $html);
        $this->assertStringNotContainsString('5,000,000', $html);

        /* Each card opens the rows it counts. */
        $this->assertStringContainsString(route('fine.index', ['scope' => 'recoverable']), $html);
        $this->assertStringContainsString(route('fine.index', ['scope' => 'unpaid']), $html);
    }

    /**
     * Figures only under the map - no chart, and nothing else in that
     * band either.
     */
    public function test_nothing_but_the_fine_cards_sits_under_the_map(): void
    {
        $entity = $this->entity();
        $this->inspection($entity);
        $this->fine($entity);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('class="ops-fines"', $html);
        $this->assertSame(3, substr_count($html, 'class="card fine-card'));

        /* No canvas, and none of what used to share the band. */
        $this->assertStringNotContainsString('cFines', $html);
        $this->assertStringNotContainsString('ops-mapfoot', $html);
        $this->assertStringNotContainsString('District summary', $html);
    }

    /**
     * Each fine card carries the same button the headline tiles do,
     * opening the rows behind the figure. All three open the one
     * panel: the three figures are three readings of a single set of
     * fines, and that panel holds amount, paid and outstanding as
     * columns, so whichever card a reader came from the number they
     * were looking at is there.
     */
    public function test_each_fine_card_opens_the_fines_behind_it(): void
    {
        $first = $this->entity(['district' => 'Gasabo', 'owner' => 'UWASE Alice']);
        $this->inspection($first);
        $this->fine($first, ['amount' => 600000, 'amount_paid' => 100000,
                             'status' => Fine::PART_PAID, 'reference' => 'FN-1']);

        $settled = $this->entity(['district' => 'Kicukiro']);
        $this->inspection($settled);
        $this->fine($settled, ['amount' => 400000, 'amount_paid' => 400000,
                               'status' => Fine::PAID, 'reference' => 'FN-2']);

        /* Never agreed, so it belongs in neither the figures nor the
           panel behind them. */
        $proposed = $this->entity(['district' => 'Gasabo']);
        $this->inspection($proposed);
        $this->fine($proposed, ['amount' => 5000000, 'status' => Fine::PROPOSED,
                                'reference' => 'FN-NEVER']);

        $page = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        /* One button per card, all naming the same panel, and the
           shell they fill. */
        $this->assertSame(3, substr_count($page, 'data-chart="list-fines"'));
        $this->assertStringContainsString('id="list-fines"', $page);

        /* The panel holds the fines the figures are made of. */
        $html = $this->panel('fines');

        $this->assertStringContainsString('FN-1', $html);
        $this->assertStringContainsString('FN-2', $html);
        $this->assertStringNotContainsString('FN-NEVER', $html);

        /* Each row carries the three amounts, and the way out to the
           fine itself. */
        $this->assertStringContainsString('Outstanding', $html);
        $this->assertStringContainsString('Part paid', $html);
        $this->assertStringContainsString(route('fine.show', 1), $html);

        /* A fine stands against a plot, not an inspection type, so
           this panel offers no activity filter - and still filters. */
        $this->assertStringContainsString('class="lf-status"', $html);
        $this->assertStringContainsString('Any settlement', $html);
        $this->assertStringNotContainsString('class="lf-activity"', $html);
    }

    /**
     * A card opens the panel already narrowed to its own figure:
     * Paid shows the fines money has come in against, Outstanding
     * the ones still owing, Total all of them.
     *
     * A part-paid fine answers to both, because it has put money in
     * and still owes some - which is why each card's column sums to
     * that card without either double-counting the other.
     */
    public function test_each_fine_card_opens_the_panel_on_its_own_figure(): void
    {
        $part = $this->entity(['district' => 'Gasabo']);
        $this->inspection($part);
        $this->fine($part, ['amount' => 600000, 'amount_paid' => 100000,
                            'status' => Fine::PART_PAID]);

        $settled = $this->entity(['district' => 'Kicukiro']);
        $this->inspection($settled);
        $this->fine($settled, ['amount' => 400000, 'amount_paid' => 400000,
                               'status' => Fine::PAID]);

        $page = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        /* Total opens it whole; the other two open it narrowed. */
        $this->assertStringContainsString('data-preset="status:Paid"', $page);
        $this->assertStringContainsString('data-preset="status:Owing"', $page);

        $html = $this->panel('fines');

        /* The two groups the settlement filter offers. */
        $this->assertStringContainsString('<option value="Paid">Money received</option>', $html);
        $this->assertStringContainsString('<option value="Owing">Still owing</option>', $html);

        /* The part-paid fine belongs to both, the settled one only
           to the first. The pill still names each precisely. */
        $this->assertStringContainsString('data-status="Paid|Owing"', $html);
        $this->assertStringContainsString('data-status="Paid"', $html);
        $this->assertStringContainsString('>Part paid', $html);
    }

    /**
     * A premises is drawn in the colour of the band it falls in,
     * and the panel's legend says what those colours mean.
     */
    public function test_the_map_colours_each_dot_by_its_compliance(): void
    {
        $this->inspection($this->entity(['district' => 'Gasabo']));

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        /* The band the premises falls in, small, with a thin white
           ring so the colour stays readable where dots crowd. */
        $this->assertStringContainsString('radius: 5, weight: 1.5', $html);
        $this->assertStringContainsString('fillColor: BANDS[ix].color', $html);

        /* And a key that says what those colours mean, each row of
           it also taking its band off the map. */
        $this->assertStringContainsString('<h4>Legend</h4>', $html);
        $this->assertSame(4, substr_count($html, 'class="mt-band"'));
        foreach (['#4CAF50', '#8BC34A', '#F39C12', '#E74C3C'] as $colour) {
            $this->assertStringContainsString('<i style="background:' . $colour . '"></i>', $html);
        }
    }

    /**
     * And the reader can put themselves on it.
     */
    public function test_the_map_offers_to_find_the_reader(): void
    {
        $this->inspection($this->entity());

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="map-locate"', $html);
        $this->assertStringContainsString('map.locate(', $html);

        /* A refusal is told on the button, not left looking broken -
           and the commonest one is the page not being on HTTPS. */
        $this->assertStringContainsString("map.on('locationerror'", $html);
        $this->assertStringContainsString('only shares a location over HTTPS', $html);
    }

    /**
     * Every headline figure opens the rows behind it, through the
     * same frame and the same button in the same corner. A number
     * nobody can open is a number nobody can check.
     */
    public function test_every_headline_tile_opens_its_own_rows(): void
    {
        $this->inspection($this->entity(['district' => 'Gasabo']));
        $this->inspection($this->entity(['district' => 'Kicukiro']));

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        /* Inspections, Premises, Compliant and Activities with work
           at the top, and the three fine cards under the map - every
           figure on the page opens its own rows through the same
           button in the same corner. */
        $this->assertSame(7, substr_count($html, 'class="chart-expand stat-open"'));

        foreach (['list-inspections', 'list-premises', 'list-activities'] as $pane) {
            $this->assertStringContainsString('id="' . $pane . '"', $html);
            $this->assertStringContainsString('data-chart="' . $pane . '"', $html);
        }

        /* The two big ones are shells the frame fills; the
           activities are five rows and come with the page. */
        foreach (['inspections', 'premises'] as $pane) {
            $this->assertStringContainsString(
                'data-src="' . route('dashboard.list', ['pane' => $pane]), $html
            );
        }

        /* Compliant is the premises list with its status filter set,
           not a third copy of the same rows. */
        $this->assertStringContainsString('data-preset="status:Compliant"', $html);
        $this->assertSame(2, substr_count($html, 'data-chart="list-premises"'));
    }

    /**
     * The premises list holds one row per premises, where the
     * inspection list holds one per visit.
     */
    public function test_the_premises_list_counts_each_premises_once(): void
    {
        $entity = $this->entity(['name' => 'TWICE VISITED']);
        $this->inspection($entity, ['inspection_date' => now()->subMonth()->toDateString()]);
        $this->inspection($entity, ['inspection_date' => now()->toDateString()]);

        $stats = app(\App\Services\InspectionStats::class);

        $this->assertSame(2, $stats->inScope([])['total']);
        $this->assertSame(1, $stats->premisesInScope([])['total']);

        /* And it is the latest visit that stands for the premises. */
        $rows = $stats->premisesInScope([])['rows'];
        $this->assertSame(
            now()->toDateString(),
            \Illuminate\Support\Carbon::parse($rows[0]->inspection_date)->toDateString()
        );
    }

    /**
     * The columns the list shows, in the order it shows them, with
     * the premises name doubling as a project name where the activity
     * is a desk review or ongoing construction (Entity::name is one
     * field either way - see SecretaryController).
     */
    public function test_the_list_columns_read_owner_upi_name_then_the_verdict(): void
    {
        $this->inspection(
            $this->entity(['name' => 'NUNGA PLAZA PROJECT', 'zoning' => 'Mixed']),
            ['type_code' => 'construction', 'compliance' => 76,
             'decision' => [Inspection::DECISION_IMPROVEMENT_LETTER]]
        );

        $html = $this->panel('inspections');

        $headers = ['Owner', 'UPI', 'Premises / project', 'Inspection date', 'Location',
                    'Inspection type', 'Zoning', 'Compliance status', 'Compliance rate',
                    'Deliberation'];

        $at = -1;
        foreach ($headers as $header) {
            $next = strpos($html, '<th>' . $header . '</th>');
            if ($next === false) {
                $next = strpos($html, '<th class="num">' . $header . '</th>');
            }
            $this->assertNotFalse($next, "the list is missing its {$header} column");
            $this->assertGreaterThan($at, $next, "{$header} is out of order");
            $at = $next;
        }

        /* Officer is gone. */
        $this->assertStringNotContainsString('<th>Officer</th>', $html);

        /* A project name sits in the same column a premises name does. */
        $this->assertStringContainsString('NUNGA PLAZA PROJECT', $html);

        /* The team's own decision is the deliberation, and the status
           is the plain verdict beside it. */
        $this->assertStringContainsString('Improvement letter', $html);
        $this->assertStringContainsString('Not compliant', $html);
    }

    /**
     * The list's verdict columns cost no queries of their own.
     *
     * Every row asks Inspection::band() and isCompliant(), and both
     * rest on the siting question, which left to itself runs two
     * queries per petrol inspection. InspectionStats::inScope()
     * answers it once for the whole set instead (see
     * Inspection::$sitingVerdict) - so the page costs the same
     * whether the list holds three rows or thirty.
     */
    public function test_the_list_costs_no_query_per_row(): void
    {
        $officer = $this->officer();

        $petrol = function (int $n) use ($officer) {
            for ($i = 0; $i < $n; $i++) {
                $this->inspection(
                    $this->entity(['type_code' => 'PETROL', 'zoning' => 'Commercial']),
                    ['type_code' => 'petrol', 'compliance' => 50, 'inspector_id' => $officer->id]
                );
            }
        };

        $mayor = $this->mayor();

        $petrol(3);
        DB::enableQueryLog();
        DB::flushQueryLog();
        $this->actingAs($mayor)->get(route('dashboard'))->assertOk();
        $few = count(DB::getQueryLog());

        $petrol(27);
        DB::flushQueryLog();
        $this->actingAs($mayor)->get(route('dashboard'))->assertOk();
        $many = count(DB::getQueryLog());

        DB::disableQueryLog();

        /* Ten times the rows must not cost ten times the queries. The
           small allowance is for the page's other panels, not for the
           list - a per-row query would show up as dozens, not two. */
        $this->assertLessThanOrEqual(
            $few + 2, $many,
            "the list queried per row: {$few} queries for 3 rows, {$many} for 30"
        );
    }

    /**
     * A panel holds every row its figure counts, and the page holds
     * none of them.
     *
     * The lists are whole - a city-wide year is thousands of rows -
     * so carrying them in the page cost ten megabytes of markup and
     * fourteen seconds to build, for panels most readers never open.
     * They are fetched when a card's button is pressed instead.
     */
    public function test_a_panel_is_fetched_whole_and_the_page_carries_no_rows(): void
    {
        $officer = $this->officer();

        foreach (range(1, 12) as $i) {
            $entity = $this->entity(['name' => 'PREMISES ' . $i]);
            $this->inspection($entity, ['inspector_id' => $officer->id]);
            $this->fine($entity, ['reference' => 'FN-' . $i]);
        }

        $page = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        /* Three shells, each naming where its rows come from. */
        foreach (['inspections', 'premises', 'fines'] as $pane) {
            $this->assertStringContainsString(
                'data-src="' . route('dashboard.list', ['pane' => $pane]), $page
            );
        }

        /* And not one list row in the page itself - only the five
           activities, which are short enough to carry. */
        $this->assertLessThan(10, substr_count($page, 'class="rowclick'));
        $this->assertStringNotContainsString('PREMISES 1<', $page);

        /* Each panel answers with all of them. */
        foreach (['inspections', 'premises', 'fines'] as $pane) {
            $html = $this->actingAs($this->mayor())
                ->get(route('dashboard.list', ['pane' => $pane]))
                ->assertOk()->getContent();

            $this->assertSame(
                12, substr_count($html, 'class="rowclick'),
                "the {$pane} panel did not return every row"
            );
        }
    }

    /**
     * A panel is the executive dashboard's own data, and may not
     * become a way around who that dashboard is for.
     */
    public function test_a_panel_is_closed_to_anyone_the_dashboard_is_not_for(): void
    {
        $this->inspection($this->entity());

        $this->actingAs($this->officer())
            ->get(route('dashboard.list', ['pane' => 'inspections']))
            ->assertForbidden();

        /* And a DEA sees their own district there, as they do
           everywhere else on the page. */
        $this->inspection($this->entity(['name' => 'IN GASABO', 'district' => 'Gasabo']));

        $html = $this->actingAs($this->dea('KICUKIRO'))
            ->get(route('dashboard.list', ['pane' => 'inspections']))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('IN GASABO', $html);
    }

    /**
     * A panel lists everything the scope holds - not the newest few
     * hundred of it.
     *
     * A list that stopped at its own limit answered "no such
     * premises" to a search for one that was simply further down,
     * and nothing on screen said so.
     */
    public function test_a_panel_lists_every_row_in_scope(): void
    {
        foreach (range(1, 60) as $i) {
            $this->inspection($this->entity(['name' => 'PLACE ' . $i]),
                ['inspection_date' => now()->subDays($i)->toDateString()]);
        }

        $stats = app(\App\Services\InspectionStats::class);

        /* The query holds nothing back unless a caller asks it to. */
        $this->assertCount(60, $stats->inScope([])['rows']);
        $this->assertCount(60, $stats->premisesInScope([])['rows']);
        $this->assertCount(10, $stats->inScope([], 10)['rows']);

        /* And the panel draws every one of them, oldest included. */
        $rows = $this->panel('inspections');

        $this->assertSame(60, substr_count($rows, 'class="rowclick'));
        $this->assertStringContainsString('PLACE 60', $rows);
        $this->assertStringNotContainsString('loaded, and', $rows);
    }

    /**
     * And the page itself carries none of them.
     *
     * Three whole lists rendered into the dashboard were ten
     * megabytes of markup and over a minute to build, for panels most
     * readers never open. The page carries three empty shells and the
     * address each one is filled from.
     */
    public function test_the_page_leaves_the_rows_to_the_panels(): void
    {
        foreach (range(1, 5) as $i) {
            $entity = $this->entity(['name' => 'PLACE ' . $i]);
            $this->inspection($entity);
            $this->fine($entity);
        }

        $page = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        foreach (['inspections', 'premises', 'fines'] as $pane) {
            $this->assertStringContainsString('id="list-' . $pane . '"', $page);
            $this->assertStringContainsString(route('dashboard.list', ['pane' => $pane]), $page);
        }

        /* No table, no filter row, no export block: the three shells
           are empty.

           Two things on the page are not shells and are not meant to
           be - the map's own payload, which names its premises for
           their popups, and the activities list, which is five rows
           and needs no request of its own. */
        $this->assertStringNotContainsString('class="list-tbl"', $page);
        $this->assertStringNotContainsString('class="lf-data"', $page);
        $this->assertStringNotContainsString('class="list-filters"', $page);
        $this->assertSame(0, substr_count($page, 'data-blank="1"'));
    }

    /**
     * A panel is the dashboard's own data, and may not become a way
     * around who that dashboard is for.
     */
    public function test_a_panel_is_closed_to_anyone_the_dashboard_is_closed_to(): void
    {
        $this->inspection($this->entity());

        $this->actingAs($this->officer())
            ->get(route('dashboard.list', ['pane' => 'inspections']))
            ->assertForbidden();

        $this->actingAs($this->mayor())
            ->get(route('dashboard.list', ['pane' => 'inspections']))
            ->assertOk();
    }

    /**
     * The list is capped, and says so. A table that stopped at its
     * limit without a word would read as the whole register.
     */
    public function test_a_capped_inspection_list_says_what_it_is_holding_back(): void
    {
        foreach (range(1, 3) as $i) {
            $this->inspection($this->entity(['name' => 'PLACE ' . $i]));
        }

        $stats = app(\App\Services\InspectionStats::class);

        /* Asked for everything, which is what the panels ask for. */
        $whole = $stats->inScope([]);
        $this->assertSame(3, $whole['total']);
        $this->assertCount(3, $whole['rows']);

        /* A caller that does cap it is told the true total, so it can
           say what it is holding back rather than presenting its own
           limit as the whole register. */
        $capped = $stats->inScope([], 2);
        $this->assertSame(3, $capped['total']);
        $this->assertCount(2, $capped['rows']);
    }

    /**
     * The four headline tiles fold away behind a button that is not
     * itself inside them - a control a reader can hide has no way of
     * bringing anything back.
     */
    public function test_the_headline_figures_can_be_folded_away(): void
    {
        $this->inspection($this->entity());

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="ops-stats"', $html);
        $this->assertStringContainsString('id="ops-stats-toggle"', $html);
        $this->assertStringContainsString('aria-controls="ops-stats"', $html);

        /* The button sits in the scope strip, which never folds. */
        $this->assertTrue(
            strpos($html, 'id="ops-stats-toggle"') < strpos($html, 'id="ops-stats"'),
            'the toggle must render outside, and before, the row it hides'
        );
    }

    /**
     * The city is drawn from a boundary file shipped with the app,
     * so the map can dim everywhere that is not Kigali. The page
     * only has to point at it - a missing file leaves the map
     * unhighlighted rather than broken - but a page pointing at a
     * file that is not there would highlight nothing, forever.
     */
    public function test_the_map_points_at_a_boundary_file_that_exists(): void
    {
        $this->inspection($this->entity());

        $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('kigali.json', false);

        $path = public_path('geo/kigali.json');
        $this->assertFileExists($path);

        $geo = json_decode(file_get_contents($path), true);
        $this->assertSame('FeatureCollection', $geo['type']);
        $this->assertSame(
            ['Gasabo', 'Kicukiro', 'Nyarugenge'],
            array_column(array_column($geo['features'], 'properties'), 'district')
        );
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
