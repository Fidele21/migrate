<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Inspection;
use App\Models\OwnerInvitation;
use App\Models\OwnerInvitationEvent;
use App\Models\OwnerResponse;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\InvitesPremisesOwners;
use Tests\TestCase;

/**
 * The inspector reading what came back, and deciding on it.
 *
 * Two things these tests exist to hold in place.
 *
 * WHO MAY REVIEW is wider than who may invite. The officer who conducted
 * the visit is the only person who can say whether "fitted on 3 March" is
 * plausible, so they read and decide the responses to their own
 * inspections whether or not they could have issued the invitation.
 *
 * A DECISION HERE IS NOT A CHANGE TO THE INSPECTION, AND NEITHER IS THE
 * OWNER'S MARK. Accepting an answer does not make the premises compliant
 * and rejecting one does not make it worse; a self-assessment of 100%
 * leaves the inspection's own figure exactly where it was. Where what the
 * owner says means the official finding should change, that change is
 * made on the inspection, through the inspection workflow, where it
 * carries a reason and reaches the report.
 */
class OwnerResponseReviewTest extends TestCase
{
    use RefreshDatabase;
    use InvitesPremisesOwners;

    private Inspection $inspection;
    private OwnerInvitation $invitation;
    private string $token;
    private User $conductingInspector;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Mail::fake();

        $this->conductingInspector = $this->inspector();
        $this->inspection = $this->premisesWithFindings($this->conductingInspector);

        [$this->invitation, $this->token] =
            $this->issueInvitation($this->inspection, $this->officer());
    }

    private function officer(string $role = 'Senior Inspector', string $district = 'GASABO'): User
    {
        $user = User::factory()->create([
            'name'        => 'KAYITESI Alphonsine',
            'is_active'   => true,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function inspector(string $district = 'GASABO', string $name = 'NSHIMIYIMANA Eric'): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');
        $this->dispatchEveryActivityTo($user);

        return $user->fresh();
    }

    /** The owner answers, as they would. */
    private function ownerAnswers(): void
    {
        $this->verifiedSession($this->invitation, $this->token);

        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [
                $this->itemKey($this->inspection, 'FS-1') => [
                    'status'      => 'yes',
                    'explanation' => 'Extinguisher fitted on 3 March by Safety Rwanda Ltd.',
                ],
                $this->itemKey($this->inspection, 'FS-2') => ['status' => 'yes'],
                $this->itemKey($this->inspection, 'FS-3') => ['status' => 'yes'],
                $this->faultKey($this->inspection) => [
                    'compliance'  => OwnerResponse::DISPUTED,
                    'explanation' => 'The occupation permit was issued in 2021.',
                ],
            ],
            'overall_explanation' => 'Dealt with as set out above.',
        ])->assertRedirect();

        $this->invitation = $this->invitation->fresh();
        $this->flushSession();
    }

    /** One of the owner's checklist answers, for deciding on. */
    private function aResponse(): OwnerResponse
    {
        return $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ITEM)
            ->orderBy('id')->firstOrFail();
    }

    /* ==============================================================
       Who may read it
       ============================================================== */

    public function test_the_inspector_who_conducted_the_visit_may_review_it(): void
    {
        $this->ownerAnswers();

        /* An Inspector holds inspection.view.own and not owner.invite:
           they could not have issued this invitation and they are
           nonetheless the person who has to judge the answer. */
        $this->assertFalse($this->conductingInspector->can('owner.invite'));

        $this->actingAs($this->conductingInspector)
            ->get(route('owner.review', $this->invitation->id))
            ->assertOk()
            ->assertSee('Extinguisher fitted on 3 March', false)
            ->assertSee('Dealt with as set out above.');
    }

    public function test_the_senior_inspector_may_review_it(): void
    {
        $this->ownerAnswers();

        $this->actingAs($this->officer())
            ->get(route('owner.review', $this->invitation->id))
            ->assertOk()
            ->assertSee('The occupation permit was issued in 2021.');
    }

    public function test_an_inspector_from_another_visit_may_not_review_it(): void
    {
        $this->ownerAnswers();

        $stranger = $this->inspector('GASABO', 'MUTONI Claudine');

        /* Same district, no part in this inspection, and holding only
           inspection.view.own. */
        $this->actingAs($stranger)
            ->get(route('owner.review', $this->invitation->id))
            ->assertForbidden();
    }

    public function test_a_director_of_another_district_may_not_review_it(): void
    {
        $this->ownerAnswers();

        $this->actingAs($this->officer('Director of Inspection', 'KICUKIRO'))
            ->get(route('owner.review', $this->invitation->id))
            ->assertForbidden();
    }

    public function test_a_visitor_with_no_account_may_not_review_it(): void
    {
        $this->ownerAnswers();

        $this->get(route('owner.review', $this->invitation->id))
            ->assertRedirect(route('login'));
    }

    /**
     * The owner's verified session is not an officer's.
     *
     * Holding a valid invitation must not reach the Unit's own screens -
     * the two sides of this module share a database and nothing else.
     */
    public function test_a_verified_owner_cannot_reach_the_officers_screens(): void
    {
        $this->ownerAnswers();
        $this->verifiedSession($this->invitation, $this->token);

        $this->get(route('owner.review', $this->invitation->id))
            ->assertRedirect(route('login'));

        $this->get(route('owner.invitations'))->assertRedirect(route('login'));

        $this->post(route('owner.invitation.revoke', $this->invitation->id),
            ['reason' => 'I would rather you did not read this.'])
            ->assertRedirect(route('login'));

        $this->assertNull($this->invitation->fresh()->revoked_at);
    }

    /* ==============================================================
       Deciding
       ============================================================== */

    public function test_an_officer_accepts_a_response(): void
    {
        $this->ownerAnswers();

        $officer  = $this->officer();
        $response = $this->aResponse();

        $this->actingAs($officer)
            ->post(route('owner.response.decide', [$this->invitation->id, $response->id]), [
                'decision' => OwnerResponse::ACCEPTED,
            ])
            ->assertRedirect();

        $response->refresh();

        $this->assertSame(OwnerResponse::ACCEPTED, $response->decision);
        $this->assertSame($officer->id, $response->decided_by);
        $this->assertNotNull($response->decided_at);

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $this->invitation->id,
            'event'               => OwnerInvitationEvent::RESPONSE_DECIDED,
            'actor_id'            => $officer->id,
        ]);
    }

    /** A rejection with no reason is a rejection nobody can answer. */
    public function test_rejecting_or_asking_for_clarification_takes_a_note(): void
    {
        $this->ownerAnswers();

        $officer  = $this->officer();
        $response = $this->aResponse();

        foreach ([OwnerResponse::REJECTED, OwnerResponse::CLARIFY] as $decision) {
            $this->actingAs($officer)
                ->post(route('owner.response.decide', [$this->invitation->id, $response->id]), [
                    'decision' => $decision,
                ])
                ->assertSessionHasErrors('note');
        }

        $this->assertNull($response->fresh()->decision);

        $this->actingAs($officer)
            ->post(route('owner.response.decide', [$this->invitation->id, $response->id]), [
                'decision' => OwnerResponse::CLARIFY,
                'note'     => 'Which floor is this photograph of?',
            ])
            ->assertRedirect();

        $this->assertSame(OwnerResponse::CLARIFY, $response->fresh()->decision);
        $this->assertSame('Which floor is this photograph of?', $response->fresh()->decision_note);
    }

    public function test_an_invented_decision_is_refused(): void
    {
        $this->ownerAnswers();

        $this->actingAs($this->officer())
            ->post(route('owner.response.decide', [$this->invitation->id, $this->aResponse()->id]), [
                'decision' => 'compliant', 'note' => 'Trying it on.',
            ])
            ->assertSessionHasErrors('decision');

        $this->assertNull($this->aResponse()->fresh()->decision);
    }

    /** A draft is not something the owner has said. */
    public function test_a_draft_response_cannot_be_decided(): void
    {
        $this->verifiedSession($this->invitation, $this->token);

        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [$this->itemKey($this->inspection, 'FS-1') => [
                'status' => 'yes', 'explanation' => 'Still typing.',
            ]],
        ])->assertRedirect();

        $this->flushSession();

        $this->actingAs($this->officer())
            ->post(route('owner.response.decide', [$this->invitation->id, $this->aResponse()->id]), [
                'decision' => OwnerResponse::ACCEPTED,
            ])
            ->assertStatus(422);

        $this->assertNull($this->aResponse()->fresh()->decision);
    }

    /**
     * A response reached through the wrong invitation is a 404.
     *
     * Without the check, any response on the platform could be decided
     * through an invitation the officer happens to be allowed to read.
     */
    public function test_a_response_from_another_invitation_cannot_be_decided(): void
    {
        $this->ownerAnswers();

        $otherInspection = $this->premisesWithFindings($this->inspector('GASABO', 'HABIMANA Jean'));
        [$other, $otherToken] = $this->issueInvitation($otherInspection, $this->officer());

        $theirResponse = OwnerResponse::create([
            'owner_invitation_id' => $other->id,
            'inspection_id'       => $otherInspection->id,
            'subject_type'        => OwnerResponse::SUBJECT_OVERALL,
            'explanation'         => 'Their words.',
        ]);

        $this->actingAs($this->officer())
            ->post(route('owner.response.decide', [$this->invitation->id, $theirResponse->id]), [
                'decision' => OwnerResponse::ACCEPTED,
            ])
            ->assertNotFound();

        $this->assertNull($theirResponse->fresh()->decision);
    }

    /* ==============================================================
       What a decision is not
       ============================================================== */

    /**
     * Accepting every answer does not move the premises.
     *
     * The official compliance status stays with the inspection and changes
     * only when an inspector changes it there.
     */
    public function test_deciding_a_response_changes_nothing_on_the_inspection(): void
    {
        $this->ownerAnswers();

        $before = DB::table('inspections')->find($this->inspection->id);
        $answer = DB::table('inspection_answers')
            ->where('inspection_id', $this->inspection->id)->where('status', 'no')->first();

        $officer = $this->officer();

        foreach ($this->invitation->responses()->where('subject_type', '!=',
                     OwnerResponse::SUBJECT_OVERALL)->get() as $response) {
            $this->actingAs($officer)
                ->post(route('owner.response.decide', [$this->invitation->id, $response->id]), [
                    'decision' => OwnerResponse::ACCEPTED,
                ])
                ->assertRedirect();
        }

        $this->assertEquals($before, DB::table('inspections')->find($this->inspection->id));
        $this->assertEquals($answer, DB::table('inspection_answers')
            ->where('inspection_id', $this->inspection->id)->where('status', 'no')->first());
    }

    /** And the review screen says so, where the officer will read it. */
    public function test_the_review_screen_says_a_decision_is_not_a_change_to_the_inspection(): void
    {
        $this->ownerAnswers();

        $this->actingAs($this->officer())
            ->get(route('owner.review', $this->invitation->id))
            ->assertOk()
            ->assertSee('not change the inspection', false)
            ->assertSee(route('inspection.show', $this->inspection->id), false);
    }

    /**
     * Both marks, and the gap between them.
     *
     * The gap is what tells an officer whether the visit is urgent: a
     * premises that scored 66.67% and now marks itself 100% is claiming a
     * 33-point improvement, and that claim is the thing to go and test.
     */
    public function test_the_review_screen_shows_both_marks_and_the_claim(): void
    {
        $this->ownerAnswers();

        $response = $this->actingAs($this->officer())
            ->get(route('owner.review', $this->invitation->id))
            ->assertOk();

        $assessment = $response->viewData('assessment');

        $this->assertSame(100.0, $assessment['percentage']);
        $this->assertSame(66.67, $assessment['official']['percentage']);

        $response->assertSee('Official, at the inspection', false)
                 ->assertSee('The owner&rsquo;s self-assessment', false)
                 ->assertSee('The claim being made')
                 ->assertSee('+33.33')
                 ->assertSee('Worth verifying on a visit', false);
    }

    /** The screen offers the visit it exists to prepare. */
    public function test_the_review_screen_offers_a_follow_up_visit(): void
    {
        $this->ownerAnswers();

        $this->actingAs($this->conductingInspector)
            ->get(route('owner.review', $this->invitation->id))
            ->assertOk()
            ->assertSee('Record a follow-up visit')
            ->assertSee(route('inspection.followup', [
                'code'   => $this->inspection->type_code,
                'entity' => $this->inspection->entity_id,
            ]), false);
    }

    /** The whole history, both sides of it, on the screen. */
    public function test_the_review_screen_shows_the_audit_trail(): void
    {
        $this->ownerAnswers();

        $this->actingAs($this->officer())
            ->get(route('owner.review', $this->invitation->id))
            ->assertOk()
            ->assertSee('Invitation issued')
            ->assertSee('Response submitted')
            ->assertSee('History');
    }

    /* ==============================================================
       The queue
       ============================================================== */

    public function test_a_submitted_response_appears_in_the_review_queue(): void
    {
        $this->ownerAnswers();

        $response = $this->actingAs($this->officer())
            ->get(route('owner.invitations', ['show' => 'to-review']))
            ->assertOk();

        $this->assertCount(1, $response->viewData('invitations'));

        /* And leaves it once every response has been decided. */
        $officer = $this->officer();

        foreach ($this->invitation->responses as $owned) {
            $this->actingAs($officer)->post(
                route('owner.response.decide', [$this->invitation->id, $owned->id]),
                ['decision' => OwnerResponse::ACCEPTED]
            );
        }

        $this->assertCount(0, $this->actingAs($officer)
            ->get(route('owner.invitations', ['show' => 'to-review']))
            ->viewData('invitations'));
    }
}
