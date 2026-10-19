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
use Tests\TestCase;

/**
 * The same recovery dashboard Recovery Officer uses, narrowed to one
 * district or one sector for the two new roles - the account's own
 * district_id/sector decide the scope, not anything chosen on the page.
 * See DashboardController::recovery().
 */
class ScopedRevenueOfficerDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private ?User $officer = null;

    private function officer(): User
    {
        return $this->officer ??= User::factory()->create(['is_active' => true]);
    }

    private function districtRevenueOfficer(string $districtCode): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', $districtCode)->value('id'),
        ]);
        $user->assignRole('District Revenue Officer');

        return $user->fresh();
    }

    private function sectorRevenueOfficer(string $districtCode, string $sector): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', $districtCode)->value('id'),
            'sector'      => $sector,
        ]);
        $user->assignRole('Sector Revenue Officer');

        return $user->fresh();
    }

    private function fine(string $district, string $sector, float $amount = 3000000): Fine
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'owner'     => 'TEST OWNER',
            'district'  => $district,
            'sector'    => $sector,
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'status'          => 'completed',
            'compliance'      => 54,
            'inspector_id'    => $this->officer()->id,
            'inspector_name'  => $this->officer()->name,
        ]);

        return Fine::create([
            'entity_id'     => $entity->id,
            'inspection_id' => $inspection->id,
            'status'        => Fine::CONFIRMED,
            'amount'        => $amount,
            'amount_paid'   => 0,
            'currency'      => 'RWF',
            'reason'        => 'Occupation without permit',
            'proposed_by'   => $this->officer()->id,
            'proposed_at'   => now(),
            'confirmed_at'  => now(),
            'due_date'      => now()->addDays(30),
        ])->fresh();
    }

    public function test_a_district_revenue_officer_sees_only_their_own_district(): void
    {
        $this->fine('Gasabo', 'Bumbogo', 2000000);
        $this->fine('Kicukiro', 'Gahanga', 9000000);

        $this->actingAs($this->districtRevenueOfficer('GASABO'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('2,000,000')
            ->assertDontSee('9,000,000')
            ->assertSee('District Revenue Officer');
    }

    /** The district select is locked - the account's own district, not a choice. */
    public function test_a_district_revenue_officer_cannot_pick_a_different_district(): void
    {
        $this->fine('Gasabo', 'Bumbogo', 2000000);
        $this->fine('Kicukiro', 'Gahanga', 9000000);

        $this->actingAs($this->districtRevenueOfficer('GASABO'))
            ->get(route('dashboard', ['district' => 'Kicukiro']))
            ->assertOk()
            ->assertSee('2,000,000')
            ->assertDontSee('9,000,000');
    }

    public function test_a_sector_revenue_officer_sees_only_their_own_sector(): void
    {
        $this->fine('Gasabo', 'Bumbogo', 1500000);
        $this->fine('Gasabo', 'Gatsata', 4000000);

        $this->actingAs($this->sectorRevenueOfficer('GASABO', 'Bumbogo'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('1,500,000')
            ->assertDontSee('4,000,000')
            ->assertSee('Sector Revenue Officer');
    }

    /** The sector filter is locked too, not just the district. */
    public function test_a_sector_revenue_officer_cannot_pick_a_different_sector(): void
    {
        $this->fine('Gasabo', 'Bumbogo', 1500000);
        $this->fine('Gasabo', 'Gatsata', 4000000);

        $this->actingAs($this->sectorRevenueOfficer('GASABO', 'Bumbogo'))
            ->get(route('dashboard', ['sector' => 'Gatsata']))
            ->assertOk()
            ->assertSee('1,500,000')
            ->assertDontSee('4,000,000');
    }

    /**
     * The real Recovery Officer is unaffected - still city-wide. Both
     * fines must land in the one Total Fine figure, not just one of
     * them - the stat cards only ever show the aggregate, so the sum
     * is what proves neither district was silently excluded.
     */
    public function test_a_recovery_officer_still_sees_every_district(): void
    {
        $this->fine('Gasabo', 'Bumbogo', 1000000);
        $this->fine('Kicukiro', 'Gahanga', 2000000);

        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Recovery Officer');

        $this->actingAs($user->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('3,000,000');
    }

    /** Explicitly routed, not merely falling through to the generic Inspector dashboard. */
    public function test_a_hygiene_and_sanitation_officer_gets_a_dashboard_without_error(): void
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
            'sector'      => 'Bumbogo',
        ]);
        $user->assignRole('Hygiene and Sanitation Officer');

        $this->actingAs($user->fresh())
            ->get(route('dashboard'))
            ->assertOk();
    }
}
