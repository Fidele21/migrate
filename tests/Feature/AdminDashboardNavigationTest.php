<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The administrator's own overview opens the filtered accounts list
 * from its stat tiles and its role/district breakdowns, rather than
 * being a dead end with numbers on it. See
 * DashboardController::administrator().
 */
class AdminDashboardNavigationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function administrator(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Administrator');

        return $user->fresh();
    }

    public function test_the_inactive_stat_tile_links_to_the_filtered_list(): void
    {
        $this->actingAs($this->administrator())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('users.index', ['status' => 'inactive']), false);
    }

    public function test_a_role_row_links_to_that_roles_own_accounts(): void
    {
        $inspector = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $inspector->assignRole('Inspector');

        $this->actingAs($this->administrator())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('users.index', ['role' => 'Inspector']), false);
    }

    public function test_a_district_row_links_to_that_districts_own_accounts(): void
    {
        $inspector = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $inspector->assignRole('Inspector');

        $this->actingAs($this->administrator())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee(
                route('users.index', ['district_id' => District::where('code', 'GASABO')->value('id')]),
                false
            );
    }

    public function test_the_jump_links_are_present(): void
    {
        $this->actingAs($this->administrator())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('#overview', false)
            ->assertSee('#breakdown', false)
            ->assertSee('#activity', false)
            ->assertSee('#platform', false);
    }
}
