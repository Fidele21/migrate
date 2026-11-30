<?php

namespace Tests\Feature;

use App\Models\ChecklistTemplate;
use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Two buildings on one parcel, recorded through the inspection form.
 *
 * The unit inspects each building on a parcel separately and serves
 * each its own letter, and that has to hold all the way through the
 * form - not just in Entity::findOrCreateFrom. Two things stood in the
 * way, and these tests pin both:
 *
 *   The second building was taken for the first and overwrote its
 *   name, owner and use, so there was only ever one record to inspect.
 *
 *   And the duplicate-visit check keyed on the premises, so even once
 *   the records were distinct, the second building inspected on a given
 *   day was refused as a repeat visit to the first.
 */
class SharedParcelFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private const PARCEL = '1/02/13/02/762';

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
            'type_code'    => $typeCode,
            'stage'        => null,
            'name'         => ucfirst($typeCode) . ' checklist',
            'version'      => 1,
            'published_at' => now(),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id'    => $templateId,
            'section_number' => 1,
            'title'          => 'Statutory Compliance',
            'sort_order'     => 1,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        DB::table('checklist_items')->insert([
            'section_id'     => $sectionId,
            'item_code'      => '1.1',
            'label'          => 'Requirement 1',
            'max_score'      => 10,
            'sort_order'     => 1,
            'allows_na'      => true,
            'is_prohibition' => false,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return ChecklistTemplate::with('sections.items')->findOrFail($templateId);
    }

    /** The form payload for one building on the shared parcel. */
    private function payload(
        User $officer,
        ChecklistTemplate $template,
        string $name,
        array $overrides = []
    ): array {
        $itemId = $template->sections->first()->items->first()->id;

        return array_merge([
            'action'          => 'draft',
            'visit_type'      => 'new',
            'name'            => $name,
            'inspection_date' => '2026-09-20',
            'owner'           => 'OWNER OF ' . $name,
            'telephone'       => '0788123456',
            'zonings'          => ['R1'],
            'use_type'        => 'Residential',
            'district'        => 'Gasabo',
            'sector'          => 'Remera',
            'cell'            => 'Rukiri I',
            'upis'            => [self::PARCEL],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'            => [['user_id' => $officer->id]],
            'answers'         => [$itemId => ['status' => 'yes']],
        ], $overrides);
    }

    public function test_two_buildings_on_one_parcel_are_inspected_the_same_day(): void
    {
        $template = $this->checklist('building');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                $this->payload($officer, $template, 'S.B.K HOUSE', ['unit_label' => 'Block A']))
            ->assertSessionHasNoErrors();

        /* The second building on the same parcel, on the same day. This
           was refused as a repeat visit to the first, because the two
           were one record. */
        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                $this->payload($officer, $template, 'BH BLESSED HOUSE', ['unit_label' => 'Block B']))
            ->assertSessionHasNoErrors();

        $buildings = Entity::onParcel(self::PARCEL);

        $this->assertSame(2, $buildings->count(),
            'Each building on the parcel gets its own record.');

        /* And each carries its own inspection, so each is scored,
           reported on and served its own letter. */
        $this->assertSame(2, Inspection::count());
        $this->assertEqualsCanonicalizing([1, 1],
            $buildings->map(fn (Entity $e) => $e->inspections()->count())->all());

        /* The first building's particulars survived the second. */
        $first = $buildings->firstWhere('name', 'S.B.K HOUSE');
        $this->assertNotNull($first);
        $this->assertSame('OWNER OF S.B.K HOUSE', $first->owner);
        $this->assertSame('Block A', $first->unit_label);
    }

    public function test_revisiting_the_same_building_is_still_caught_as_a_repeat(): void
    {
        $template = $this->checklist('building');
        $officer  = $this->officer();

        $payload = $this->payload($officer, $template, 'S.B.K HOUSE', ['unit_label' => 'Block A']);

        $this->actingAs($officer)->post(route('inspection.store', 'building'), $payload)
            ->assertSessionHasNoErrors();

        /* The same building, the same day. The duplicate check must
           still hold - distinguishing buildings on a parcel was never
           meant to let the same one be recorded twice. */
        $this->actingAs($officer)->post(route('inspection.store', 'building'), $payload)
            ->assertSessionHas('warning');

        $this->assertSame(1, Inspection::count());
        $this->assertSame(1, Entity::onParcel(self::PARCEL)->count());
    }

    public function test_picking_a_building_attaches_the_inspection_to_it(): void
    {
        $template = $this->checklist('building');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                $this->payload($officer, $template, 'S.B.K HOUSE'))
            ->assertSessionHasNoErrors();

        $existing = Entity::onParcel(self::PARCEL)->sole();

        /* The officer picked this building from the parcel panel on a
           later visit, having corrected its name on the form. The id
           settles which building is meant. */
        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                $this->payload($officer, $template, 'S.B.K HOUSE LTD', [
                    'entity_id'       => $existing->id,
                    'inspection_date' => '2026-09-27',
                ]))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Entity::onParcel(self::PARCEL)->count());
        $this->assertSame('S.B.K HOUSE LTD', $existing->refresh()->name);
        $this->assertSame(2, $existing->inspections()->count());
    }

    public function test_the_form_asks_which_building_on_the_parcel(): void
    {
        $this->checklist('building');

        $this->actingAs($this->officer())
            ->get(route('inspection.create', 'building'))
            ->assertOk()
            ->assertSee('Building or unit')
            ->assertSee('name="unit_label"', false)
            ->assertSee('name="entity_id"', false)
            /* Looked up as the parcel is typed, and on a button too: a
               search the officer asked for says something back either
               way, where one that happens on its own can only stay
               quiet. */
            ->assertSee('id="upi-search"', false)
            ->assertSee('Search this parcel');
    }

    /**
     * The panel belongs to recording a visit, never to editing one.
     *
     * An edit belongs to a building already decided, and the form writes
     * what it carries onto that building. Offering the neighbours here
     * would let a mis-click fill the form with a neighbour's particulars
     * and save them over this building - the very defect being fixed,
     * arriving by another door.
     */
    public function test_editing_an_inspection_offers_no_parcel_panel(): void
    {
        $template = $this->checklist('building');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'),
                $this->payload($officer, $template, 'S.B.K HOUSE'))
            ->assertSessionHasNoErrors();

        $inspection = Inspection::sole();

        $this->actingAs($officer)
            ->get(route('inspection.edit', $inspection))
            ->assertOk()
            ->assertDontSee('id="parcel-panel"', false)
            ->assertDontSee('name="entity_id"', false)
            ->assertDontSee('id="upi-search"', false)
            /* The unit label is still editable: correcting or adding it
               touches only the building this inspection belongs to. */
            ->assertSee('name="unit_label"', false);
    }
}
