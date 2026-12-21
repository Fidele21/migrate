<?php

namespace Tests\Feature;

use App\Mail\OwnerResponseSubmitted;
use App\Models\District;
use App\Models\Inspection;
use App\Models\InspectionAnswer;
use App\Models\InspectionFault;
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
 * What a premises owner may write, and what they may not touch.
 *
 * The first half is the ordinary business of the portal: the findings it
 * offers, saving a draft, submitting once. The second half is the promise
 * the whole module rests on - that nothing an owner sends can alter the
 * City's record of what was found at their premises - and it is tested by
 * trying to break it rather than by reading the code.
 */
class OwnerPortalResponseTest extends TestCase
{
    use RefreshDatabase;
    use InvitesPremisesOwners;

    private Inspection $inspection;
    private OwnerInvitation $invitation;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Mail::fake();

        $this->inspection = $this->premisesWithFindings($this->inspector());

        [$this->invitation, $this->token] =
            $this->issueInvitation($this->inspection, $this->officer());

        $this->verifiedSession($this->invitation, $this->token);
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

    /** The key for a finding, as the form builds it. */
    private function answerKey(): string
    {
        return 'answer:' . $this->inspection->answers()->where('status', 'no')->value('id');
    }

    private function faultKey(): string
    {
        return 'fault:' . $this->inspection->faults()->value('id');
    }

    /* ==============================================================
       What the portal offers
       ============================================================== */

    /**
     * Only the findings that went against the premises.
     *
     * A checklist answers every item and most of them pass; sending a
     * business a hundred rows is how you guarantee nobody answers. And an
     * item the inspector marked not applicable is not a finding against
     * them at all.
     */
    public function test_the_portal_offers_failed_items_and_faults_and_nothing_else(): void
    {
        $response = $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertOk();

        $findings = $response->viewData('findings');

        $this->assertCount(2, $findings,
            'One failed checklist item and one fault; the passing item and the '
            . 'not-applicable item must not be offered.');

        $response->assertSee('fire extinguisher', false)
                 ->assertSee('Occupation without an occupation permit')
                 ->assertDontSee('Emergency exits are unobstructed')
                 ->assertDontSee('generator room is separately ventilated');
    }

    /** The owner sees what the inspector wrote, or they cannot answer it. */
    public function test_the_portal_shows_the_inspectors_own_note(): void
    {
        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertSee('No extinguisher on the second floor.')
            ->assertSee('The second-floor extinguisher was missing its service tag.');
    }

    /** And the remaining period, on every screen, always. */
    public function test_every_portal_screen_states_the_remaining_period(): void
    {
        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertSee('days left')
            ->assertSee($this->invitation->deadlineLabel());

        $this->flushSession();

        $this->get(route('owner.portal.open', ['token' => $this->token]))
            ->assertSee($this->invitation->deadlineLabel());
    }

    /* ==============================================================
       Drafting
       ============================================================== */

    public function test_a_draft_is_saved_and_read_back(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [
                $this->answerKey() => [
                    'compliance'  => OwnerResponse::COMPLIED,
                    'explanation' => 'Replaced on 3 March by Safety Rwanda Ltd.',
                ],
            ],
            'overall_explanation' => 'Most of this has been dealt with.',
        ])->assertRedirect(route('owner.portal.respond', ['token' => $this->token]));

        $saved = $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ANSWER)->first();

        $this->assertSame(OwnerResponse::COMPLIED, $saved->compliance);
        $this->assertSame('Replaced on 3 March by Safety Rwanda Ltd.', $saved->explanation);

        /* A draft is not a submission. */
        $this->assertNull($this->invitation->fresh()->submitted_at);

        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertSee('Replaced on 3 March by Safety Rwanda Ltd.', false);

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $this->invitation->id,
            'event'               => OwnerInvitationEvent::DRAFT_SAVED,
        ]);
    }

    /**
     * A form posts a field for every finding, answered or not.
     *
     * Nine findings and three answers must not leave six empty rows behind,
     * or the review screen shows six findings as answered with nothing in
     * them.
     */
    public function test_an_empty_answer_leaves_no_row_behind(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [
                $this->answerKey() => ['compliance' => '', 'explanation' => ''],
                $this->faultKey()  => ['compliance' => OwnerResponse::DISPUTED,
                                       'explanation' => 'The permit was issued in 2021.'],
            ],
        ])->assertRedirect();

        $this->assertSame(1, $this->invitation->responses()->count());
        $this->assertSame(OwnerResponse::SUBJECT_FAULT,
            $this->invitation->responses()->first()->subject_type);
    }

    /** Saving twice updates the row rather than making a second one. */
    public function test_saving_again_updates_the_same_row(): void
    {
        foreach (['First attempt.', 'Corrected wording.'] as $words) {
            $this->post(route('owner.portal.save', ['token' => $this->token]), [
                'answers' => [$this->answerKey() => [
                    'compliance' => OwnerResponse::COMPLIED, 'explanation' => $words,
                ]],
            ])->assertRedirect();
        }

        $this->assertSame(1, $this->invitation->responses()->count());
        $this->assertSame('Corrected wording.',
            $this->invitation->responses()->first()->explanation);
    }

    /**
     * A key naming a finding on another inspection is dropped in silence.
     *
     * Not refused with a message - there is nothing to tell an honest
     * owner, whose form cannot have produced it, and nothing worth
     * confirming to anybody who sent it deliberately.
     */
    public function test_an_answer_for_another_inspections_finding_is_discarded(): void
    {
        $other    = $this->premisesWithFindings($this->inspector());
        $theirKey = 'answer:' . $other->answers()->where('status', 'no')->value('id');

        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [
                $theirKey => [
                    'compliance'  => OwnerResponse::COMPLIED,
                    'explanation' => 'Nothing to see here.',
                ],
            ],
        ])->assertRedirect();

        $this->assertSame(0, OwnerResponse::count(),
            "An invitation must not be able to answer another inspection's findings.");
    }

    /* ==============================================================
       Submitting
       ============================================================== */

    public function test_submitting_closes_the_response_and_tells_the_officers(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [
                $this->answerKey() => [
                    'compliance'  => OwnerResponse::COMPLIED,
                    'explanation' => 'Extinguisher fitted and serviced.',
                ],
                $this->faultKey() => [
                    'compliance'  => OwnerResponse::DISPUTED,
                    'explanation' => 'The occupation permit was issued in 2021.',
                ],
            ],
            'overall_explanation' => 'Dealt with as set out above.',
        ])->assertRedirect(route('owner.portal.open', ['token' => $this->token]));

        $invitation = $this->invitation->fresh();

        $this->assertNotNull($invitation->submitted_at);
        $this->assertSame(OwnerInvitation::SUBMITTED, $invitation->status);
        $this->assertFalse($invitation->mayAcceptWork());

        /* Three rows: two findings and the covering statement. */
        $this->assertSame(3, $invitation->responses()->count());
        $this->assertSame('Dealt with as set out above.',
            $invitation->responses()->where('subject_type', OwnerResponse::SUBJECT_OVERALL)
                       ->value('explanation'));

        Mail::assertSent(OwnerResponseSubmitted::class);

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $invitation->id,
            'event'               => OwnerInvitationEvent::SUBMITTED,
        ]);
    }

    public function test_submitting_takes_a_covering_statement(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [$this->answerKey() => ['compliance' => OwnerResponse::COMPLIED]],
            'overall_explanation' => '   ',
        ])->assertSessionHasErrors('overall_explanation');

        $this->assertNull($this->invitation->fresh()->submitted_at);
    }

    public function test_a_submitted_response_cannot_be_edited(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [$this->answerKey() => [
                'compliance' => OwnerResponse::COMPLIED, 'explanation' => 'Done.',
            ]],
            'overall_explanation' => 'Dealt with.',
        ])->assertRedirect();

        /* The session is closed on submission, so reopen one to prove the
           refusal is the invitation's state and not the missing session. */
        $this->verifiedSession($this->invitation->fresh(), $this->token);

        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [$this->answerKey() => [
                'compliance' => OwnerResponse::DISPUTED, 'explanation' => 'Changed my mind.',
            ]],
        ])->assertForbidden();

        $this->assertSame('Done.', $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ANSWER)->value('explanation'));
    }

    /** A double-click, or a phone and a laptop at once. */
    public function test_a_second_submission_cannot_overwrite_the_first(): void
    {
        $payload = [
            'answers' => [$this->answerKey() => ['compliance' => OwnerResponse::COMPLIED]],
            'overall_explanation' => 'Dealt with.',
        ];

        $this->post(route('owner.portal.submit', ['token' => $this->token]), $payload)
            ->assertRedirect();

        $first = $this->invitation->fresh()->submitted_at;

        $this->verifiedSession($this->invitation->fresh(), $this->token);
        $this->travel(5)->minutes();

        $this->post(route('owner.portal.submit', ['token' => $this->token]), $payload)
            ->assertForbidden();

        $this->assertTrue($this->invitation->fresh()->submitted_at->eq($first),
            'The submission timestamp must not move on a replayed submission.');
    }

    /**
     * The server decides whether the period is over, not the page.
     *
     * The portal hides the button past the deadline. A hidden button is a
     * courtesy and never a control, and the request can be replayed from
     * a tab that was open before midnight.
     */
    public function test_the_deadline_is_enforced_on_the_server(): void
    {
        $this->travel(15)->days();

        /* Verified afresh, inside the grace period, so the refusal below
           is unmistakably the deadline and not a session that timed out.
           The owner can still get in and read what they sent - that is
           what the grace period is for - and still cannot add to it. */
        $this->verifiedSession($this->invitation->fresh(), $this->token);

        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertOk()
            ->assertSee('response period is closed');

        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [$this->answerKey() => ['compliance' => OwnerResponse::COMPLIED]],
            'overall_explanation' => 'Late.',
        ])->assertForbidden();

        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [$this->answerKey() => ['compliance' => OwnerResponse::COMPLIED]],
        ])->assertForbidden();

        $this->assertNull($this->invitation->fresh()->submitted_at);
        $this->assertSame(0, OwnerResponse::count());
    }

    /* ==============================================================
       What an owner cannot touch

       The promise the module rests on, tested by trying to break it.
       ============================================================== */

    /**
     * No request shape reaches the official record.
     *
     * Every column a hostile request might hope to write is named here,
     * posted alongside a legitimate answer, and the official rows are
     * compared before and after. The portal takes a claim, an explanation
     * and a date, and there is no path from a request to anything else.
     */
    public function test_nothing_an_owner_posts_can_alter_the_official_record(): void
    {
        $answer = $this->inspection->answers()->where('status', 'no')->first();
        $fault  = $this->inspection->faults()->first();

        $before = [
            'inspection' => DB::table('inspections')->find($this->inspection->id),
            'answer'     => DB::table('inspection_answers')->find($answer->id),
            'fault'      => DB::table('inspection_faults')->find($fault->id),
        ];

        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            /* A legitimate answer, so the request is accepted and the
               writes below are not simply refused wholesale. */
            'answers' => [
                $this->answerKey() => [
                    'compliance'  => OwnerResponse::DISPUTED,
                    'explanation' => 'We disagree.',

                    /* And everything a hostile client might try to smuggle
                       alongside it. */
                    'status'        => 'yes',
                    'comment'       => 'Rewritten by the owner.',
                    'decision'      => OwnerResponse::ACCEPTED,
                    'decision_note' => 'Accepted by myself.',
                    'decided_by'    => 1,
                    'amount'        => 0,
                ],
            ],
            'overall_explanation' => 'See above.',

            /* At the top level too, where a careless controller might
               merge the request into a model. */
            'compliance'     => 100,
            'decision'       => Inspection::DECISION_COMPLIANT,
            'earned_score'   => 15,
            'status'         => Inspection::DRAFT,
            'observations'   => 'The premises was perfect.',
            'letter_required' => 0,
            'inspection_id'  => 999,
            'entity_id'      => 999,
            'submitted_at'   => '2020-01-01 00:00:00',
            'responds_by'    => '2099-01-01 00:00:00',
            'expires_at'     => '2099-01-01 00:00:00',
            'revoked_at'     => null,
            'token_hash'     => str_repeat('0', 64),
            'otp_hash'       => null,
            'verified_at'    => '2020-01-01 00:00:00',
        ])->assertRedirect();

        $this->assertEquals($before['inspection'],
            DB::table('inspections')->find($this->inspection->id),
            'The inspection itself must be untouched by anything an owner posts.');

        $this->assertEquals($before['answer'],
            DB::table('inspection_answers')->find($answer->id),
            'A checklist answer is the inspector\'s record and must be untouched.');

        $this->assertEquals($before['fault'],
            DB::table('inspection_faults')->find($fault->id),
            'A recorded fault, and its amount, must be untouched.');

        /* And the owner's own row carries no decision: the inspector's
           half of it is not fillable, so a posted decision cannot land
           even on the table the owner does write to. */
        $written = $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ANSWER)->first();

        $this->assertNull($written->decision);
        $this->assertNull($written->decision_note);
        $this->assertNull($written->decided_by);
        $this->assertSame(OwnerResponse::DISPUTED, $written->compliance);

        /* Nor could they move their own deadline or re-verify themselves. */
        $invitation = $this->invitation->fresh();

        $this->assertTrue($invitation->responds_by->isBefore(now()->addDays(20)));
        $this->assertSame(hash('sha256', $this->token), $invitation->token_hash);
    }

    /** An owner's claim is never read as a compliance status. */
    public function test_an_owners_claim_does_not_change_the_premises_compliance(): void
    {
        $compliance = $this->inspection->compliance;
        $decision   = $this->inspection->decision;

        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [
                $this->answerKey() => ['compliance' => OwnerResponse::COMPLIED],
                $this->faultKey()  => ['compliance' => OwnerResponse::COMPLIED],
            ],
            'overall_explanation' => 'Everything has been put right.',
        ])->assertRedirect();

        $fresh = $this->inspection->fresh();

        $this->assertEquals($compliance, $fresh->compliance);
        $this->assertEquals($decision, $fresh->decision);
        $this->assertSame(Inspection::COMPLETED, $fresh->status);
    }

    /** And they cannot delete any of it either. */
    public function test_an_owner_cannot_delete_an_official_finding(): void
    {
        $answers = InspectionAnswer::where('inspection_id', $this->inspection->id)->count();
        $faults  = InspectionFault::where('inspection_id', $this->inspection->id)->count();

        /* The only DELETE the portal exposes is the one that removes the
           owner's own attachment, and it is scoped to the invitation. */
        $this->delete(route('owner.portal.evidence.remove', [
            'token' => $this->token, 'evidence' => 1,
        ]))->assertNotFound();

        $this->assertSame($answers,
            InspectionAnswer::where('inspection_id', $this->inspection->id)->count());
        $this->assertSame($faults,
            InspectionFault::where('inspection_id', $this->inspection->id)->count());
        $this->assertNotNull($this->inspection->fresh());
    }

    /* ==============================================================
       More time
       ============================================================== */

    public function test_asking_for_more_time_does_not_move_the_deadline(): void
    {
        $deadline = $this->invitation->responds_by->copy();

        $this->post(route('owner.portal.extension', ['token' => $this->token]), [
            'days' => 21, 'reason' => 'The contractor cannot attend until month end.',
        ])->assertRedirect();

        $invitation = $this->invitation->fresh();

        $this->assertTrue($invitation->responds_by->eq($deadline),
            'A period a business can extend by asking is not a period.');
        $this->assertTrue($invitation->hasOpenExtensionRequest());
        $this->assertSame(21, $invitation->extension_days);
    }

    public function test_more_time_may_only_be_asked_for_once(): void
    {
        $ask = [
            'days' => 14, 'reason' => 'We need longer to gather the receipts.',
        ];

        $this->post(route('owner.portal.extension', ['token' => $this->token]), $ask)
            ->assertRedirect();

        $this->post(route('owner.portal.extension', ['token' => $this->token]), $ask)
            ->assertStatus(422);
    }

    public function test_a_request_for_more_time_takes_a_reason(): void
    {
        $this->post(route('owner.portal.extension', ['token' => $this->token]), [
            'days' => 14, 'reason' => 'no',
        ])->assertSessionHasErrors('reason');

        $this->assertFalse($this->invitation->fresh()->hasOpenExtensionRequest());
    }
}
