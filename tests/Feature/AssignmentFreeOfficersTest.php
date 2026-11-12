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
 * Who is free on the day, said on the form rather than at the bottom of
 * it.
 *
 * An officer may hold one assignment of a category over a period, and an
 * officer who does the visit themselves may hold one activity at all -
 * the rules assertNoClashes() refuses a filled-in form by. The form is
 * now given each candidate's own diary so it can set aside whoever is
 * not free on the dates chosen, which is what the officer giving out the
 * work actually wants to see. See Assignment::busyWindowsFor().
 */
class AssignmentFreeOfficersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        Carbon::setTestNow('2026-02-05 09:00:00');
    }

    private function officer(string $role, string $name, string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'name' => $name, 'is_active' => true,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function heldBy(array $members, array $overrides = []): Assignment
    {
        $assignment = Assignment::create(array_merge([
            'type_code' => 'petrol', 'quantity' => 1, 'sharing' => Assignment::TEAM,
            'starts_on' => '2026-02-10', 'due_on' => '2026-02-12',
            'assigned_by' => $members[0]->id,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
            'status' => Assignment::ACTIVE,
        ], $overrides));

        $assignment->members()->attach(collect($members)->pluck('id'));

        return $assignment;
    }

    /* ==============================================================
       The windows themselves
       ============================================================== */

    public function test_a_window_is_returned_for_every_officer_holding_it(): void
    {
        $first  = $this->officer('Inspector', 'First Officer');
        $second = $this->officer('Inspector', 'Second Officer');
        $idle   = $this->officer('Inspector', 'Idle Officer');

        $this->heldBy([$first, $second]);

        $windows = Assignment::busyWindowsFor([$first->id, $second->id, $idle->id]);

        $this->assertSame([['from' => '2026-02-10', 'to' => '2026-02-12', 'type' => 'petrol']],
            $windows[$first->id]);
        $this->assertSame($windows[$first->id], $windows[$second->id]);
        $this->assertArrayNotHasKey($idle->id, $windows, 'An officer with nothing on is simply absent.');
    }

    public function test_a_cancelled_assignment_leaves_nobody_busy(): void
    {
        $inspector = $this->officer('Inspector', 'First Officer');

        $this->heldBy([$inspector], ['status' => Assignment::CANCELLED]);

        $this->assertSame([], Assignment::busyWindowsFor([$inspector->id]));
    }

    /** The assignment being edited is not a reason its own officers are busy. */
    public function test_one_assignment_may_be_left_out_of_the_reckoning(): void
    {
        $inspector  = $this->officer('Inspector', 'First Officer');
        $assignment = $this->heldBy([$inspector]);

        $this->assertSame([], Assignment::busyWindowsFor([$inspector->id], $assignment->id));
    }

    public function test_no_officers_is_no_query_and_no_windows(): void
    {
        $this->assertSame([], Assignment::busyWindowsFor([]));
    }

    /* ==============================================================
       What the form is given
       ============================================================== */

    public function test_the_assign_form_carries_each_candidates_diary(): void
    {
        $director = $this->officer('Director of Inspection', 'The Director');
        $busy     = $this->officer('Inspector', 'Busy Officer');
        $free     = $this->officer('Inspector', 'Free Officer');

        $this->heldBy([$busy]);

        $this->actingAs($director)->get(route('assignment.create'))
            ->assertOk()
            ->assertViewHas('diary', function (array $diary) use ($busy, $free) {
                return $diary[$busy->id]['oneActivity'] === true
                    && count($diary[$busy->id]['busy']) === 1
                    && $diary[$busy->id]['busy'][0]['type'] === 'petrol'
                    && $diary[$busy->id]['busy'][0]['label'] === 'Petrol Station, 10 Feb – 12 Feb'
                    && $diary[$free->id]['busy'] === [];
            });
    }

    /** A single-day assignment reads as the one date, not a range of one. */
    public function test_a_one_day_window_is_labelled_with_the_single_date(): void
    {
        $director = $this->officer('Director of Inspection', 'The Director');
        $busy     = $this->officer('Inspector', 'Busy Officer');

        $this->heldBy([$busy], ['starts_on' => '2026-02-10', 'due_on' => '2026-02-10']);

        $this->actingAs($director)->get(route('assignment.create'))
            ->assertOk()
            ->assertViewHas('diary', fn (array $diary) => $diary[$busy->id]['busy'][0]['label'] === 'Petrol Station, 10 Feb');
    }

    /**
     * A Director or Senior Inspector holds work to pass it on, so a
     * second activity over the same days is their ordinary case - only a
     * clash of the same category bars them. The form is told which kind
     * of officer each candidate is so it can apply the right rule.
     */
    public function test_an_officer_who_dispatches_work_is_not_bound_to_one_activity(): void
    {
        $chief    = $this->officer('Chief Inspector', 'The Chief', 'KICUKIRO');
        $senior   = $this->officer('Senior Inspector', 'The Senior');

        $this->actingAs($chief)->get(route('assignment.create'))
            ->assertOk()
            ->assertViewHas('diary', fn (array $diary) => $diary[$senior->id]['oneActivity'] === false);
    }

    /** The form gives the script an officer to hide and somewhere to say so. */
    public function test_the_form_marks_up_each_officer_for_the_script(): void
    {
        $director  = $this->officer('Director of Inspection', 'The Director');
        $inspector = $this->officer('Inspector', 'Free Officer');

        $html = $this->actingAs($director)->get(route('assignment.create'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('data-officer="' . $inspector->id . '"', $html);
        $this->assertStringContainsString('id="who-grid"', $html);
        $this->assertStringContainsString('id="who-busy"', $html);
    }

    public function test_the_edit_form_leaves_out_the_assignment_being_edited(): void
    {
        $director  = $this->officer('Director of Inspection', 'The Director');
        $inspector = $this->officer('Inspector', 'Busy Officer');

        $assignment = $this->heldBy([$inspector], ['assigned_by' => $director->id]);

        $this->actingAs($director)->get(route('assignment.edit', $assignment))
            ->assertOk()
            ->assertViewHas('diary', fn (array $diary) => $diary[$inspector->id]['busy'] === []);
    }

    /** A second assignment of their own still shows on the edit form. */
    public function test_the_edit_form_still_shows_other_work_of_the_same_officer(): void
    {
        $director  = $this->officer('Director of Inspection', 'The Director');
        $inspector = $this->officer('Inspector', 'Busy Officer');

        $assignment = $this->heldBy([$inspector], ['assigned_by' => $director->id]);
        $this->heldBy([$inspector], [
            'type_code' => 'building', 'starts_on' => '2026-02-20', 'due_on' => '2026-02-21',
        ]);

        $this->actingAs($director)->get(route('assignment.edit', $assignment))
            ->assertOk()
            ->assertViewHas('diary', function (array $diary) use ($inspector) {
                return count($diary[$inspector->id]['busy']) === 1
                    && $diary[$inspector->id]['busy'][0]['type'] === 'building';
            });
    }
}
