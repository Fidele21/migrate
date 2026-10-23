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

    /** Not offered on an ordinary first or second typo - only once it looks like someone is stuck. */
    public function test_the_whatsapp_contact_is_not_offered_after_one_or_two_failed_attempts(): void
    {
        $user = $this->account();

        $this->followingRedirects()->post(route('login'), ['email' => $user->email, 'password' => 'wrong-1'])
            ->assertDontSee('Chat with support');

        $this->followingRedirects()->post(route('login'), ['email' => $user->email, 'password' => 'wrong-2'])
            ->assertDontSee('Chat with support');
    }

    public function test_the_whatsapp_contact_appears_after_three_failed_attempts(): void
    {
        $user = $this->account();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong-1']);
        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong-2']);

        $this->followingRedirects()->post(route('login'), ['email' => $user->email, 'password' => 'wrong-3'])
            ->assertSee('Chat with support')
            ->assertDontSee('0782 253 882');
    }

    /** A mistyped email matches no account, so it must still count towards the threshold. */
    public function test_an_unrecognised_email_also_counts_towards_the_whatsapp_threshold(): void
    {
        $this->post(route('login'), ['email' => 'nobody1@example.com', 'password' => 'x']);
        $this->post(route('login'), ['email' => 'nobody2@example.com', 'password' => 'x']);

        $this->followingRedirects()->post(route('login'), ['email' => 'nobody3@example.com', 'password' => 'x'])
            ->assertSee('Chat with support');
    }

    public function test_a_successful_login_resets_the_count_for_the_next_session(): void
    {
        $user = $this->account();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong-1']);
        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong-2']);
        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertRedirect(route('dashboard'));

        $this->post(route('logout'));

        $this->followingRedirects()->post(route('login'), ['email' => $user->email, 'password' => 'wrong-again'])
            ->assertDontSee('Chat with support');
    }
}
