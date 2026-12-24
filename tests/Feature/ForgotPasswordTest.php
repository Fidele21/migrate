<?php

namespace Tests\Feature;

use App\Mail\PasswordResetLink;
use App\Models\User;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

/**
 * A holder who has forgotten their password can reset it themselves,
 * through an emailed link, rather than waiting on an administrator.
 * See ForgotPasswordController.
 */
class ForgotPasswordTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * No authenticator app on the account: this file is about the
     * password, and an enrolled account would be sent to the code
     * challenge rather than to the dashboard. The challenge itself is
     * covered by TwoFactorSignInTest.
     */
    private function account(): User
    {
        $user = User::factory()->withoutAuthenticator()->create(['is_active' => true]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    public function test_the_request_screen_opens(): void
    {
        $this->get(route('password.request'))->assertOk();
    }

    public function test_requesting_a_link_for_a_real_address_sends_the_branded_mail(): void
    {
        Mail::fake();
        $user = $this->account();

        $this->post(route('password.email'), ['email' => $user->email])
            ->assertRedirect()
            ->assertSessionHas('status');

        Mail::assertSent(PasswordResetLink::class, fn ($mail) => $mail->hasTo($user->email));
    }

    /** No hint that the address does or doesn't hold an account. */
    public function test_requesting_a_link_for_an_unknown_address_shows_the_same_message_and_sends_nothing(): void
    {
        Mail::fake();

        $unknown = $this->post(route('password.email'), ['email' => 'nobody@kigalicity.gov.rw'])
            ->assertRedirect()
            ->assertSessionHas('status');

        $known = $this->post(route('password.email'), ['email' => $this->account()->email])
            ->assertRedirect()
            ->assertSessionHas('status');

        $this->assertSame(
            $unknown->getSession()->get('status'),
            $known->getSession()->get('status'),
        );

        Mail::assertNotSent(PasswordResetLink::class, fn ($mail) => $mail->hasTo('nobody@kigalicity.gov.rw'));
    }

    public function test_the_reset_screen_opens_with_a_token(): void
    {
        $user = $this->account();

        $this->get(route('password.reset', ['token' => 'whatever-token', 'email' => $user->email]))
            ->assertOk()
            ->assertSee($user->email);
    }

    public function test_a_valid_token_resets_the_password_and_signs_in_with_it(): void
    {
        $user = $this->account();
        $token = Password::createToken($user);

        $this->post(route('password.store'), [
            'token'                 => $token,
            'email'                 => $user->email,
            'password'              => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertRedirect(route('login'));

        $this->assertTrue(Hash::check('a-brand-new-password', $user->fresh()->password));
        $this->assertFalse($user->fresh()->must_change_password);

        /* The second factor, not the dashboard: every account on this
           platform now answers a code as well as a password, and
           reaching that screen is what proves the new password was
           accepted. See TwoFactorSignInTest for the rest of the
           journey. */
        $this->post(route('login'), [
            'email' => $user->email, 'password' => 'a-brand-new-password',
        ])->assertRedirect(route('two-factor.challenge'));
    }

    public function test_an_invalid_token_is_refused(): void
    {
        $user = $this->account();

        $this->post(route('password.store'), [
            'token'                 => 'not-the-real-token',
            'email'                 => $user->email,
            'password'              => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertSessionHasErrors('email');

        $this->assertFalse(Hash::check('a-brand-new-password', $user->fresh()->password));
    }

    /** A reset is also an unlock, the same rule an administrator's own reset follows. */
    public function test_resetting_the_password_clears_a_login_lockout(): void
    {
        $user = $this->account();

        for ($i = 0; $i < 3; $i++) {
            $this->post(route('login'), ['email' => $user->email, 'password' => 'wrong']);
        }
        $this->assertTrue($user->fresh()->isLocked());

        $token = Password::createToken($user);

        $this->post(route('password.store'), [
            'token'                 => $token,
            'email'                 => $user->email,
            'password'              => 'a-brand-new-password',
            'password_confirmation' => 'a-brand-new-password',
        ])->assertRedirect(route('login'));

        $this->assertFalse($user->fresh()->isLocked());
        $this->assertSame(0, $user->fresh()->failed_login_attempts);
    }
}
