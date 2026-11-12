<?php

namespace Tests\Feature;

use App\Http\Controllers\AssignmentController;
use App\Models\Assignment;
use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Work given to a team is the team's, not so many each.
 *
 * Two inspectors sent to a site go together, sign one report between
 * them, and only one of them saves the record. Every figure that
 * measured the work by inspector_id - the account that pressed Save -
 * credited that one officer with all of it and the other with none:
 * their own target read nothing done, their My Box still listed the
 * task as wanting work, and the Staff marks had nothing against their
 * name. See Assignment::doneFor() and Inspection::scopeForOfficer().
 */
class AssignmentTeamCreditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function officer(string $role, string $name): User
    {
        $user = User::factory()->create([
            'name' => $name, 'is_active' => true,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function assignment(array $members, string $sharing = Assignment::TEAM, int $quantity = 1): Assignment
    {
        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => $quantity, 'sharing' => $sharing,
            'starts_on' => '2026-02-01', 'due_on' => '2026-02-28',
            'assigned_by' => $this->officer('Director of Inspection', 'THE DIRECTOR ' . fake()->unique()->numberBetween(1, 9999))->id,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
            'status' => Assignment::ACTIVE,
        ]);

        $assignment->members()->attach(collect($members)->pluck('id'));

        return $assignment->fresh('members');
    }

    /**
     * One visit, recorded by $recorder, conducted by $team - the shape
     * the inspection form produces when an officer records a visit and
     * names who was on it.
     */
    private function visit(User $recorder, array $team, ?string $sealedAt = null): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => '2026-02-10', 'inspector_id' => $recorder->id,
            'inspector_name' => $recorder->name, 'district_id' => $recorder->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);

        foreach ($team as $member) {
            $inspection->team()->create([
                'user_id' => $member->id, 'name' => $member->name, 'is_lead' => $member->is($team[0]),
            ]);
        }

        if ($sealedAt !== null) {
            Document::create([
                'type' => 'report', 'inspection_id' => $inspection->id,
                'status' => 'approved', 'district_id' => $recorder->district_id,
                'title' => $entity->name, 'created_by' => $recorder->id,
                'sealed_at' => $sealedAt,
            ]);
        }

        return $inspection;
    }

    /* ==============================================================
       A team target is the team's
       ============================================================== */

    public function test_one_members_visit_counts_toward_the_target_for_every_member(): void
    {
        $first  = $this->officer('Inspector', 'First Officer');
        $second = $this->officer('Inspector', 'Second Officer');

        $assignment = $this->assignment([$first, $second], Assignment::TEAM, 2);

        $this->visit($first, [$first, $second]);

        $this->assertSame(1, $assignment->doneFor($first->id));
        $this->assertSame(1, $assignment->doneFor($second->id),
            'The officer who did not save the record is on the same team target.');
        $this->assertSame($assignment->progressFor($first->id), $assignment->progressFor($second->id));
    }

    /** And the task stops being listed as wanting work from either of them. */
    public function test_a_met_team_target_is_no_longer_open_work_for_either_member(): void
    {
        $first  = $this->officer('Inspector', 'First Officer');
        $second = $this->officer('Inspector', 'Second Officer');

        $this->assignment([$first, $second], Assignment::TEAM, 1);

        $this->visit($first, [$first, $second]);

        $this->assertSame(0, AssignmentController::openCountFor($first));
        $this->assertSame(0, AssignmentController::openCountFor($second));
    }

    /** Nothing done yet still wants work from both of them. */
    public function test_an_untouched_team_target_is_open_work_for_both(): void
    {
        $first  = $this->officer('Inspector', 'First Officer');
        $second = $this->officer('Inspector', 'Second Officer');

        $this->assignment([$first, $second], Assignment::TEAM, 1);

        $this->assertSame(1, AssignmentController::openCountFor($first));
        $this->assertSame(1, AssignmentController::openCountFor($second));
    }

    /* ==============================================================
       A visit belongs to whoever conducted it
       ============================================================== */

    /**
     * The officer who was there but whose colleague typed the record in
     * is credited with it. Held individually here - a share each, which
     * is how work passed down more than once arrives - so there is no
     * team target doing the crediting instead.
     */
    public function test_an_officer_is_credited_for_a_visit_a_colleague_recorded(): void
    {
        $recorder = $this->officer('Inspector', 'First Officer');
        $teammate = $this->officer('Inspector', 'Second Officer');

        $theirs = $this->assignment([$teammate], Assignment::INDIVIDUAL, 1);

        $this->visit($recorder, [$recorder, $teammate]);

        $this->assertSame(1, $theirs->doneBy($teammate->id));
        $this->assertSame(1, $theirs->doneFor($teammate->id));
    }

    /**
     * Recording a colleague's findings is not conducting the visit, and
     * is not credited as one - the rule Inspection::conductedBy()
     * already applies to editing and signing a report.
     */
    public function test_an_officer_who_only_recorded_the_visit_is_not_credited(): void
    {
        $recorder = $this->officer('Inspector', 'First Officer');
        $teammate = $this->officer('Inspector', 'Second Officer');

        $recorders = $this->assignment([$recorder], Assignment::INDIVIDUAL, 1);

        $this->visit($recorder, [$teammate]);

        $this->assertSame(0, $recorders->doneBy($recorder->id));
        $this->assertSame(0, $recorders->doneFor($recorder->id));
    }

    /** With nobody named, the account that recorded it still stands. */
    public function test_the_recorder_stands_where_no_team_was_named(): void
    {
        $inspector  = $this->officer('Inspector', 'Lone Officer');
        $assignment = $this->assignment([$inspector], Assignment::INDIVIDUAL, 1);

        $this->visit($inspector, []);

        $this->assertSame(1, $assignment->doneBy($inspector->id));
    }

    /* ==============================================================
       Where the assignment itself stands
       ============================================================== */

    /**
     * A task read by the recorder alone sat at "pending, nothing
     * sealed" when the work had been done and signed off, because the
     * officer who saved the record was not the one holding the task.
     */
    public function test_a_sealed_visit_a_colleague_recorded_advances_the_assignment(): void
    {
        $recorder = $this->officer('Inspector', 'First Officer');
        $holder   = $this->officer('Inspector', 'Second Officer');

        $assignment = $this->assignment([$holder], Assignment::TEAM, 1);

        $this->visit($recorder, [$recorder, $holder], '2026-02-12 09:00:00');

        $this->assertSame(Assignment::WORK_SEALED, $assignment->workStatus());
        $this->assertSame(1, $assignment->sealedCount());
        $this->assertSame(1, $assignment->sealedFor($holder->id));
        $this->assertTrue($assignment->isMet());
    }

    /** One visit by two officers is one visit, not two. */
    public function test_a_visit_the_whole_team_conducted_is_counted_once(): void
    {
        $first  = $this->officer('Inspector', 'First Officer');
        $second = $this->officer('Inspector', 'Second Officer');

        $assignment = $this->assignment([$first, $second], Assignment::TEAM, 2);

        $this->visit($first, [$first, $second], '2026-02-12 09:00:00');

        $this->assertSame(1, $assignment->done());
        $this->assertSame(1, $assignment->sealedCount());
        $this->assertCount(1, $assignment->matchedInspections());
    }
}
