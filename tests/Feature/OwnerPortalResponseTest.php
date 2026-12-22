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
use App\Services\OwnerSelfAssessment;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Tests\Support\InvitesPremisesOwners;
use Tests\TestCase;

/**
 * What a premises owner may answer, what it comes to, and what they may
 * not touch.
 *
 * Three things this holds in place.
 *
 * THE FORM IS THE FOLLOW-UP CHECKLIST. Every requirement on the
 * inspection's template, answered Yes / No / N-A the way an inspector
 * answers it, with the inspector's own answer carried in beside it.
 *
 * IT IS NEVER A VISIT. No inspections row is created, no
 * inspection_answers row is touched, and the official mark does not move -
 * whatever the owner answers and however the request is shaped.
 *
 * THE MARK IS THEIRS AND IS CALCULATED LIKE AN INSPECTOR'S. Earned weight
 * over possible weight, prohibition rule honoured, N-A counting towards
 * neither side.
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

    private function key(string $itemCode): string
    {
        return $this->itemKey($this->inspection, $itemCode);
    }

    private function mark(): ?array
    {
        return app(OwnerSelfAssessment::class)->for($this->invitation->fresh());
    }

    /* ==============================================================
       The form is the follow-up checklist
       ============================================================== */

    /**
     * Every requirement, not only the failures.
     *
     * The change this whole rework exists for: a mark needs a
     * denominator, and a form showing three of seventy requirements has
     * none.
     */
    public function test_the_portal_offers_the_whole_checklist(): void
    {
        $response = $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertOk();

        $checklist = $response->viewData('checklist');

        $this->assertCount(1, $checklist, 'One section on this template.');
        $this->assertCount(3, $checklist->first()['items'],
            'All three requirements must be offered, not only the one that failed.');

        $response->assertSee('fire extinguisher', false)
                 ->assertSee('Emergency exits are unobstructed')
                 ->assertSee('The generator room is separately ventilated');
    }

    /** The inspector's own answer travels with each requirement. */
    public function test_each_requirement_shows_what_the_inspector_answered(): void
    {
        $items = $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertOk()
            ->assertSee('No extinguisher on the second floor.')
            ->assertSee('At the inspection:', false)
            ->viewData('checklist')->first()['items']->keyBy('reference');

        $this->assertSame('no',  $items['FS-1']['official_status']);
        $this->assertTrue($items['FS-1']['was_failure']);

        $this->assertSame('yes', $items['FS-2']['official_status']);
        $this->assertFalse($items['FS-2']['was_failure']);

        $this->assertSame('na',  $items['FS-3']['official_status']);
        $this->assertFalse($items['FS-3']['was_failure'],
            'An item the inspector marked N/A is not a finding against the premises.');
    }

    /** Faults are offered too, and keep their own vocabulary. */
    public function test_faults_are_offered_separately_from_the_checklist(): void
    {
        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertOk()
            ->assertSee('Occupation without an occupation permit')
            ->assertSee('These are contraventions recorded at the visit', false);
    }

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

    public function test_a_checklist_answer_is_saved_and_read_back(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [
                $this->key('FS-1') => [
                    'status'      => 'yes',
                    'explanation' => 'Replaced on 3 March by Safety Rwanda Ltd.',
                ],
            ],
        ])->assertRedirect(route('owner.portal.respond', ['token' => $this->token]));

        $saved = $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ITEM)->sole();

        $this->assertSame('yes', $saved->status);
        $this->assertNull($saved->compliance, 'A requirement carries no claim vocabulary.');
        $this->assertSame('Replaced on 3 March by Safety Rwanda Ltd.', $saved->explanation);

        $this->assertNull($this->invitation->fresh()->submitted_at);

        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertSee('Replaced on 3 March by Safety Rwanda Ltd.', false);

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $this->invitation->id,
            'event'               => OwnerInvitationEvent::DRAFT_SAVED,
        ]);
    }

    /**
     * A seventy-item form posts a field per requirement, answered or not.
     *
     * Thirty empty rows behind an abandoned draft would be thirty rows the
     * mark and the progress count both had to learn to ignore.
     */
    public function test_an_unanswered_requirement_leaves_no_row_behind(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [
                $this->key('FS-1') => ['status' => 'yes'],
                $this->key('FS-2') => ['status' => '', 'explanation' => ''],
                $this->key('FS-3') => ['status' => ''],
            ],
        ])->assertRedirect();

        $this->assertSame(1, $this->invitation->responses()->count());
    }

    public function test_saving_again_updates_the_same_row(): void
    {
        foreach (['no', 'yes'] as $status) {
            $this->post(route('owner.portal.save', ['token' => $this->token]), [
                'answers' => [$this->key('FS-1') => ['status' => $status]],
            ])->assertRedirect();
        }

        $this->assertSame(1, $this->invitation->responses()->count());
        $this->assertSame('yes', $this->invitation->responses()->sole()->status);
    }

    /**
     * A key naming a requirement on another inspection is dropped silently.
     *
     * There is nothing to tell an honest owner, whose form cannot have
     * produced it, and nothing worth confirming to anybody who sent it
     * deliberately.
     */
    public function test_an_answer_for_another_inspections_requirement_is_discarded(): void
    {
        $other = $this->premisesWithFindings($this->inspector());

        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [
                $this->itemKey($other, 'FS-1') => ['status' => 'yes'],
            ],
        ])->assertRedirect();

        $this->assertSame(0, OwnerResponse::count(),
            "An invitation must not be able to answer another inspection's checklist.");
    }

    /**
     * The two vocabularies do not cross.
     *
     * A claim posted against a requirement, or a status posted against a
     * fault, is discarded. Allowing either would put a value in a column
     * that is read as something else - and `status` on a fault would reach
     * the mark, which is the one way a figure could be inflated by a field
     * the form never offered.
     */
    public function test_a_claim_cannot_be_posted_against_a_requirement(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [
                $this->key('FS-1') => [
                    'status'     => 'yes',
                    'compliance' => OwnerResponse::COMPLIED,
                ],
                $this->faultKey($this->inspection) => [
                    'status'     => 'yes',
                    'compliance' => OwnerResponse::DISPUTED,
                ],
            ],
        ])->assertRedirect();

        $item = $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ITEM)->sole();
        $fault = $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_FAULT)->sole();

        $this->assertSame('yes', $item->status);
        $this->assertNull($item->compliance);

        $this->assertSame(OwnerResponse::DISPUTED, $fault->compliance);
        $this->assertNull($fault->status,
            'A status on a fault would reach the mark, and a fault carries no weight.');
    }

    public function test_an_invented_status_is_refused(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => 'compliant']],
        ])->assertSessionHasErrors('answers.' . $this->key('FS-1') . '.status');

        $this->assertSame(0, OwnerResponse::count());
    }

    /* ==============================================================
       The mark
       ============================================================== */

    /** Earned over possible, exactly as Inspection::recalculate() does it. */
    public function test_the_mark_is_calculated_from_the_owners_own_answers(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [
                $this->key('FS-1') => ['status' => 'yes'],
                $this->key('FS-2') => ['status' => 'yes'],
                $this->key('FS-3') => ['status' => 'no'],
            ],
        ])->assertRedirect();

        $mark = $this->mark();

        /* Two of three at weight 5: 10 earned of 15 possible. */
        $this->assertSame(10.0, $mark['earned']);
        $this->assertSame(15.0, $mark['possible']);
        $this->assertSame(66.67, $mark['percentage']);
        $this->assertSame(3, $mark['answered']);
        $this->assertSame(3, $mark['total']);
        $this->assertSame('improve', $mark['band']['key']);
    }

    /** N/A counts towards neither side, the same as for an inspector. */
    public function test_not_applicable_leaves_the_denominator_alone(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [
                $this->key('FS-1') => ['status' => 'yes'],
                $this->key('FS-2') => ['status' => 'yes'],
                $this->key('FS-3') => ['status' => 'na'],
            ],
        ])->assertRedirect();

        $mark = $this->mark();

        $this->assertSame(10.0, $mark['possible'], 'N/A must not be asked of the premises.');
        $this->assertSame(100.0, $mark['percentage']);
        $this->assertSame(2, $mark['answered']);
        $this->assertSame('compliant', $mark['band']['key']);
    }

    /** A mark earned on part of the checklist says so. */
    public function test_a_mark_on_too_little_of_the_checklist_is_flagged(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => 'yes']],
        ])->assertRedirect();

        $assessment = $this->mark();

        $this->assertSame(100.0, $assessment['percentage']);
        $this->assertFalse(app(OwnerSelfAssessment::class)->isRepresentative($assessment));

        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertSee('Answer more of the checklist', false);
    }

    /** The owner sees both marks, and which is which. */
    public function test_the_portal_shows_the_owners_mark_beside_the_citys(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes'),
        ])->assertRedirect();

        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertOk()
            ->assertSee('Your self-assessment')
            ->assertSee('The City&rsquo;s mark at the inspection', false)
            ->assertSee('not the City&rsquo;s mark', false)
            /* The figure and its per-cent sign are separate elements, so
               the number is what is asserted: 66.67 is the inspection's
               own mark from the fixture, 100 the owner's. */
            ->assertSee('66.67')
            /* The official band reads off the team's recorded decision,
               not the percentage alone - see Inspection::band(). The
               owner's own has no decision behind it and bands by score. */
            ->assertSee('Improvement letter')
            ->assertSee('Compliant');
    }

    /** And it is on the screen a submission lands on. */
    public function test_the_mark_is_shown_after_submitting(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes'),
            'overall_explanation' => 'We have been through it ourselves.',
        ])->assertRedirect(route('owner.portal.open', ['token' => $this->token]));

        $this->get(route('owner.portal.open', ['token' => $this->token]))
            ->assertOk()
            ->assertSee('Your self-assessment')
            ->assertSee('What happens now');
    }

    /** A category that is not scored is shown no figure at all. */
    public function test_a_desk_review_has_no_mark(): void
    {
        $this->inspection->forceFill(['type_code' => 'desk_review'])->save();

        $this->assertNull($this->mark(),
            'A desk review is not scored, and 0% would read as a catastrophic result.');

        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertOk()
            ->assertDontSee('Your self-assessment');
    }

    /** The mark is kept with the submission, not only displayed. */
    public function test_the_mark_is_recorded_on_the_audit_trail(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes'),
            'overall_explanation' => 'All put right.',
        ])->assertRedirect();

        $event = $this->invitation->events()
            ->where('event', OwnerInvitationEvent::SUBMITTED)->sole();

        $this->assertSame('100%', $event->detail['self_assessment']);
        $this->assertSame('Compliant', $event->detail['band']);
        $this->assertSame('3 of 3', $event->detail['items_answered']);
    }

    /* ==============================================================
       Submitting
       ============================================================== */

    public function test_submitting_closes_the_response_and_tells_the_officers(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes') + [
                $this->faultKey($this->inspection) => [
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

        /* Three requirements, one fault, and the covering statement. */
        $this->assertSame(5, $invitation->responses()->count());

        Mail::assertSent(OwnerResponseSubmitted::class);

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $invitation->id,
            'event'               => OwnerInvitationEvent::SUBMITTED,
        ]);
    }

    /* ==============================================================
       Every requirement is mandatory
       ============================================================== */

    /**
     * A checklist answered in part cannot be submitted.
     *
     * A self-assessment built from half a checklist is a percentage of
     * whatever the owner felt like answering, and an inspector reading
     * "100%" cannot tell which of the two they have been handed.
     */
    public function test_an_incomplete_checklist_cannot_be_submitted(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [
                $this->key('FS-1') => ['status' => 'yes'],
                $this->key('FS-2') => ['status' => 'yes'],
                /* FS-3 left alone. */
            ],
            'overall_explanation' => 'Mostly done.',
        ])->assertRedirect()->assertSessionHasErrors('answers');

        $this->assertNull($this->invitation->fresh()->submitted_at,
            'An incomplete checklist must not submit.');
    }

    /** The complaint says how many, so the number is never a surprise. */
    public function test_the_refusal_counts_what_is_missing(): void
    {
        $response = $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => 'yes']],
            'overall_explanation' => 'Started.',
        ])->assertRedirect();

        $this->assertStringContainsString(
            '2 requirements are still unanswered',
            $response->getSession()->get('errors')->first('answers')
        );
    }

    /**
     * What the owner typed survives a refusal.
     *
     * Somebody who has worked down sixty-eight of seventy requirements and
     * pressed Submit must not be handed their form back empty. The draft
     * is written before anything is refused.
     */
    public function test_a_refused_submission_still_saves_the_draft(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [
                $this->key('FS-1') => ['status' => 'yes',
                                       'explanation' => 'Extinguisher fitted in March.'],
                $this->key('FS-2') => ['status' => 'no'],
            ],
            'overall_explanation' => 'Partly done.',
        ])->assertRedirect()->assertSessionHasErrors('answers');

        $saved = $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ITEM)->get();

        $this->assertCount(2, $saved, 'The answers given must be kept.');
        $this->assertSame('Extinguisher fitted in March.',
            $saved->firstWhere('status', 'yes')->explanation);
    }

    /**
     * And the page is told exactly which ones, so it can point at them.
     *
     * The keys travel in the session; the page resolves them against the
     * checklist it renders anyway. See OwnerFindings::unanswered().
     */
    public function test_the_refusal_names_the_missing_requirements(): void
    {
        $response = $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => 'yes']],
            'overall_explanation' => 'Started.',
        ])->assertRedirect();

        $this->assertEqualsCanonicalizing(
            [$this->key('FS-2'), $this->key('FS-3')],
            $response->getSession()->get('missing')
        );
    }

    /** And the page marks them and lists them where they can be reached. */
    public function test_the_page_marks_and_lists_each_missing_requirement(): void
    {
        $anchor = \App\Services\OwnerFindings::anchorFor($this->key('FS-2'));

        $this->followingRedirects()
            ->post(route('owner.portal.submit', ['token' => $this->token]), [
                'answers' => [$this->key('FS-1') => ['status' => 'yes']],
                'overall_explanation' => 'Started.',
            ])
            ->assertOk()
            ->assertSee('Every requirement has to be answered before you can submit')
            /* The gap carries the anchor its jump link points at. */
            ->assertSee('id="' . $anchor . '"', false)
            ->assertSee('href="#' . $anchor . '"', false)
            ->assertSee('is-missing', false);
    }

    /** A complete checklist submits, and the gap panel never appears. */
    public function test_a_complete_checklist_submits(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes'),
            'overall_explanation' => 'All of it has been checked.',
        ])->assertRedirect(route('owner.portal.open', ['token' => $this->token]))
          ->assertSessionHasNoErrors();

        $this->assertNotNull($this->invitation->fresh()->submitted_at);
    }

    /**
     * Not applicable is an answer.
     *
     * The rule is that every requirement is answered, not that every
     * requirement is met - an owner marking an item N/A has engaged with
     * it, and refusing that would be refusing the honest response.
     */
    public function test_not_applicable_counts_as_answered(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'na'),
            'overall_explanation' => 'None of this applies to us.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotNull($this->invitation->fresh()->submitted_at);
    }

    /**
     * A fault left unanswered does not block the submission.
     *
     * A fault is answered by agreeing with it or contesting it, and an
     * owner who simply accepts one has nothing to say. Holding a
     * submission hostage to that would require a business to argue.
     */
    public function test_an_unanswered_fault_does_not_block_submission(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes'),
            'overall_explanation' => 'The checklist is done; we accept the fault.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertNotNull($this->invitation->fresh()->submitted_at);
    }

    /** Saving a draft is never held to the same rule. */
    public function test_a_draft_may_be_saved_half_finished(): void
    {
        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => 'yes']],
        ])->assertRedirect()->assertSessionHasNoErrors();

        $this->assertSame(1, $this->invitation->responses()->count());
    }

    public function test_submitting_takes_a_covering_statement(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => 'yes']],
            'overall_explanation' => '   ',
        ])->assertSessionHasErrors('overall_explanation');

        $this->assertNull($this->invitation->fresh()->submitted_at);
    }

    public function test_a_submitted_response_cannot_be_edited(): void
    {
        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes'),
            'overall_explanation' => 'Dealt with.',
        ])->assertRedirect()->assertSessionHasNoErrors();

        /* The session is closed on submission, so reopen one to prove the
           refusal is the invitation's state and not the missing session. */
        $this->verifiedSession($this->invitation->fresh(), $this->token);

        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => 'no']],
        ])->assertForbidden();

        $this->assertSame('yes', $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ITEM)->value('status'));
    }

    /** A double-click, or a phone and a laptop at once. */
    public function test_a_second_submission_cannot_overwrite_the_first(): void
    {
        $payload = [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes'),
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
     * courtesy and never a control, and the request can be replayed from a
     * tab that was open before midnight.
     */
    public function test_the_deadline_is_enforced_on_the_server(): void
    {
        $this->travel(15)->days();

        /* Verified afresh, inside the grace period, so the refusal below is
           unmistakably the deadline and not a session that timed out. */
        $this->verifiedSession($this->invitation->fresh(), $this->token);

        $this->get(route('owner.portal.respond', ['token' => $this->token]))
            ->assertOk()
            ->assertSee('response period is closed');

        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => 'yes']],
            'overall_explanation' => 'Late.',
        ])->assertForbidden();

        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => 'yes']],
        ])->assertForbidden();

        $this->assertNull($this->invitation->fresh()->submitted_at);
        $this->assertSame(0, OwnerResponse::count());
    }

    /* ==============================================================
       It is never a visit, and never the City's record
       ============================================================== */

    /**
     * Answering the checklist creates no inspection.
     *
     * The requirement this rework was asked for alongside the mark: the
     * owner's form looks like a follow-up and must not be recorded as one.
     * Only an inspector records a visit.
     */
    public function test_submitting_does_not_record_a_visit(): void
    {
        $before = Inspection::withTrashed()->pluck('id')->all();

        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes'),
            'overall_explanation' => 'All put right.',
        ])->assertRedirect();

        $this->assertSame($before, Inspection::withTrashed()->pluck('id')->all(),
            'No inspections row may be created by an owner answering the checklist.');

        $this->assertSame(1, $this->inspection->entity->inspections()->count(),
            'The premises still has exactly the one visit an inspector carried out.');

        /* And the visit number did not move: a follow-up increments it, a
           self-assessment does not exist in that sequence at all. */
        $this->assertSame(1, (int) $this->inspection->fresh()->visit_number);
    }

    /**
     * No request shape reaches the official record.
     *
     * Every column a hostile request might hope to write is named here,
     * posted alongside a legitimate answer, and the official rows are
     * compared before and after.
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
                $this->key('FS-1') => [
                    'status'      => 'yes',
                    'explanation' => 'Done.',

                    /* And everything a hostile client might smuggle
                       alongside it. */
                    'comment'       => 'Rewritten by the owner.',
                    'decision'      => OwnerResponse::ACCEPTED,
                    'decision_note' => 'Accepted by myself.',
                    'decided_by'    => 1,
                    'amount'        => 0,
                    'max_score'     => 999,
                ],
            ],
            'overall_explanation' => 'See above.',

            /* At the top level too, where a careless controller might
               merge the request into a model. */
            'compliance'      => 100,
            'earned_score'    => 15,
            'possible_score'  => 15,
            'decision'        => Inspection::DECISION_COMPLIANT,
            'status'          => Inspection::DRAFT,
            'observations'    => 'The premises was perfect.',
            'letter_required' => 0,
            'visit_type'      => 'followup',
            'visit_number'    => 2,
            'inspection_id'   => 999,
            'entity_id'       => 999,
            'submitted_at'    => '2020-01-01 00:00:00',
            'responds_by'     => '2099-01-01 00:00:00',
            'expires_at'      => '2099-01-01 00:00:00',
            'revoked_at'      => null,
            'token_hash'      => str_repeat('0', 64),
            'otp_hash'        => null,
            'verified_at'     => '2020-01-01 00:00:00',
        ])->assertRedirect();

        $this->assertEquals($before['inspection'],
            DB::table('inspections')->find($this->inspection->id),
            'The inspection itself must be untouched by anything an owner posts.');

        $this->assertEquals($before['answer'],
            DB::table('inspection_answers')->find($answer->id),
            "A checklist answer is the inspector's record and must be untouched.");

        $this->assertEquals($before['fault'],
            DB::table('inspection_faults')->find($fault->id),
            'A recorded fault, and its amount, must be untouched.');

        /* The owner's own row carries no decision: the inspector's half is
           not fillable, so a posted decision cannot land even on the table
           the owner does write to. */
        $written = $this->invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ITEM)->sole();

        $this->assertNull($written->decision);
        $this->assertNull($written->decision_note);
        $this->assertNull($written->decided_by);
        $this->assertSame('yes', $written->status);

        /* Nor could they move their own deadline or re-verify themselves. */
        $invitation = $this->invitation->fresh();

        $this->assertTrue($invitation->responds_by->isBefore(now()->addDays(20)));
        $this->assertSame(hash('sha256', $this->token), $invitation->token_hash);
    }

    /** A perfect self-assessment does not move the City's figure. */
    public function test_a_full_self_assessment_does_not_change_the_official_mark(): void
    {
        $compliance = $this->inspection->compliance;
        $decision   = $this->inspection->decision;
        $earned     = $this->inspection->earned_score;

        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'answers' => $this->answerWholeChecklist($this->inspection, 'yes'),
            'overall_explanation' => 'Everything has been put right.',
        ])->assertRedirect();

        $fresh = $this->inspection->fresh();

        $this->assertEquals($compliance, $fresh->compliance);
        $this->assertEquals($earned, $fresh->earned_score);
        $this->assertEquals($decision, $fresh->decision);
        $this->assertSame(Inspection::COMPLETED, $fresh->status);

        /* And the owner's own mark says 100% beside it, which is the point:
           two numbers, both true, neither pretending to be the other. */
        $this->assertSame(100.0, $this->mark()['percentage']);
        $this->assertSame(66.67, $this->mark()['official']['percentage']);
    }

    /** And they cannot delete any of it either. */
    public function test_an_owner_cannot_delete_an_official_finding(): void
    {
        $answers = InspectionAnswer::where('inspection_id', $this->inspection->id)->count();
        $faults  = InspectionFault::where('inspection_id', $this->inspection->id)->count();

        $this->post(route('owner.portal.save', ['token' => $this->token]), [
            'answers' => [$this->key('FS-1') => ['status' => '']],
        ])->assertRedirect();

        $this->assertSame($answers,
            InspectionAnswer::where('inspection_id', $this->inspection->id)->count());
        $this->assertSame($faults,
            InspectionFault::where('inspection_id', $this->inspection->id)->count());
        $this->assertNotNull($this->inspection->fresh());
    }

    /** There is no upload endpoint at all any more. */
    public function test_the_portal_takes_no_uploads(): void
    {
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('owner.portal.evidence'));
        $this->assertFalse(\Illuminate\Support\Facades\Route::has('owner.evidence.show'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasTable('owner_evidence'));

        $this->post('/premises-response/' . $this->token . '/evidence', [])
            ->assertNotFound();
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
        $ask = ['days' => 14, 'reason' => 'We need longer to check every item.'];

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
