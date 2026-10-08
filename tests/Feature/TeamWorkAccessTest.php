<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\MyWork;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The team has equal rights over the work it did.
 *
 * Editing an inspection and signing its report both ask whether the
 * officer was on the visit. Every listing asked something else - whether
 * their account happened to type it in - so two officers who inspected a
 * premises together had different desks afterwards:
 *
 *   the colleague who did not save the draft could edit it but could not
 *   find it, because their Drafts screen was empty and the only route to
 *   the work was a link from somebody else
 *
 *   a completed visit counted on one officer's dashboard and not on the
 *   other's, though both were named on the report and both had to sign it
 *
 * One definition now answers both questions - Inspection::conductedBy()
 * for a record, scopeForOfficer() for a list - and these tests run them
 * over the same records so the pair cannot drift.
 *
 * Alongside, the two rules about who may raise a letter and when.
 */
class TeamWorkAccessTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /* ==============================================================
       The work a colleague recorded is still yours
       ============================================================== */

    /** A draft your colleague saved is on your Drafts screen. */
    public function test_a_draft_a_colleague_saved_is_listed_for_the_whole_team(): void
    {
        $recorder  = $this->officer('UWIKUNDA Idesbald');
        $colleague = $this->officer('MUKAMANA Claire');

        $inspection = $this->inspection($recorder, 'draft', [$recorder, $colleague]);

        foreach ([$recorder, $colleague] as $officer) {
            $this->actingAs($officer)
                ->get(route('inspection.drafts'))
                ->assertOk()
                ->assertSee($inspection->entity->name);
        }
    }

    /** And an officer who was not on the visit does not see it. */
    public function test_a_draft_is_not_listed_for_an_officer_who_was_not_on_the_visit(): void
    {
        $recorder = $this->officer('UWIKUNDA Idesbald');
        $stranger = $this->officer('HABIMANA Jean');

        $inspection = $this->inspection($recorder, 'draft', [$recorder]);

        $this->actingAs($stranger)
            ->get(route('inspection.drafts'))
            ->assertOk()
            ->assertDontSee($inspection->entity->name);
    }

    /**
     * A completed visit counts for everyone who made it.
     *
     * Counted through MyWork, which is what the dashboard tiles read and
     * what their listing pages page - so the tile and the list cannot
     * disagree about whose work this was.
     */
    public function test_a_completed_visit_counts_for_every_officer_who_was_on_it(): void
    {
        $recorder  = $this->officer('UWIKUNDA Idesbald');
        $colleague = $this->officer('MUKAMANA Claire');

        $this->inspection($recorder, 'completed', [$recorder, $colleague]);

        $work = app(MyWork::class);

        foreach ([$recorder, $colleague] as $officer) {
            $this->assertSame(1, $work->count('completed', $officer),
                "{$officer->name} was on this visit and it must count for them");

            $this->assertSame(1, $work->count('month', $officer));
        }
    }

    /** The dashboard says the same, and its listing page agrees with it. */
    public function test_the_colleague_s_dashboard_and_listing_agree(): void
    {
        $recorder  = $this->officer('UWIKUNDA Idesbald');
        $colleague = $this->officer('MUKAMANA Claire');

        $inspection = $this->inspection($recorder, 'completed', [$recorder, $colleague]);

        $this->actingAs($colleague)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee($inspection->entity->name);

        $this->actingAs($colleague)
            ->get(route('mywork', 'completed'))
            ->assertOk()
            ->assertSee($inspection->entity->name);
    }

    /** And it is on their My Box, under their own completed work. */
    public function test_the_colleague_s_my_box_carries_the_work(): void
    {
        $recorder  = $this->officer('UWIKUNDA Idesbald');
        $colleague = $this->officer('MUKAMANA Claire');

        $inspection = $this->inspection($recorder, 'completed', [$recorder, $colleague]);

        $this->actingAs($colleague)
            ->get(route('mybox'))
            ->assertOk()
            ->assertSee($inspection->entity->name);
    }

    /**
     * The record check and the list check answer the same question.
     *
     * They are two pieces of code saying one thing, which is how they come
     * apart. Run over the same records, they must agree for every officer
     * about every inspection.
     */
    public function test_the_record_check_and_the_list_check_cannot_drift(): void
    {
        $recorder  = $this->officer('UWIKUNDA Idesbald');
        $colleague = $this->officer('MUKAMANA Claire');
        $stranger  = $this->officer('HABIMANA Jean');

        $withTeam = $this->inspection($recorder, 'completed', [$recorder, $colleague]);

        /* A record from before the team was a list of accounts: the
           recorder stands only because there is nobody else named. */
        $noTeam = $this->inspection($recorder, 'completed', []);

        /* And one naming an officer by name alone, with no account linked. */
        $byName = $this->inspection($stranger, 'draft', []);
        $byName->team()->create(['name' => '  mukamana claire  ']);

        foreach ([$recorder, $colleague, $stranger] as $officer) {
            $listed = Inspection::forOfficer($officer)->pluck('id')->sort()->values()->all();

            $expected = collect([$withTeam, $noTeam, $byName])
                ->filter(fn ($i) => $i->fresh()->conductedBy($officer))
                ->pluck('id')->sort()->values()->all();

            $this->assertSame($expected, $listed,
                "the list and the record check disagree for {$officer->name}");
        }
    }

    /* ==============================================================
       Who may raise a letter, and when
       ============================================================== */

    /**
     * The Director may not draft before the report has been signed.
     *
     * Refused for the unsigned report rather than for who they are, which
     * is the more useful answer: it names the thing that has to happen,
     * and it is the same refusal an officer on the visit would get.
     */
    public function test_the_director_cannot_draft_before_the_report_is_signed(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->director();

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $this->report($inspection, sealed: false);

        $this->actingAs($director)
            ->get(route('letter.create', $inspection))
            ->assertStatus(422);

        $this->assertFalse($inspection->fresh()->letterMayBeDraftedBy($director));
    }

    /**
     * And may once it has.
     *
     * The signed report is what makes the letter theirs to write: it is
     * the moment the findings stop being one officer's account and become
     * the City's. Before this the Director held the right to draft and was
     * refused for not having been on the visit, so a letter nobody on the
     * team got round to writing could not be written at all.
     */
    public function test_the_director_may_draft_once_the_report_is_signed(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->director();

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $this->report($inspection, sealed: true);

        $this->actingAs($director)
            ->get(route('letter.create', $inspection))
            ->assertOk();
    }

    /** A signed report in another district is still not theirs. */
    public function test_a_director_of_another_district_may_not_draft(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->director('GASABO');

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $this->report($inspection, sealed: true);

        $this->actingAs($director)
            ->get(route('letter.create', $inspection))
            ->assertForbidden();
    }

    /**
     * An officer on the visit waits for the signature too.
     *
     * The inspection page had always required it - "a letter states
     * findings; the sealed report evidences them" - while the controller
     * behind the button asked only that the inspection be completed. Two
     * rules for one decision, and the looser was the one that counted: an
     * officer who reached the route directly could raise a letter on
     * findings nobody had signed for. One rule now, the stricter one.
     */
    public function test_a_letter_waits_for_the_report_to_be_signed(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $this->actingAs($inspector)
            ->get(route('letter.create', $inspection))
            ->assertStatus(422);

        $this->report($inspection, sealed: true);

        $this->actingAs($inspector)
            ->get(route('letter.create', $inspection))
            ->assertOk();
    }

    /** The button and the route behind it agree, in both directions. */
    public function test_the_draft_letter_button_matches_what_the_route_allows(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $this->actingAs($inspector)
            ->get(route('inspection.show', $inspection))
            ->assertOk()
            ->assertDontSee('Draft Letter');

        $this->report($inspection, sealed: true);

        $this->actingAs($inspector)
            ->get(route('inspection.show', $inspection))
            ->assertOk()
            ->assertSee('Draft Letter');

        /* And it closes again once a letter has gone out. */
        $this->letter($inspection, $inspector)
            ->forceFill(['status' => Document::ISSUED, 'dispatched_at' => now()])->save();

        $this->actingAs($inspector)
            ->get(route('inspection.show', $inspection))
            ->assertOk()
            ->assertDontSee('Draft Letter')
            ->assertSee('Letter served');
    }

    /**
     * No second letter stands against the same inspection, at any stage.
     *
     * One was draftable while the first sat merely approved and not yet
     * issued - a gap, since what a second letter cites is the same visit
     * twice regardless of whether the first has gone out yet. At most one
     * letter may stand at a time; discarding it, not waiting for it to be
     * served, is what reopens the inspection to a fresh one.
     */
    public function test_no_second_letter_stands_against_the_same_inspection(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $this->report($inspection, sealed: true);

        $letter = $this->letter($inspection, $inspector);

        /* Blocked while the first is merely approved and not yet issued. */
        $letter->forceFill(['status' => Document::APPROVED])->save();

        $this->actingAs($inspector)
            ->get(route('letter.create', $inspection))
            ->assertStatus(422);

        $letter->forceFill([
            'status'        => Document::ISSUED,
            'dispatched_at' => now(),
        ])->save();

        $this->actingAs($inspector)
            ->get(route('letter.create', $inspection))
            ->assertStatus(422);

        /* And it cannot be slipped past the form either. */
        $this->actingAs($inspector)
            ->post(route('letter.store', $inspection), [
                'letter_type' => 'enforcement',
                'subject'     => 'Ibisabwa',
                'salutation'  => 'company',
            ])
            ->assertStatus(422);
    }

    /**
     * Discarding a letter that never left draft reopens the inspection to
     * a fresh one - the one way around the lock above.
     */
    public function test_discarding_a_draft_letter_allows_a_fresh_one(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $this->report($inspection, sealed: true);

        $letter = $this->letter($inspection, $inspector);

        $this->actingAs($inspector)
            ->get(route('letter.create', $inspection))
            ->assertStatus(422);

        $this->actingAs($inspector)
            ->delete(route('letter.destroy', $letter))
            ->assertRedirect(route('inspection.show', $inspection));

        $this->assertSoftDeleted('documents', ['id' => $letter->id]);

        $this->actingAs($inspector)
            ->get(route('letter.create', $inspection))
            ->assertOk();
    }

    /** A reviewer holding the letter may not discard it - only return it. */
    public function test_a_reviewer_may_not_discard_a_letter_they_do_not_hold_as_drafter(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->director();

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $this->report($inspection, sealed: true);

        $letter = $this->letter($inspection, $inspector);
        $letter->forceFill(['status' => Document::PENDING_DIRECTOR])->save();

        $this->actingAs($director)
            ->delete(route('letter.destroy', $letter))
            ->assertForbidden();
    }

    /* ==============================================================
       Returned means returned
       ============================================================== */

    /**
     * A draft is not a rejection.
     *
     * My Box asked for RETURNED or DRAFT, so every draft an officer had
     * started appeared under "Returned for revision - sent back with
     * comments", over a Revise button, with nothing sent back and no
     * comment to read. A warning that cries wolf about ordinary work
     * teaches the officer to close the panel without reading it - and a
     * letter the Director really did return is in the same list.
     */
    public function test_a_draft_letter_is_not_reported_as_returned(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $this->letter($inspection, $inspector);

        $html = $this->actingAs($inspector)->get(route('mybox'))
            ->assertOk()
            ->assertSee('Letters and reports in draft')
            ->getContent();

        $this->assertStringNotContainsString('Returned for revision', $html,
            'an unsubmitted draft must not be reported as sent back by a reviewer');
    }

    /** And one a reviewer did send back says who sent it and why. */
    public function test_a_returned_letter_names_the_reviewer_and_the_reason(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->director();

        $inspection = $this->inspection($inspector, 'completed', [$inspector]);

        $letter = $this->letter($inspection, $inspector);
        $letter->forceFill(['status' => Document::RETURNED])->save();

        $letter->transitionLog()->create([
            'from_status' => Document::PENDING_DIRECTOR,
            'to_status'   => Document::RETURNED,
            'actor_id'    => $director->id,
            'actor_role'  => 'Director of Inspection',
            'comment'     => 'The deadline is wrong, please correct it.',
        ]);

        $this->actingAs($inspector)
            ->get(route('mybox'))
            ->assertOk()
            ->assertSee('Returned for revision')
            ->assertSee($director->name)
            ->assertSee('The deadline is wrong, please correct it.')
            /* And straight to the letter's own form, not the retired
               general editor it used to point at. */
            ->assertSee(route('letter.edit', $letter), false);
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(string $name, string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => 'Inspector',
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function director(string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'name'        => 'NIYONZIMA Director',
            'is_active'   => true,
            'position'    => 'Director of Inspection',
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Director of Inspection');

        return $user->fresh();
    }

    /** @param array<int, User> $team */
    private function inspection(User $recorder, string $status, array $team): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'owner'     => 'MURERWA ANNET',
            'telephone' => '0788123456',
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $recorder->id,
            'inspector_name'  => $recorder->name,
            'district_id'     => $recorder->district_id,
            'status'          => $status,
            'compliance'      => 61,
            'recommendations' => "Shyira ahagaragara icyapa.",
        ]);

        foreach ($team as $i => $member) {
            $inspection->team()->create([
                'user_id' => $member->id,
                'name'    => $member->name,
                'is_lead' => $i === 0,
            ]);
        }

        return $inspection->fresh();
    }

    private function report(Inspection $inspection, bool $sealed): Document
    {
        return Document::create([
            'type'          => 'report',
            'inspection_id' => $inspection->id,
            'status'        => $sealed ? Document::APPROVED : Document::DRAFT,
            'district_id'   => $inspection->district_id,
            'title'         => $inspection->entity->name,
            'created_by'    => $inspection->inspector_id,
            'sealed_at'     => $sealed ? now() : null,
        ]);
    }

    private function letter(Inspection $inspection, User $officer): Document
    {
        return Document::create([
            'type'          => 'letter',
            'letter_type'   => 'enforcement',
            'inspection_id' => $inspection->id,
            'status'        => Document::DRAFT,
            'district_id'   => $inspection->district_id,
            'title'         => $inspection->entity->name,
            'subject'       => 'Ibisabwa nyuma y\'ubugenzuzi bwakozwe',
            'salutation'    => 'company',
            'deadline_days' => 30,
            'created_by'    => $officer->id,
        ])->fresh();
    }
}
