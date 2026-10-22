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
 * The executive dashboard once had the same problem, then dropped its
 * filter panel entirely in a later redesign - it is covered here only
 * by a guard against that panel coming back.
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

    public function test_the_supervisor_overview_carries_the_chosen_sector_for_the_dropdown_to_restore(): void
    {
        $html = $this->actingAs($this->seniorInspector())
            ->get(route('dashboard', ['district' => 'Kicukiro', 'sector' => 'Gatenga']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-sector="Gatenga"', $html);
        $this->assertNoDuplicateFilterWiring($html);
    }

    /**
     * The executive dashboard dropped its filter panel entirely - a
     * one-screen snapshot, nothing else - so there is no dropdown left
     * to restore, and none of the shared filter-bar script's wiring
     * (cascading selects, date popover) applies here any more. A
     * district/sector in the URL still reaches the controller and
     * narrows the snapshot - see ExecutiveDashboardTest for that - this
     * only guards against the filter panel itself coming back.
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
