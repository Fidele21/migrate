<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Sector Revenue Officer and Hygiene and Sanitation Officer are bound
 * to one sector within their district - narrower than the existing
 * district-bound roles, which stop at the district. See
 * UserController::applyScopeRules() and User::isSectorBound().
 */
class UserSectorRoleTest extends TestCase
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

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name'        => 'MUKAMANA Claire',
            'email'       => 'claire@kigalicity.gov.rw',
            'role'        => 'Sector Revenue Officer',
            'district_id' => District::where('code', 'GASABO')->value('id'),
            'sector'      => 'Bumbogo',
        ];
    }

    public function test_the_create_screen_renders_the_new_roles_and_the_sector_field(): void
    {
        $this->actingAs($this->administrator())
            ->get(route('users.create'))
            ->assertOk()
            ->assertSee('District Revenue Officer')
            ->assertSee('Sector Revenue Officer')
            ->assertSee('Hygiene and Sanitation Officer')
            ->assertSee('name="sector"', false);
    }

    public function test_a_sector_revenue_officer_can_be_created_with_a_valid_sector(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('users.store'), $this->payload())
            ->assertRedirect(route('users.index'));

        $user = User::where('email', 'claire@kigalicity.gov.rw')->firstOrFail();

        $this->assertTrue($user->hasRole('Sector Revenue Officer'));
        $this->assertSame('Bumbogo', $user->sector);
        $this->assertSame(District::where('code', 'GASABO')->value('id'), $user->district_id);
        $this->assertTrue($user->isSectorBound());
    }

    public function test_a_sector_revenue_officer_without_a_sector_is_refused(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('users.store'), $this->payload(['sector' => null]))
            ->assertSessionHasErrors('sector');

        $this->assertSame(0, User::where('email', 'claire@kigalicity.gov.rw')->count());
    }

    /** A sector from a different district is not that district's own. */
    public function test_a_sector_that_does_not_belong_to_the_district_is_refused(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('users.store'), $this->payload([
                'district_id' => District::where('code', 'GASABO')->value('id'),
                'sector'      => 'Nyarugunga', // a Kicukiro sector, not Gasabo's
            ]))
            ->assertSessionHasErrors('sector');
    }

    public function test_a_hygiene_and_sanitation_officer_follows_the_same_rule(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('users.store'), $this->payload([
                'role' => 'Hygiene and Sanitation Officer',
            ]))
            ->assertRedirect(route('users.index'));

        $user = User::where('email', 'claire@kigalicity.gov.rw')->firstOrFail();
        $this->assertSame('Bumbogo', $user->sector);
    }

    /** A district-bound role is not sector-bound - no sector is kept. */
    public function test_a_district_revenue_officer_keeps_no_sector(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('users.store'), $this->payload([
                'role'   => 'District Revenue Officer',
                'sector' => 'Bumbogo',
            ]))
            ->assertRedirect(route('users.index'));

        $user = User::where('email', 'claire@kigalicity.gov.rw')->firstOrFail();
        $this->assertNull($user->sector);
        $this->assertFalse($user->isSectorBound());
    }

    /** A city-wide Recovery Officer needs neither a district nor a sector. */
    public function test_a_recovery_officer_needs_no_district_or_sector(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('users.store'), $this->payload([
                'role'        => 'Recovery Officer',
                'district_id' => null,
                'sector'      => null,
            ]))
            ->assertRedirect(route('users.index'));

        $user = User::where('email', 'claire@kigalicity.gov.rw')->firstOrFail();
        $this->assertNull($user->district_id);
        $this->assertNull($user->sector);
        $this->assertTrue($user->isCityWide());
    }

    /** A District Revenue Officer, like any other district-bound role, must name one. */
    public function test_a_district_revenue_officer_must_have_a_district(): void
    {
        $this->actingAs($this->administrator())
            ->post(route('users.store'), $this->payload([
                'role'        => 'District Revenue Officer',
                'district_id' => null,
                'sector'      => null,
            ]))
            ->assertSessionHasErrors('district_id');
    }

    public function test_editing_a_sector_bound_role_clears_the_sector_if_the_role_changes(): void
    {
        $target = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
            'sector'      => 'Bumbogo',
        ]);
        $target->assignRole('Sector Revenue Officer');

        $this->actingAs($this->administrator())
            ->put(route('users.update', $target), $this->payload([
                'role'   => 'Recovery Officer',
                'district_id' => null,
                'sector' => null,
            ]))
            ->assertRedirect(route('users.index'));

        $target->refresh();
        $this->assertNull($target->sector);
        $this->assertTrue($target->hasRole('Recovery Officer'));
    }
}
