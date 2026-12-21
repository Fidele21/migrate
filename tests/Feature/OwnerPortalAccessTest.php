<?php

namespace Tests\Feature;

use App\Mail\OwnerInvitationOtp;
use App\Models\District;
use App\Models\OwnerInvitation;
use App\Models\OwnerInvitationEvent;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\InvitesPremisesOwners;
use Tests\TestCase;

/**
 * Getting into the premises owner portal, and being kept out of it.
 *
 * The portal has no account behind it: the token is the credential and a
 * one-time code proves the address. These tests are about that pair - what
 * each half does on its own, what neither does, and what happens when
 * somebody holds one and not the other.
 */
class OwnerPortalAccessTest extends TestCase
{
    use RefreshDatabase;
    use InvitesPremisesOwners;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Mail::fake();
    }

    private function officer(): User
    {
        $user = User::factory()->create([
            'name'        => 'KAYITESI Alphonsine',
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Senior Inspector');

        return $user->fresh();
    }

    private function inspector(): User
    {
        $user = User::factory()->create([
            'name'        => 'NSHIMIYIMANA Eric',
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');
        $this->dispatchEveryActivityTo($user);

        return $user->fresh();
    }

    /** @return array{0: OwnerInvitation, 1: string} */
    private function invitation(int $days = 14): array
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        return $this->issueInvitation($inspection, $officer, days: $days);
    }

    /* ==============================================================
       The token on its own
       ============================================================== */

    public function test_a_token_that_names_nothing_is_a_plain_404(): void
    {
        /* Indistinguishable from a token that names something private.
           Any difference between the two is a way to ask this platform
           whether a given link was ever issued. */
        $this->get(route('owner.portal.open', ['token' => str_repeat('a', 43)]))
            ->assertNotFound();
    }

    public function test_a_malformed_token_never_reaches_the_application(): void
    {
        foreach (["../../etc/passwd", "'; DROP TABLE owner_invitations; --", 'short', '<script>'] as $nonsense) {
            $response = $this->get('/premises-response/' . urlencode($nonsense));

            $this->assertContains($response->status(), [404, 405],
                'A malformed token must be refused by the route, not resolved.');
        }

        /* And the table is still there, which is the point of the second
           case above. */
        $this->assertTrue(\Schema::hasTable('owner_invitations'));
    }

    public function test_the_link_alone_shows_no_findings(): void
    {
        [, $token] = $this->invitation();

        $this->get(route('owner.portal.open', ['token' => $token]))
            ->assertOk()
            /* The premises, yes - the holder has to know which link this
               is. The findings, never: anybody holding a forwarded link
               reaches this page. */
            ->assertSee('BLESSED HOUSE')
            ->assertDontSee('fire extinguisher')
            ->assertDontSee('Occupation without an occupation permit')
            ->assertSee('Confirm it is you');
    }

    public function test_the_link_alone_cannot_reach_the_response_form(): void
    {
        [, $token] = $this->invitation();

        $this->get(route('owner.portal.respond', ['token' => $token]))
            ->assertRedirect(route('owner.portal.open', ['token' => $token]));
    }

    public function test_the_link_alone_cannot_save_anything(): void
    {
        [$invitation, $token] = $this->invitation();

        $this->post(route('owner.portal.save', ['token' => $token]), [
            'answers' => ['answer:1' => ['compliance' => 'complied']],
        ])->assertRedirect(route('owner.portal.open', ['token' => $token]));

        $this->assertSame(0, $invitation->responses()->count());
    }

    public function test_opening_the_link_is_recorded(): void
    {
        [$invitation, $token] = $this->invitation();

        $this->get(route('owner.portal.open', ['token' => $token]))->assertOk();

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $invitation->id,
            'event'               => OwnerInvitationEvent::OPENED,
            'actor_type'          => OwnerInvitationEvent::OWNER,
        ]);

        $this->assertNotNull($invitation->fresh()->first_opened_at);

        /* One event per invitation, not one per refresh - or eleven
           identical lines bury the attempt that matters. */
        $this->get(route('owner.portal.open', ['token' => $token]))->assertOk();

        $this->assertSame(1, $invitation->events()
            ->where('event', OwnerInvitationEvent::OPENED)->count());
    }

    /* ==============================================================
       The code
       ============================================================== */

    public function test_the_code_goes_to_the_registered_address_and_nowhere_else(): void
    {
        [$invitation, $token] = $this->invitation();

        $this->post(route('owner.portal.code', ['token' => $token]), [
            /* An attacker's own address, posted in the hope that the
               portal will take it. The invitation's address is the
               second factor; the visitor does not get to nominate it. */
            'email' => 'attacker@example.com',
        ])->assertRedirect();

        Mail::assertSent(OwnerInvitationOtp::class,
            fn ($mail) => $mail->hasTo('owner@example.rw'));

        Mail::assertNotSent(OwnerInvitationOtp::class,
            fn ($mail) => $mail->hasTo('attacker@example.com'));

        $this->assertSame('owner@example.rw', $invitation->fresh()->email);
    }

    public function test_the_code_is_stored_only_as_a_hash(): void
    {
        [$invitation, $token] = $this->invitation();

        $code = null;

        $this->post(route('owner.portal.code', ['token' => $token]));

        Mail::assertSent(OwnerInvitationOtp::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        $this->assertMatchesRegularExpression('/^\d{6}$/', (string) $code);

        $stored = \DB::table('owner_invitations')->where('id', $invitation->id)->value('otp_hash');

        $this->assertNotSame($code, $stored);
        $this->assertStringNotContainsString((string) $code, (string) $stored);
        $this->assertTrue(\Hash::check($code, $stored));
    }

    /** The code is never in the subject line, where a lock screen shows it. */
    public function test_the_code_is_not_in_the_subject_line(): void
    {
        [, $token] = $this->invitation();

        $this->post(route('owner.portal.code', ['token' => $token]));

        Mail::assertSent(OwnerInvitationOtp::class, function ($mail) {
            $this->assertStringNotContainsString(
                $mail->code, $mail->envelope()->subject
            );

            return true;
        });
    }

    public function test_the_right_code_opens_the_portal(): void
    {
        [$invitation, $token] = $this->invitation();

        $code = $this->requestCode($token);

        $this->post(route('owner.portal.verify', ['token' => $token]), ['code' => $code])
            ->assertRedirect(route('owner.portal.respond', ['token' => $token]));

        $this->get(route('owner.portal.respond', ['token' => $token]))
            ->assertOk()
            ->assertSee('fire extinguisher');

        $invitation->refresh();

        $this->assertNotNull($invitation->verified_at);
        $this->assertSame(OwnerInvitation::VERIFIED, $invitation->status);

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $invitation->id,
            'event'               => OwnerInvitationEvent::OTP_VERIFIED,
        ]);
    }

    public function test_a_wrong_code_is_refused_and_counted(): void
    {
        [$invitation, $token] = $this->invitation();

        $this->requestCode($token);

        $this->post(route('owner.portal.verify', ['token' => $token]), ['code' => '000001'])
            ->assertSessionHasErrors('code');

        $this->assertSame(1, $invitation->fresh()->otp_attempts);

        /* A failed attempt is kept. A verification trail that recorded
           only the successes could not show that somebody was guessing. */
        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $invitation->id,
            'event'               => OwnerInvitationEvent::OTP_FAILED,
        ]);

        $this->get(route('owner.portal.respond', ['token' => $token]))->assertRedirect();
    }

    public function test_the_code_cannot_be_used_twice(): void
    {
        [$invitation, $token] = $this->invitation();

        $code = $this->requestCode($token);

        $this->post(route('owner.portal.verify', ['token' => $token]), ['code' => $code])
            ->assertRedirect(route('owner.portal.respond', ['token' => $token]));

        /* Consumed. The same code must not work from a second device, for
           somebody who read it over a shoulder, or out of a proxy log. */
        $this->assertNull($invitation->fresh()->otp_hash);

        $this->flushSession();

        $this->post(route('owner.portal.verify', ['token' => $token]), ['code' => $code])
            ->assertSessionHasErrors('code');

        $this->get(route('owner.portal.respond', ['token' => $token]))->assertRedirect();
    }

    public function test_an_expired_code_is_refused(): void
    {
        [$invitation, $token] = $this->invitation();

        $code = $this->requestCode($token);

        $this->travel(config('owner_portal.otp.ttl_minutes') + 1)->minutes();

        $this->post(route('owner.portal.verify', ['token' => $token]), ['code' => $code])
            ->assertSessionHasErrors('code');

        /* And it cost an attempt. A guess against a dead code is still a
           guess, and not counting it would leave a window in which
           guessing is free. */
        $this->assertSame(1, $invitation->fresh()->otp_attempts);
    }

    public function test_verification_locks_after_too_many_wrong_codes(): void
    {
        [$invitation, $token] = $this->invitation();

        $code = $this->requestCode($token);

        $max = (int) config('owner_portal.otp.max_attempts');

        for ($i = 0; $i < $max; $i++) {
            $this->post(route('owner.portal.verify', ['token' => $token]), ['code' => '000001']);
        }

        $this->assertTrue($invitation->fresh()->otpIsLocked());

        /* Even the right code is now refused. */
        $this->post(route('owner.portal.verify', ['token' => $token]), ['code' => $code])
            ->assertSessionHasErrors('code');

        $this->get(route('owner.portal.respond', ['token' => $token]))->assertRedirect();
    }

    /** A fresh code must not be the way around the lock. */
    public function test_a_locked_invitation_cannot_be_unlocked_by_asking_for_a_new_code(): void
    {
        [$invitation, $token] = $this->invitation();

        $this->requestCode($token);

        for ($i = 0; $i < (int) config('owner_portal.otp.max_attempts'); $i++) {
            $this->post(route('owner.portal.verify', ['token' => $token]), ['code' => '000001']);
        }

        Mail::fake();

        $this->travel(2)->minutes();   // past the resend throttle

        $this->post(route('owner.portal.code', ['token' => $token]))
            ->assertSessionHasErrors('code');

        Mail::assertNothingSent();

        $this->assertTrue($invitation->fresh()->otpIsLocked());
    }

    public function test_a_new_code_is_not_sent_twice_in_quick_succession(): void
    {
        [, $token] = $this->invitation();

        $this->post(route('owner.portal.code', ['token' => $token]));
        $this->post(route('owner.portal.code', ['token' => $token]));

        Mail::assertSentCount(2);   // the invitation itself, plus one code
    }

    /* ==============================================================
       The session, and what it is bound to
       ============================================================== */

    /**
     * A session verified for one invitation does not open another.
     *
     * The session holds a fingerprint of the token it was opened with, so
     * there is no URL to change that carries it across.
     */
    public function test_a_verified_session_does_not_carry_to_another_invitation(): void
    {
        [$mine, $myToken]       = $this->invitation();
        [$theirs, $theirToken]  = $this->invitation();

        $this->verifiedSession($mine, $myToken);

        $this->get(route('owner.portal.respond', ['token' => $myToken]))->assertOk();

        /* Their link, my session. The middleware re-reads the invitation
           from the token and finds the session was opened for a
           different one. */
        $this->get(route('owner.portal.respond', ['token' => $theirToken]))
            ->assertRedirect(route('owner.portal.open', ['token' => $theirToken]));

        $this->post(route('owner.portal.save', ['token' => $theirToken]), [])
            ->assertRedirect(route('owner.portal.open', ['token' => $theirToken]));

        $this->assertSame(0, $theirs->responses()->count());
    }

    public function test_a_verified_session_expires_on_its_own_clock(): void
    {
        [$invitation, $token] = $this->invitation();

        $this->verifiedSession($invitation, $token);

        $this->get(route('owner.portal.respond', ['token' => $token]))->assertOk();

        $this->travel(config('owner_portal.otp.session_minutes') + 1)->minutes();

        $this->get(route('owner.portal.respond', ['token' => $token]))->assertRedirect();
    }

    /**
     * Revocation takes effect mid-visit.
     *
     * The owner has the page open and a verified session. There is no next
     * sign-in at which a revocation could take hold, so it has to take
     * hold now - which is why the middleware re-reads the invitation on
     * every request rather than trusting the session.
     */
    public function test_revoking_closes_a_session_that_is_already_open(): void
    {
        [$invitation, $token] = $this->invitation();

        $this->verifiedSession($invitation, $token);
        $this->get(route('owner.portal.respond', ['token' => $token]))->assertOk();

        app(\App\Services\OwnerInvitations::class)
            ->revoke($invitation, $this->officer(), 'Sent to the wrong address.');

        $this->get(route('owner.portal.respond', ['token' => $token]))
            ->assertRedirect(route('owner.portal.open', ['token' => $token]));

        $this->post(route('owner.portal.save', ['token' => $token]), [
            'answers' => ['answer:1' => ['compliance' => 'complied']],
        ])->assertRedirect();

        $this->assertSame(0, $invitation->fresh()->responses()->count());

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $invitation->id,
            'event'               => OwnerInvitationEvent::ACCESS_REFUSED,
        ]);
    }

    /**
     * Expiry does not wait on a scheduled job.
     *
     * Every guard asks the clock, not the status column. If owners:remind
     * never runs, nothing becomes accessible that should not be.
     */
    public function test_an_expired_invitation_is_refused_without_the_scheduler_having_run(): void
    {
        [$invitation, $token] = $this->invitation(days: 3);

        $this->verifiedSession($invitation, $token);

        $this->travel(4)->days();

        /* Verified afresh, so the refusals below are unmistakably the
           deadline rather than a session that timed out four days ago. */
        $this->verifiedSession($invitation->fresh(), $token);

        /* The column still says what it said when it was written. */
        $this->assertSame(OwnerInvitation::VERIFIED, $invitation->fresh()->status);

        /* And the portal refuses it anyway. */
        $this->assertFalse($invitation->fresh()->mayAcceptWork());

        $this->post(route('owner.portal.save', ['token' => $token]), [
            'answers' => ['answer:1' => ['compliance' => 'complied']],
        ])->assertForbidden();

        /* Readable through the grace period, which is the point of there
           being two dates. */
        $this->get(route('owner.portal.respond', ['token' => $token]))->assertOk();

        $this->travel(config('owner_portal.grace_days') + 1)->days();

        $this->get(route('owner.portal.respond', ['token' => $token]))->assertRedirect();
    }

    /* ==============================================================
       Rate limiting
       ============================================================== */

    public function test_code_attempts_are_rate_limited(): void
    {
        [, $token] = $this->invitation();

        $this->requestCode($token);

        $refused = false;

        for ($i = 0; $i < 12; $i++) {
            $status = $this->post(route('owner.portal.verify', ['token' => $token]),
                ['code' => '000001'])->status();

            if ($status === 429) {
                $refused = true;
                break;
            }
        }

        $this->assertTrue($refused,
            'Guessing the code must meet a rate limit as well as the attempt lock.');
    }

    public function test_asking_for_codes_is_rate_limited(): void
    {
        [, $token] = $this->invitation();

        $refused = false;

        for ($i = 0; $i < 8; $i++) {
            if ($this->post(route('owner.portal.code', ['token' => $token]))->status() === 429) {
                $refused = true;
                break;
            }
        }

        $this->assertTrue($refused, "An owner's inbox must not be floodable.");
    }

    /* ==============================================================
       Helpers
       ============================================================== */

    /** Ask for a code and read it, as the owner reads it in their inbox. */
    private function requestCode(string $token): string
    {
        $this->post(route('owner.portal.code', ['token' => $token]));

        $code = null;

        Mail::assertSent(OwnerInvitationOtp::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });

        return (string) $code;
    }
}
