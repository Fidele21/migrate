<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Three wrong passwords in a row locks the account for a cooling-off
 * period - a guess cannot simply be retried forever. See
 * AuthController::login() and User::recordFailedLogin()/isLocked().
 */
class AuthLockoutTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    private function account(): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'password'  => 'correct-password',
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    public function test_two_wrong_passwords_do_not_lock_the_account(): void
    {
        $user = $this->account();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong-1'])
            ->assertSessionHasErrors('email');
        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong-2'])
            ->assertSessionHasErrors('email');

        $this->assertFalse($user->fresh()->isLocked());

        // The third attempt, correct this time, still succeeds.
        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertRedirect(route('dashboard'));
    }

    public function test_three_wrong_passwords_lock_the_account(): void
    {
        $user = $this->account();

        for ($i = 0; $i < 3; $i++) {
            $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong']);
        }

        $this->assertTrue($user->fresh()->isLocked());
        $this->assertSame(3, $user->fresh()->failed_login_attempts);
    }

    /** Once locked, even the correct password has to wait. */
    public function test_a_locked_account_is_refused_even_with_the_correct_password(): void
    {
        $user = $this->account();

        for ($i = 0; $i < 3; $i++) {
            $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong']);
        }

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_a_successful_login_clears_any_earlier_failed_attempts(): void
    {
        $user = $this->account();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong']);
        $this->assertSame(1, $user->fresh()->failed_login_attempts);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertRedirect(route('dashboard'));

        $this->assertSame(0, $user->fresh()->failed_login_attempts);
        $this->assertFalse($user->fresh()->isLocked());
    }

    /** An administrator's reset is also an unlock. */
    public function test_an_administrators_password_reset_lifts_a_lockout(): void
    {
        $user = $this->account();

        for ($i = 0; $i < 3; $i++) {
            $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong']);
        }
        $this->assertTrue($user->fresh()->isLocked());

        $admin = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $admin->assignRole('Administrator');

        $this->actingAs($admin->fresh())
            ->post(route('users.reset', $user))
            ->assertRedirect();

        $this->assertFalse($user->fresh()->isLocked());
        $this->assertSame(0, $user->fresh()->failed_login_attempts);
    }

    /** A deactivated account is refused for its own reason, independent of the lock. */
    public function test_a_deactivated_account_is_refused_regardless_of_lockout(): void
    {
        $user = $this->account();
        $user->update(['is_active' => false]);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertSessionHasErrors('email');

        $this->assertGuest();
    }

    public function test_the_login_page_offers_a_forgot_password_link(): void
    {
        $this->get(route('login'))
            ->assertOk()
            ->assertSee(route('password.request'), false);
    }
}
