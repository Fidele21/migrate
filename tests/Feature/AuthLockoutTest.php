<?php

namespace Tests\Feature;

use App\Mail\SignInCode;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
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

    /**
     * No authenticator app on the account.
     *
     * Every account answers a second factor now, so this does not avoid
     * the challenge - it decides which one. With no app enrolled, email
     * is the only method, the chooser is skipped, and completeSignIn()
     * below can walk the whole journey without a TOTP secret. This file
     * is about what three wrong passwords do; the codes themselves are
     * TwoFactorSignInTest's subject.
     */
    private function account(): User
    {
        $user = User::factory()->withoutAuthenticator()->create([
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

        // The third attempt, correct this time, still gets through.
        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertRedirect(route('two-factor.challenge'));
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

        /* Cleared by the sign-in completing, which now means the code as
           well as the password - so the whole journey is walked rather
           than the first half of it. */
        $this->completeSignIn($user)->assertRedirect(route('dashboard'));

        $this->assertSame(0, $user->fresh()->failed_login_attempts);
        $this->assertFalse($user->fresh()->isLocked());
    }

    /**
     * Password, emailed code, in.
     *
     * These accounts have no authenticator app - see account() above -
     * so email is their only method, the chooser is skipped, and the
     * code has to be read back out of the mail that was sent.
     */
    private function completeSignIn(User $user): \Illuminate\Testing\TestResponse
    {
        Mail::fake();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password']);
        /* Picking the method is what records it for the request that
           follows; choosing email is also what sends the mail. */
        $this->post(route('two-factor.method'), ['method' => 'email']);

        $code = null;
        Mail::assertSent(SignInCode::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $this->post(route('two-factor.verify'), ['code' => $code]);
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

    /**
     * AuthController::countFailedAttempt() builds up the count a failed
     * sign-in attempt leaves in the session - checked directly against
     * the session rather than by rendering a second, separate request,
     * since the test session driver (array, see phpunit.xml) does not
     * itself persist across separate $this->post() calls the way a
     * browser's cookie and the database driver used outside testing do.
     */
    public function test_a_failed_attempt_is_counted_in_the_session(): void
    {
        $user = $this->account();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong'])
            ->assertSessionHasErrors('email')
            ->assertSessionHas('login_fail_count', 1);
    }

    /** A mistyped email matches no account, so it must still count towards the threshold. */
    public function test_an_unrecognised_email_also_counts_towards_the_threshold(): void
    {
        $this->withSession(['login_fail_count' => 2])
            ->post(route('login'), ['email' => 'nobody@example.com', 'password' => 'x'])
            ->assertSessionHas('login_fail_count', 3);
    }

    public function test_a_successful_login_clears_the_failed_attempt_count(): void
    {
        $user = $this->account();

        $this->withSession(['login_fail_count' => 2]);

        $this->completeSignIn($user)
            ->assertRedirect(route('dashboard'))
            ->assertSessionMissing('login_fail_count');
    }

    /**
     * The view's own half of the behaviour, rendered directly rather
     * than through an HTTP round trip - $errors has to be a real
     * ViewErrorBag for @if($errors->any()) to behave as it does for an
     * actual failed sign-in, which a plain GET to the login page never
     * carries on its own.
     */
    private function renderLoginPageWithError(int $failCount): string
    {
        $errors = new ViewErrorBag();
        $errors->put('default', new MessageBag(['email' => 'Those credentials do not match our records.']));

        session(['login_fail_count' => $failCount]);

        return view('auth.login')->with('errors', $errors)->render();
    }

    /** Not offered on an ordinary first or second typo - only once it looks like someone is stuck. */
    public function test_the_whatsapp_contact_is_not_offered_below_the_threshold(): void
    {
        $this->assertStringNotContainsString('Chat with support', $this->renderLoginPageWithError(1));
        $this->assertStringNotContainsString('Chat with support', $this->renderLoginPageWithError(2));
    }

    public function test_the_whatsapp_contact_appears_past_the_threshold(): void
    {
        $html = $this->renderLoginPageWithError(3);

        $this->assertStringContainsString('Chat with support', $html);
        $this->assertStringNotContainsString('0782 253 882', $html);
    }
}
