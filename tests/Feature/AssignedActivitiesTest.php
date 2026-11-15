<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\Entity;
use App\Models\User;
use App\Services\AssignedActivities;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An officer inspects the work they were given.
 *
 * The Inspect menu used to offer every live category on the platform,
 * so an Inspector whose work plan named one thing was shown eleven and
 * chose for themselves. It now offers the categories they hold an
 * assignment in, and where they hold none it offers nothing - and the
 * screens behind the menu refuse what the menu does not offer, because
 * an address can be typed.
 *
 * The ranks that hand work down are not narrowed: they answer for a
 * district or the city rather than for a list of visits.
 */
class AssignedActivitiesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function officer(string $role, string $name = 'Officer'): User
    {
        $user = User::factory()->create([
            'name' => $name, 'is_active' => true,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function assignment(User $holder, string $typeCode, array $overrides = []): Assignment
    {
        $assignment = Assignment::create(array_merge([
            'type_code'   => $typeCode,
            'quantity'    => 5,
            'sharing'     => Assignment::INDIVIDUAL,
            'starts_on'   => '2026-01-01',
            'due_on'      => '2026-12-31',
            'assigned_by' => $this->officer('Director of Inspection', 'DISPATCHER')->id,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
            'status'      => Assignment::ACTIVE,
        ], $overrides));

        $assignment->members()->attach($holder->id);

        return $assignment;
    }

    /* ==============================================================
       What is on offer
       ============================================================== */

    public function test_an_inspector_is_offered_the_category_they_hold(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building');

        $this->assertTrue(AssignedActivities::binds($inspector));
        $this->assertSame(['building'], AssignedActivities::codesFor($inspector));
        $this->assertTrue(AssignedActivities::mayStart($inspector, 'building'));
    }

    public function test_an_inspector_is_not_offered_a_category_they_do_not_hold(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building');

        $this->assertFalse(AssignedActivities::mayStart($inspector, 'petrol'));
    }

    public function test_an_inspector_with_no_assignment_is_offered_nothing(): void
    {
        $inspector = $this->officer('Inspector');

        $this->assertSame([], AssignedActivities::codesFor($inspector));
        $this->assertSame([], AssignedActivities::groupsFor($inspector));
        $this->assertFalse(AssignedActivities::mayStart($inspector, 'building'));
    }

    /** The groups keep the config's own shape, with the empty ones dropped. */
    public function test_the_menu_keeps_only_the_groups_that_have_something_left(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building');

        $groups = AssignedActivities::groupsFor($inspector);

        $this->assertSame(['fire'], array_keys($groups));
        $this->assertSame(['building'], array_keys($groups['fire']['types']));
        $this->assertSame('Occupied Building', $groups['fire']['types']['building']['name']);
    }

    /**
     * Work past its due date is still theirs to record. Refusing it
     * would make overdue work impossible to record at all, and lateness
     * is answered for in the marks rather than by a lockout.
     */
    public function test_an_assignment_past_its_due_date_is_still_offered(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building', [
            'starts_on' => '2026-01-01', 'due_on' => '2026-01-31',
        ]);

        $this->assertTrue(AssignedActivities::mayStart($inspector, 'building'));
    }

    public function test_a_cancelled_assignment_is_not_offered(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building', ['status' => Assignment::CANCELLED]);

        $this->assertSame([], AssignedActivities::codesFor($inspector));
        $this->assertFalse(AssignedActivities::mayStart($inspector, 'building'));
    }

    /** A hygiene officer does the same fieldwork, and is held the same way. */
    public function test_a_hygiene_officer_is_bound_to_their_assignments_too(): void
    {
        $officer = $this->officer('Hygiene and Sanitation Officer');

        $this->assertTrue(AssignedActivities::binds($officer));
        $this->assertFalse(AssignedActivities::mayStart($officer, 'building'));
    }

    /* ==============================================================
       The ranks that give work out keep every category
       ============================================================== */

    /**
     * The three ranks that inspect whatever they judge needs
     * inspecting. Named one by one rather than asserted of a list,
     * because this is the rule and not a side effect of one.
     *
     * @dataProvider ranksThatInspectFreely
     */
    public function test_a_senior_rank_inspects_without_being_assigned(string $role): void
    {
        $officer = $this->officer($role);

        $this->assertFalse(AssignedActivities::binds($officer));
        $this->assertTrue(AssignedActivities::mayStart($officer, 'building'));
        $this->assertTrue(AssignedActivities::mayStart($officer, 'petrol'));

        /* And the whole menu, not merely the right to type an address. */
        $this->assertSame(
            array_keys(config('inspection_types.groups')),
            array_keys(AssignedActivities::groupsFor($officer))
        );
    }

    public static function ranksThatInspectFreely(): array
    {
        return [
            'Director of Inspection' => ['Director of Inspection'],
            'Senior Inspector'       => ['Senior Inspector'],
            'Chief Inspector'        => ['Chief Inspector'],
        ];
    }

    /** And the form itself opens for them, with nothing assigned. */
    public function test_a_senior_inspector_may_open_the_form_unassigned(): void
    {
        $senior = $this->officer('Senior Inspector');

        $this->actingAs($senior)
            ->get(route('inspection.create', 'petrol'))
            ->assertOk();

        $this->actingAs($senior)
            ->get(route('entity.add', 'petrol'))
            ->assertOk();
    }

    /* ==============================================================
       And the screens agree with the menu
       ============================================================== */

    public function test_the_form_opens_for_a_category_the_inspector_holds(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building');

        $this->actingAs($inspector)
            ->get(route('inspection.create', 'building'))
            ->assertOk();
    }

    public function test_the_form_is_refused_for_a_category_they_do_not_hold(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building');

        $this->actingAs($inspector)
            ->get(route('inspection.create', 'petrol'))
            ->assertForbidden();
    }

    public function test_adding_a_premises_file_is_refused_for_an_unassigned_category(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building');

        $this->actingAs($inspector)
            ->get(route('entity.add', 'petrol'))
            ->assertForbidden();
    }

    /** Revisiting a premises is still conducting an inspection. */
    public function test_a_follow_up_is_refused_for_an_unassigned_category(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building');

        $entity = Entity::create([
            'type_code' => 'PETROL', 'name' => 'SOME STATION', 'district' => 'Kicukiro',
        ]);

        $this->actingAs($inspector)
            ->get(route('inspection.followup', ['petrol', $entity->id]))
            ->assertForbidden();

        $this->actingAs($inspector)
            ->get(route('inspection.followup', ['building', $entity->id]))
            ->assertOk();
    }

    public function test_an_inspector_with_no_assignment_cannot_start_anything(): void
    {
        $inspector = $this->officer('Inspector');

        $this->actingAs($inspector)
            ->get(route('entity.add', 'building'))
            ->assertForbidden();

        $this->actingAs($inspector)
            ->get(route('inspection.create', 'building'))
            ->assertForbidden();
    }

    /** The refusal says who dispatches work, rather than only "forbidden". */
    public function test_the_refusal_names_who_gives_the_work_out(): void
    {
        $inspector = $this->officer('Inspector');

        $this->assertStringContainsString(
            'Director of Inspection',
            AssignedActivities::refusalFor($inspector, 'building')
        );
    }

    /** And the menu itself says so, rather than standing empty. */
    public function test_the_inspect_menu_states_the_absence(): void
    {
        $inspector = $this->officer('Inspector');

        $this->actingAs($inspector)
            ->get(route('mybox'))
            ->assertOk()
            ->assertSee('No work has been assigned to you');
    }

    public function test_the_inspect_menu_offers_the_assigned_activity(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building');

        $html = $this->actingAs($inspector)->get(route('mybox'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(route('entity.add', 'building'), $html);
        $this->assertStringNotContainsString(route('entity.add', 'petrol'), $html);
        $this->assertStringNotContainsString('No work has been assigned to you', $html);
    }

    /**
     * Drafts offered "Add File" for petrol whatever the officer worked
     * on - a hard-coded category, and a refusal for anyone not assigned
     * it. It carries the Inspect menu now, which offers their own.
     */
    public function test_the_drafts_screen_offers_the_officers_own_activities(): void
    {
        $inspector = $this->officer('Inspector');
        $this->assignment($inspector, 'building');

        $html = $this->actingAs($inspector)->get(route('inspection.drafts'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(route('entity.add', 'building'), $html);
        $this->assertStringNotContainsString(route('entity.add', 'petrol'), $html);
    }

    public function test_a_director_sees_the_whole_menu_on_the_same_screen(): void
    {
        $director = $this->officer('Director of Inspection');

        $html = $this->actingAs($director)->get(route('mybox'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(route('entity.add', 'building'), $html);
        $this->assertStringContainsString(route('entity.add', 'petrol'), $html);
    }
}
