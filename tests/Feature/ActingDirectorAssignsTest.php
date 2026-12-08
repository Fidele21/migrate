<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\RoleDelegation;
use App\Models\User;
use App\Support\Kigali;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * An officer standing in for a Director gives out that Director's work.
 *
 * Handing over an office that cannot assign has handed over very little:
 * a district's inspectors go a fortnight with nobody to place work on
 * them. But assigning is the one part of a Director's job a handover did
 * not reach on its own, and the reason is worth keeping in a test.
 *
 * Authority is lent in one place - Gate::after - and that hook answers
 * can(), which covers every check phrased as a permission. Assigning has
 * no permission to phrase: RolePermissionSeeder defines none, because who
 * may assign to whom is a fact about the chain of command rather than a
 * capability, and it is held as a map of ranks in
 * AssignmentController::MAY_ASSIGN_TO. A check of that shape asks
 * hasRole(), and hasRole() cannot see a handover - the stand-in is still
 * an Inspector, and should still be one in the org chart.
 *
 * So these checks ask User::holdsOffice() instead, and what follows holds
 * both halves of that: the office arrives, and it leaves again on time.
 */
class ActingDirectorAssignsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        RoleDelegation::forgetOffices();
        Mail::fake();

        /* A fixed February window, the same choice AssignmentEditTest
           makes: the dates posted below have to sit inside the
           assignment period, and rewriting them relative to today for
           the sake of a guard these cases do not test is noise. */
        Carbon::setTestNow('2026-02-05 09:00:00');
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(string $role, string $district = 'GASABO'): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /** A handover already agreed, over the days given. */
    private function handover(User $from, User $to, $startsOn, $endsOn): RoleDelegation
    {
        return RoleDelegation::create([
            'delegator_id' => $from->id,
            'delegate_id'  => $to->id,
            'office'       => 'Director of Inspection',
            'district_id'  => $from->district_id,
            'starts_on'    => $startsOn,
            'ends_on'      => $endsOn,
            'status'       => RoleDelegation::ACCEPTED,
            'reason'       => 'Annual leave',
            'requested_at' => now(),
            'responded_at' => now(),
        ]);
    }

    /** The district's Director away, with one of its inspectors covering. */
    private function standingIn(): array
    {
        $director = $this->officer('Director of Inspection');
        $standIn  = $this->officer('Inspector');

        $this->handover($director, $standIn, Kigali::today()->subDay(), Kigali::today()->addDays(7));

        return [$director, $standIn->fresh()];
    }

    /* ==============================================================
       The office arrives
       ============================================================== */

    public function test_an_inspector_of_their_own_account_is_offered_nothing_to_assign(): void
    {
        $inspector = $this->officer('Inspector');

        $this->assertFalse($inspector->mayAssignWork(),
            'An Inspector reaches their own work plan through My Box.');

        $this->actingAs($inspector)->get(route('assignment.index'))
            ->assertOk()
            ->assertDontSee('Assign work');

        $this->actingAs($inspector)->get(route('assignment.create'))
            ->assertForbidden();
    }

    public function test_an_acting_director_is_offered_the_assign_button(): void
    {
        [, $standIn] = $this->standingIn();

        $this->assertTrue($standIn->mayAssignWork(),
            'The sidebar has to offer Assign, or the office was handed over in name only.');

        $this->actingAs($standIn)->get(route('assignment.index'))
            ->assertOk()
            ->assertSee('Assign work');
    }

    public function test_an_acting_director_is_offered_their_district_s_inspectors(): void
    {
        [, $standIn] = $this->standingIn();

        $colleague = $this->officer('Inspector');
        $elsewhere = $this->officer('Inspector', 'KICUKIRO');

        $response = $this->actingAs($standIn)->get(route('assignment.create'))->assertOk();

        $candidates = $response->viewData('candidates');

        $this->assertTrue($candidates->contains('id', $colleague->id),
            'A Director assigns to their own inspectors, and so does their stand-in.');

        $this->assertFalse($candidates->contains('id', $elsewhere->id),
            'Standing in adds authority without widening where it reaches.');

        $this->assertFalse($candidates->contains('id', $standIn->id),
            'Nobody assigns to themselves.');
    }

    public function test_an_acting_director_may_actually_give_the_work_out(): void
    {
        [, $standIn] = $this->standingIn();

        $colleague = $this->officer('Inspector');

        $this->actingAs($standIn)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-06',
            'due_on'    => '2026-02-13',
            'members'   => [$colleague->id],
        ])->assertRedirect();

        $assignment = Assignment::first();

        $this->assertNotNull($assignment, 'The assignment was given.');

        $this->assertSame($standIn->id, $assignment->assigned_by,
            'Recorded against the officer who acted, not the Director they stood in for.');

        $this->assertTrue($assignment->members->contains('id', $colleague->id));
    }

    /**
     * The stand-in supervises the district's inspectors while the
     * handover runs, which is what puts work delegated down to them on
     * the Assignments list at all - see AssignmentController::index().
     */
    public function test_an_acting_director_reads_the_work_their_inspectors_hold(): void
    {
        [$director, $standIn] = $this->standingIn();

        $colleague = $this->officer('Inspector');

        $this->actingAs($director)->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-06',
            'due_on'    => '2026-02-13',
            'members'   => [$colleague->id],
        ])->assertRedirect();

        $this->assertTrue($standIn->supervisesInspectors());

        $rows = $this->actingAs($standIn)->get(route('assignment.index'))
            ->assertOk()
            ->viewData('rows');

        $this->assertCount(1, $rows,
            'Work the absent Director placed on the district inspectors is the '
            . 'stand-in to watch over.');
    }

    /**
     * The plan they draw up is the plan they read.
     *
     * An Inspector reads the Work Plan as 'own' - their own share of it.
     * Giving them a district's work to place and a plan showing only
     * their own share would be two answers to the same question, so
     * workPlanScope() asks the office too. The district and not the city:
     * how far an overseeing officer reads has always been the account's
     * own binding, and a handover does not move anybody's posting.
     */
    public function test_an_acting_director_reads_the_district_s_plan(): void
    {
        [, $standIn] = $this->standingIn();

        $this->assertSame('district', $standIn->workPlanScope());

        $this->actingAs($standIn)->get(route('workplan'))->assertOk();
    }

    /* ==============================================================
       And leaves again
       ============================================================== */

    public function test_the_office_is_not_held_before_the_handover_starts(): void
    {
        $director = $this->officer('Director of Inspection');
        $standIn  = $this->officer('Inspector');

        $this->handover($director, $standIn, Kigali::today()->addDays(3), Kigali::today()->addDays(10));

        $this->assertFalse($standIn->fresh()->mayAssignWork());

        $this->actingAs($standIn->fresh())->get(route('assignment.create'))
            ->assertForbidden();
    }

    public function test_the_office_goes_back_when_the_handover_ends(): void
    {
        $director = $this->officer('Director of Inspection');
        $standIn  = $this->officer('Inspector');

        $this->handover($director, $standIn, Kigali::today()->subDays(9), Kigali::today()->subDay());

        $this->assertFalse($standIn->fresh()->mayAssignWork(),
            'A lapsed handover assigns nothing, with nothing having had to run overnight.');

        $this->assertSame('own', $standIn->fresh()->workPlanScope(),
            'And the plan narrows back to their own share of it.');

        $this->actingAs($standIn->fresh())->post(route('assignment.store'), [
            'type_code' => 'building',
            'starts_on' => '2026-02-06',
            'due_on'    => '2026-02-13',
            'members'   => [$this->officer('Inspector')->id],
        ])->assertForbidden();

        $this->assertSame(0, Assignment::count());
    }

    public function test_a_revoked_handover_assigns_nothing(): void
    {
        $director = $this->officer('Director of Inspection');
        $standIn  = $this->officer('Inspector');

        $handover = $this->handover($director, $standIn,
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        $handover->forceFill(['revoked_at' => now(), 'revoked_by' => $director->id])->save();

        $this->assertFalse($standIn->fresh()->mayAssignWork());
    }

    /**
     * Borrowing the office does not change the post the account holds.
     *
     * holdsOffice() answers "may you, today"; the org chart, account
     * administration and the Work Plan's own scope all read the role
     * itself, and an eight-day handover must not move anybody in them.
     */
    public function test_the_stand_in_is_still_an_inspector(): void
    {
        [, $standIn] = $this->standingIn();

        $this->assertTrue($standIn->holdsOffice('Director of Inspection'));

        $this->assertFalse($standIn->hasRole('Director of Inspection'),
            'The handover grants authority and never rewrites the org chart.');

        $this->assertTrue($standIn->hasRole('Inspector'));
    }

    public function test_an_office_nobody_stands_in_for_is_not_granted(): void
    {
        [, $standIn] = $this->standingIn();

        $this->assertFalse($standIn->holdsOffice('Senior Inspector'),
            'One office was handed over, not the rank above it.');

        $this->assertFalse($standIn->holdsOffice('Chief Inspector'));
    }

    /* ==============================================================
       The absent Director's own share
       ============================================================== */

    /**
     * A share held by the Director, given to them from above.
     *
     * Four building inspections for the district, held individually,
     * which is how a rank's own share is always held. The stand-in is
     * not a member of this and never will be: it is the Director's
     * share, and the question is whether whoever holds that office
     * today can place it.
     */
    private function heldByTheDirector(User $director, int $quantity = 4): Assignment
    {
        $senior = $this->officer('Senior Inspector', 'GASABO');

        $assignment = Assignment::create([
            'type_code'   => 'building',
            'quantity'    => $quantity,
            'sharing'     => Assignment::INDIVIDUAL,
            'starts_on'   => '2026-02-01',
            'due_on'      => '2026-02-28',
            'assigned_by' => $senior->id,
            'district_id' => $director->district_id,
            'status'      => Assignment::ACTIVE,
        ]);

        $assignment->members()->attach($director->id);

        return $assignment->fresh('members');
    }

    private function passOn(User $actor, Assignment $parent, User $inspector, int $quantity = 2)
    {
        return $this->actingAs($actor)->post(route('assignment.store'), [
            'parent_id' => $parent->id,
            'quantity'  => $quantity,
            'starts_on' => $parent->starts_on->toDateString(),
            'due_on'    => $parent->due_on->toDateString(),
            'members'   => [$inspector->id],
        ]);
    }

    public function test_the_absent_director_s_assignment_is_on_the_stand_in_s_list(): void
    {
        [$director, $standIn] = $this->standingIn();

        $parent = $this->heldByTheDirector($director);

        $rows = $this->actingAs($standIn)->get(route('assignment.index'))
            ->assertOk()
            ->viewData('rows');

        $this->assertTrue($rows->contains(fn ($r) => $r['assignment']->id === $parent->id),
            'Work the office has to place must be findable by whoever holds the office.');

        $row = $rows->first(fn ($r) => $r['assignment']->id === $parent->id);

        $this->assertTrue($row['isHolder'],
            'Held on behalf of the officer being covered for, which is still work on this desk.');
    }

    public function test_the_stand_in_is_offered_the_pass_on_button_on_it(): void
    {
        [$director, $standIn] = $this->standingIn();

        $parent = $this->heldByTheDirector($director);
        $this->officer('Inspector');

        $response = $this->actingAs($standIn)->get(route('assignment.show', $parent))->assertOk();

        $this->assertTrue($response->viewData('canDelegate'),
            'Nothing stops this share being placed except the share itself.');

        $this->assertSame(4, $response->viewData('myRemaining'),
            'The four are the Director, not the stand-in who holds none of their own.');

        $this->assertSame($director->id, $response->viewData('onBehalfOf')?->id,
            'And the page says whose four they are.');
    }

    public function test_the_stand_in_may_pass_on_the_absent_director_s_share(): void
    {
        [$director, $standIn] = $this->standingIn();

        $parent    = $this->heldByTheDirector($director);
        $colleague = $this->officer('Inspector');

        $this->passOn($standIn, $parent, $colleague)->assertRedirect();

        $child = Assignment::where('parent_id', $parent->id)->first();

        $this->assertNotNull($child, 'The share was placed.');
        $this->assertSame(2, $child->quantity);
        $this->assertTrue($child->members->contains('id', $colleague->id));
    }

    /**
     * The share goes on being counted against the officer whose share it
     * is - which is what keeps the ceiling honest, since passableBy() is
     * built on sealedFor() and sealedFor() finds delegated work by
     * assigned_by. Recorded against the stand-in instead, the Director's
     * four would read as never worked and could be placed without end.
     */
    public function test_the_share_placed_still_counts_against_the_director(): void
    {
        [$director, $standIn] = $this->standingIn();

        $parent    = $this->heldByTheDirector($director);
        $colleague = $this->officer('Inspector');

        $this->passOn($standIn, $parent, $colleague)->assertRedirect();

        $parent = $parent->fresh('members');

        $this->assertSame(2, $parent->delegatedBy($director->id),
            'Out of the four, two are now out.');

        $this->assertSame(0, $parent->delegatedBy($standIn->id),
            'The stand-in holds no share of their own here, and is credited with none.');

        $child = Assignment::where('parent_id', $parent->id)->first();

        $this->assertSame($director->id, $child->assigned_by,
            'Whose share it came out of.');

        $this->assertSame($standIn->id, $child->acted_by,
            'And who actually placed it - the record says both.');
    }

    public function test_the_stand_in_may_correct_what_they_placed(): void
    {
        [$director, $standIn] = $this->standingIn();

        $parent    = $this->heldByTheDirector($director);
        $colleague = $this->officer('Inspector');

        $this->passOn($standIn, $parent, $colleague)->assertRedirect();

        $child = Assignment::where('parent_id', $parent->id)->first();

        $this->assertTrue($child->mayBeManagedBy($standIn->fresh()),
            'An officer who cannot fix a date on work they just gave out has not been given much.');

        $this->actingAs($standIn)->put(route('assignment.update', $child), [
            'quantity'     => 2,
            'starts_on'    => '2026-02-07',
            'due_on'       => '2026-02-20',
            'members'      => [$colleague->id],
            'instructions' => 'Start with the two on the main road.',
        ])->assertRedirect();

        $this->assertSame('2026-02-20', $child->fresh()->due_on->toDateString());
    }

    public function test_an_inspector_standing_in_for_nobody_may_not_touch_another_officer_s_share(): void
    {
        $director  = $this->officer('Director of Inspection');
        $outsider  = $this->officer('Inspector');
        $colleague = $this->officer('Inspector');

        $parent = $this->heldByTheDirector($director);

        $this->passOn($outsider, $parent, $colleague)->assertForbidden();

        $this->assertSame(0, Assignment::where('parent_id', $parent->id)->count());
    }

    public function test_the_directors_share_is_out_of_reach_once_the_handover_ends(): void
    {
        $director = $this->officer('Director of Inspection');
        $standIn  = $this->officer('Inspector');

        $this->handover($director, $standIn, Kigali::today()->subDays(9), Kigali::today()->subDay());

        $parent    = $this->heldByTheDirector($director);
        $colleague = $this->officer('Inspector');

        $this->passOn($standIn->fresh(), $parent, $colleague)->assertForbidden();

        $this->assertSame(0, Assignment::where('parent_id', $parent->id)->count());

        $rows = $this->actingAs($standIn->fresh())->get(route('assignment.index'))
            ->assertOk()
            ->viewData('rows');

        $this->assertFalse($rows->contains(fn ($r) => $r['assignment']->id === $parent->id),
            'A lapsed handover puts that desk back out of sight.');
    }

    /**
     * A Director passing on their own share records no actor, which is
     * every pass-on that has ever happened up to now.
     */
    public function test_a_holder_passing_on_their_own_share_records_no_stand_in(): void
    {
        $director  = $this->officer('Director of Inspection');
        $colleague = $this->officer('Inspector');

        $parent = $this->heldByTheDirector($director);

        $this->passOn($director, $parent, $colleague)->assertRedirect();

        $child = Assignment::where('parent_id', $parent->id)->first();

        $this->assertSame($director->id, $child->assigned_by);
        $this->assertNull($child->acted_by,
            'Nobody stood in, so there is nothing to record.');
    }
}
