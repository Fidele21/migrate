<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Only the officer who gave an assignment may change it, and only
 * while it is still active. See AssignmentController::edit()/update().
 */
class AssignmentEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        /* These cases all work a February 2026 window. Passing a share
           down is refused once that window has closed - see
           Assignment::outOfTime() - so the clock is held inside it,
           rather than every date here being rewritten relative to today
           for the sake of one guard that is not what they test. */
        Carbon::setTestNow('2026-02-05 09:00:00');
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

    public function test_the_assigner_can_change_the_dates_and_instructions(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->actingAs($director)->put(route('assignment.update', $assignment), [
            'starts_on'    => '2026-02-03',
            'due_on'       => '2026-02-12',
            'instructions' => 'Focus on fire exits',
            'members'      => [$inspector->id],
        ])->assertRedirect(route('assignment.show', $assignment));

        $assignment->refresh();

        $this->assertSame('2026-02-03', $assignment->starts_on->toDateString());
        $this->assertSame('2026-02-12', $assignment->due_on->toDateString());
        $this->assertSame('Focus on fire exits', $assignment->instructions);
    }

    public function test_omitting_the_target_on_edit_leaves_it_unchanged(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'quantity'  => 4,
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->actingAs($director)->put(route('assignment.update', $assignment), [
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->assertSame(4, $assignment->refresh()->quantity);
    }

    public function test_a_first_given_assignments_target_can_be_changed_on_edit(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'quantity'  => 1,
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->actingAs($director)->put(route('assignment.update', $assignment), [
            'quantity'  => 3,
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->assertSame(3, $assignment->refresh()->quantity);
    }

    public function test_someone_other_than_the_assigner_cannot_edit_it(): void
    {
        $director  = $this->director();
        $other     = $this->director('GASABO');
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->actingAs($other)->get(route('assignment.edit', $assignment))
            ->assertForbidden();

        $this->actingAs($other)->put(route('assignment.update', $assignment), [
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertForbidden();
    }

    public function test_a_cancelled_assignment_can_no_longer_be_edited(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect();

        $assignment = Assignment::first();
        $assignment->update(['status' => Assignment::CANCELLED]);

        $this->actingAs($director)->get(route('assignment.edit', $assignment))
            ->assertStatus(422);
    }

    public function test_editing_into_a_clash_with_another_active_assignment_is_rejected(): void
    {
        $director   = $this->director();
        $inspector  = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code'  => 'petrol',
            'single_day' => '1',
            'starts_on'  => '2026-03-10',
            'members'    => [$inspector->id],
        ])->assertRedirect();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code'  => 'building',
            'single_day' => '1',
            'starts_on'  => '2026-03-20',
            'members'    => [$inspector->id],
        ])->assertRedirect();

        $buildingOne = Assignment::where('type_code', 'building')->first();

        $this->actingAs($director)->put(route('assignment.update', $buildingOne), [
            'single_day' => '1',
            'starts_on'  => '2026-03-10',
            'members'    => [$inspector->id],
        ])->assertSessionHasErrors('members');
    }

    public function test_editing_the_assignment_itself_is_not_mistaken_for_a_clash_with_itself(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code'  => 'building',
            'single_day' => '1',
            'starts_on'  => '2026-03-10',
            'members'    => [$inspector->id],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->actingAs($director)->put(route('assignment.update', $assignment), [
            'single_day' => '1',
            'starts_on'  => '2026-03-10',
            'instructions' => 'Same day, same assignment, just edited',
            'members'    => [$inspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();
    }

    /**
     * A first-given assignment is always one visit, not a count — see
     * AssignmentController::store(). A share passed down from it keeps
     * the same cap, but still must not be moved to dates outside the
     * period the parent itself covers.
     */
    public function test_a_passed_on_shares_dates_must_still_sit_inside_the_parent(): void
    {
        $senior = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $senior->assignRole('Senior Inspector');

        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($senior)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'members'   => [$director->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $parent = Assignment::first();

        $this->actingAs($director)->post(route('assignment.store'), [
            'parent_id' => $parent->id,
            'type_code' => 'building',
            'quantity'  => 1,
            'starts_on' => '2026-02-05',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $child = Assignment::where('parent_id', $parent->id)->first();

        $this->actingAs($director)->put(route('assignment.update', $child), [
            'quantity'  => 1,
            'starts_on' => '2026-01-20',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertSessionHasErrors('due_on');

        $this->actingAs($director)->put(route('assignment.update', $child), [
            'quantity'  => 1,
            'starts_on' => '2026-02-06',
            'due_on'    => '2026-02-12',
            'members'   => [$inspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $child->refresh();
        $this->assertSame('2026-02-06', $child->starts_on->toDateString());
        $this->assertSame('2026-02-12', $child->due_on->toDateString());
    }
}
