<?php

namespace Tests\Feature;

use App\Models\ChecklistTemplate;
use App\Models\District;
use App\Models\Entity;
use App\Models\EntityZoning;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A premises may span more than one zoning.
 *
 * A plot is zoned by the Master Plan and a single premises can sit
 * across a boundary - a commercial frontage on a residential street, a
 * yard reaching into a wetland buffer. One dropdown made the officer
 * pick whichever seemed to matter most.
 *
 * Which mattered was exactly the problem. A petrol station in a wetland
 * zoning is a siting violation, and a siting violation means permanent
 * closure whatever the station scores elsewhere - see
 * Inspection::PETROL_WETLAND_ZONING_CODES. Three places tested the one
 * recorded code against that list, so a station whose wetland zoning
 * was the officer's second choice read as correctly sited. An
 * enforcement finding the platform could not see.
 *
 * entities.zoning stays as the primary code, as entities.upi stays
 * beside entity_upis, so every existing reader keeps working.
 */
class MultipleZoningTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function officer(): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');
        $this->dispatchEveryActivityTo($user);

        return $user->fresh();
    }

    private function checklist(string $typeCode): ChecklistTemplate
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code' => $typeCode, 'stage' => null, 'name' => 'Checklist',
            'version' => 1, 'published_at' => now(),
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id' => $templateId, 'section_number' => 1,
            'title' => 'Statutory Compliance', 'sort_order' => 1,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        DB::table('checklist_items')->insert([
            'section_id' => $sectionId, 'item_code' => '1.1',
            'label' => 'Requirement 1', 'max_score' => 10, 'sort_order' => 1,
            'allows_na' => true, 'is_prohibition' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return ChecklistTemplate::with('sections.items')->findOrFail($templateId);
    }

    private function payload(User $officer, ChecklistTemplate $t, array $extra = []): array
    {
        return array_merge([
            'action'          => 'complete',
            'visit_type'      => 'new',
            'name'            => 'NYABUGOGO PLAZA',
            'inspection_date' => '2026-09-20',
            'owner'           => 'MURERWA ANNET',
            'telephone'       => '0788123456',
            'zonings'         => ['C1'],
            'use_type'        => 'Mixed use',
            'district'        => 'Gasabo',
            'sector'          => 'Remera',
            'cell'            => 'Rukiri I',
            'upis'            => ['1/02/13/02/762'],
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'building_category' => 'Category 3',
            'team'            => [['user_id' => $officer->id]],
            'decision'        => [Inspection::DECISION_COMPLIANT],
            'answers'         => [$t->sections->first()->items->first()->id => ['status' => 'yes']],
        ], $extra);
    }

    /* ==============================================================
       Recording a set
       ============================================================== */

    public function test_a_premises_records_every_zoning_it_spans(): void
    {
        $t = $this->checklist('building');
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                   $this->payload($officer, $t, ['zonings' => ['C1', 'R2', 'W3']]))
            ->assertSessionHasNoErrors();

        $entity = Inspection::sole()->entity;

        $this->assertSame(['C1', 'R2', 'W3'], $entity->zoningList());
    }

    /** The first chosen is the primary, and the column every old reader uses. */
    public function test_the_first_zoning_chosen_is_the_primary(): void
    {
        $t = $this->checklist('building');
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                   $this->payload($officer, $t, ['zonings' => ['R2', 'C1']]))
            ->assertSessionHasNoErrors();

        $entity = Inspection::sole()->entity;

        $this->assertSame('R2', $entity->zoning);
        $this->assertTrue($entity->zonings()->where('code', 'R2')->sole()->is_primary);
        $this->assertFalse($entity->zonings()->where('code', 'C1')->sole()->is_primary);
    }

    public function test_one_zoning_is_still_the_ordinary_case(): void
    {
        $t = $this->checklist('building');
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'), $this->payload($officer, $t))
            ->assertSessionHasNoErrors();

        $entity = Inspection::sole()->entity;

        $this->assertSame(['C1'], $entity->zoningList());
        $this->assertSame('C1', $entity->zoning);
    }

    public function test_at_least_one_zoning_is_required(): void
    {
        $t = $this->checklist('building');
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                   $this->payload($officer, $t, ['zonings' => []]))
            ->assertSessionHasErrors('zonings');
    }

    /** Codes are checked against the Master Plan, not taken on trust. */
    public function test_a_code_outside_the_master_plan_is_refused(): void
    {
        $t = $this->checklist('building');
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                   $this->payload($officer, $t, ['zonings' => ['NOT_A_ZONE']]))
            ->assertSessionHasErrors('zonings.0');
    }

    /** Editing the set drops what was removed and keeps what remains. */
    public function test_editing_replaces_the_set(): void
    {
        $t = $this->checklist('building');
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                   $this->payload($officer, $t, ['action' => 'draft', 'zonings' => ['C1', 'R2', 'W3']]))
            ->assertSessionHasNoErrors();

        $inspection = Inspection::sole();

        $this->actingAs($officer)
            ->put(route('inspection.update', $inspection),
                  $this->payload($officer, $t, ['action' => 'draft', 'zonings' => ['C1', 'I1']]))
            ->assertSessionHasNoErrors();

        $this->assertSame(['C1', 'I1'], $inspection->entity->fresh()->zoningList());
    }

    /* ==============================================================
       The enforcement finding this existed to fix
       ============================================================== */

    /**
     * A wetland zoning recorded second weighs as much as one recorded
     * first.
     *
     * This is the miss: the station is sited in a wetland, so it closes
     * permanently however it scored - but the wetland code was the
     * officer's second choice, and every reader tested only the first.
     */
    public function test_a_wetland_zoning_is_caught_wherever_it_sits_in_the_set(): void
    {
        $entity = Entity::create([
            'type_code' => 'petrol', 'name' => 'NYABUGOGO STATION',
            'district' => 'Gasabo', 'zoning' => 'C1',
        ]);

        EntityZoning::create(['entity_id' => $entity->id, 'code' => 'C1', 'is_primary' => true]);
        EntityZoning::create(['entity_id' => $entity->id, 'code' => 'W3', 'is_primary' => false]);

        $this->assertTrue($entity->hasWetlandZoning(),
            'A wetland code anywhere in the set is a wetland siting.');

        $officer = $this->officer();

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'petrol',
            'inspection_date' => now()->toDateString(),
            'inspector_id' => $officer->id, 'inspector_name' => $officer->name,
            'status' => 'completed', 'compliance' => 99,
        ]);

        $this->assertTrue($inspection->hasSitingViolation(),
            'A station in a wetland is sited wrongly whatever it scored.');
    }

    public function test_a_premises_in_no_wetland_zoning_is_not_flagged(): void
    {
        $entity = Entity::create([
            'type_code' => 'petrol', 'name' => 'REMERA STATION',
            'district' => 'Gasabo', 'zoning' => 'C1',
        ]);

        EntityZoning::create(['entity_id' => $entity->id, 'code' => 'C1', 'is_primary' => true]);
        EntityZoning::create(['entity_id' => $entity->id, 'code' => 'R2', 'is_primary' => false]);

        $this->assertFalse($entity->hasWetlandZoning());
    }

    /**
     * A premises whose zoning lives only in the primary column is still
     * answered.
     *
     * entities.zoning is what a direct write sets, and the legacy import
     * and the fine import both do exactly that. Reading only the table
     * would make such a premises invisible to the wetland check.
     */
    public function test_a_premises_with_only_the_primary_column_still_answers(): void
    {
        $entity = Entity::create([
            'type_code' => 'petrol', 'name' => 'OLD RECORD',
            'district' => 'Gasabo', 'zoning' => 'W4',
        ]);

        $this->assertSame(['W4'], $entity->zoningList());
        $this->assertTrue($entity->hasWetlandZoning());
    }

    /** Every creation path records at least the primary code. */
    public function test_creating_a_premises_records_its_primary_zoning(): void
    {
        $entity = Entity::findOrCreateFrom([
            'type_code' => 'building', 'name' => 'KIGALI HEIGHTS',
            'upi' => '1/02/13/02/762', 'zoning' => 'C1', 'district' => 'Gasabo',
        ]);

        $this->assertDatabaseHas('entity_zonings', [
            'entity_id' => $entity->id, 'code' => 'C1', 'is_primary' => true,
        ]);
    }

    /* ==============================================================
       On the form
       ============================================================== */

    public function test_the_form_offers_every_code_as_a_checkbox(): void
    {
        $this->checklist('building');

        $body = $this->actingAs($this->officer())
            ->get(route('inspection.create', 'building'))
            ->assertOk()->getContent();

        /* One checkbox per code in the Master Plan, and no single-value
           zoning field left behind. */
        $this->assertSame(
            count(EntityZoning::codes()),
            preg_match_all('/name="zonings\[\]"/', $body)
        );
        $this->assertSame(0, preg_match_all('/name="zoning"/', $body));
    }

    public function test_the_form_marks_a_wetland_code(): void
    {
        $this->checklist('building');

        $this->actingAs($this->officer())
            ->get(route('inspection.create', 'building'))
            ->assertOk()
            ->assertSee('is-wetland', false);
    }

    public function test_reopening_an_inspection_shows_every_zoning_chosen(): void
    {
        $t = $this->checklist('building');
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                   $this->payload($officer, $t, ['action' => 'draft', 'zonings' => ['C1', 'W3']]))
            ->assertSessionHasNoErrors();

        $body = $this->actingAs($officer)
            ->get(route('inspection.edit', Inspection::sole()))
            ->assertOk()->getContent();

        /* \s+ because the template puts @checked on its own line, so the
           rendered attribute is separated by a newline and indentation
           rather than a single space. */
        $this->assertSame(2, preg_match_all('/value="(?:C1|W3)"\s+checked/', $body),
            'both codes come back ticked');

        /* And nothing else is ticked. */
        $this->assertSame(2, preg_match_all('/name="zonings\[\]"[^>]*\s+checked/', $body));
    }
}
