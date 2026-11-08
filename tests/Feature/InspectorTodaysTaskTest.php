<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Inspector dashboard's "Today's task" card - what a Director
 * dispatched to this officer, covering today, so the dashboard answers
 * "what do I do now" without the officer going to find their own
 * assignment. See DashboardController::inspector().
 */
class InspectorTodaysTaskTest extends TestCase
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
            'name' => 'MUKAMANA Director', 'is_active' => true,
            'district_id' => District::where('code', $district)->value('id'),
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

    private function assignment(User $director, User $inspector, array $overrides = []): Assignment
    {
        $assignment = Assignment::create(array_merge([
            'type_code'    => 'petrol',
            'quantity'     => 1,
            'sharing'      => Assignment::TEAM,
            'starts_on'    => now()->toDateString(),
            'due_on'       => now()->toDateString(),
            'instructions' => 'Check the siting against the plan on file.',
            'assigned_by'  => $director->id,
            'assigned_at'  => now(),
            'district_id'  => $director->district_id,
            'status'       => Assignment::ACTIVE,
        ], $overrides));

        $assignment->members()->attach($inspector->id);

        return $assignment;
    }

    public function test_an_inspector_sees_todays_dispatched_task(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();
        $this->assignment($director, $inspector);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee("Today's task", false)
            ->assertSee('Petrol Station')
            ->assertSee('MUKAMANA Director')
            ->assertSee('Check the siting against the plan on file.')
            ->assertSee('Start inspection');
    }

    /**
     * Nothing dispatched means nothing drawn.
     *
     * The strip used to say "no task assigned for today" when there
     * was none. That is a line of chrome reporting an absence, and on
     * a dashboard sized to one window the map is worth more than the
     * line - so the strip appears only when there is a task in it.
     */
    public function test_an_inspector_with_no_assignment_today_is_shown_no_strip_at_all(): void
    {
        $inspector = $this->inspector();

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            /* The eyebrow and the button the strip carries - neither
               is on the page when the strip is not. */
            ->assertDontSee("Today's task")
            ->assertDontSee('Start inspection');
    }

    public function test_an_assignment_for_a_different_day_does_not_count_as_todays_task(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();
        $this->assignment($director, $inspector, [
            'starts_on' => now()->addDays(3)->toDateString(),
            'due_on'    => now()->addDays(3)->toDateString(),
        ]);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee("Today's task")
            ->assertDontSee('Start inspection');
    }

    /** The task card's own "Details" link opens the assignment itself. */
    public function test_the_task_cards_details_link_opens_the_assignment(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();
        $assignment = $this->assignment($director, $inspector);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('assignment.show', $assignment), false);
    }
}
