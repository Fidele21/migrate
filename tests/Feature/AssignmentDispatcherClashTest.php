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
 * "One day, one activity" (see Assignment::otherActivityClashFor())
 * binds an Inspector, who does the single visit themselves - it must
 * not also bind a Director or Senior Inspector, who holds work only to
 * dispatch it on. A Director needs to receive a petrol assignment, a
 * waste-water assignment and an occupied-building assignment for the
 * same day at once, each meant for a different inspector under them;
 * only once it reaches the inspector who will actually do the visit
 * does a second activity on the same day become a real clash.
 */
class AssignmentDispatcherClashTest extends TestCase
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

    private function chief(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Chief Inspector');

        return $user->fresh();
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

    /** A Director may hold several different activities the same day - each bound for a different inspector. */
    public function test_a_director_can_receive_several_different_activities_for_the_same_day(): void
    {
        $chief    = $this->chief();
        $director = $this->director();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'petrol',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'districts' => [$director->district_id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'waste_water',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'districts' => [$director->district_id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'districts' => [$director->district_id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->assertSame(3, Assignment::where('district_id', $director->district_id)->count());
    }

    /** The Director can then dispatch each of those to a different inspector, same day, no clash. */
    public function test_a_director_can_dispatch_each_activity_to_a_different_inspector_the_same_day(): void
    {
        $chief    = $this->chief();
        $director = $this->director();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'petrol',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'districts' => [$director->district_id],
        ]);
        $petrol = Assignment::where('type_code', 'petrol')->first();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'districts' => [$director->district_id],
        ]);
        $building = Assignment::where('type_code', 'building')->first();

        $petrolInspector   = $this->inspector();
        $buildingInspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'parent_id' => $petrol->id,
            'type_code' => 'petrol',
            'quantity'  => 1,
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'members'   => [$petrolInspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->actingAs($director)->post(route('assignment.store'), [
            'parent_id' => $building->id,
            'type_code' => 'building',
            'quantity'  => 1,
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'members'   => [$buildingInspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();
    }

    /** An Inspector still cannot hold two different activities the same day - they do the one visit themselves. */
    public function test_an_inspector_still_cannot_receive_two_different_activities_the_same_day(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'petrol',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertSessionHasErrors('members');

        $this->assertSame(1, Assignment::count());
    }

    /** Two assignments of the SAME activity to the same Director for overlapping dates is still a real clash. */
    public function test_a_director_still_cannot_receive_two_assignments_of_the_same_activity_over_the_same_dates(): void
    {
        $chief    = $this->chief();
        $director = $this->director();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'petrol',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'districts' => [$director->district_id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'petrol',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'districts' => [$director->district_id],
        ])->assertSessionHasErrors('members');

        $this->assertSame(1, Assignment::count());
    }
}
