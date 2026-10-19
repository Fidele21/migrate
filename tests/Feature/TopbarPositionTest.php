<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The topbar introduces a signed-in officer by their own job post, not
 * the system role that governs what they may do - a name is
 * introduced by who someone is at work, not by the permission tier
 * the platform happens to file them under. See layouts/app.blade.php.
 */
class TopbarPositionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_the_topbar_shows_the_job_post_once_one_is_set(): void
    {
        $user = User::factory()->create(['is_active' => true, 'position' => 'Environmental Officer']);
        $user->assignRole('Inspector');

        $this->actingAs($user->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Environmental Officer');
    }

    /** No position set yet - the line still has to say something, so it falls back to the role. */
    public function test_the_topbar_falls_back_to_the_role_with_no_position_set(): void
    {
        $user = User::factory()->create(['is_active' => true, 'position' => null]);
        $user->assignRole('Inspector');

        $this->actingAs($user->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Inspector');
    }
}
