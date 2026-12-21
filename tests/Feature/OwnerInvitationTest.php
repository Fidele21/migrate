<?php

namespace Tests\Feature;

use App\Mail\OwnerInvitationIssued;
use App\Models\District;
use App\Models\Inspection;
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
 * Issuing an invitation to a premises owner, and withdrawing one.
 *
 * The officer's half of the Premises Owner Portal: who may ask a business
 * to answer an inspection, what the invitation is allowed to be, and what
 * is kept about it. The owner's half is OwnerPortalAccessTest and
 * OwnerPortalResponseTest.
 */
class OwnerInvitationTest extends TestCase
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

    private function officer(string $role = 'Senior Inspector', ?string $district = 'GASABO'): User
    {
        $user = User::factory()->create([
            'name'        => 'KAYITESI Alphonsine',
            'is_active'   => true,
            'district_id' => $district ? District::where('code', $district)->value('id') : null,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function inspector(?string $district = 'GASABO'): User
    {
        $user = User::factory()->create([
            'name'        => 'NSHIMIYIMANA Eric',
            'is_active'   => true,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');
        $this->dispatchEveryActivityTo($user);

        return $user->fresh();
    }

    /* ==============================================================
       Who may issue one
       ============================================================== */

    public function test_the_senior_inspector_may_invite_a_premises_owner(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        $this->actingAs($officer)
            ->get(route('owner.invite', $inspection))
            ->assertOk()
            ->assertSee('Invite the premises owner');
    }

    public function test_an_inspector_may_not_invite_a_premises_owner(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->premisesWithFindings($inspector);

        /* The field officer who carried out the visit is not the office
           that puts the City's name to an email carrying a key to it. */
        $this->actingAs($inspector)
            ->get(route('owner.invite', $inspection))
            ->assertForbidden();

        $this->actingAs($inspector)
            ->post(route('owner.invite.store', $inspection), [
                'email' => 'owner@example.rw', 'days' => 14,
            ])
            ->assertForbidden();

        $this->assertSame(0, OwnerInvitation::count());
    }

    /** Oversight reads the record and never authors it. */
    public function test_a_mayor_may_not_invite_a_premises_owner(): void
    {
        $mayor      = $this->officer('Lord Mayor', null);
        $inspection = $this->premisesWithFindings($this->inspector());

        $this->actingAs($mayor)
            ->post(route('owner.invite.store', $inspection), [
                'email' => 'owner@example.rw', 'days' => 14,
            ])
            ->assertForbidden();
    }

    /**
     * A city-wide permission is not a city-wide reach.
     *
     * The Director of Inspection holds owner.invite and one district. An
     * inspection in another district is not theirs to invite about, and
     * the permission alone would have let them.
     */
    public function test_a_director_may_not_invite_about_another_district(): void
    {
        $director = $this->officer('Director of Inspection', 'GASABO');

        $elsewhere  = District::where('code', 'KICUKIRO')->value('id');
        $inspection = $this->premisesWithFindings($this->inspector('KICUKIRO'), $elsewhere);

        $this->actingAs($director)
            ->post(route('owner.invite.store', $inspection), [
                'email' => 'owner@example.rw', 'days' => 14,
            ])
            ->assertForbidden();

        $this->assertSame(0, OwnerInvitation::count());
    }

    /* ==============================================================
       What an invitation is allowed to be
       ============================================================== */

    public function test_a_draft_inspection_cannot_be_sent_to_an_owner(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        $inspection->forceFill(['status' => Inspection::DRAFT])->save();

        $this->actingAs($officer)
            ->post(route('owner.invite.store', $inspection), [
                'email' => 'owner@example.rw', 'days' => 14,
            ])
            ->assertStatus(422);

        $this->assertSame(0, OwnerInvitation::count());
    }

    public function test_the_response_period_is_held_to_its_bounds(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        foreach ([0, 1, 365] as $days) {
            $this->actingAs($officer)
                ->post(route('owner.invite.store', $inspection), [
                    'email' => 'owner@example.rw', 'days' => $days,
                ])
                ->assertSessionHasErrors('days');
        }

        $this->assertSame(0, OwnerInvitation::count());
    }

    public function test_only_one_invitation_may_be_open_on_an_inspection(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        $this->issueInvitation($inspection, $officer);

        /* A business holding two working links can answer one and find
           the other still asking, and withdrawing one would leave the
           other alive. */
        $this->actingAs($officer)
            ->post(route('owner.invite.store', $inspection), [
                'email' => 'someone.else@example.rw', 'days' => 14,
            ])
            ->assertStatus(422);

        $this->assertSame(1, OwnerInvitation::count());
    }

    /** Once the first is withdrawn, a second may be issued. */
    public function test_a_withdrawn_invitation_frees_the_inspection_for_another(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        [$first] = $this->issueInvitation($inspection, $officer);

        $this->actingAs($officer)
            ->post(route('owner.invitation.revoke', $first->id), [
                'reason' => 'Sent to the previous tenant in error.',
            ])
            ->assertRedirect();

        $this->actingAs($officer)
            ->post(route('owner.invite.store', $inspection), [
                'email' => 'correct.owner@example.rw', 'days' => 14,
            ])
            ->assertRedirect();

        $this->assertSame(2, OwnerInvitation::count());
    }

    /* ==============================================================
       The credential itself
       ============================================================== */

    /**
     * The token in the email is nowhere in the database.
     *
     * The single most important assertion in this module. A database
     * dump, a backup or a reporting replica must not be a set of working
     * keys to every premises that has ever been invited.
     */
    public function test_the_token_is_stored_only_as_a_hash(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        [$invitation, $token] = $this->issueInvitation($inspection, $officer);

        $this->assertNotEmpty($token);

        $row = (array) \DB::table('owner_invitations')->find($invitation->id);

        foreach ($row as $column => $value) {
            $this->assertNotSame($token, (string) $value,
                "The raw token was stored in owner_invitations.$column.");
            $this->assertStringNotContainsString($token, (string) $value,
                "The raw token appears inside owner_invitations.$column.");
        }

        $this->assertSame(hash('sha256', $token), $row['token_hash']);

        /* And it is not in the audit trail either, which is read by
           officers and kept forever. */
        foreach (\DB::table('owner_invitation_events')->pluck('detail') as $detail) {
            $this->assertStringNotContainsString($token, (string) $detail);
        }
    }

    public function test_two_invitations_never_share_a_token(): void
    {
        $officer = $this->officer();

        $first  = $this->premisesWithFindings($this->inspector());
        $second = $this->premisesWithFindings($this->inspector());

        [, $tokenA] = $this->issueInvitation($first, $officer);
        [, $tokenB] = $this->issueInvitation($second, $officer);

        $this->assertNotSame($tokenA, $tokenB);
        $this->assertGreaterThanOrEqual(40, strlen($tokenA));
    }

    public function test_the_invitation_email_carries_the_link_and_no_findings(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        $this->issueInvitation($inspection, $officer);

        Mail::assertSent(OwnerInvitationIssued::class, function ($mail) {
            $body = (string) $mail->render();

            /* An inbox is not the place to publish what was found at a
               named business. The premises and the deadline, yes; the
               failed item, the fault and the amount, never. */
            $this->assertStringNotContainsString('fire extinguisher', strtolower($body));
            $this->assertStringNotContainsString('occupation permit', strtolower($body));
            $this->assertStringNotContainsString('100,000', $body);
            $this->assertStringContainsString('BLESSED HOUSE', $body);
            $this->assertStringContainsString('premises-response/', $body);

            return $mail->hasTo('owner@example.rw');
        });
    }

    /* ==============================================================
       What is kept
       ============================================================== */

    public function test_issuing_writes_its_own_audit_trail(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        [$invitation] = $this->issueInvitation($inspection, $officer);

        $events = $invitation->events()->pluck('event')->all();

        $this->assertContains(OwnerInvitationEvent::ISSUED, $events);
        $this->assertContains(OwnerInvitationEvent::MAIL_SENT, $events);

        $issued = $invitation->events()->where('event', OwnerInvitationEvent::ISSUED)->first();

        $this->assertSame(OwnerInvitationEvent::OFFICER, $issued->actor_type);
        $this->assertSame($officer->id, $issued->actor_id);
    }

    /** An audit row cannot be amended. That is what makes it an audit row. */
    public function test_the_audit_trail_has_no_updated_at(): void
    {
        $this->assertNull(OwnerInvitationEvent::UPDATED_AT);
        $this->assertFalse(
            \Schema::hasColumn('owner_invitation_events', 'updated_at'),
            'owner_invitation_events must not carry updated_at: a row that can be '
            . 'modified is not an audit trail.'
        );
    }

    /* ==============================================================
       Withdrawing
       ============================================================== */

    public function test_withdrawing_takes_a_written_reason(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        [$invitation] = $this->issueInvitation($inspection, $officer);

        $this->actingAs($officer)
            ->post(route('owner.invitation.revoke', $invitation->id), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->assertNull($invitation->fresh()->revoked_at);
    }

    public function test_withdrawing_records_who_and_why(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        [$invitation] = $this->issueInvitation($inspection, $officer);

        $this->actingAs($officer)
            ->post(route('owner.invitation.revoke', $invitation->id), [
                'reason' => 'The address belongs to a former property manager.',
            ])
            ->assertRedirect();

        $invitation->refresh();

        $this->assertNotNull($invitation->revoked_at);
        $this->assertSame($officer->id, $invitation->revoked_by);
        $this->assertSame(OwnerInvitation::REVOKED, $invitation->status);
        $this->assertFalse($invitation->mayBeRead());
        $this->assertFalse($invitation->mayAcceptWork());

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $invitation->id,
            'event'               => OwnerInvitationEvent::REVOKED,
            'actor_id'            => $officer->id,
        ]);
    }

    /* ==============================================================
       More time
       ============================================================== */

    public function test_granting_more_time_moves_both_dates_together(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        [$invitation, $token] = $this->issueInvitation($inspection, $officer, days: 5);

        $this->verifiedSession($invitation, $token);
        $this->post(route('owner.portal.extension', ['token' => $token]), [
            'days' => 10, 'reason' => 'The contractor cannot attend until month end.',
        ])->assertRedirect();

        $before   = $invitation->fresh();
        $deadline = $before->responds_by->copy();
        $expiry   = $before->expires_at->copy();

        $this->actingAs($officer)
            ->post(route('owner.invitation.extend', $invitation->id), [
                'outcome' => 'granted', 'days' => 7, 'note' => 'Reasonable.',
            ])
            ->assertRedirect();

        $after = $invitation->fresh();

        $this->assertTrue($after->responds_by->eq($deadline->addDays(7)));
        /* The link's own life has to move with it, or an extension would
           hand the owner more time to answer than the link is alive for. */
        $this->assertTrue($after->expires_at->eq($expiry->addDays(7)));
        $this->assertSame('granted', $after->extension_outcome);
        $this->assertSame(7, $after->extension_days);
    }

    public function test_refusing_more_time_leaves_the_deadline_alone(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        [$invitation, $token] = $this->issueInvitation($inspection, $officer, days: 5);

        $this->verifiedSession($invitation, $token);
        $this->post(route('owner.portal.extension', ['token' => $token]), [
            'days' => 10, 'reason' => 'We need more time to gather the receipts.',
        ]);

        $deadline = $invitation->fresh()->responds_by->copy();

        $this->actingAs($officer)
            ->post(route('owner.invitation.extend', $invitation->id), [
                'outcome' => 'refused', 'note' => 'Three weeks was already given.',
            ])
            ->assertRedirect();

        $this->assertTrue($invitation->fresh()->responds_by->eq($deadline));
        $this->assertSame('refused', $invitation->fresh()->extension_outcome);
    }

    public function test_an_extension_cannot_be_decided_where_none_was_asked_for(): void
    {
        $officer    = $this->officer();
        $inspection = $this->premisesWithFindings($this->inspector());

        [$invitation] = $this->issueInvitation($inspection, $officer);

        $this->actingAs($officer)
            ->post(route('owner.invitation.extend', $invitation->id), [
                'outcome' => 'granted', 'days' => 30,
            ])
            ->assertStatus(422);
    }

    /* ==============================================================
       The list
       ============================================================== */

    public function test_an_officer_sees_only_invitations_in_their_own_scope(): void
    {
        $gasabo   = $this->officer('Director of Inspection', 'GASABO');
        $kicukiro = District::where('code', 'KICUKIRO')->value('id');

        $mine      = $this->premisesWithFindings($this->inspector('GASABO'));
        $elsewhere = $this->premisesWithFindings($this->inspector('KICUKIRO'), $kicukiro);

        $chief = $this->officer('Chief Inspector', null);

        $this->issueInvitation($mine, $chief);
        $this->issueInvitation($elsewhere, $chief);

        $response = $this->actingAs($gasabo)->get(route('owner.invitations'))->assertOk();

        $this->assertCount(1, $response->viewData('invitations'),
            'A Director of Inspection must see only their own district.');

        $this->assertCount(2, $this->actingAs($chief)
            ->get(route('owner.invitations'))->viewData('invitations'),
            'A Chief Inspector reads the whole city.');
    }
}
