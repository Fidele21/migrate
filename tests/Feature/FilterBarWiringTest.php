<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Two screens - the activity page (type.show) and the supervisor's
 * Overview - each carried their own leftover copy of the district/
 * sector/cell cascading and date-popover logic the shared filter-bar
 * script (layouts.app) already provides generically.
 *
 * That left both broken in a different way: the local copy on
 * type.show and the supervisor Overview never set data-sector/
 * data-cell, so the shared script restored the Sector and Cell selects
 * to "All" on reload even though the filter was actually applied; and
 * the Period button had two (sometimes three) click listeners toggling
 * the same popover, which cancelled each other out and made the button
 * look dead. The fix is to let the shared script own all of it and
 * strip the local copies down to whatever it does not already do (the
 * collapsible panel on the Overview).
 *
 * The executive dashboard - which the Chief Inspector, the Senior
 * Inspector and the Director now read too - went the other way: it
 * carries a filter of its own, on purpose, because the shared script
 * leaves Sector and Cell disabled until a district is chosen and that
 * screen must let either be chosen on its own. It is guarded here
 * against adopting #fpanel, which would hand it back that cascade.
 */
class FilterBarWiringTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function seniorInspector(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Senior Inspector');

        return $user->fresh();
    }

    /** Every input[type=date] the shared script binds comes from one place now. */
    private function assertNoDuplicateFilterWiring(string $html): void
    {
        $this->assertStringNotContainsString(
            'own closure', $html,
            'a page-local copy of the date-popover script is still present'
        );
        $this->assertSame(
            1, substr_count($html, "getElementById('date-btn')"),
            'the date button is still wired by more than one script'
        );
        $this->assertStringNotContainsString(
            "onclick=\"event.stopPropagation();document.getElementById('date-pop')",
            $html,
            'the date button still has its own inline toggle, racing the shared script'
        );
    }

    public function test_the_activity_page_carries_the_chosen_sector_for_the_dropdown_to_restore(): void
    {
        $html = $this->actingAs($this->seniorInspector())
            ->get(route('type.show', ['code' => 'building', 'district' => 'Kicukiro', 'sector' => 'Gatenga']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-sector="Gatenga"', $html);
        $this->assertNoDuplicateFilterWiring($html);
    }

    /**
     * A Senior Inspector reads the executive overview now, which keeps
     * the chosen sector a different way: the option is rendered
     * selected by the server rather than restored by a script from a
     * data attribute. The thing that matters is unchanged - the
     * sector survives the reload and the control says so.
     */
    public function test_the_overview_keeps_the_chosen_sector_in_its_own_control(): void
    {
        $html = $this->actingAs($this->seniorInspector())
            ->get(route('dashboard', ['district' => 'Kicukiro', 'sector' => 'Gatenga']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('<option value="Gatenga" selected', $html);
        $this->assertStringNotContainsString('id="fpanel"', $html);
    }

    /**
     * The executive dashboard keeps its own filter rather than the
     * shared one, and must go on doing so: #fpanel brings with it the
     * cascade that leaves Sector and Cell disabled until a district is
     * picked, which is the one thing this screen's filter exists to
     * avoid. See DashboardController::locationOptions().
     */
    public function test_the_executive_dashboard_has_no_filter_panel(): void
    {
        $mayor = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $mayor->assignRole('Lord Mayor');

        $html = $this->actingAs($mayor->fresh())
            ->get(route('dashboard', ['district' => 'Kicukiro', 'sector' => 'Gatenga']))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('id="fpanel"', $html);
    }
}
