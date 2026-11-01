<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Choosing Petrol Station on the executive dashboard brings the petrol
 * category page's own findings onto it.
 *
 * Petrol is the one activity carrying a finding no other has: a station
 * can be sited somewhere it may never lawfully operate, and no
 * operating score redeems that. Those panels used to live only at
 * /inspection/petrol, so a Mayor narrowing the dashboard to petrol saw
 * the money and the trend but not the closure case. They are drawn
 * under the executive cards now rather than instead of them - see
 * DashboardController::petrolPanels().
 */
class ExecutivePetrolPanelsTest extends TestCase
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

    private function officer(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function entity(array $overrides = []): Entity
    {
        return Entity::create(array_merge([
            'type_code' => 'PETROL',
            'name'      => 'STATION ' . fake()->unique()->numberBetween(1000, 99999),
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
            'type_code'       => 'petrol',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'district_id'     => $entity->district_id,
            'status'          => 'completed',
            'compliance'      => 80,
        ], $overrides));
    }

    /** The petrol checklist, built once so answers have items to hang on. */
    private function petrolChecklist(): int
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code' => 'petrol', 'stage' => null, 'name' => 'Petrol checklist',
            'version' => 1, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id' => $templateId, 'section_number' => 1, 'title' => 'Siting',
            'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        /* The three siting items petrolSitingBreakdown() names, plus
           the one the band check uses. Inserted with their real ids,
           because both the breakdown and Inspection::band() look them
           up by id rather than by code. */
        foreach ([51 => 'Plot size', 55 => 'Power line clearance', 56 => 'Distance from sensitive areas'] as $id => $label) {
            DB::table('checklist_items')->insertOrIgnore([
                'id' => $id, 'section_id' => $sectionId,
                'item_code' => '1.' . $id, 'label' => $label, 'max_score' => 10,
                'sort_order' => $id, 'allows_na' => true, 'is_prohibition' => true,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        DB::table('checklist_items')->insertOrIgnore([
            'id' => Inspection::PETROL_SITING_ITEMS[0], 'section_id' => $sectionId,
            'item_code' => '1.0', 'label' => 'Siting requirement', 'max_score' => 10,
            'sort_order' => 1, 'allows_na' => true, 'is_prohibition' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return $sectionId;
    }

    private function answer(Inspection $inspection, int $itemId, string $status): void
    {
        DB::table('inspection_answers')->insert([
            'inspection_id' => $inspection->id,
            'item_id'       => $itemId,
            'status'        => $status,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    /** A station flagged for closure: sited against the rules. */
    private function flagged(string $name, float $compliance = 95): Inspection
    {
        $this->petrolChecklist();

        $inspection = $this->inspection(
            $this->entity(['name' => $name]),
            ['compliance' => $compliance]
        );

        $this->answer($inspection, Inspection::PETROL_SITING_ITEMS[0], 'no');

        return $inspection;
    }

    private function dashboard(array $query = []): string
    {
        return $this->actingAs($this->mayor())
            ->get(route('dashboard', $query))
            ->assertOk()
            ->getContent();
    }

    /* ---------------- When the section appears ---------------- */

    public function test_the_petrol_content_takes_over_the_dashboard_slots(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->dashboard(['type' => 'petrol']);

        /* The location chart's slot, the mix chart's heading, the
           siting pair, and the tile that opens the closure list. */
        $this->assertStringContainsString('Why stations must close', $html);
        $this->assertStringContainsString('Deliberation status', $html);
        $this->assertStringContainsString('Siting vs operations', $html);
        $this->assertStringContainsString('Criteria most failed', $html);
        $this->assertStringContainsString('For closure', $html);
    }

    /**
     * Replaced, not appended: the slot that took over petrol content
     * must give up what it held, or the page grows past the one
     * screen it is built to be.
     */
    public function test_the_slots_give_up_what_they_otherwise_hold(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->dashboard(['type' => 'petrol']);

        /* The heading, not the bare words: the chart machinery below
           is still called the compliance mix in its own comments and
           variable names, and renaming that would say the code does
           something it does not. What must be gone is the card. */
        $this->assertStringNotContainsString('<h3>Compliance mix</h3>', $html);

        /* The location breakdown gave up its card to the grounds for
           closure, so neither of its charts is drawn. */
        $this->assertStringNotContainsString('id="cSectors"', $html);
        $this->assertStringNotContainsString('id="cDistrict"', $html);

        /* The trend, by contrast, is kept: the station list moved to
           the tile that opens it and freed this column up again. */
        $this->assertStringContainsString('id="cTrend"', $html);
    }

    /**
     * In the slots, not after them.
     *
     * "Keeps the layout" is a claim about where the markup lands: the
     * grounds for closure stand in the card the location chart holds
     * otherwise, and the siting comparison in the trend's. Appended
     * after the grid instead they would render below the fold, which
     * is the thing this page is built not to do. Checked by position,
     * since a string can be present and still be in the wrong place.
     */
    public function test_the_petrol_content_stands_inside_the_layout_slots(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->dashboard(['type' => 'petrol']);

        /* Anchored on the exact markup attributes, not on the bare
           class names: every one of these names also appears in the
           page's own stylesheet, which the layout renders into the
           head - so a bare "ops-mapcol" finds the CSS rule long
           before the div it styles. */
        $geoCard  = strpos($html, 'class="card geo-card"');
        $why      = strpos($html, 'Why stations must close');
        $mapCol   = strpos($html, 'class="ops-mapcol"');
        $right    = strpos($html, 'class="ops-right"');
        $siting   = strpos($html, 'Siting vs operations');
        $offstage = strpos($html, 'class="offstage"');

        foreach (compact('geoCard', 'why', 'mapCol', 'right', 'siting', 'offstage') as $name => $at) {
            $this->assertNotFalse($at, "{$name} is not on the page at all");
        }

        /* The grounds for closure stand in the geo card, which closes
           where the map column opens. */
        $this->assertGreaterThan($geoCard, $why);
        $this->assertLessThan($mapCol, $why);

        /* The siting comparison stands in the right-hand column. */
        $this->assertGreaterThan($right, $siting);

        /* And nothing petrol-specific trails the grid entirely. */
        $this->assertLessThan($offstage, $siting);
    }

    /** Those same slots are untouched for every other activity. */
    public function test_the_usual_cards_are_intact_without_petrol(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Compliance mix', $html);
        $this->assertStringContainsString('Trend &mdash; last 6 months', $html);
        $this->assertStringNotContainsString('Why stations must close', $html);
    }

    /**
     * The map, the mix chart and the server-side tally all read one
     * band set, and for petrol that set is the enforcement outcomes -
     * permanent closure among them, which no percentage can produce.
     */
    public function test_the_map_and_the_mix_read_the_deliberation_bands(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->dashboard(['type' => 'petrol']);

        /* The flag the map's own colouring keys off. */
        $this->assertStringContainsString('has_siting_violation', $html);
        $this->assertStringContainsString('PETROL_BANDS = true', $html);
        $this->assertStringContainsString('Permanent closure', $html);
        /* The band's own colour, from ComplianceBand. */
        $this->assertStringContainsString('#B71C1C', $html);
    }

    public function test_the_deliberation_tally_counts_a_flagged_station_as_permanent(): void
    {
        $this->petrolChecklist();

        /* Scores 95 - compliant on nothing but the number, and still a
           permanent closure because of where it stands. */
        $flagged = $this->inspection($this->entity(['name' => 'RISKY FUEL STOP']), ['compliance' => 95]);
        $this->answer($flagged, Inspection::PETROL_SITING_ITEMS[0], 'no');

        $clean = $this->inspection($this->entity(['name' => 'GOOD STATION']), ['compliance' => 99]);
        $this->answer($clean, Inspection::PETROL_SITING_ITEMS[0], 'yes');

        $response = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol']))
            ->assertOk();

        $tally = $response->viewData('petrolPanels')['deliberation'];

        $this->assertSame(1, $tally['permanent']['count']);
        $this->assertSame(1, $tally['compliant']['count']);
        $this->assertSame(0, $tally['improve']['count']);
        $this->assertSame(0, $tally['temporary']['count']);
    }

    /** The unnarrowed page keeps the picture across every activity. */
    public function test_the_petrol_panels_are_absent_from_the_unnarrowed_page(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $response = $this->actingAs($this->mayor())->get(route('dashboard'))->assertOk();

        $this->assertNull($response->viewData('petrolPanels'));
        $this->assertStringNotContainsString('Why stations must close', $response->getContent());
    }

    public function test_the_petrol_panels_are_absent_for_another_activity(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $response = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'building']))
            ->assertOk();

        $this->assertNull($response->viewData('petrolPanels'));
        $this->assertStringNotContainsString('Why stations must close', $response->getContent());
    }

    /* ---------------- Navigating the panels ---------------- */

    /**
     * Every petrol panel opens full screen.
     *
     * The frame moves the element named by data-chart into itself, so
     * the button is only real if that id is actually on the page -
     * which is what is checked here, rather than the button alone.
     */
    public function test_each_petrol_panel_has_a_working_full_view_button(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->dashboard(['type' => 'petrol']);

        foreach (['petrol-grounds', 'petrol-closures', 'mix-full', 'cTrend', 'list-closures'] as $id) {
            $this->assertStringContainsString('data-chart="' . $id . '"', $html,
                "no full-view button targets {$id}");
            $this->assertStringContainsString('id="' . $id . '"', $html,
                "the full-view button for {$id} points at an element that is not on the page");
        }
    }

    /**
     * No full-view button anywhere on the petrol page points at
     * something that is not there.
     *
     * The frame finds its panel by id and silently does nothing when
     * it cannot - so a button whose target has been renamed or
     * conditioned away is a dead control that still looks live. This
     * checks every button on the page, not only the ones added here.
     */
    public function test_no_full_view_button_points_at_a_missing_element(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->dashboard(['type' => 'petrol']);

        preg_match_all('/data-chart="([^"]+)"/', $html, $m);

        $this->assertNotEmpty($m[1], 'no full-view buttons on the page at all');

        foreach (array_unique($m[1]) as $target) {
            $this->assertStringContainsString('id="' . $target . '"', $html,
                "a full-view button targets \"{$target}\", which is not on the page");
        }
    }

    /** The button has to survive an empty scope, or it opens nothing. */
    public function test_the_full_view_targets_exist_on_an_empty_scope(): void
    {
        $html = $this->dashboard(['type' => 'petrol']);

        foreach (['petrol-grounds', 'petrol-closures', 'mix-full', 'list-closures'] as $id) {
            $this->assertStringContainsString('id="' . $id . '"', $html,
                "{$id} is missing when nothing is in scope");
        }
    }

    /* ---------------- The closure list ---------------- */

    /**
     * The "For closure" tile opens the stations behind it, and that
     * list is the only place they are enumerated.
     */
    public function test_the_closure_tile_opens_the_only_list_of_flagged_stations(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->dashboard(['type' => 'petrol']);

        $this->assertStringContainsString('data-chart="list-closures"', $html);
        $this->assertStringContainsString('id="list-closures"', $html);

        /* The right-hand card used to render the same rows as its own
           list. That markup must be gone - asserted on the row class
           rather than on how many times the name appears, since the
           name is also in the map's own data for its popup. */
        $this->assertStringNotContainsString('class="pc-row"', $html);
        $this->assertStringNotContainsString('class="pc-list"', $html);

        /* And the station is in the list the tile opens. */
        $pane = substr($html, (int) strpos($html, 'id="list-closures"'));
        $this->assertStringContainsString('RISKY FUEL STOP', $pane);
    }

    /**
     * A station told to close has to be told why. The ground is the
     * first thing its owner will contest, and a list without it is
     * not a finding anybody can act on.
     */
    public function test_the_closure_list_names_the_ground_for_each_station(): void
    {
        $this->petrolChecklist();

        $wetland = Inspection::PETROL_WETLAND_ZONING_CODES[0];

        /* Two grounds at once: zoned wetland, and failing plot size. */
        $both = $this->inspection($this->entity([
            'name' => 'TWO GROUNDS', 'zoning' => $wetland,
        ]));
        $this->answer($both, 51, 'no');

        /* One ground, and a different one. */
        $one = $this->inspection($this->entity(['name' => 'ONE GROUND']));
        $this->answer($one, 55, 'no');

        $response = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol']))
            ->assertOk();

        $html    = $response->getContent();
        $reasons = $response->viewData('petrolPanels')['reasons'];

        $this->assertStringContainsString('Ground for permanent closure', $html);

        $this->assertSame(
            ['Wetland zoning', 'Plot size'],
            $reasons[$both->id]
        );
        $this->assertSame(['Power line clearance'], $reasons[$one->id]);

        $this->assertStringContainsString('Wetland zoning', $html);
        $this->assertStringContainsString('Power line clearance', $html);
    }

    /** The list carries enough to identify a station, not just a name. */
    public function test_the_closure_list_identifies_each_station(): void
    {
        $this->petrolChecklist();

        $inspection = $this->inspection($this->entity([
            'name'     => 'RISKY FUEL STOP',
            'upi'      => '1/02/03/04/567',
            'district' => 'Kicukiro',
            'sector'   => 'Gahanga',
        ]));
        $this->answer($inspection, 51, 'no');

        $html = $this->dashboard(['type' => 'petrol']);

        foreach (['RISKY FUEL STOP', '1/02/03/04/567', 'Kicukiro', 'Gahanga'] as $expected) {
            $this->assertStringContainsString($expected, $html);
        }

        foreach (['Station', 'UPI', 'District', 'Sector'] as $column) {
            $this->assertStringContainsString('<th>' . $column . '</th>', $html);
        }

        /* Right-aligned, so it carries a class the others do not. */
        $this->assertStringContainsString('<th class="num">Compliance</th>', $html);
    }

    /**
     * The deliberation figures are readable without interacting.
     *
     * A reader should not have to hover a slice to learn how many
     * stations must close, and the colour key the map is read by
     * should not be hidden behind a tooltip either.
     */
    public function test_the_deliberation_figures_are_stated_in_the_markup(): void
    {
        $this->flagged('ONE');
        $this->flagged('TWO', 60);

        $html = $this->dashboard(['type' => 'petrol']);

        /* A legend row per band, carrying its own count and share. */
        foreach (['permanent', 'compliant', 'improve', 'temporary'] as $key) {
            $this->assertStringContainsString('data-band="' . $key . '"', $html);
        }

        $this->assertStringContainsString('class="mk-n"', $html);
        $this->assertStringContainsString('class="mk-pct"', $html);

        /* Two flagged stations, stated as a number in the page rather
           than only reachable through a tooltip. */
        $this->assertMatchesRegularExpression(
            '/data-band="permanent".*?class="mk-n">2</s', $html
        );
    }

    /**
     * The proportion is drawn as a bar, not a canvas.
     *
     * Four outcomes in a column this narrow left a pie no radius worth
     * drawing once a legend stood beside it, and a canvas fighting its
     * own aspect ratio is what "does not fit" looks like. A bar takes
     * the width it is given at any size.
     */
    public function test_the_deliberation_proportion_is_drawn_without_a_canvas(): void
    {
        $this->flagged('ONE');

        $html = $this->dashboard(['type' => 'petrol']);

        $this->assertStringContainsString('class="mix-bar"', $html);
        $this->assertStringContainsString('class="mb-seg"', $html);

        /* No mix canvas to mis-size, and so no mix chart to build. */
        $this->assertStringNotContainsString('id="cMix"', $html);
    }

    /** Off petrol the pie is untouched. */
    public function test_the_mix_pie_still_stands_without_petrol(): void
    {
        $this->flagged('ONE');

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="cMix"', $html);
        $this->assertStringNotContainsString('class="mix-bar"', $html);
    }

    /**
     * Siting and operations each open their own criteria, the way the
     * petrol category page's two gauges do - a figure a reader cannot
     * get behind is a figure they cannot act on.
     */
    public function test_siting_and_operations_each_open_their_own_criteria(): void
    {
        $this->flagged('ONE');

        $html = $this->dashboard(['type' => 'petrol']);

        foreach (['siting', 'operations'] as $group) {
            $this->assertStringContainsString(
                route('analysis.group', ['code' => 'petrol', 'group' => $group]),
                $html,
                "the {$group} figure does not open its own criteria"
            );
        }
    }

    /** The drill-through carries the scope the figure was counted on. */
    public function test_the_criteria_links_carry_the_scope(): void
    {
        $this->flagged('ONE');

        $html = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol', 'district' => 'Kicukiro']))
            ->assertOk()->getContent();

        $this->assertStringContainsString(
            route('analysis.group', [
                'code' => 'petrol', 'group' => 'siting', 'district' => 'Kicukiro',
            ]),
            $html
        );
    }

    /**
     * One number, one place.
     *
     * The closure count is reported by the tile and by the legend row
     * beside the pie. It used to be stated a third time in a heading
     * over a second copy of the list, which is the repetition this
     * guards against coming back.
     */
    public function test_the_closure_count_is_not_repeated_in_a_card_heading(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->dashboard(['type' => 'petrol']);

        /* The heading and the count that sat in it are both gone from
           the cards; the list's own head carries the figure once. */
        $this->assertDoesNotMatchRegularExpression(
            '/For permanent closure\s*<em>/', $html
        );
        $this->assertStringNotContainsString('<h3 class="sub-h3">For permanent closure</h3>', $html);

        /* The tile still reports it, and the legend still names the band. */
        $this->assertStringContainsString('For closure', $html);
        $this->assertStringContainsString('data-band="permanent"', $html);
    }

    /* ---------------- The executive page is still itself ---------------- */

    /** The fines cards stay exactly as they are, and so does the map. */
    public function test_the_fines_cards_and_the_map_are_untouched(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $html = $this->dashboard(['type' => 'petrol']);

        $this->assertStringContainsString('Total fines', $html);
        $this->assertStringContainsString('Paid', $html);
        $this->assertStringContainsString('Outstanding', $html);
        /* The executive map, not the category page's own. */
        $this->assertStringContainsString('cok-map', $html);
    }

    /* ---------------- What the panels say ---------------- */

    public function test_a_flagged_station_is_listed_for_permanent_closure(): void
    {
        $this->flagged('RISKY FUEL STOP');

        $response = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol']))
            ->assertOk();

        $stations = $response->viewData('petrolPanels')['stations'];

        $this->assertCount(1, $stations);
        $this->assertSame('RISKY FUEL STOP', $stations->first()->name);
        $this->assertStringContainsString('RISKY FUEL STOP', $response->getContent());
    }

    /** A compliant, correctly-sited station is not up for closure. */
    public function test_a_station_with_no_siting_failure_is_not_listed(): void
    {
        $this->petrolChecklist();

        $inspection = $this->inspection($this->entity(['name' => 'GOOD STATION']), ['compliance' => 99]);
        $this->answer($inspection, Inspection::PETROL_SITING_ITEMS[0], 'yes');

        $response = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol']))
            ->assertOk();

        $this->assertCount(0, $response->viewData('petrolPanels')['stations']);
    }

    /**
     * Each reason counted against what was actually assessed for it,
     * so the bar reads as a rate rather than a bare tally.
     */
    public function test_the_breakdown_counts_each_reason_against_what_was_assessed(): void
    {
        $this->petrolChecklist();

        /* Item 51 is Plot size, and is also PETROL_SITING_ITEMS[0] -
           one answer of 'no' both flags the station and counts
           against the Plot size bar, so it is recorded once. */
        $failing = $this->inspection($this->entity(['name' => 'PLOT TOO SMALL']));
        $this->answer($failing, 51, 'no');

        $passing = $this->inspection($this->entity(['name' => 'PLOT FINE']));
        $this->answer($passing, 51, 'yes');

        $response = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol']))
            ->assertOk();

        $bars = collect($response->viewData('petrolPanels')['breakdown']['bars'])
            ->keyBy('label');

        $this->assertSame(2, $bars['Plot size']['assessed']);
        $this->assertSame(1, $bars['Plot size']['failed']);
        $this->assertSame(50.0, (float) $bars['Plot size']['rate']);
    }

    /** Wetland zoning is a property of the premises, not an answer. */
    public function test_wetland_zoning_counts_as_a_reason_to_close(): void
    {
        $this->petrolChecklist();

        $wetland = Inspection::PETROL_WETLAND_ZONING_CODES[0];

        $inspection = $this->inspection(
            $this->entity(['name' => 'WETLAND STATION', 'zoning' => $wetland])
        );
        $this->answer($inspection, Inspection::PETROL_SITING_ITEMS[0], 'no');

        $response = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol']))
            ->assertOk();

        $bars = collect($response->viewData('petrolPanels')['breakdown']['bars'])
            ->keyBy('label');

        $this->assertSame(1, $bars['Wetland zoning']['failed']);
        $this->assertStringContainsString('Wetland zoning', $response->getContent());
    }

    /**
     * The figures are the category page's, read on the same scope, so
     * the two screens cannot disagree about which stations must close.
     */
    public function test_the_dashboard_and_the_category_page_agree(): void
    {
        $this->flagged('RISKY FUEL STOP');
        $this->flagged('ANOTHER BAD SITE', 70);

        $mayor = $this->mayor();

        $dashboard = $this->actingAs($mayor)
            ->get(route('dashboard', ['type' => 'petrol']))->assertOk();

        $category = $this->actingAs($mayor)
            ->get(route('type.show', ['code' => 'petrol']))->assertOk();

        $this->assertSame(
            $category->viewData('permanentStations')->pluck('name')->sort()->values()->all(),
            $dashboard->viewData('petrolPanels')['stations']->pluck('name')->sort()->values()->all()
        );

        $this->assertSame(
            $category->viewData('permanentBreakdown')['bars'],
            $dashboard->viewData('petrolPanels')['breakdown']['bars']
        );
    }

    /* ---------------- Scope and edges ---------------- */

    /** The panels read the page's own scope, district included. */
    public function test_the_panels_are_narrowed_by_district(): void
    {
        $this->petrolChecklist();

        $kicukiro = $this->inspection($this->entity(['name' => 'KICUKIRO STATION', 'district' => 'Kicukiro']));
        $this->answer($kicukiro, Inspection::PETROL_SITING_ITEMS[0], 'no');

        $gasabo = $this->inspection($this->entity(['name' => 'GASABO STATION', 'district' => 'Gasabo']));
        $this->answer($gasabo, Inspection::PETROL_SITING_ITEMS[0], 'no');

        $response = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'petrol', 'district' => 'Gasabo']))
            ->assertOk();

        $names = $response->viewData('petrolPanels')['stations']->pluck('name');

        $this->assertTrue($names->contains('GASABO STATION'));
        $this->assertFalse($names->contains('KICUKIRO STATION'));
    }

    /** A DEA is bound to their district, and the panels follow. */
    public function test_a_dea_sees_only_their_own_district(): void
    {
        $this->petrolChecklist();

        $kicukiro = $this->inspection($this->entity(['name' => 'KICUKIRO STATION', 'district' => 'Kicukiro']));
        $this->answer($kicukiro, Inspection::PETROL_SITING_ITEMS[0], 'no');

        $gasabo = $this->inspection($this->entity(['name' => 'GASABO STATION', 'district' => 'Gasabo']));
        $this->answer($gasabo, Inspection::PETROL_SITING_ITEMS[0], 'no');

        $dea = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $dea->assignRole('DEA');

        $response = $this->actingAs($dea->fresh())
            /* Asking for Gasabo anyway - the scope is the account's. */
            ->get(route('dashboard', ['type' => 'petrol', 'district' => 'Gasabo']))
            ->assertOk();

        $names = $response->viewData('petrolPanels')['stations']->pluck('name');

        $this->assertTrue($names->contains('KICUKIRO STATION'));
        $this->assertFalse($names->contains('GASABO STATION'));
    }

    /** No petrol work at all is an empty state, not an error. */
    public function test_an_empty_petrol_scope_renders(): void
    {
        $html = $this->dashboard(['type' => 'petrol']);

        $this->assertStringContainsString('No siting failure', $html);
        $this->assertStringContainsString('No station is for permanent closure', $html);
    }
}
