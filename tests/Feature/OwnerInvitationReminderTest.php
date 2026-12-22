<?php

namespace Tests\Feature;

use App\Mail\OwnerInvitationReminder;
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
 * The daily sweep: one reminder each, and expired invitations written down.
 *
 * See App\Console\Commands\RemindPremisesOwners, and routes/console.php for
 * when it runs. The point worth testing hardest is the one the command's
 * own docblock makes: expiry does not depend on this running. If the
 * scheduler stops, nothing becomes accessible that should not be - the
 * command only writes down what the clock already says.
 */
class OwnerInvitationReminderTest extends TestCase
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
    private function invitation(int $days): array
    {
        return $this->issueInvitation(
            $this->premisesWithFindings($this->inspector()),
            $this->officer(),
            days: $days,
        );
    }

    /* ==============================================================
       Reminding
       ============================================================== */

    public function test_an_owner_is_reminded_as_the_deadline_approaches(): void
    {
        [$invitation] = $this->invitation(days: 2);

        $this->artisan('owners:remind')->assertSuccessful();

        Mail::assertSent(OwnerInvitationReminder::class,
            fn ($mail) => $mail->hasTo('owner@example.rw'));

        $invitation->refresh();

        $this->assertNotNull($invitation->reminded_at);

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $invitation->id,
            'event'               => OwnerInvitationEvent::REMINDED,
            'actor_type'          => OwnerInvitationEvent::SYSTEM,
        ]);
    }

    public function test_an_owner_with_time_to_spare_is_not_reminded(): void
    {
        [$invitation] = $this->invitation(days: 30);

        $this->artisan('owners:remind')->assertSuccessful();

        Mail::assertNotSent(OwnerInvitationReminder::class);
        $this->assertNull($invitation->fresh()->reminded_at);
    }

    /**
     * Once, not daily.
     *
     * A deadline that emails every morning is a deadline people filter,
     * and the Unit has to be able to say it gave one reminder rather than
     * harassed a business.
     */
    public function test_an_owner_is_reminded_only_once(): void
    {
        $this->invitation(days: 2);

        $this->artisan('owners:remind')->assertSuccessful();
        $this->artisan('owners:remind')->assertSuccessful();

        Mail::assertSentCount(2);   // the invitation itself, plus one reminder
    }

    public function test_an_owner_who_has_already_answered_is_not_reminded(): void
    {
        [$invitation, $token] = $this->invitation(days: 2);

        $this->verifiedSession($invitation, $token);

        /* The whole checklist: every requirement is mandatory before a
           response will submit at all - see
           OwnerPortalController::submit(). */
        $this->post(route('owner.portal.submit', ['token' => $token]), [
            'answers' => $this->answerWholeChecklist($invitation->inspection, 'yes'),
            'overall_explanation' => 'Already dealt with.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->artisan('owners:remind')->assertSuccessful();

        Mail::assertNotSent(OwnerInvitationReminder::class);
    }

    public function test_a_withdrawn_invitation_is_not_reminded(): void
    {
        [$invitation] = $this->invitation(days: 2);

        app(\App\Services\OwnerInvitations::class)
            ->revoke($invitation, $this->officer(), 'Sent to the wrong address.');

        $this->artisan('owners:remind')->assertSuccessful();

        Mail::assertNotSent(OwnerInvitationReminder::class);
    }

    /**
     * A sweep that has not run for a week does not send a flurry of
     * reminders about deadlines that have already gone.
     */
    public function test_a_deadline_already_passed_is_not_reminded_about(): void
    {
        $this->invitation(days: 2);

        $this->travel(5)->days();

        $this->artisan('owners:remind')->assertSuccessful();

        Mail::assertNotSent(OwnerInvitationReminder::class);
    }

    /** The reminder carries no link, because none can be recovered. */
    public function test_the_reminder_carries_no_portal_link(): void
    {
        $this->invitation(days: 2);

        $this->artisan('owners:remind')->assertSuccessful();

        Mail::assertSent(OwnerInvitationReminder::class, function ($mail) {
            $this->assertStringNotContainsString('premises-response/', (string) $mail->render());

            return true;
        });
    }

    /* ==============================================================
       Closing what has run out
       ============================================================== */

    public function test_an_expired_invitation_has_its_status_written_down(): void
    {
        [$invitation] = $this->invitation(days: 2);

        $this->travel(3)->days();

        /* Before the sweep: the column is stale and the application
           already knows better. */
        $this->assertNotSame(OwnerInvitation::EXPIRED, $invitation->fresh()->status);
        $this->assertSame(OwnerInvitation::EXPIRED, $invitation->fresh()->currentStatus());
        $this->assertFalse($invitation->fresh()->mayAcceptWork());

        $this->artisan('owners:remind')->assertSuccessful();

        $this->assertSame(OwnerInvitation::EXPIRED, $invitation->fresh()->status);

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $invitation->id,
            'event'               => OwnerInvitationEvent::EXPIRED,
            'actor_type'          => OwnerInvitationEvent::SYSTEM,
        ]);
    }

    /**
     * Nothing the owner drafted is deleted when the invitation expires.
     *
     * An officer granting an extension next week needs the draft still to
     * be there, and a record of what a business was asked and did not
     * answer is part of the file.
     */
    public function test_expiry_deletes_nothing_the_owner_wrote(): void
    {
        [$invitation, $token] = $this->invitation(days: 2);

        $this->verifiedSession($invitation, $token);

        $this->post(route('owner.portal.save', ['token' => $token]), [
            'answers' => [$this->itemKey($invitation->inspection, 'FS-1') => [
                'status'      => 'no',
                'explanation' => 'The contractor is coming on Friday.',
            ]],
        ])->assertRedirect();

        $this->travel(3)->days();
        $this->artisan('owners:remind')->assertSuccessful();

        $this->assertSame(1, $invitation->fresh()->responses()->count());
        $this->assertSame('The contractor is coming on Friday.',
            $invitation->fresh()->responses()->first()->explanation);
    }

    /** A dry run says what it would do and does none of it. */
    public function test_a_dry_run_changes_nothing(): void
    {
        [$invitation] = $this->invitation(days: 2);

        $this->artisan('owners:remind --dry')->assertSuccessful();

        Mail::assertNotSent(OwnerInvitationReminder::class);
        $this->assertNull($invitation->fresh()->reminded_at);
    }

    /** An invitation an officer has just extended comes back out of expiry. */
    public function test_granting_more_time_takes_an_invitation_out_of_expiry(): void
    {
        [$invitation, $token] = $this->invitation(days: 2);

        $this->verifiedSession($invitation, $token);
        $this->post(route('owner.portal.extension', ['token' => $token]), [
            'days' => 14, 'reason' => 'The contractor cannot attend until month end.',
        ])->assertRedirect();

        $this->travel(3)->days();
        $this->artisan('owners:remind')->assertSuccessful();

        $this->assertSame(OwnerInvitation::EXPIRED, $invitation->fresh()->status);

        app(\App\Services\OwnerInvitations::class)
            ->decideExtension($invitation->fresh(), $this->officer(), granted: true, days: 14);

        $revived = $invitation->fresh();

        $this->assertNotSame(OwnerInvitation::EXPIRED, $revived->status);
        $this->assertTrue($revived->mayAcceptWork());
    }
}
