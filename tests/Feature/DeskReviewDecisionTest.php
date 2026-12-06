<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\OscAction;
use App\Models\User;
use App\Services\DeskReviewDecisions;
use App\Services\OscRegister;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A desk review goes back to its reviewer for a decision.
 *
 * The One Stop Center's portal made two gaps visible and could answer
 * neither, because the answer to both belongs to the office that read
 * the file.
 *
 * A review sealed with no finding recorded - 180 of the production
 * register's 644. The Center cannot act on it and the owner cannot be
 * told anything.
 *
 * And a refused file the Center has answered. The Unit found it wanting,
 * the Center withheld the permit or sent it back and recorded what it
 * did, and nothing then asked the reviewer whether the submission
 * complies after all. The loop had no closing side, so a file stayed
 * refused on the record however thoroughly it had been put right.
 *
 * What is pinned down here is the loop itself, and the one fact that
 * makes it work: the day the decision was recorded. The Center's answer
 * answers the finding that stood in front of it, so a reviewer
 * re-deciding a file puts it back on the Center's worklist rather than
 * leaving it answered for ever.
 *
 * And the seal is never reopened. What the sealed report states is kept
 * on the row and printed beside every fresh rendering of it, exactly as
 * it is when an appeal changes a decision.
 */
class DeskReviewDecisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /* ==============================================================
       Fixtures
       ============================================================== */

    /**
     * An officer of the Unit. 'Inspector' by default, which is the role
     * that conducts a desk review - and, since the office asked for it,
     * the role that may no longer decide one that has come back. The two
     * senior offices are asked for by name where the decision is the
     * thing under test.
     */
    private function inspector(string $role = 'Inspector'): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /**
     * An office that may decide a review that has come back.
     *
     * The Chief Inspector, city-wide, by default. Deciding a returned
     * review is review.decide, which belongs to the two senior offices
     * and the district's own Director of Inspection - see
     * DeskReviewDecisionController::mayDecide(). A plain Inspector
     * conducts the reading and may no longer re-decide it.
     */
    private function decider(string $role = 'Chief Inspector'): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function osc(string $role = 'OSC Team Leader'): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function premises(string $upi): Entity
    {
        return Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'owner'     => 'MUKAMANA Alice',
            'upi'       => $upi,
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
            'cell'      => 'Rukiri I',
        ])->recordPrimaryParcel();
    }

    /** A sealed desk review, which is the only kind this portal reads. */
    private function review(User $inspector, Entity $entity, array $overrides = []): Inspection
    {
        $review = Inspection::create(array_merge([
            'entity_id'       => $entity->id,
            'type_code'       => 'desk_review',
            'stage'           => 'ncp',
            'inspection_date' => now()->subDays(30)->toDateString(),
            'reviewed_on'     => now()->subDays(30)->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => Inspection::COMPLETED,
            'decision'        => [Inspection::DECISION_INCOMPLIANT],
            'decided_at'      => now()->subDays(30),
            'observations'    => 'The structural drawings were not stamped by an engineer.',
            'recommendations' => 'Resubmit the stamped drawings before the permit is acted upon.',
        ], $overrides));

        $review->documents()->create([
            'type'        => 'report',
            'status'      => 'approved',
            'district_id' => $inspector->district_id,
            'title'       => 'Desk review report',
            'created_by'  => $inspector->id,
            'sealed_at'   => now()->subDays(28),
        ]);

        return $review;
    }

    /** The Center's answer, recorded as closing its part. */
    private function centerClosed(Inspection $review, User $officer): OscAction
    {
        return OscAction::create([
            'inspection_id' => $review->id,
            'upi'           => $review->entity?->upiList()[0] ?? null,
            'action'        => OscAction::PERMIT_MODIFICATION,
            'detail'        => 'The permit was amended to require the engineer\'s stamp before works resume.',
            'acted_on'      => now()->toDateString(),
            'resolved'      => true,
            'actor_id'      => $officer->id,
            'actor_role'    => 'OSC Team Leader',
        ]);
    }

    private function filters(): array
    {
        return OscRegister::filters(new \Illuminate\Http\Request());
    }

    /* ==============================================================
       What reaches the queue
       ============================================================== */

    /** A review sealed with no finding is waiting on its reviewer. */
    public function test_a_review_that_decided_nothing_is_waiting_on_the_reviewer(): void
    {
        $inspector = $this->inspector();
        $review    = $this->review($inspector, $this->premises('1/02/05/03/5001'), [
            'decision'   => null,
            'decided_at' => null,
        ]);

        $this->assertTrue($review->awaitsReviewerDecision());

        $this->actingAs($this->decider())
            ->get(route('review.decisions'))
            ->assertOk()
            ->assertSee('1/02/05/03/5001')
            ->assertSee('No finding recorded');
    }

    /**
     * A refused file is waiting on nobody until the Center has answered
     * it - and then it is waiting on the reviewer.
     */
    public function test_a_refused_file_waits_for_the_center_and_then_for_the_reviewer(): void
    {
        $inspector = $this->inspector();
        $officer   = $this->osc();
        $review    = $this->review($inspector, $this->premises('1/02/05/03/5002'));

        /* Before the Center has answered: the Center's worklist, and not
           the Unit's. */
        $this->assertFalse($review->fresh()->awaitsReviewerDecision());
        $this->assertSame(1, app(OscRegister::class)
            ->standingQuery($this->filters(), 'owed')->count());
        $this->assertSame(0, app(DeskReviewDecisions::class)->count($this->decider()));

        $this->centerClosed($review, $officer);

        /* After: off the Center's worklist and onto the Unit's queue. */
        $this->assertTrue($review->fresh()->awaitsReviewerDecision());
        $this->assertSame(0, app(OscRegister::class)
            ->standingQuery($this->filters(), 'owed')->count());
        $this->assertSame(1, app(OscRegister::class)
            ->standingQuery($this->filters(), 'modified')->count());
        $this->assertSame(1, app(DeskReviewDecisions::class)->count($this->decider()));

        $this->actingAs($this->decider())
            ->get(route('review.decisions'))
            ->assertOk()
            ->assertSee('1/02/05/03/5002')
            ->assertSee('Answered by the Center');
    }

    /** A compliant review the Center owes nothing on is waiting on nobody. */
    public function test_a_compliant_review_is_waiting_on_nobody(): void
    {
        $inspector = $this->inspector();
        $review    = $this->review($inspector, $this->premises('1/02/05/03/5003'), [
            'decision' => [Inspection::DECISION_COMPLIANT],
        ]);

        $this->assertFalse($review->awaitsReviewerDecision());
        $this->assertSame(0, app(DeskReviewDecisions::class)->count($this->decider()));
    }

    /**
     * And an unsealed review is not on this queue either.
     *
     * The decision on a report nobody has signed off belongs on the form
     * the reviewer is still filling in, not on a worklist telling them
     * to decide again.
     */
    public function test_an_unsealed_review_is_not_on_the_queue(): void
    {
        $inspector = $this->inspector();

        $review = Inspection::create([
            'entity_id'       => $this->premises('1/02/05/03/5004')->id,
            'type_code'       => 'desk_review',
            'stage'           => 'ncp',
            'inspection_date' => now()->subDays(5)->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => Inspection::COMPLETED,
            'decision'        => null,
        ]);

        $this->assertFalse($review->awaitsReviewerDecision());
        $this->assertSame(0, app(DeskReviewDecisions::class)->count($this->decider()));

        $this->actingAs($this->decider())->get(route('review.decide', $review))->assertNotFound();
    }

    /* ==============================================================
       Recording the decision
       ============================================================== */

    /** The reviewer decides, and the sealed report goes on saying what it said. */
    public function test_the_reviewer_records_a_decision_and_the_seal_is_not_reopened(): void
    {
        $inspector = $this->inspector();
        $officer   = $this->osc();
        $review    = $this->review($inspector, $this->premises('1/02/05/03/5005'));

        $this->centerClosed($review, $officer);

        $sealed  = $review->report()->sealed_at;
        $decider = $this->decider();

        $this->actingAs($decider)
            ->get(route('review.decide', $review))
            ->assertOk()
            ->assertSee('Does the submission comply?')
            ->assertSee('What the One Stop Center did');

        $this->actingAs($decider)->post(route('review.decide.store', $review), [
            'decision' => Inspection::DECISION_COMPLIANT,
            'note'     => 'The stamped structural drawings were resubmitted and answer the finding.',
        ])->assertRedirect(route('review.decisions'));

        $fresh = $review->fresh();

        $this->assertSame([Inspection::DECISION_COMPLIANT], $fresh->decisions());
        /* The office that decided it, which is not the officer who read
           the file: a finding changed after a report was sealed is a
           decision the Chief Inspector or the Senior Inspector answers
           for, and decided_by is where that is kept. */
        $this->assertSame($decider->id, $fresh->decided_by);
        $this->assertNotSame($inspector->id, $fresh->decided_by);
        $this->assertNotNull($fresh->decided_at);

        /* What the sealed report states, kept - and the seal itself
           untouched. */
        $this->assertSame([Inspection::DECISION_INCOMPLIANT], $fresh->originalDecisions());
        $this->assertEquals($sealed, $fresh->report()->sealed_at);

        /* And the sentence a reader holding the signed paper is owed. */
        $note = $fresh->decisionAmendmentNote();
        $this->assertStringContainsString('Decided again by the reviewer', $note);
        $this->assertStringContainsString('Incompliant', $note);

        /* The observations are the officer's account of the day and are
           not rewritten; the reasoning is added under the
           recommendations with its date. */
        $this->assertSame('The structural drawings were not stamped by an engineer.',
            $fresh->observations);
        $this->assertStringContainsString('Resubmit the stamped drawings', $fresh->recommendations);
        $this->assertStringContainsString('answer the finding', $fresh->recommendations);

        /* Off the queue, and off the Center's register entirely - a
           compliant review is nothing this office has to act on, so it
           no longer appears under any standing at all. */
        $this->assertSame(0, app(DeskReviewDecisions::class)->count($this->decider()));
        $this->assertSame(0, app(OscRegister::class)
            ->standingQuery($this->filters(), null)->count());
    }

    /**
     * Deciding incompliant again puts the file back on the Center's
     * worklist, which is the whole point of dating the decision.
     *
     * Without decided_at the Center's earlier report would go on
     * answering a finding since revised, and a file refused twice would
     * read as answered for ever.
     */
    public function test_deciding_incompliant_again_returns_the_file_to_the_center(): void
    {
        $inspector = $this->inspector();
        $officer   = $this->osc();
        $review    = $this->review($inspector, $this->premises('1/02/05/03/5006'));

        $this->centerClosed($review, $officer);

        $this->assertSame(1, app(OscRegister::class)
            ->standingQuery($this->filters(), 'modified')->count());

        /* A second forward before the decision, and another before the
           Center's next answer. Both timestamps are stored to the
           second, so without this the decision and the action that
           preceded it can land on the same one - and "answered since
           the decision" is then true of an action that came first. Real
           use never runs this fast; a test does. */
        $this->travel(2)->seconds();

        $this->actingAs($this->decider())->post(route('review.decide.store', $review), [
            'decision' => Inspection::DECISION_INCOMPLIANT,
            'note'     => 'What came back still carries no engineer\'s stamp on the drawings.',
        ])->assertRedirect();

        /* Back with the Center, and off the Unit's queue until the
           Center answers again. */
        $this->assertSame(1, app(OscRegister::class)
            ->standingQuery($this->filters(), 'owed')->count());
        $this->assertSame(0, app(OscRegister::class)
            ->standingQuery($this->filters(), 'modified')->count());
        $this->assertSame(0, app(DeskReviewDecisions::class)->count($this->decider()));

        /* The Center answers once more, and it is the Unit's again. */
        $this->travel(2)->seconds();
        $this->centerClosed($review->fresh(), $officer);

        $this->assertSame(1, app(DeskReviewDecisions::class)->count($this->decider()));
    }

    /** Only the two findings a desk review may reach, and a reason in words. */
    public function test_the_decision_is_one_of_two_and_needs_a_reason(): void
    {
        $inspector = $this->inspector();
        $review    = $this->review($inspector, $this->premises('1/02/05/03/5007'), [
            'decision'   => null,
            'decided_at' => null,
        ]);

        $this->actingAs($this->decider())->post(route('review.decide.store', $review), [
            'decision' => Inspection::DECISION_FINE,
            'note'     => 'A fine is not a finding a desk review may reach.',
        ])->assertSessionHasErrors('decision');

        $this->actingAs($this->decider())->post(route('review.decide.store', $review), [
            'decision' => Inspection::DECISION_COMPLIANT,
            'note'     => 'fine',
        ])->assertSessionHasErrors('note');

        $this->assertNull($review->fresh()->decided_at);
    }

    /* ==============================================================
       Who may answer
       ============================================================== */

    /** Another district's review is not this officer's to decide. */
    public function test_another_districts_review_is_refused(): void
    {
        $gasabo = $this->inspector();

        $other = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $other->assignRole('Inspector');

        $review = $this->review($gasabo, $this->premises('1/02/05/03/5008'), [
            'decision'   => null,
            'decided_at' => null,
        ]);

        $this->assertSame(0, app(DeskReviewDecisions::class)->count($other->fresh()));

        $this->actingAs($other->fresh())
            ->get(route('review.decide', $review))
            ->assertForbidden();
    }

    /** And the Center cannot decide a finding. It is not their finding. */
    public function test_the_center_cannot_decide_a_review(): void
    {
        $inspector = $this->inspector();
        $review    = $this->review($inspector, $this->premises('1/02/05/03/5009'), [
            'decision'   => null,
            'decided_at' => null,
        ]);

        $officer = $this->osc();

        $this->actingAs($officer)->get(route('review.decisions'))->assertForbidden();
        $this->actingAs($officer)->get(route('review.decide', $review))->assertForbidden();

        $this->actingAs($officer)->post(route('review.decide.store', $review), [
            'decision' => Inspection::DECISION_COMPLIANT,
            'note'     => 'The Center has no business recording the Unit\'s finding.',
        ])->assertForbidden();

        $this->assertNull($review->fresh()->decided_at);
    }

    /* ==============================================================
       The two offices that read the Center's portal
       ============================================================== */

    /**
     * The Chief Inspector and the Senior Inspector read the portal, and
     * reach it from their own Enforcement group.
     *
     * Reading and nothing else: loading a permit and answering for a
     * refused file are the Center's acts, not theirs.
     */
    public function test_the_chief_and_senior_inspector_read_the_centers_portal(): void
    {
        foreach (['Chief Inspector', 'Senior Inspector'] as $role) {
            $officer = $this->inspector($role);

            $this->assertTrue($officer->can('osc.portal'), "{$role} cannot read the portal.");
            $this->assertFalse($officer->can('osc.permit.load'), "{$role} may load a permit.");
            $this->assertFalse($officer->can('osc.action.record'), "{$role} may answer for the Center.");

            /* Every screen in the portal opens. */
            foreach (['/osc', '/osc/permits', '/osc/reviews', '/osc/issues'] as $screen) {
                $this->actingAs($officer)->get($screen)->assertOk();
            }

            /* The whole group, and the cross-link under Enforcement as
               well. It was the cross-link alone for a release, on the
               reasoning that the portal's screens carry their own tab
               strip - and what that actually gave these two offices was
               one way in and no sight of what was behind it. The office
               asked for the whole thing. */
            $html = $this->actingAs($officer)->get('/osc')->assertOk()->getContent();

            $this->assertStringContainsString('<summary>One Stop Center</summary>', $html);
            $this->assertStringContainsString('One Stop Center &rarr;', $html);

            foreach (['OSC Portal', 'Permits', 'Desk Reviews', 'UPIs with Issues'] as $entry) {
                $this->assertStringContainsString('>' . $entry . '</a>', $html,
                    "{$role} is not offered {$entry}.");
            }

            /* And the two acts are refused, not merely hidden. */
            $this->actingAs($officer)->get('/osc/permits/new')->assertForbidden();
        }
    }

    /**
     * Deciding a returned review belongs to the two senior offices and
     * the district's own Director of Inspection.
     *
     * The screen opened on inspection.create to start with, which every
     * officer who records an inspection holds - so every field inspector
     * could re-decide a sealed finding, including one they had read
     * themselves and one the Center had already acted on. The office
     * asked for it to be the two senior offices' alone at first, and
     * asked since for the Director of Inspection to answer the same way
     * for their own district's files.
     */
    public function test_the_senior_offices_and_the_director_may_decide_a_returned_review(): void
    {
        $inspector = $this->inspector();
        $review    = $this->review($inspector, $this->premises('1/02/05/03/5010'), [
            'decision'   => null,
            'decided_at' => null,
        ]);

        /* The officer who read the file may not re-decide it. */
        $this->assertFalse($inspector->can('review.decide'));

        $this->actingAs($inspector)->get(route('review.decisions'))->assertForbidden();
        $this->actingAs($inspector)->get(route('review.decide', $review))->assertForbidden();

        $this->actingAs($inspector)->post(route('review.decide.store', $review), [
            'decision' => Inspection::DECISION_COMPLIANT,
            'note'     => 'An inspector may not answer for a finding at this stage.',
        ])->assertForbidden();

        $this->assertNull($review->fresh()->decided_at);

        /* Nor is the queue offered to them in the sidebar. */
        $html = $this->actingAs($inspector)->get('/')->assertOk()->getContent();
        $this->assertStringNotContainsString('To Decide', $html);

        /* The two senior offices and the Director of Inspection all may,
           and are all offered it - the review was recorded in the same
           district the Director covers, so it is theirs to decide too. */
        foreach (['Chief Inspector', 'Senior Inspector', 'Director of Inspection'] as $role) {
            $office = $this->decider($role);

            $this->assertTrue($office->can('review.decide'), "{$role} may not decide.");
            $this->actingAs($office)->get(route('review.decide', $review))->assertOk();

            $html = $this->actingAs($office)->get('/')->assertOk()->getContent();
            $this->assertStringContainsString('To Decide', $html, "{$role} is not offered the queue.");
        }
    }

    /**
     * A Director of Inspection reaches their own district's reviews, not
     * every district's - unlike the two senior offices, who hold
     * inspection.view.all and read the whole city. The permission is the
     * same for all three; DeskReviewDecisions::visibleTo() is what
     * narrows it.
     */
    public function test_a_director_only_decides_their_own_districts_reviews(): void
    {
        $gasabo = $this->inspector();
        $review = $this->review($gasabo, $this->premises('1/02/05/03/5011'), [
            'decision'   => null,
            'decided_at' => null,
        ]);

        $ownDirector = $this->decider('Director of Inspection');

        $otherDirector = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $otherDirector->assignRole('Director of Inspection');

        $this->assertSame(1, app(DeskReviewDecisions::class)->count($ownDirector));
        $this->actingAs($ownDirector)->get(route('review.decide', $review))->assertOk();

        $this->assertSame(0, app(DeskReviewDecisions::class)->count($otherDirector->fresh()));
        $this->actingAs($otherDirector->fresh())
            ->get(route('review.decide', $review))
            ->assertForbidden();
    }

    /** The Center's own offices keep their full navigation group. */
    public function test_the_centers_offices_keep_their_own_navigation(): void
    {
        $officer = $this->osc('Director of OSC');

        $html = $this->actingAs($officer)->get('/osc')->assertOk()->getContent();

        $this->assertStringContainsString('<summary>One Stop Center</summary>', $html);
        $this->assertStringNotContainsString('<summary>Enforcement</summary>', $html);
    }

    /** A Mayor is not given the portal by inheriting the Chief's reach. */
    public function test_the_mayors_do_not_inherit_the_portal(): void
    {
        foreach (['Lord Mayor', 'Vice Mayor', 'DEA'] as $role) {
            $officer = $this->inspector($role);

            $this->assertFalse($officer->can('osc.portal'),
                "{$role} was given the portal by inheritance.");
        }
    }
}
