<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\InspectorMarks;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * An assignment may now name where its work is actually meant to
 * happen - one day instead of a range, and a district or a sector (or
 * several of either) instead of none at all. An assignment naming
 * neither is read exactly as it always was: by type, officer and date
 * alone. See Assignment::narrowToArea().
 */
class AssignmentAreaTest extends TestCase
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

    private function chief(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Chief Inspector');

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

    private function inspectionIn(User $inspector, string $sector, string $date): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Kicukiro',
            'sector'    => $sector,
        ]);

        return Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => $date, 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);
    }

    /* ==============================================================
       Creating the assignment
       ============================================================== */

    public function test_single_day_sets_the_due_date_to_the_start_date(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code'  => 'building',
            'quantity'   => 3,
            'single_day' => '1',
            'starts_on'  => '2026-02-10',
            'members'    => [$inspector->id],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->assertSame('2026-02-10', $assignment->starts_on->toDateString());
        $this->assertSame('2026-02-10', $assignment->due_on->toDateString());
    }

    public function test_choosing_sectors_records_them_on_the_assignment(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'quantity'  => 3,
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'members'   => [$inspector->id],
            'sectors'   => ['Gahanga', 'Nyarugunga'],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->assertSame(['Gahanga', 'Nyarugunga'], $assignment->sectors);
    }

    public function test_a_chief_inspector_may_target_several_districts_at_once(): void
    {
        $chief     = $this->chief();
        $directorA = $this->director('GASABO');
        $directorB = $this->director('KICUKIRO');

        $gasabo   = District::where('code', 'GASABO')->first();
        $kicukiro = District::where('code', 'KICUKIRO')->first();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'building',
            'quantity'  => 20,
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'members'   => [$directorA->id, $directorB->id],
            'districts' => [$gasabo->id, $kicukiro->id],
        ])->assertRedirect();

        $assignment = Assignment::first()->load('districts');

        $this->assertSame($gasabo->id, $assignment->district_id);
        $this->assertEqualsCanonicalizing(
            [$gasabo->id, $kicukiro->id],
            $assignment->districts->pluck('id')->all()
        );
    }

    /**
     * The form sends a Director's own district as area metadata on
     * every submission, hidden and always the same value - this must
     * never be read as a district to resolve a recipient from, or the
     * Director ends up a member of their own assignment.
     */
    public function test_a_directors_own_district_tag_does_not_add_them_as_a_member(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'members'   => [$inspector->id],
            'districts' => [$director->district_id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $assignment = Assignment::first();

        $this->assertFalse($assignment->members->contains('id', $director->id));
        $this->assertTrue($assignment->members->contains('id', $inspector->id));
    }

    /**
     * Passing on a share is the exact case this broke: the Director
     * already holds the assignment it comes from, over the same dates,
     * so resolving their own district tag back to themselves clashed
     * with the share they were in the middle of passing on.
     */
    public function test_passing_on_a_share_does_not_clash_with_the_directors_own_district_tag(): void
    {
        $senior   = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $senior->assignRole('Senior Inspector');

        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($senior)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'districts' => [$director->district_id],
        ])->assertRedirect();

        $parent = Assignment::first();

        $this->actingAs($director)->post(route('assignment.store'), [
            'parent_id' => $parent->id,
            'type_code' => 'building',
            'quantity'  => 1,
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'members'   => [$inspector->id],
            'districts' => [$director->district_id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $child = Assignment::where('parent_id', $parent->id)->first();

        $this->assertNotNull($child);
        $this->assertFalse($child->members->contains('id', $director->id));
        $this->assertTrue($child->members->contains('id', $inspector->id));
    }

    /**
     * The "Pass on" form never renders a submittable type_code field -
     * the category is fixed to the parent's own and shown read-only -
     * so passing on a share must not require one. See the disabled
     * input in assignment/create.blade.php and the override in
     * AssignmentController::store().
     */
    public function test_passing_on_a_share_needs_no_type_code_of_its_own(): void
    {
        $senior   = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $senior->assignRole('Senior Inspector');

        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($senior)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'districts' => [$director->district_id],
        ])->assertRedirect();

        $parent = Assignment::first();

        $this->actingAs($director)->post(route('assignment.store'), [
            'parent_id' => $parent->id,
            'quantity'  => 1,
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'members'   => [$inspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $child = Assignment::where('parent_id', $parent->id)->first();

        $this->assertNotNull($child);
        $this->assertSame('building', $child->type_code);
    }

    /** The sectors a share was itself given over carry into the "Pass on" form by default. */
    public function test_the_pass_on_form_pre_fills_the_parents_own_sectors(): void
    {
        $senior = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $senior->assignRole('Senior Inspector');

        $director = $this->director();

        $this->actingAs($senior)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'districts' => [$director->district_id],
            'sectors'   => ['Gahanga', 'Kagarama'],
        ])->assertRedirect();

        $parent = Assignment::first();

        $this->actingAs($director)
            ->get(route('assignment.create', ['from' => $parent->id]))
            ->assertOk()
            ->assertSee('Gahanga')
            ->assertSee('Kagarama');
    }

    /** A day is one activity, not two different ones competing for it. */
    public function test_an_inspector_cannot_be_given_a_different_activity_the_same_day(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code'  => 'building',
            'single_day' => '1',
            'starts_on'  => '2026-03-10',
            'members'    => [$inspector->id],
        ])->assertRedirect();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code'  => 'petrol',
            'single_day' => '1',
            'starts_on'  => '2026-03-10',
            'members'    => [$inspector->id],
        ])->assertSessionHasErrors('members');

        $this->assertSame(1, Assignment::count());
    }

    public function test_the_same_activity_on_a_different_day_is_not_a_clash(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code'  => 'building',
            'single_day' => '1',
            'starts_on'  => '2026-03-10',
            'members'    => [$inspector->id],
        ])->assertRedirect();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code'  => 'petrol',
            'single_day' => '1',
            'starts_on'  => '2026-03-11',
            'members'    => [$inspector->id],
        ])->assertRedirect()->assertSessionDoesntHaveErrors();

        $this->assertSame(2, Assignment::count());
    }

    public function test_quantity_defaults_to_one_when_not_delegating_a_share(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'members'   => [$inspector->id],
        ])->assertRedirect();

        $this->assertSame(1, Assignment::first()->quantity);
    }

    /** A first-given assignment may still name a real target now, split
        between individually-held officers the same way a passed-down
        share always has been. */
    public function test_a_first_given_assignment_may_name_a_real_target(): void
    {
        $chief     = $this->chief();
        $directorA = $this->director('GASABO');
        $directorB = $this->director('KICUKIRO');

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'building',
            'quantity'  => 10,
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'members'   => [$directorA->id, $directorB->id],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->assertSame(10, $assignment->quantity);
        $this->assertSame(5, $assignment->shareEach());
    }

    /** Naming a district is how a city-wide officer reaches its Director now. */
    public function test_choosing_only_a_district_assigns_to_its_director(): void
    {
        $chief    = $this->chief();
        $director = $this->director('GASABO');
        $gasabo   = District::where('code', 'GASABO')->first();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'districts' => [$gasabo->id],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->assertTrue($assignment->members->contains('id', $director->id));
    }

    public function test_a_district_with_no_director_is_refused(): void
    {
        $chief  = $this->chief();
        $gasabo = District::where('code', 'GASABO')->first();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
            'districts' => [$gasabo->id],
        ])->assertSessionHasErrors('districts');

        $this->assertSame(0, Assignment::count());
    }

    public function test_neither_a_district_nor_an_officer_is_refused(): void
    {
        $chief = $this->chief();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-01',
            'due_on'    => '2026-02-28',
        ])->assertSessionHasErrors('members');
    }

    /** A Director is reached through the district field now, not this list too. */
    public function test_the_create_form_does_not_offer_a_director_to_a_chief_inspector_directly(): void
    {
        $chief    = $this->chief();
        $director = $this->director('GASABO');

        $html = $this->actingAs($chief)->get(route('assignment.create'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString($director->name, $html);
    }

    /**
     * A Senior Inspector's candidate list is always empty now - their
     * only target, the Director, is reached through the district field
     * instead - so that must not be read as "nobody to assign to at all".
     */
    public function test_a_senior_inspector_still_gets_the_form_despite_an_empty_candidate_list(): void
    {
        $senior = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $senior->assignRole('Senior Inspector');

        $this->actingAs($senior)->get(route('assignment.create'))
            ->assertOk()
            ->assertSee('District')
            ->assertDontSee('There is nobody for you to assign work to');
    }

    /* ==============================================================
       What counts, once an area is named
       ============================================================== */

    public function test_an_assignment_naming_no_area_counts_regardless_of_sector(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => 5, 'sharing' => Assignment::INDIVIDUAL,
            'starts_on' => '2026-02-01', 'due_on' => '2026-02-28',
            'assigned_by' => $director->id, 'district_id' => $director->district_id,
            'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach($inspector->id);

        $this->inspectionIn($inspector, 'Gahanga', '2026-02-10');
        $this->inspectionIn($inspector, 'Nyarugunga', '2026-02-11');

        $this->assertSame(2, $assignment->doneBy($inspector->id));
    }

    public function test_an_assignment_naming_a_sector_only_counts_work_in_it(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => 5, 'sharing' => Assignment::INDIVIDUAL,
            'starts_on' => '2026-02-01', 'due_on' => '2026-02-28',
            'assigned_by' => $director->id, 'district_id' => $director->district_id,
            'sectors' => ['Gahanga'],
            'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach($inspector->id);

        $this->inspectionIn($inspector, 'Gahanga', '2026-02-10');
        $this->inspectionIn($inspector, 'Nyarugunga', '2026-02-11');

        $this->assertSame(1, $assignment->doneBy($inspector->id));
    }

    /** The mark has to agree with progress about what the assignment covers. */
    public function test_inspector_marks_respect_the_sector_an_assignment_named(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => 5, 'sharing' => Assignment::INDIVIDUAL,
            'starts_on' => '2026-02-01', 'due_on' => '2026-02-28',
            'assigned_by' => $director->id, 'district_id' => $director->district_id,
            'sectors' => ['Gahanga'],
            'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach($inspector->id);

        $inGahanga = $this->inspectionIn($inspector, 'Gahanga', '2026-02-10');
        $inGahanga->documents()->create([
            'type' => 'report', 'status' => 'approved', 'district_id' => $inspector->district_id,
            'title' => 'Report', 'created_by' => $inspector->id, 'sealed_at' => '2026-02-12 09:00:00',
        ]);

        $outside = $this->inspectionIn($inspector, 'Nyarugunga', '2026-02-11');
        $outside->documents()->create([
            'type' => 'report', 'status' => 'approved', 'district_id' => $inspector->district_id,
            'title' => 'Report', 'created_by' => $inspector->id, 'sealed_at' => '2026-02-12 09:00:00',
        ]);

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(1, $marks['byType']['building']['handedOver']);
    }

    /* ==============================================================
       Assignments is the Work Plan - one list, not two
       ============================================================== */

    public function test_a_director_sees_work_delegated_to_their_own_inspectors(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => 1, 'sharing' => Assignment::TEAM,
            'starts_on' => '2026-02-10', 'due_on' => '2026-02-10',
            'assigned_by' => $director->id, 'district_id' => $director->district_id,
            'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach($inspector->id);

        $html = $this->actingAs($director)->get(route('assignment.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($inspector->name, $html);
        $this->assertStringContainsString('Occupied Building', $html);
        $this->assertStringNotContainsString('Target', $html);
    }

    /** A Chief still sees a Director's own quota - they gave it out. */
    public function test_a_chief_sees_a_quota_they_gave_even_before_its_delegated(): void
    {
        $chief    = $this->chief();
        $director = $this->director();

        Assignment::create([
            'type_code' => 'building', 'quantity' => 10, 'sharing' => Assignment::INDIVIDUAL,
            'starts_on' => '2026-02-01', 'due_on' => '2026-02-28',
            'assigned_by' => $chief->id, 'district_id' => $director->district_id,
            'status' => Assignment::ACTIVE,
        ])->members()->attach($director->id);

        $html = $this->actingAs($chief)->get(route('assignment.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($director->name, $html);
    }

    /**
     * /work-plan was a redirect to the Assignments list while the two
     * were the same thing. They are not any more - the plan is its own
     * screen now, read by period rather than by owner - so the address
     * answers for itself. See WorkPlanController and WorkPlanTest.
     */
    public function test_the_work_plan_address_opens_the_work_plan(): void
    {
        $this->actingAs($this->director())
            ->get('/work-plan')
            ->assertOk()
            ->assertSee('Work Plan');
    }

    public function test_filtering_assignments_by_inspector_name(): void
    {
        $director = $this->director();
        $kept     = $this->inspector();
        $other    = $this->inspector();

        foreach ([$kept, $other] as $member) {
            Assignment::create([
                'type_code' => 'building', 'quantity' => 1, 'sharing' => Assignment::TEAM,
                'starts_on' => '2026-02-10', 'due_on' => '2026-02-10',
                'assigned_by' => $director->id, 'district_id' => $director->district_id,
                'status' => Assignment::ACTIVE,
            ])->members()->attach($member->id);
        }

        $html = $this->actingAs($director)
            ->get(route('assignment.index', ['inspector' => $kept->name]))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($kept->name, $html);
        $this->assertStringNotContainsString($other->name, $html);
    }

    public function test_filtering_assignments_by_status(): void
    {
        $director = $this->director();
        $inspector = $this->inspector();

        $pending = Assignment::create([
            'type_code' => 'building', 'quantity' => 1, 'sharing' => Assignment::TEAM,
            'starts_on' => '2026-02-10', 'due_on' => '2026-02-10',
            'assigned_by' => $director->id, 'district_id' => $director->district_id,
            'status' => Assignment::ACTIVE,
        ]);
        $pending->members()->attach($inspector->id);

        $html = $this->actingAs($director)
            ->get(route('assignment.index', ['status' => 'sealed']))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString(route('assignment.show', $pending), $html);
    }
}
