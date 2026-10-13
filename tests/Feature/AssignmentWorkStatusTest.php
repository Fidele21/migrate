<?php

namespace Tests\Feature;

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
 * Where a day's assigned work actually stands: pending until something
 * is recorded, completed once the inspection is done but nothing is
 * signed, submitted once the team has signed and only the Director has
 * not, sealed once the Director has. See Assignment::workStatus() -
 * read on the Assignments list itself, which is the Work Plan.
 */
class AssignmentWorkStatusTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function director(string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Director of Inspection');

        return $user->fresh();
    }

    private function inspector(string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function assignment(User $director, array $members): Assignment
    {
        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => 1, 'sharing' => Assignment::TEAM,
            'starts_on' => '2026-02-10', 'due_on' => '2026-02-10',
            'assigned_by' => $director->id, 'district_id' => $director->district_id,
            'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach(collect($members)->pluck('id'));

        return $assignment;
    }

    private function inspectionFor(User $inspector): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district' => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => '2026-02-10', 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);

        $inspection->team()->create(['user_id' => $inspector->id, 'name' => $inspector->name, 'is_lead' => true]);

        return $inspection;
    }

    public function test_an_assignment_with_nothing_recorded_is_pending(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();
        $assignment = $this->assignment($director, [$inspector]);

        $this->assertSame(Assignment::WORK_PENDING, $assignment->workStatus());
    }

    public function test_an_inspection_done_with_no_report_is_completed(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();
        $assignment = $this->assignment($director, [$inspector]);

        $this->inspectionFor($inspector);

        $this->assertSame(Assignment::WORK_COMPLETED, $assignment->workStatus());
    }

    public function test_a_report_the_team_signed_and_the_director_has_not_is_submitted(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();
        $assignment = $this->assignment($director, [$inspector]);

        $inspection = $this->inspectionFor($inspector);
        $report = $inspection->documents()->create([
            'type' => 'report', 'status' => 'draft', 'district_id' => $inspector->district_id,
            'title' => 'Report', 'created_by' => $inspector->id,
        ]);
        $report->signatures()->create([
            'signer_id' => $inspector->id, 'signer_role' => 'Inspector', 'signer_name' => $inspector->name,
            'content_hash' => 'x', 'stage' => Document::STAGE_INSPECTOR, 'signed_at' => now(),
        ]);

        $this->assertSame(Assignment::WORK_SUBMITTED, $assignment->workStatus());
    }

    public function test_a_report_the_director_has_signed_is_sealed(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();
        $assignment = $this->assignment($director, [$inspector]);

        $inspection = $this->inspectionFor($inspector);
        $inspection->documents()->create([
            'type' => 'report', 'status' => 'approved', 'district_id' => $inspector->district_id,
            'title' => 'Report', 'created_by' => $inspector->id, 'sealed_at' => now(),
        ]);

        $this->assertSame(Assignment::WORK_SEALED, $assignment->workStatus());
    }

    public function test_the_show_page_offers_a_report_link_for_a_matched_visit(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();
        $assignment = $this->assignment($director, [$inspector]);

        $inspection = $this->inspectionFor($inspector);

        $html = $this->actingAs($director)->get(route('assignment.show', $assignment))
            ->assertOk()->getContent();

        $this->assertStringContainsString(route('inspection.show', $inspection), $html);
        $this->assertStringContainsString('View report', $html);
    }

    public function test_the_assigner_sees_an_edit_button_and_nobody_else_does(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();
        $assignment = $this->assignment($director, [$inspector]);

        $this->actingAs($director)->get(route('assignment.show', $assignment))
            ->assertOk()
            ->assertSee(route('assignment.edit', $assignment), false);

        $this->actingAs($inspector)->get(route('assignment.show', $assignment))
            ->assertOk()
            ->assertDontSee(route('assignment.edit', $assignment), false);
    }

    public function test_the_whole_assignment_is_only_as_advanced_as_its_least_advanced_piece(): void
    {
        $director  = $this->director();
        $first     = $this->inspector();
        $second    = $this->inspector();
        $assignment = $this->assignment($director, [$first, $second]);

        $sealedInspection = $this->inspectionFor($first);
        $sealedInspection->documents()->create([
            'type' => 'report', 'status' => 'approved', 'district_id' => $first->district_id,
            'title' => 'Report', 'created_by' => $first->id, 'sealed_at' => now(),
        ]);

        // Second officer's own visit is still just completed, nothing signed.
        $this->inspectionFor($second);

        $this->assertSame(Assignment::WORK_COMPLETED, $assignment->workStatus());
    }

    /**
     * A target of several visits is judged against how many have gone
     * all the way to a sealed report - a visit merely completed does
     * not count toward it, however finished it looks otherwise.
     */
    public function test_a_target_of_several_is_only_met_once_that_many_are_sealed(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => 2, 'sharing' => Assignment::TEAM,
            'starts_on' => '2026-02-10', 'due_on' => '2026-02-11',
            'assigned_by' => $director->id, 'district_id' => $director->district_id,
            'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach($inspector->id);

        $sealed = $this->inspectionFor($inspector);
        $sealed->documents()->create([
            'type' => 'report', 'status' => 'approved', 'district_id' => $inspector->district_id,
            'title' => 'Report', 'created_by' => $inspector->id, 'sealed_at' => now(),
        ]);

        $this->assertSame(1, $assignment->sealedCount());
        $this->assertFalse($assignment->isMet());

        $secondEntity = \App\Models\Entity::create([
            'type_code' => 'BUILDING', 'name' => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district' => 'Kicukiro',
        ]);
        $second = Inspection::create([
            'entity_id' => $secondEntity->id, 'type_code' => 'building',
            'inspection_date' => '2026-02-11', 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);
        $second->documents()->create([
            'type' => 'report', 'status' => 'approved', 'district_id' => $inspector->district_id,
            'title' => 'Report', 'created_by' => $inspector->id, 'sealed_at' => now(),
        ]);

        $this->assertSame(2, $assignment->sealedCount());
        $this->assertTrue($assignment->isMet());
    }

    /** A target not yet sealed stays overdue even once every visit is "done". */
    public function test_a_target_past_due_with_nothing_sealed_is_overdue_even_if_completed(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => 1, 'sharing' => Assignment::TEAM,
            'starts_on' => '2020-01-01', 'due_on' => '2020-01-01',
            'assigned_by' => $director->id, 'district_id' => $director->district_id,
            'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach($inspector->id);

        $entity = \App\Models\Entity::create([
            'type_code' => 'BUILDING', 'name' => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district' => 'Kicukiro',
        ]);
        Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => '2020-01-01', 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);

        $this->assertTrue($assignment->isOverdue());
    }
}
