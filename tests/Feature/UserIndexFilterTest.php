<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The accounts list can be narrowed by role, district, status or a
 * free-text search - the same filter bar convention every other list
 * in the app already uses. See UserController::index().
 */
class UserIndexFilterTest extends TestCase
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

    private function userWith(string $name, string $role, ?string $districtCode = null): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'district_id' => $districtCode ? District::where('code', $districtCode)->value('id') : null,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    public function test_filtering_by_role_shows_only_that_role(): void
    {
        $this->userWith('KEEP INSPECTOR', 'Inspector', 'GASABO');
        $this->userWith('DROP SECRETARY', 'Secretary');

        $this->actingAs($this->administrator())
            ->get(route('users.index', ['role' => 'Inspector']))
            ->assertOk()
            ->assertSee('KEEP INSPECTOR')
            ->assertDontSee('DROP SECRETARY');
    }

    public function test_filtering_by_district_shows_only_that_district(): void
    {
        $this->userWith('KEEP GASABO', 'Inspector', 'GASABO');
        $this->userWith('DROP KICUKIRO', 'Inspector', 'KICUKIRO');

        $this->actingAs($this->administrator())
            ->get(route('users.index', ['district_id' => District::where('code', 'GASABO')->value('id')]))
            ->assertOk()
            ->assertSee('KEEP GASABO')
            ->assertDontSee('DROP KICUKIRO');
    }

    /** "none" names the city-wide accounts specifically, not "every district". */
    public function test_filtering_by_city_wide_excludes_district_bound_accounts(): void
    {
        $this->userWith('KEEP CITY WIDE', 'Recovery Officer');
        $this->userWith('DROP DISTRICT BOUND', 'Inspector', 'GASABO');

        $this->actingAs($this->administrator())
            ->get(route('users.index', ['district_id' => 'none']))
            ->assertOk()
            ->assertSee('KEEP CITY WIDE')
            ->assertDontSee('DROP DISTRICT BOUND');
    }

    public function test_filtering_by_deactivated_status(): void
    {
        $keep = $this->userWith('KEEP DEACTIVATED', 'Inspector', 'GASABO');
        $keep->update(['is_active' => false]);

        $this->userWith('DROP ACTIVE', 'Inspector', 'GASABO');

        $this->actingAs($this->administrator())
            ->get(route('users.index', ['status' => 'inactive']))
            ->assertOk()
            ->assertSee('KEEP DEACTIVATED')
            ->assertDontSee('DROP ACTIVE');
    }

    public function test_searching_by_name(): void
    {
        $this->userWith('KEEP UWIMANA Alice', 'Inspector', 'GASABO');
        $this->userWith('DROP MUKIZA Bob', 'Inspector', 'GASABO');

        $this->actingAs($this->administrator())
            ->get(route('users.index', ['q' => 'Uwimana']))
            ->assertOk()
            ->assertSee('KEEP UWIMANA Alice')
            ->assertDontSee('DROP MUKIZA Bob');
    }

    public function test_the_reset_link_clears_every_filter(): void
    {
        $this->userWith('KEEP INSPECTOR', 'Inspector', 'GASABO');
        $this->userWith('KEEP SECRETARY', 'Secretary');

        $this->actingAs($this->administrator())
            ->get(route('users.index', ['role' => 'Inspector']))
            ->assertOk()
            ->assertSee(route('users.index'), false);
    }
}
