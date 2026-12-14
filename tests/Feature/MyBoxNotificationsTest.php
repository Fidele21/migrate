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
 * My Box's own badge carries one colour per reason a visit is owed -
 * work assigned and not yet done, a report awaiting this person's
 * signature, a letter sent back for revision - rather than one number
 * that only says "something". See AppServiceProvider::boot().
 */
class MyBoxNotificationsTest extends TestCase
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

    public function test_an_inspector_does_not_see_the_assign_link_but_a_director_does(): void
    {
        $inspector = $this->inspector();
        $director  = $this->director();

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee(route('assignment.index'), false);

        $this->actingAs($director)->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('assignment.index'), false);
    }

    public function test_the_badge_shows_an_open_assignment(): void
    {
        $director  = $this->director();
        $inspector = $this->inspector();

        $assignment = Assignment::create([
            'type_code' => 'building', 'quantity' => 1, 'sharing' => Assignment::TEAM,
            'starts_on' => now()->toDateString(), 'due_on' => now()->addDays(3)->toDateString(),
            'assigned_by' => $director->id, 'district_id' => $inspector->district_id,
            'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach($inspector->id);

        $html = $this->actingAs($inspector)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('tb-count tb-count-assign', $html);
    }

    public function test_the_badge_shows_a_report_awaiting_signature(): void
    {
        $inspector = $this->inspector();

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district' => 'Kicukiro',
        ]);
        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);
        $inspection->team()->create(['user_id' => $inspector->id, 'name' => $inspector->name, 'is_lead' => true]);

        $inspection->documents()->create([
            'type' => 'report', 'status' => 'draft', 'signature_stage' => 'pending_signatures',
            'district_id' => $inspector->district_id, 'title' => 'Report', 'created_by' => $inspector->id,
        ]);

        $html = $this->actingAs($inspector)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('tb-count tb-count-sign', $html);
    }

    public function test_the_badge_shows_a_letter_returned_for_revision(): void
    {
        $inspector = $this->inspector();

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district' => 'Kicukiro',
        ]);
        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);

        Document::create([
            'type' => 'letter', 'inspection_id' => $inspection->id,
            'title' => 'Enforcement letter', 'created_by' => $inspector->id,
            'status' => Document::RETURNED,
        ]);

        $html = $this->actingAs($inspector)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('tb-count tb-count-revise', $html);
    }

    public function test_the_badge_is_absent_when_nothing_is_owed(): void
    {
        $inspector = $this->inspector();

        $html = $this->actingAs($inspector)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringNotContainsString('tb-count tb-count-assign', $html);
        $this->assertStringNotContainsString('tb-count tb-count-sign', $html);
        $this->assertStringNotContainsString('tb-count tb-count-revise', $html);
    }

    /* ==============================================================
       The tiles across the top of My Box
       ============================================================== */

    /**
     * A tile that opens nothing is worse than no tile.
     *
     * The rule My Box's own tile row states, and which five of its
     * tiles did not follow: they printed for everybody. A secretary
     * neither inspects nor drafts, so all five stood at nought above a
     * page carrying no such section, each linking to an anchor that was
     * not on it.
     */
    public function test_my_box_prints_a_secretary_no_tile_that_opens_nothing(): void
    {
        $secretary = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $secretary->assignRole('Secretary');

        $html = $this->actingAs($secretary->fresh())->get(route('mybox'))->assertOk()->getContent();

        foreach (['Inspections in progress', 'Completed by me', 'Sent onward',
                  'Returned to me', 'Letters &amp; reports in draft'] as $tile) {
            $this->assertStringNotContainsString($tile, $html,
                "My Box should not offer a Secretary the \"{$tile}\" tile.");
        }

        /* What does concern them stays: the registry queue is reached
           on letter.reference, which is a secretary's own. */
        $this->assertStringContainsString('Awaiting my action', $html);
    }

    /** A district secretary is narrowed the same way the city's is. */
    public function test_my_box_prints_a_district_secretary_no_tile_that_opens_nothing(): void
    {
        $secretary = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $secretary->assignRole('District Secretary');

        $html = $this->actingAs($secretary->fresh())->get(route('mybox'))->assertOk()->getContent();

        foreach (['Inspections in progress', 'Completed by me', 'Sent onward',
                  'Returned to me', 'Letters &amp; reports in draft'] as $tile) {
            $this->assertStringNotContainsString($tile, $html,
                "My Box should not offer a District Secretary the \"{$tile}\" tile.");
        }

        $this->assertStringContainsString('Awaiting my action', $html);
    }

    /**
     * And an officer who does that work keeps every one of them, empty
     * or not - the tile is printed for whoever holds the section, not
     * for whoever happens to have something in it today.
     */
    public function test_an_inspector_keeps_the_tiles_for_work_that_is_theirs(): void
    {
        $html = $this->actingAs($this->inspector())->get(route('mybox'))->assertOk()->getContent();

        foreach (['Inspections in progress', 'Completed by me', 'Sent onward',
                  'Returned to me', 'Letters &amp; reports in draft'] as $tile) {
            $this->assertStringContainsString($tile, $html,
                "My Box should still offer an Inspector the \"{$tile}\" tile.");
        }
    }
}
