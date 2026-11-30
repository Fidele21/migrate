<?php

namespace Tests\Feature;

use App\Models\ChecklistTemplate;
use App\Models\District;
use App\Models\Inspection;
use App\Models\User;
use App\Support\BuildingCategory;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Every inspection states the building category, and all but a hygiene
 * one has to.
 *
 * Thirty-nine of the fifty-two sanctions in the fault schedule are
 * priced by building category, so an inspection that does not state it
 * can record a fault carrying no amount at all. Only construction and
 * a desk review asked for it on the form; the faults panel asked on
 * behalf of the others, but only where a fault schedule had been
 * seeded - so most types offered the officer no way to give it.
 *
 * Every type asks now, and every type but a hygiene chapter must
 * answer to complete: a chapter judges how a premises is kept rather
 * than what was built. App\Support\BuildingCategory holds the rule and
 * the form, the validation and the faults panel all read it there.
 */
class BuildingCategoryRequiredTest extends TestCase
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

    private function checklist(string $typeCode, ?string $stage = null): ChecklistTemplate
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code'    => $typeCode,
            'stage'        => $stage,
            'name'         => $typeCode . ' checklist',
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

    private function payload(User $officer, ChecklistTemplate $template, array $extra = []): array
    {
        $itemId = $template->sections->first()->items->first()->id;

        return array_merge([
            'action'          => 'complete',
            'visit_type'      => 'new',
            'name'            => 'ENGEN GAHANGA',
            'inspection_date' => '2026-09-20',
            'owner'           => 'MURERWA ANNET',
            'telephone'       => '0788123456',
            'zonings'          => ['R1'],
            'use_type'        => 'Commercial',
            'district'        => 'Gasabo',
            'sector'          => 'Remera',
            'cell'            => 'Rukiri I',
            'upis'            => ['1/02/13/02/762'],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'            => [['user_id' => $officer->id]],
            'decision'        => [Inspection::DECISION_COMPLIANT],
            'answers'         => [$itemId => ['status' => 'yes']],
        ], $extra);
    }

    /* ==============================================================
       The rule itself
       ============================================================== */

    public function test_every_type_but_a_hygiene_one_owes_a_category(): void
    {
        foreach (['building', 'petrol', 'construction', 'desk_review',
                  'housing_profile', 'road_inspection', 'street_light'] as $code) {
            $this->assertTrue(BuildingCategory::requiredFor($code), $code);
        }

        foreach (['hyg_waste', 'hyg_public_places', 'hyg_food_plant',
                  'hyg_industrial', 'hyg_buildings', 'hyg_protected_areas',
                  'waste_water', 'solid_waste', 'public_spaces', 'wetland',
                  'quarries_mining', 'illegal_dumping'] as $code) {
            $this->assertFalse(BuildingCategory::requiredFor($code), $code);
        }
    }

    /* ==============================================================
       Recording it
       ============================================================== */

    public function test_an_inspection_cannot_complete_without_a_category(): void
    {
        $template = $this->checklist('petrol');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'),
                   $this->payload($officer, $template))
            ->assertSessionHasErrors('building_category');

        $this->assertSame(0, Inspection::count());
    }

    public function test_an_inspection_completes_once_the_category_is_given(): void
    {
        $template = $this->checklist('petrol');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'),
                   $this->payload($officer, $template, ['building_category' => 'Category 4']))
            ->assertSessionHasNoErrors();

        $this->assertSame('Category 4',
            Inspection::where('type_code', 'petrol')->sole()->building_category);
    }

    /**
     * A draft saves without it, as it does without every other
     * judgement on the form. An officer part way through has not
     * established the category yet, and a draft that cannot be saved is
     * a draft that gets abandoned.
     */
    public function test_a_draft_saves_without_a_category(): void
    {
        $template = $this->checklist('petrol');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'),
                   $this->payload($officer, $template, ['action' => 'draft']))
            ->assertSessionHasNoErrors();

        $this->assertSame('draft',
            Inspection::where('type_code', 'petrol')->sole()->status);
    }

    public function test_a_hygiene_inspection_completes_without_a_category(): void
    {
        $template = $this->checklist('hyg_public_places', 'restaurants');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'hyg_public_places'),
                   $this->payload($officer, $template, ['stage' => 'restaurants']))
            ->assertSessionHasNoErrors();

        $this->assertSame('completed',
            Inspection::where('type_code', 'hyg_public_places')->sole()->status);
    }

    /* ==============================================================
       On the form
       ============================================================== */

    /**
     * Exactly one select carrying the id, on every type. The faults
     * panel's script reads the first it finds, so a second would be
     * read instead of the real one.
     */
    public function test_every_form_offers_the_category_exactly_once(): void
    {
        foreach (['petrol', 'building', 'construction', 'hyg_public_places'] as $code) {
            $this->checklist($code, $code === 'construction' ? 'substructure' : null);

            if ($code === 'hyg_public_places') {
                $this->checklist($code, 'restaurants');
            }

            $body = $this->actingAs($this->officer())
                ->get(route('inspection.create', $code))
                ->assertOk()->getContent();

            $this->assertSame(1, preg_match_all('/id="building_category"/', $body),
                $code . ' must offer the category exactly once.');
        }
    }

    /* ==============================================================
       Where the premises stands

       A parcel number locates a plot on paper; the coordinates locate
       the building the officer stood in front of. Several buildings on
       one parcel share a UPI and do not share a position, so on a
       shared parcel this is the one fact that says which building was
       seen - and once the visit is over there is no recovering it.
       ============================================================== */

    public function test_an_inspection_cannot_complete_without_coordinates(): void
    {
        $template = $this->checklist('petrol');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'), $this->payload($officer, $template, [
                'building_category' => 'Category 4',
                'latitude'          => '',
                'longitude'         => '',
            ]))
            ->assertSessionHasErrors(['latitude', 'longitude']);

        $this->assertSame(0, Inspection::count());
    }

    /**
     * A draft still saves without them.
     *
     * A device that cannot get a fix indoors must not cost an officer
     * the form they have been filling in.
     */
    public function test_a_draft_saves_without_coordinates(): void
    {
        $template = $this->checklist('petrol');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'), $this->payload($officer, $template, [
                'action'    => 'draft',
                'latitude'  => '',
                'longitude' => '',
            ]))
            ->assertSessionHasNoErrors();

        $this->assertSame('draft',
            Inspection::where('type_code', 'petrol')->sole()->status);
    }

    /** A figure outside Kigali is a mistyping, not a location. */
    public function test_coordinates_outside_kigali_are_refused(): void
    {
        $template = $this->checklist('petrol');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'), $this->payload($officer, $template, [
                'building_category' => 'Category 4',
                'latitude'          => '-4.3200',
                'longitude'         => '15.3100',
            ]))
            ->assertSessionHasErrors(['latitude', 'longitude']);
    }

    public function test_the_coordinates_are_recorded_against_the_premises(): void
    {
        $template = $this->checklist('petrol');
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'),
                   $this->payload($officer, $template, ['building_category' => 'Category 4']))
            ->assertSessionHasNoErrors();

        $entity = Inspection::where('type_code', 'petrol')->sole()->entity;

        $this->assertEquals(-1.9441, (float) $entity->latitude);
        $this->assertEquals(30.0619, (float) $entity->longitude);
    }

    public function test_the_form_asks_for_the_coordinates_as_required(): void
    {
        $this->checklist('petrol');

        $this->actingAs($this->officer())
            ->get(route('inspection.create', 'petrol'))
            ->assertOk()
            ->assertSee('Coordinates')
            ->assertSee('needed to complete')
            ->assertSee('id="latitude"', false)
            ->assertSee('id="longitude"', false);
    }

    public function test_the_form_stars_the_category_where_it_is_required(): void
    {
        $this->checklist('petrol');

        $this->actingAs($this->officer())
            ->get(route('inspection.create', 'petrol'))
            ->assertOk()
            ->assertSee('Select a category')
            ->assertSee('Building category');
    }
}
