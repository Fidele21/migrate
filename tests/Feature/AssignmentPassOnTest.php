<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Passing work down is not a one-off. A Director who has already given
 * their share to one inspector may give it to another - an inspector
 * falls ill, is moved, or simply does not get to it, and the work still
 * has to be placed. Only two things stop them: the share is sealed, or
 * the period is over. See Assignment::passableBy() and mayPassOn().
 */
class AssignmentPassOnTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        /* Inside the window every assignment here covers, so "out of
           time" is only ever true where a test says so. */
        Carbon::setTestNow('2026-02-10 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function officer(string $role, string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /**
     * A share of one held by a Director - what an assignment given with
     * no target of its own comes to, and the case that could be passed
     * on exactly once.
     */
    private function heldByDirector(User $director, string $dueOn = '2026-02-28'): Assignment
    {
        $senior = $this->officer('Senior Inspector');

        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => 1, 'sharing' => Assignment::INDIVIDUAL,
            'starts_on' => '2026-02-01', 'due_on' => $dueOn,
            'assigned_by' => $senior->id, 'district_id' => $director->district_id,
            'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach($director->id);

        return $assignment->fresh('members');
    }

    private function passOn(User $director, Assignment $parent, User $inspector)
    {
        return $this->actingAs($director)->post(route('assignment.store'), [
            'parent_id' => $parent->id,
            'quantity'  => 1,
            'starts_on' => $parent->starts_on->toDateString(),
            'due_on'    => $parent->due_on->toDateString(),
            'members'   => [$inspector->id],
        ]);
    }

    /** A sealed building inspection by this officer, inside the window. */
    private function sealedVisitBy(User $inspector): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district' => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => '2026-02-09', 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);

        $inspection->documents()->create([
            'type' => 'report', 'status' => 'approved', 'district_id' => $inspector->district_id,
            'title' => 'Report', 'created_by' => $inspector->id, 'sealed_at' => now(),
        ]);

        return $inspection;
    }

    public function test_a_holder_may_pass_the_same_share_on_again_to_another_inspector(): void
    {
        $director   = $this->officer('Director of Inspection');
        $assignment = $this->heldByDirector($director);

        $this->passOn($director, $assignment, $this->officer('Inspector'))
            ->assertRedirect();

        /* The whole share is now out with the first inspector. Nothing
           has been sealed, so there is still work to place. */
        $this->passOn($director, $assignment, $this->officer('Inspector'))
            ->assertRedirect()
            ->assertSessionHasNoErrors();

        $this->assertSame(2, $assignment->children()->count());
    }

    public function test_the_pass_on_button_stays_after_the_whole_share_has_been_given_out(): void
    {
        $director   = $this->officer('Director of Inspection');
        $assignment = $this->heldByDirector($director);

        $this->passOn($director, $assignment, $this->officer('Inspector'))->assertRedirect();

        $this->actingAs($director)->get(route('assignment.show', $assignment))
            ->assertOk()
            ->assertSee(route('assignment.create', ['from' => $assignment->id]), false);
    }

    public function test_nothing_more_may_be_passed_on_once_the_share_is_sealed(): void
    {
        $director   = $this->officer('Director of Inspection');
        $inspector  = $this->officer('Inspector');
        $assignment = $this->heldByDirector($director);

        $this->passOn($director, $assignment, $inspector)->assertRedirect();

        $this->sealedVisitBy($inspector);

        $this->assertSame(0, $assignment->passableBy($director->id));

        $this->actingAs($director)
            ->get(route('assignment.create', ['from' => $assignment->id]))
            ->assertStatus(422);

        $this->actingAs($director)->get(route('assignment.show', $assignment))
            ->assertOk()
            ->assertDontSee(route('assignment.create', ['from' => $assignment->id]), false)
            ->assertSee('nothing left to pass on');
    }

    public function test_nothing_may_be_passed_on_once_the_period_has_ended(): void
    {
        $director   = $this->officer('Director of Inspection');
        $this->officer('Inspector');
        $assignment = $this->heldByDirector($director, '2026-02-09');

        $this->assertTrue($assignment->outOfTime());

        $this->actingAs($director)
            ->get(route('assignment.create', ['from' => $assignment->id]))
            ->assertStatus(422);

        $this->actingAs($director)->get(route('assignment.show', $assignment))
            ->assertOk()
            ->assertDontSee(route('assignment.create', ['from' => $assignment->id]), false)
            ->assertSee('no longer time to pass this on');
    }

    /** The due date itself is a day the work may still be placed on. */
    public function test_the_due_date_itself_is_still_in_time(): void
    {
        $director   = $this->officer('Director of Inspection');
        $assignment = $this->heldByDirector($director, '2026-02-10');

        $this->assertFalse($assignment->outOfTime());

        $this->passOn($director, $assignment, $this->officer('Inspector'))
            ->assertRedirect()
            ->assertSessionHasNoErrors();
    }
}
