<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Choosing Desk Review on the executive dashboard draws the One Stop
 * Center's own dashboard.
 *
 * A desk review is a file read at a desk. There is no premises to score,
 * no mean to take, no fine to chase and nothing to put on a compliance
 * band - so narrowed to desk reviews the executive page's own panels
 * answer questions the work does not raise. The Center's screen answers
 * the ones it does: how many projects were reviewed, how many held up,
 * and what became of the rest.
 *
 * It is the same screen and not a copy of it. One partial draws both -
 * osc/partials/dashboard.blade.php - and every figure on either comes
 * from App\Services\OscRegister, so a desk review counted on the Center's
 * portal and counted here is the same desk review. What these tests pin
 * down is the three ways the two screens differ:
 *
 *   TWO MORE TILES  how many projects were reviewed at all, and how many
 *                   of them complied. An executive reads the desk as a
 *                   whole before reading what is wrong with it.
 *
 *   NO ISSUE STRAND the parcels carrying something, and the bars that
 *                   break them down by district, are not here. That is
 *                   the Center's own work on its own register.
 *
 *   NO DEAD LINKS   the DEA and the Director of Inspection read these
 *                   figures and hold no osc.portal, so the four tiles
 *                   that open the Center's register carry the figure
 *                   without a link into a 403. The two added ones open
 *                   the page's own frame instead, so those are openable
 *                   by every office that reads this dashboard.
 *
 * And that it is instead of, not as well as: the executive page's own
 * panels are not drawn underneath, because every chart in them would be
 * looking for a canvas that is not on the page.
 */
class ExecutiveDeskReviewPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /* ==============================================================
       Fixtures
       ============================================================== */

    /**
     * An office that reads this dashboard and the Center's portal too.
     *
     * Both offices that asked for the portal hold it - see
     * RolePermissionSeeder - and the Chief Inspector reads the executive
     * screen as well, so this is the account the tiles' links are tested
     * through.
     */
    private function chiefInspector(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Chief Inspector');

        return $user->fresh();
    }

    /**
     * An office that reads this dashboard and nothing of the Center's.
     *
     * The DEA, and not a Mayor: both Mayors hold osc.portal - see
     * RolePermissionSeeder - and the DEA, like the Director of
     * Inspection, does not. All four read this dashboard.
     */
    private function dea(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('DEA');

        return $user->fresh();
    }

    private function inspector(): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function premises(array $overrides = []): Entity
    {
        return Entity::create(array_merge([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'owner'     => 'MUKAMANA Alice',
            'upi'       => '1/' . fake()->unique()->numberBetween(10, 99)
                                . '/02/03/' . fake()->unique()->numberBetween(1000, 9999),
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
            'cell'      => 'Rukiri I',
            'latitude'  => -1.9536,
            'longitude' => 30.1044,
        ], $overrides))->recordPrimaryParcel();
    }

    /**
     * A desk review as the register counts one.
     *
     * Sealed, completed and decided, which is the whole of what
     * OscRegister::presentable() admits - a review missing any of the
     * three is counted nowhere on this screen, so a fixture without all
     * three is a fixture for an empty page.
     */
    private function review(string $decision, array $overrides = []): Inspection
    {
        $inspector = $this->inspector();

        $review = Inspection::create(array_merge([
            'entity_id'       => $this->premises()->id,
            'type_code'       => 'desk_review',
            'stage'           => 'ncp',
            'inspection_date' => now()->subDays(12)->toDateString(),
            'reviewed_on'     => now()->subDays(12)->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => Inspection::COMPLETED,
            'decision'        => [$decision],
        ], $overrides));

        $review->documents()->create([
            'type'        => 'report',
            'status'      => 'approved',
            'district_id' => $inspector->district_id,
            'title'       => 'Desk review report',
            'created_by'  => $inspector->id,
            'sealed_at'   => now(),
        ]);

        return $review;
    }

    private function dashboard(array $query = [], ?User $as = null): string
    {
        return $this->actingAs($as ?: $this->chiefInspector())
            ->get(route('dashboard', $query))
            ->assertOk()
            ->getContent();
    }

    /** The figure one tile carries, whichever way the tile is drawn. */
    private function tile(string $html, string $label): ?string
    {
        return preg_match(
            '~<b>([\d,]+)</b>\s*<span>' . preg_quote($label, '~') . '</span>~',
            $html,
            $m
        ) ? $m[1] : null;
    }

    /* ==============================================================
       The Center's screen takes over
       ============================================================== */

    public function test_desk_review_draws_the_centers_dashboard_instead_of_this_pages_panels(): void
    {
        $this->review(Inspection::DECISION_COMPLIANT);

        $html = $this->dashboard(['type' => 'desk_review']);

        /* The Center's own panels. */
        $this->assertStringContainsString('Review outcomes', $html);
        $this->assertStringContainsString('Files we have answered', $html);
        $this->assertStringContainsString('Issued against reviewed', $html);

        /* Instead of, not as well as. #ops-stats is the executive
           page's own row of tiles and the Summary tile is its last, so
           their absence is how we know the grid was replaced rather
           than appended to. Asserted on the markup and not on the
           caption - "The Summary" is also a comment in this page's own
           stylesheet, which goes down with every version of it. */
        $this->assertStringNotContainsString('id="ops-stats"', $html);
        $this->assertStringNotContainsString('data-chart="list-summary"', $html);
    }

    /**
     * And only there. Every other scope keeps the executive page.
     */
    public function test_every_other_scope_keeps_this_pages_own_panels(): void
    {
        $this->review(Inspection::DECISION_COMPLIANT);

        foreach ([[], ['type' => 'building']] as $query) {
            $html = $this->dashboard($query);

            $this->assertStringContainsString('id="ops-stats"', $html);
            $this->assertStringContainsString('data-chart="list-summary"', $html);
            $this->assertStringNotContainsString('Total reviewed projects', $html);
            $this->assertStringNotContainsString('Review outcomes', $html);
        }
    }

    /* ==============================================================
       The two tiles this screen adds
       ============================================================== */

    /**
     * Both added tiles open the rows behind them, and open the ones
     * they counted.
     *
     * Not the Center's register: that list is every incompliant review
     * and never a compliant one, so neither figure has a tab on it to
     * point at. They open the page's own frame, pointed at the pane
     * that asks OscRegister the very query each figure was counted with
     * - see DashboardController::executiveList()'s 'desk-reviews'.
     */
    public function test_both_added_tiles_open_the_rows_they_counted(): void
    {
        $this->review(Inspection::DECISION_COMPLIANT);
        $this->review(Inspection::DECISION_INCOMPLIANT);

        $html = $this->dashboard(['type' => 'desk_review']);

        /* The shell the frame fills, and the two tiles that point at
           it - each with its own rows. */
        $this->assertStringContainsString('id="list-desk-reviews"', $html);

        $all = route('dashboard.list', ['pane' => 'desk-reviews', 'type' => 'desk_review']);
        $compliant = route('dashboard.list', [
            'pane' => 'desk-reviews', 'outcome' => 'compliant', 'type' => 'desk_review',
        ]);

        $this->assertStringContainsString('data-src="' . e($all) . '"', $html);
        $this->assertStringContainsString('data-src="' . e($compliant) . '"', $html);

        /* And the panes themselves hold what the tiles said: two
           reviews in all, one of which complied. */
        $rows = $this->actingAs($this->chiefInspector())
            ->get($all)->assertOk()->getContent();
        $this->assertStringContainsString('<b class="lf-count">2</b>', $rows);
        $this->assertStringContainsString('desk reviews in this scope', $rows);

        $rows = $this->actingAs($this->chiefInspector())
            ->get($compliant)->assertOk()->getContent();
        $this->assertStringContainsString('<b class="lf-count">1</b>', $rows);
        $this->assertStringContainsString('desk review in this scope', $rows);
    }

    /**
     * And the tile looks like a tile.
     *
     * .chart-expand is a 24px button in a card's corner everywhere else
     * on these screens, so a tile wearing it needs the override that
     * takes its position and size back. Without the panel's own skin on
     * the page the two added tiles collapse into icons in the corner of
     * the row, which is the kind of fault a passing test suite happily
     * ships - so the rule is asserted rather than assumed.
     */
    public function test_a_tile_that_opens_the_frame_is_still_drawn_as_a_tile(): void
    {
        $this->review(Inspection::DECISION_COMPLIANT);

        $html = $this->dashboard(['type' => 'desk_review']);

        $this->assertStringContainsString('.ops-indicators .stat.chart-expand{position:relative', $html);
        $this->assertStringContainsString('.ops-indicators .stat .stat-open{position:absolute', $html);
    }

    /**
     * And the pane counts the register, not the inspection scope.
     *
     * The scope holds every desk_review inspection, an unsealed draft
     * included; the tile counts the sealed, finished, decided ones. A
     * pane drawn from the scope would open more rows than the figure
     * above it, which is the defect this pane exists to avoid.
     */
    public function test_the_pane_leaves_out_what_the_tile_did_not_count(): void
    {
        $this->review(Inspection::DECISION_COMPLIANT);

        $draft = $this->review(Inspection::DECISION_COMPLIANT);
        $draft->documents()->update(['sealed_at' => null, 'status' => 'draft']);

        $url = route('dashboard.list', ['pane' => 'desk-reviews', 'type' => 'desk_review']);

        $html = $this->dashboard(['type' => 'desk_review']);
        $this->assertSame('1', $this->tile($html, 'Total reviewed projects'));

        $rows = $this->actingAs($this->chiefInspector())
            ->get($url)->assertOk()->getContent();

        $this->assertStringContainsString('<b class="lf-count">1</b>', $rows);
    }

    /** A panel is the dashboard's own data, and no wider than it. */
    public function test_the_pane_is_refused_to_an_office_the_dashboard_is_not_for(): void
    {
        $this->actingAs($this->inspector())
            ->get(route('dashboard.list', ['pane' => 'desk-reviews']))
            ->assertForbidden();
    }

    public function test_the_two_added_tiles_count_the_register_the_rings_are_drawn_from(): void
    {
        $this->review(Inspection::DECISION_COMPLIANT);
        $this->review(Inspection::DECISION_COMPLIANT);
        $this->review(Inspection::DECISION_INCOMPLIANT);

        $html = $this->dashboard(['type' => 'desk_review']);

        /* Three files read, two of which held up - and the third is the
           one the Center's own four tiles are about. */
        $this->assertSame('3', $this->tile($html, 'Total reviewed projects'));
        $this->assertSame('2', $this->tile($html, 'Compliant'));
        $this->assertSame('1', $this->tile($html, 'Incompliant Desk Review'));
    }

    /**
     * A review the Unit has not finished with is on nobody's dashboard.
     *
     * The same gate the Center's portal reads: until the report is
     * sealed the finding is the reviewer's working draft and can still
     * be signed the other way. The tile that would otherwise be wrong is
     * "Total reviewed projects", which is why it is asserted here and
     * not only above.
     */
    public function test_an_unsealed_review_is_not_counted_as_reviewed(): void
    {
        $review = $this->review(Inspection::DECISION_COMPLIANT);
        $review->documents()->update(['sealed_at' => null, 'status' => 'draft']);

        $html = $this->dashboard(['type' => 'desk_review']);

        $this->assertSame('0', $this->tile($html, 'Total reviewed projects'));
        $this->assertSame('0', $this->tile($html, 'Compliant'));
    }

    /* ==============================================================
       And the one it drops
       ============================================================== */

    public function test_the_parcels_carrying_an_issue_are_not_on_this_screen(): void
    {
        $this->review(Inspection::DECISION_INCOMPLIANT);

        $html = $this->dashboard(['type' => 'desk_review']);

        /* Neither the tile nor the bars that break it down. */
        $this->assertStringNotContainsString('Parcels with an issue', $html);
        $this->assertStringNotContainsString('Issues by district', $html);
        $this->assertStringNotContainsString('oscDistrict', $html);
    }

    /**
     * And the way in is on the page: Desk Review is one of the Activity
     * filter's own choices, so nobody has to type a query string to
     * reach this screen.
     */
    public function test_the_activity_filter_offers_the_way_into_desk_review(): void
    {
        $html = $this->dashboard();

        $this->assertStringContainsString(
            'href="' . e(route('dashboard', ['type' => 'desk_review'])) . '"',
            $html
        );
    }

    /* ==============================================================
       Who can get underneath a figure
       ============================================================== */

    public function test_an_office_holding_the_portal_gets_its_tiles_as_links(): void
    {
        $this->review(Inspection::DECISION_INCOMPLIANT);

        $html = $this->dashboard(['type' => 'desk_review'], $this->chiefInspector());

        $this->assertStringContainsString(route('osc.reviews', ['standing' => 'owed']), $html);
    }

    /**
     * And an office that does not hold it gets the figures and no links.
     *
     * A tile that opens a 403 is worse than a tile that opens nothing,
     * so the figure is drawn as a plain tile. The figures themselves are
     * not withheld: the DEA reads the city's desk reviews from this page,
     * and what is refused them is the Center's own screens.
     */
    public function test_an_office_without_the_portal_gets_the_figures_and_no_links(): void
    {
        $this->review(Inspection::DECISION_INCOMPLIANT);

        $dea = $this->dea();
        $this->assertFalse($dea->can('osc.portal'));

        $html = $this->dashboard(['type' => 'desk_review'], $dea);

        $this->assertSame('1', $this->tile($html, 'Total reviewed projects'));
        $this->assertSame('1', $this->tile($html, 'Incompliant Desk Review'));

        /* Nothing of the Center's is linked to. */
        $this->assertStringNotContainsString(route('osc.reviews'), $html);
        $this->assertStringNotContainsString(route('osc.index'), $html);

        /* The two that open the page's own frame still do: those rows
           are this dashboard's, and this office reads this dashboard. */
        $this->assertStringContainsString('id="list-desk-reviews"', $html);
        $this->assertStringContainsString('data-chart="list-desk-reviews"', $html);
    }
}
