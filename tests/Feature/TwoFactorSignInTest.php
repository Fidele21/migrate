<?php

namespace Tests\Feature;

use App\Mail\SignInCode;
use App\Models\User;
use App\Services\TwoFactor;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/**
 * A code from an authenticator app, after the password.
 *
 * Covers the two halves separately, because they fail differently:
 *
 *   THE CHALLENGE   an enrolled account is not signed in by a correct
 *                   password. The thing to prove here is the negative -
 *                   that the session is NOT authenticated between the
 *                   password and the code - because a bug there is
 *                   invisible from the screen: the officer is redirected
 *                   to the challenge either way and never notices that
 *                   anything behind it was already open to them.
 *
 *   THE ENROLMENT   the four inspection ranks are made to set one up,
 *                   and nobody else is.
 *
 * See AuthController::login(), TwoFactorChallengeController,
 * TwoFactorController and App\Http\Middleware\RequireTwoFactor.
 */
class TwoFactorSignInTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * An officer, enrolled or not.
     *
     * The factory enrols by default - see Database\Factories\UserFactory,
     * which explains why - so "enrolled" here is the plain create() and
     * the un-enrolled account is the one that asks for a state.
     */
    private function account(string $role = 'Inspector', bool $enrolled = true): User
    {
        $factory = User::factory();

        if (! $enrolled) {
            $factory = $factory->withoutAuthenticator();
        }

        $user = $factory->create([
            'is_active'            => true,
            'password'             => 'correct-password',
            'must_change_password' => false,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /**
     * The code the holder's app would be showing.
     *
     * Generated with the library's own defaults rather than through
     * App\Services\TwoFactor, deliberately: if that class ever changed
     * the algorithm, the digit count or the period, every phone already
     * enrolled would stop working, and a test that generated its codes
     * the same new way would still pass. This is the phone's side of the
     * agreement, written out independently.
     */
    private function codeFor(User $user): string
    {
        return (new Google2FA())->getCurrentOtp($user->two_factor_secret);
    }

    /**
     * Password accepted, and a method picked - the two steps that now
     * stand between a sign-in page and a code field.
     */
    private function passwordThenChoose(User $user, string $method): void
    {
        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password']);
        $this->post(route('two-factor.method'), ['method' => $method]);
    }

    /**
     * The code that was actually mailed.
     *
     * Read back off the Mailable rather than out of the database, which
     * holds only a hash - and which is the point: what is stored must
     * not be enough to sign in with.
     */
    private function mailedCode(): ?string
    {
        $code = null;

        Mail::assertSent(SignInCode::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return $code;
    }

    /* ==============================================================
       The challenge
       ============================================================== */

    public function test_a_correct_password_alone_does_not_sign_in_an_enrolled_account(): void
    {
        $user = $this->account();

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertRedirect(route('two-factor.challenge'));

        /* The whole point. Not "redirected to the challenge" - not
           signed in. */
        $this->assertGuest();
    }

    /** And nothing behind the challenge is open in the meantime. */
    public function test_the_platform_is_not_reachable_while_a_code_is_outstanding(): void
    {
        $user = $this->account();

        $this->passwordThenChoose($user, 'app');

        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_the_right_code_completes_the_sign_in(): void
    {
        $user = $this->account();

        $this->passwordThenChoose($user, 'app');

        $this->post(route('two-factor.verify'), ['code' => $this->codeFor($user)])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user->fresh());
        $this->assertNotNull($user->fresh()->last_login_at);
    }

    public function test_a_wrong_code_does_not_sign_anyone_in(): void
    {
        $user = $this->account();

        $this->passwordThenChoose($user, 'app');

        $this->post(route('two-factor.verify'), ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    /**
     * A wrong code counts against the same three-strikes lockout a wrong
     * password does. Without this, an attacker holding the password has
     * unlimited guesses at six digits.
     */
    public function test_three_wrong_codes_lock_the_account(): void
    {
        $user = $this->account();

        $this->passwordThenChoose($user, 'app');

        for ($i = 0; $i < 3; $i++) {
            $this->post(route('two-factor.verify'), ['code' => '000000']);
        }

        $this->assertTrue($user->fresh()->isLocked());

        // And the right code now has to wait like everything else.
        $this->post(route('two-factor.verify'), ['code' => $this->codeFor($user->fresh())])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    /**
     * The same six digits cannot be presented twice, even inside the
     * thirty seconds they are valid for - see
     * App\Services\TwoFactor::verify().
     */
    public function test_a_code_cannot_be_used_a_second_time(): void
    {
        $user = $this->account();
        $code = $this->codeFor($user);

        $this->passwordThenChoose($user, 'app');
        $this->post(route('two-factor.verify'), ['code' => $code])
            ->assertRedirect(route('dashboard'));

        $this->post(route('logout'));

        // Same code, same thirty-second slice, second attempt.
        $this->passwordThenChoose($user, 'app');
        $this->post(route('two-factor.verify'), ['code' => $code])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    public function test_a_recovery_code_signs_in_and_is_then_spent(): void
    {
        $user  = $this->account();
        $codes = $user->two_factor_recovery_codes;

        $this->passwordThenChoose($user, 'app');
        $this->post(route('two-factor.verify'), ['code' => $codes[0]])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user->fresh());
        $this->assertSame(7, $user->fresh()->twoFactorRecoveryCodesLeft());

        $this->post(route('logout'));

        // The same one, a second time.
        $this->passwordThenChoose($user, 'app');
        $this->post(route('two-factor.verify'), ['code' => $codes[0]])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    /** Typed off a printout, in lower case, without the hyphen. */
    public function test_a_recovery_code_is_accepted_however_it_is_typed(): void
    {
        $user = $this->account();
        $code = strtolower(str_replace('-', ' ', $user->two_factor_recovery_codes[0]));

        $this->passwordThenChoose($user, 'app');
        $this->post(route('two-factor.verify'), ['code' => $code])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user->fresh());
    }

    /** A browser left on the challenge page over a weekend is not one code from a session. */
    public function test_a_half_finished_sign_in_expires(): void
    {
        $user = $this->account();

        $this->passwordThenChoose($user, 'app');

        /* Past the pending window, which is deliberately longer than the
           emailed code's own ten minutes - see
           TwoFactorChallengeController::PENDING_MINUTES. */
        $this->travel(16)->minutes();

        $this->post(route('two-factor.verify'), ['code' => $this->codeFor($user)])
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    /** Nobody reaches the challenge without having passed a password first. */
    public function test_the_challenge_cannot_be_reached_without_a_password(): void
    {
        $this->get(route('two-factor.challenge'))->assertRedirect(route('login'));
        $this->post(route('two-factor.verify'), ['code' => '000000'])->assertRedirect(route('login'));
    }

    /** An account deactivated while the page sat open does not get in. */
    public function test_an_account_deactivated_mid_sign_in_is_refused(): void
    {
        $user = $this->account();

        $this->passwordThenChoose($user, 'app');

        $user->update(['is_active' => false]);

        $this->post(route('two-factor.verify'), ['code' => $this->codeFor($user)])
            ->assertRedirect(route('login'));

        $this->assertGuest();
    }

    /* An account that never enrolled used to sign in on its password
       alone. It does not any more - every account has an emailed code
       to fall back on - which is the subject of
       test_a_password_alone_never_signs_anybody_in() below. */

    /* ==============================================================
       Choosing where the code arrives
       ============================================================== */

    /** An enrolled account is offered both ways, with the address masked. */
    public function test_an_enrolled_account_is_offered_both_methods(): void
    {
        $user = $this->account('Inspector');

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password']);

        $this->get(route('two-factor.challenge'))
            ->assertOk()
            /* Presented as a dialog, not a page of its own - it is a
               question asked in the middle of signing in. */
            ->assertSee('role="dialog"', false)
            ->assertSee('Email')
            ->assertSee('Authenticator app')
            ->assertSee($user->maskedEmail())
            /* Masked, not whole: a sign-in screen is readable by
               whoever is standing behind the officer. */
            ->assertDontSee($user->email);
    }

    /** With no app enrolled there is nothing to choose, so the menu is skipped. */
    public function test_an_account_without_an_app_goes_straight_to_the_email_code(): void
    {
        $user = $this->account('Secretary', enrolled: false);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password']);

        $this->get(route('two-factor.challenge'))->assertRedirect(route('two-factor.code'));
    }

    /** Nobody signs in on a password alone any more, enrolled or not. */
    public function test_a_password_alone_never_signs_anybody_in(): void
    {
        $user = $this->account('Secretary', enrolled: false);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password'])
            ->assertRedirect(route('two-factor.challenge'));

        $this->assertGuest();
        $this->get(route('dashboard'))->assertRedirect(route('login'));
    }

    public function test_the_emailed_code_signs_in(): void
    {
        Mail::fake();
        $user = $this->account('Secretary', enrolled: false);

        $this->passwordThenChoose($user, 'email');

        Mail::assertSent(SignInCode::class, fn ($m) => $m->hasTo($user->email));

        $this->post(route('two-factor.verify'), ['code' => $this->mailedCode()])
            ->assertRedirect(route('dashboard'));

        $this->assertAuthenticatedAs($user->fresh());
    }

    /** What is stored is a hash - the database copy is not a credential. */
    public function test_the_emailed_code_is_not_stored_in_plain(): void
    {
        Mail::fake();
        $user = $this->account('Secretary', enrolled: false);

        $this->passwordThenChoose($user, 'email');

        $stored = $user->fresh()->two_factor_email_hash;

        $this->assertNotNull($stored);
        $this->assertNotSame($this->mailedCode(), $stored);
    }

    public function test_a_wrong_emailed_code_is_refused_and_counts_against_the_lockout(): void
    {
        Mail::fake();
        $user = $this->account('Secretary', enrolled: false);

        $this->passwordThenChoose($user, 'email');

        $this->post(route('two-factor.verify'), ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
        $this->assertSame(1, $user->fresh()->failed_login_attempts);
    }

    /** Single use: the same code cannot sign two devices in. */
    public function test_an_emailed_code_cannot_be_used_twice(): void
    {
        Mail::fake();
        $user = $this->account('Secretary', enrolled: false);

        $this->passwordThenChoose($user, 'email');
        $code = $this->mailedCode();

        $this->post(route('two-factor.verify'), ['code' => $code])->assertRedirect(route('dashboard'));
        $this->post(route('logout'));

        $this->passwordThenChoose($user, 'email');
        $this->post(route('two-factor.verify'), ['code' => $code])->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    public function test_an_expired_emailed_code_is_refused(): void
    {
        Mail::fake();
        $user = $this->account('Secretary', enrolled: false);

        $this->passwordThenChoose($user, 'email');
        $code = $this->mailedCode();

        $this->travel((int) config('two_factor.email.ttl_minutes') + 1)->minutes();

        $this->post(route('two-factor.verify'), ['code' => $code])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    /**
     * Enough wrong guesses kill the code itself.
     *
     * Driven against the model rather than through the sign-in screen,
     * because over HTTP it is unreachable: the account locks on three
     * failed attempts (User::MAX_LOGIN_ATTEMPTS) and the code allows
     * five, so the stricter limit always bites first. That is the right
     * way round - this is the backstop, not the gate - and the test says
     * so rather than pretending the screen can reach it.
     */
    public function test_the_emailed_code_dies_after_too_many_guesses(): void
    {
        $user = $this->account('Secretary', enrolled: false);
        $code = $user->issueSignInCode();

        for ($i = 0; $i < (int) config('two_factor.email.max_attempts'); $i++) {
            $this->assertFalse($user->verifySignInCode('000000'));
        }

        $this->assertTrue($user->fresh()->signInCodeIsLocked());

        // Even the code that was actually issued is now dead.
        $this->assertFalse($user->fresh()->verifySignInCode($code));
    }

    /** The account's own three-strikes lockout is what an attacker meets first. */
    public function test_three_wrong_emailed_codes_lock_the_account(): void
    {
        Mail::fake();
        $user = $this->account('Secretary', enrolled: false);

        $this->passwordThenChoose($user, 'email');

        for ($i = 0; $i < 3; $i++) {
            $this->post(route('two-factor.verify'), ['code' => '000000']);
        }

        $this->assertTrue($user->fresh()->isLocked());

        $this->post(route('two-factor.verify'), ['code' => $this->mailedCode()])
            ->assertSessionHasErrors('code');

        $this->assertGuest();
    }

    /** An inbox is not a weapon: a fresh code cannot be demanded on repeat. */
    public function test_a_second_code_cannot_be_asked_for_straight_away(): void
    {
        Mail::fake();
        $user = $this->account('Secretary', enrolled: false);

        $this->passwordThenChoose($user, 'email');

        $this->post(route('two-factor.send'))->assertSessionHasErrors('code');

        Mail::assertSentCount(1);

        // Once the cooling-off has passed, another may be had.
        $this->travel((int) config('two_factor.email.resend_seconds') + 1)->seconds();
        $this->post(route('two-factor.send'))->assertRedirect(route('two-factor.code'));

        Mail::assertSentCount(2);
    }

    /** Loading the code screen must never send mail - only asking does. */
    public function test_no_mail_is_sent_by_merely_opening_the_screens(): void
    {
        Mail::fake();
        $user = $this->account('Secretary', enrolled: false);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password']);
        $this->get(route('two-factor.challenge'));
        $this->get(route('two-factor.code'));
        $this->get(route('two-factor.code'));

        Mail::assertNothingSent();
    }

    /** A method the account does not have cannot be asked for. */
    public function test_an_account_without_an_app_cannot_choose_it(): void
    {
        $user = $this->account('Secretary', enrolled: false);

        $this->post(route('login'), ['email' => $user->email, 'password' => 'correct-password']);

        $this->post(route('two-factor.method'), ['method' => 'app'])
            ->assertRedirect(route('two-factor.challenge'));

        $this->assertGuest();
    }

    /* ==============================================================
       Who is made to enrol
       ============================================================== */

    public static function requiredRoles(): array
    {
        return [
            ['Chief Inspector'],
            ['Senior Inspector'],
            ['Director of Inspection'],
            ['Inspector'],
        ];
    }

    /** @dataProvider requiredRoles */
    public function test_the_inspection_ranks_are_sent_to_set_one_up(string $role): void
    {
        $user = $this->account($role, enrolled: false);

        $this->actingAs($user)
            ->get(route('dashboard'))
            ->assertRedirect(route('two-factor.setup'));
    }

    public function test_other_roles_are_not_made_to_enrol(): void
    {
        foreach (['Secretary', 'Recovery Officer', 'Administrator', 'Lord Mayor'] as $role) {
            $user = $this->account($role, enrolled: false);

            $this->assertFalse($user->mustRegisterTwoFactor(), "{$role} should not be forced to enrol");
        }
    }

    /** The enrolment screen itself is reachable, or the redirect above is a loop. */
    public function test_the_setup_screen_is_reachable_by_an_officer_who_must_enrol(): void
    {
        $user = $this->account('Inspector', enrolled: false);

        $response = $this->actingAs($user)->get(route('two-factor.setup'))->assertOk();

        /* The QR code is drawn by this server and written into the page,
           not fetched from an image service with the secret in the URL -
           see App\Services\TwoFactor::qrSvg(). */
        $response->assertSee('<svg', false)
                 ->assertDontSee('chart.googleapis.com')
                 ->assertSee('authenticator');

        /* The secret is written when the QR code is drawn - but the
           account is not enrolled by that alone. */
        $this->assertNotNull($user->fresh()->two_factor_secret);
        $this->assertFalse($user->fresh()->twoFactorEnabled());
    }

    /**
     * The name the authenticator app lists this platform under.
     *
     * Its own setting, not config('app.name') - an app shows this in a
     * narrow column beside an officer's personal accounts, where "CoK
     * Inspection Platform" is truncated to something they cannot pick
     * out. See config/two_factor.php.
     */
    public function test_the_authenticator_app_lists_a_short_name(): void
    {
        $user      = $this->account('Inspector', enrolled: false);
        $twoFactor = app(TwoFactor::class);

        $this->actingAs($user)->get(route('two-factor.setup'))->assertOk();

        $uri = $twoFactor->otpauthUri($user->fresh(), $user->fresh()->two_factor_secret);

        $this->assertStringContainsString('CoK-IDMS', $uri);
        $this->assertStringNotContainsString('Inspection Platform', $uri);
    }

    /** Reloading the page must not hand out a second key, invalidating the one just scanned. */
    public function test_the_secret_survives_a_reload_of_the_setup_screen(): void
    {
        $user = $this->account('Inspector', enrolled: false);

        $this->actingAs($user)->get(route('two-factor.setup'));
        $first = $user->fresh()->two_factor_secret;

        $this->actingAs($user->fresh())->get(route('two-factor.setup'));

        $this->assertSame($first, $user->fresh()->two_factor_secret);
    }

    public function test_enrolment_needs_a_code_that_works(): void
    {
        $user = $this->account('Inspector', enrolled: false);

        $this->actingAs($user)->get(route('two-factor.setup'));

        $this->actingAs($user->fresh())
            ->post(route('two-factor.confirm'), ['code' => '000000'])
            ->assertSessionHasErrors('code');

        $this->assertFalse($user->fresh()->twoFactorEnabled());
    }

    public function test_a_confirmed_enrolment_switches_it_on_and_issues_recovery_codes(): void
    {
        $user = $this->account('Inspector', enrolled: false);

        $this->actingAs($user)->get(route('two-factor.setup'));
        $user = $user->fresh();

        $this->actingAs($user)
            ->post(route('two-factor.confirm'), ['code' => $this->codeFor($user)])
            ->assertRedirect(route('two-factor.codes'))
            ->assertSessionHas('two_factor_codes');

        $this->assertTrue($user->fresh()->twoFactorEnabled());
        $this->assertSame(TwoFactor::RECOVERY_CODE_COUNT, $user->fresh()->twoFactorRecoveryCodesLeft());

        // And the platform opens up again.
        $this->actingAs($user->fresh())->get(route('dashboard'))->assertOk();
    }

    /**
     * The panel on My Account, rendered in both states.
     *
     * Compiling is not rendering: the enabled half reads
     * two_factor_confirmed_at and the recovery count, and a template
     * that compiles will still fall over on a null there.
     */
    public function test_the_my_account_panel_renders_either_way(): void
    {
        $enrolled = $this->account('Senior Inspector');

        $this->actingAs($enrolled)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Sign-in from your phone')
            ->assertSee('8 of 8');

        $notEnrolled = $this->account('Secretary', enrolled: false);

        $this->actingAs($notEnrolled)
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Set up authenticator app');
    }

    /** An officer who is running out of recovery codes is told so. */
    public function test_the_panel_warns_when_the_recovery_codes_are_nearly_gone(): void
    {
        $user = $this->account('Senior Inspector');

        $user->forceFill([
            'two_factor_recovery_codes' => array_slice($user->two_factor_recovery_codes, 0, 1),
        ])->save();

        $this->actingAs($user->fresh())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Almost out of recovery codes');
    }

    /* ==============================================================
       Taking it off again
       ============================================================== */

    public function test_a_required_role_cannot_switch_it_off(): void
    {
        $user = $this->account('Inspector');

        $this->actingAs($user)
            ->delete(route('two-factor.destroy'), ['current_password' => 'correct-password'])
            ->assertSessionHasErrors('current_password');

        $this->assertTrue($user->fresh()->twoFactorEnabled());
    }

    public function test_anybody_else_may_switch_it_off_with_their_password(): void
    {
        $user = $this->account('Secretary');

        $this->actingAs($user)
            ->delete(route('two-factor.destroy'), ['current_password' => 'wrong'])
            ->assertSessionHasErrors('current_password');
        $this->assertTrue($user->fresh()->twoFactorEnabled());

        $this->actingAs($user->fresh())
            ->delete(route('two-factor.destroy'), ['current_password' => 'correct-password'])
            ->assertRedirect(route('profile.edit'));

        $this->assertFalse($user->fresh()->twoFactorEnabled());
        $this->assertNull($user->fresh()->two_factor_secret);
    }

    /** The lost phone: an administrator clears it, and the officer re-enrols. */
    public function test_an_administrator_clears_a_lost_phone(): void
    {
        $user  = $this->account('Inspector');
        $admin = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $admin->assignRole('Administrator');

        $this->actingAs($admin->fresh())
            ->post(route('users.reset.2fa', $user))
            ->assertRedirect();

        $this->assertFalse($user->fresh()->twoFactorEnabled());
        $this->assertNull($user->fresh()->two_factor_secret);

        /* Cleared, not exempted: the officer is met by the enrolment
           screen rather than let through on a password. */
        $this->assertTrue($user->fresh()->mustRegisterTwoFactor());
    }

    /**
     * The button is on the account list, and only where there is an
     * enrolment to clear.
     *
     * hasTwoFactorEnrolment() answers that without decrypting the
     * secret, which matters on a page that asks it of every row - see
     * the method's own docblock.
     */
    public function test_the_account_list_offers_the_reset_only_where_there_is_one(): void
    {
        $enrolled    = $this->account('Inspector');
        $notEnrolled = $this->account('Secretary', enrolled: false);

        $admin = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $admin->assignRole('Administrator');

        $this->assertTrue($enrolled->hasTwoFactorEnrolment());
        $this->assertFalse($notEnrolled->hasTwoFactorEnrolment());

        $this->actingAs($admin->fresh())
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee(route('users.reset.2fa', $enrolled), false)
            ->assertDontSee(route('users.reset.2fa', $notEnrolled), false);
    }

    /** Nothing to reset is said, rather than silently reported as done. */
    public function test_resetting_an_account_that_never_enrolled_is_refused(): void
    {
        $user  = $this->account('Secretary', enrolled: false);
        $admin = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $admin->assignRole('Administrator');

        $this->actingAs($admin->fresh())
            ->post(route('users.reset.2fa', $user))
            ->assertSessionHasErrors('user');
    }

    /** Nobody else may clear somebody's second factor. */
    public function test_an_ordinary_officer_cannot_clear_another_accounts_authenticator(): void
    {
        $user = $this->account('Inspector');
        $peer = $this->account('Inspector');

        $this->actingAs($peer)
            ->post(route('users.reset.2fa', $user))
            ->assertForbidden();

        $this->assertTrue($user->fresh()->twoFactorEnabled());
    }

    /* ==============================================================
       At rest
       ============================================================== */

    /** The secret is not readable in the table it is stored in. */
    public function test_the_secret_is_encrypted_in_the_database(): void
    {
        $user = $this->account();

        $stored = \DB::table('users')->where('id', $user->id)->value('two_factor_secret');

        $this->assertNotSame($user->two_factor_secret, $stored);
        $this->assertStringNotContainsString($user->two_factor_secret, (string) $stored);
    }
}
