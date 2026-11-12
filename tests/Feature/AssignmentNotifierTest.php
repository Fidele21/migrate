<?php

namespace Tests\Feature;

use App\Mail\AssignmentGiven;
use App\Models\Assignment;
use App\Models\District;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A holder is told by email the moment work is given to them - a
 * Director reached through their district, or an Inspector given a
 * share passed down from one - rather than only finding out once they
 * happen to open the Assignments page. See AssignmentNotifier.
 */
class AssignmentNotifierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Mail::fake();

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

    public function test_a_director_is_emailed_when_work_is_given_to_them(): void
    {
        $chief    = $this->chief();
        $director = $this->director();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'petrol',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'districts' => [$director->district_id],
        ])->assertRedirect();

        Mail::assertSent(AssignmentGiven::class, fn ($mail) => $mail->hasTo($director->email)
            && $mail->typeName === 'Petrol Station'
            && $mail->assignedByName === $chief->name);
    }

    /** The officer who gave the assignment is not emailed about their own action. */
    public function test_the_assigner_is_not_emailed(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect();

        Mail::assertNotSent(AssignmentGiven::class, fn ($mail) => $mail->hasTo($director->email));
    }

    /** Passing a share down notifies whoever it was passed to. */
    public function test_an_inspector_is_emailed_when_a_director_passes_down_a_share(): void
    {
        $chief     = $this->chief();
        $director  = $this->director();
        $inspector = $this->inspector();

        $this->actingAs($chief)->post(route('assignment.store'), [
            'type_code' => 'petrol',
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'districts' => [$director->district_id],
        ]);
        $parent = Assignment::first();

        $this->actingAs($director)->post(route('assignment.store'), [
            'parent_id' => $parent->id,
            'type_code' => 'petrol',
            'quantity'  => 1,
            'starts_on' => '2026-02-10',
            'due_on'    => '2026-02-10',
            'members'   => [$inspector->id],
        ])->assertRedirect();

        Mail::assertSent(AssignmentGiven::class, fn ($mail) => $mail->hasTo($inspector->email));
    }
}
