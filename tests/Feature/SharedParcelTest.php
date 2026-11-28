<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\EntityUpi;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Several buildings may stand on one parcel.
 *
 * A UPI identifies a parcel of land, not a building. One parcel often
 * carries several buildings in separate occupancy - three houses behind
 * one gate, each with its own owner - and each is inspected on its own
 * and served its own letter. Parcel 1/01/09/03/000 in the live register
 * carries three such buildings.
 *
 * The defect these tests pin: Entity::findOrCreateFrom matched a
 * premises on its UPI alone, then called fill() on what it found. So
 * the second building recorded on a parcel was taken for the first and
 * wrote its own name, owner, telephone and use over it - silently, with
 * no second row to recover the first from, and retroactively changing
 * what the first building's already-issued report and letter displayed.
 */
class SharedParcelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private const PARCEL = '1/01/09/03/000';

    /**
     * A building on a parcel, as the inspection form would record it.
     *
     * The parcel is not written into entity_upis here: findOrCreateFrom
     * records it, which is what the legacy and fine imports rely on -
     * neither of them ever wrote to that table.
     */
    private function record(array $overrides = []): Entity
    {
        return Entity::findOrCreateFrom(array_merge([
            'type_code' => 'waste_water',
            'name'      => 'S.B.K House',
            'upi'       => self::PARCEL,
            'owner'     => 'BISAMAZA Private',
            'telephone' => '0788000001',
            'use_type'  => 'Commercial Building',
            'district'  => 'Gasabo',
        ], $overrides));
    }

    public function test_a_premises_records_the_parcel_it_stands_on(): void
    {
        $entity = $this->record();

        $this->assertDatabaseHas('entity_upis', [
            'entity_id'  => $entity->id,
            'upi'        => self::PARCEL,
            'is_primary' => true,
        ]);
    }

    public function test_recording_a_parcel_twice_adds_no_second_row(): void
    {
        $entity = $this->record();
        $this->record(['telephone' => '0788111111']);

        $this->assertSame(1, EntityUpi::where('entity_id', $entity->id)
            ->where('upi', self::PARCEL)->count());
    }

    public function test_a_second_building_on_a_known_parcel_gets_its_own_record(): void
    {
        $first = $this->record();

        $second = $this->record([
            'name'      => 'BH Blessed House',
            'owner'     => 'NYIRAMANA Anne',
            'telephone' => '0788000002',
            'use_type'  => 'Mixed Use',
        ]);

        $this->assertNotSame($first->id, $second->id,
            'A different building on the same parcel must not be taken for the first.');

        /* The defect itself: the first building's particulars survive
           the second being recorded. */
        $first->refresh();
        $this->assertSame('S.B.K House', $first->name);
        $this->assertSame('BISAMAZA Private', $first->owner);
        $this->assertSame('0788000001', $first->telephone);
        $this->assertSame('Commercial Building', $first->use_type);

        $this->assertSame(2, Entity::onParcel(self::PARCEL)->count());
    }

    public function test_a_third_building_on_the_same_parcel_is_its_own_record_too(): void
    {
        $this->record();
        $this->record(['name' => 'BH Blessed House', 'owner' => 'NYIRAMANA Anne']);
        $this->record(['name' => 'CHIC Ltd',         'owner' => 'Joseph MUSERUKA']);

        $buildings = Entity::onParcel(self::PARCEL);

        $this->assertSame(3, $buildings->count());
        $this->assertEqualsCanonicalizing(
            ['BH Blessed House', 'CHIC Ltd', 'S.B.K House'],
            $buildings->pluck('name')->all(),
        );
        $this->assertEqualsCanonicalizing(
            ['NYIRAMANA Anne', 'Joseph MUSERUKA', 'BISAMAZA Private'],
            $buildings->pluck('owner')->all(),
        );
    }

    public function test_the_same_building_revisited_keeps_one_record(): void
    {
        $first = $this->record();

        /* The same building, named the same way, with a correction to
           the telephone. This must attach to the existing record -
           otherwise the inspection history is severed, which is the
           defect the UPI matching was there to prevent. */
        $again = $this->record(['telephone' => '0788999999']);

        $this->assertSame($first->id, $again->id);
        $this->assertSame(1, Entity::onParcel(self::PARCEL)->count());
        $this->assertSame('0788999999', $first->refresh()->telephone);
    }

    public function test_a_name_differing_only_in_case_or_spacing_is_the_same_building(): void
    {
        $first = $this->record();
        $again = $this->record(['name' => '  s.b.k  house ']);

        $this->assertSame($first->id, $again->id,
            'Case and spacing carry no meaning in a premises name.');
    }

    public function test_punctuation_at_the_end_of_a_name_is_the_same_building(): void
    {
        $first = $this->record(['name' => 'CHIC Ltd']);

        $this->assertSame($first->id, $this->record(['name' => 'CHIC Ltd.'])->id,
            'A full stop at the end of a name is not a second building.');
        $this->assertSame(1, Entity::onParcel(self::PARCEL)->count());
    }

    public function test_two_buildings_sharing_a_name_are_told_apart_by_their_unit_label(): void
    {
        $blockA = $this->record(['name' => 'Kigali Heights', 'unit_label' => 'Block A']);
        $blockB = $this->record(['name' => 'Kigali Heights', 'unit_label' => 'Block B']);

        $this->assertNotSame($blockA->id, $blockB->id);

        /* And each is found again by its own label rather than by the
           name they share. */
        $this->assertSame($blockA->id,
            $this->record(['name' => 'Kigali Heights', 'unit_label' => 'Block A'])->id);
        $this->assertSame($blockB->id,
            $this->record(['name' => 'Kigali Heights', 'unit_label' => 'Block B'])->id);

        $this->assertSame(2, Entity::onParcel(self::PARCEL)->count());
    }

    public function test_the_building_the_officer_picked_is_the_one_recorded_against(): void
    {
        $first  = $this->record();
        $second = $this->record(['name' => 'BH Blessed House', 'owner' => 'NYIRAMANA Anne']);

        /* The officer picked the second building on the form and
           corrected its name in the same breath. The id settles which
           building is meant - matching never gets a say, so the
           correction cannot land on a neighbour. */
        $chosen = Entity::findOrCreateFrom([
            'entity_id' => $second->id,
            'type_code' => 'waste_water',
            'name'      => 'BH Blessed House Ltd',
            'upi'       => self::PARCEL,
            'owner'     => 'NYIRAMANA Anne',
            'telephone' => '0788000002',
            'use_type'  => 'Mixed Use',
            'district'  => 'Gasabo',
        ]);

        $this->assertSame($second->id, $chosen->id);
        $this->assertSame('BH Blessed House Ltd', $chosen->name);
        $this->assertSame('S.B.K House', $first->refresh()->name);
    }

    public function test_a_blank_unit_label_never_erases_one_already_recorded(): void
    {
        $blockA = $this->record(['name' => 'Kigali Heights', 'unit_label' => 'Block A']);

        /* The same building picked on the form, saved with the unit
           field left empty. Erasing the label would put this building
           and its neighbour back to being one record. */
        $again = Entity::findOrCreateFrom([
            'entity_id'  => $blockA->id,
            'type_code'  => 'waste_water',
            'name'       => 'Kigali Heights',
            'unit_label' => '',
            'upi'        => self::PARCEL,
            'owner'      => 'BISAMAZA Private',
            'telephone'  => '0788000001',
            'district'   => 'Gasabo',
        ]);

        $this->assertSame($blockA->id, $again->id);
        $this->assertSame('Block A', $again->refresh()->unit_label);
    }

    public function test_a_premises_record_names_the_other_buildings_on_its_parcel(): void
    {
        $first = $this->record();
        $this->record(['name' => 'BH Blessed House', 'owner' => 'NYIRAMANA Anne']);
        $this->record(['name' => 'CHIC Ltd',         'owner' => 'Joseph MUSERUKA']);

        $neighbours = $first->neighboursOnParcel();

        $this->assertSame(2, $neighbours->count());
        $this->assertNotContains($first->id, $neighbours->pluck('id')->all());
    }

    public function test_a_building_alone_on_its_parcel_has_no_neighbours(): void
    {
        $this->assertTrue($this->record()->neighboursOnParcel()->isEmpty());
    }

    public function test_the_parcel_lookup_lists_the_buildings_on_a_parcel(): void
    {
        $this->record();
        $this->record(['name' => 'BH Blessed House', 'owner' => 'NYIRAMANA Anne']);

        $response = $this->actingAs($this->officer())
            ->getJson(route('parcel.lookup', ['upi' => self::PARCEL]));

        $response->assertOk()->assertJsonCount(2, 'buildings');
        $this->assertEqualsCanonicalizing(
            ['S.B.K House', 'BH Blessed House'],
            collect($response->json('buildings'))->pluck('name')->all(),
        );
    }

    public function test_the_lookup_offers_nothing_for_a_half_typed_parcel(): void
    {
        $this->record();

        /* Half a parcel number matches a good part of the city, and
           offering those as candidates would invite the officer to pick
           a premises on another plot. The answer says which case this
           is, so the form can tell "not finished typing" apart from
           "this parcel holds nothing". */
        $this->actingAs($this->officer())
            ->getJson(route('parcel.lookup', ['upi' => '1/01/09']))
            ->assertOk()
            ->assertJsonCount(0, 'buildings')
            ->assertJsonPath('whole_upi', false);
    }

    public function test_the_lookup_says_a_whole_parcel_holds_nothing(): void
    {
        $this->actingAs($this->officer())
            ->getJson(route('parcel.lookup', ['upi' => '1/04/11/02/9999']))
            ->assertOk()
            ->assertJsonCount(0, 'buildings')
            ->assertJsonPath('whole_upi', true);
    }

    public function test_the_lookup_carries_the_particulars_the_form_fills_in(): void
    {
        $this->record(['email' => 'sbk@example.rw']);

        $building = $this->actingAs($this->officer())
            ->getJson(route('parcel.lookup', ['upi' => self::PARCEL]))
            ->assertOk()
            ->json('buildings.0');

        foreach (['owner', 'telephone', 'email', 'use_type', 'district',
                  'sector', 'full_name', 'unit_label', 'source'] as $key) {
            $this->assertArrayHasKey($key, $building, $key . ' is missing');
        }

        $this->assertSame('BISAMAZA Private', $building['owner']);
        $this->assertSame('sbk@example.rw', $building['email']);
        $this->assertSame('register', $building['source']);
    }

    /**
     * The kind being recorded comes first, and the others still show.
     *
     * A hotel inspected for hygiene and for wastewater is one hotel, so
     * hiding the other record would have the officer make a second one.
     */
    public function test_the_lookup_puts_the_kind_being_recorded_first(): void
    {
        $this->record(['type_code' => 'building', 'name' => 'A Building Record']);
        $this->record(['type_code' => 'waste_water', 'name' => 'Z Wastewater Record']);

        $buildings = $this->actingAs($this->officer())
            ->getJson(route('parcel.lookup', ['upi' => self::PARCEL, 'type' => 'waste_water']))
            ->assertOk()
            ->json('buildings');

        $this->assertCount(2, $buildings);
        $this->assertSame('Z Wastewater Record', $buildings[0]['name'],
            'The kind being recorded is almost always the one meant.');
        $this->assertTrue($buildings[0]['same_type']);
        $this->assertFalse($buildings[1]['same_type']);
    }

    public function test_the_lookup_refuses_a_request_with_no_parcel(): void
    {
        $this->actingAs($this->officer())
            ->getJson(route('parcel.lookup'))
            ->assertStatus(422);
    }

    public function test_the_parcel_page_shows_every_building_standing_on_it(): void
    {
        $this->record();
        $this->record(['name' => 'BH Blessed House', 'owner' => 'NYIRAMANA Anne']);

        $this->actingAs($this->officer())
            ->get(route('parcel.show', self::PARCEL))
            ->assertOk()
            ->assertSee('S.B.K House')
            ->assertSee('BH Blessed House')
            ->assertSee('NYIRAMANA Anne');
    }

    /* ==============================================================
       The fine register, whose sheet names no premises

       It carries a parcel and an owner and nothing else, so the
       importer invents a premises name from the owner. That invention
       cannot be matched against the real names in the register, so the
       parcel decides - and where a parcel carries several buildings,
       the owner is the only thing that tells them apart.
       See Entity::matchOnParcelAlone().
       ============================================================== */

    /** A row as the fine importer presents it: a parcel and an owner. */
    private function fineRow(array $overrides = []): Entity
    {
        return Entity::findOrCreateFrom(array_merge([
            'name_is_placeholder' => true,
            'type_code'           => 'waste_water',
            'name'                => 'BISAMAZA Private',
            'upi'                 => self::PARCEL,
            'owner'               => 'BISAMAZA Private',
            'district'            => 'Gasabo',
        ], $overrides));
    }

    public function test_a_fine_attaches_to_the_one_building_on_the_parcel(): void
    {
        $existing = $this->record();

        $this->assertSame($existing->id, $this->fineRow()->id);
        $this->assertSame(1, Entity::onParcel(self::PARCEL)->count());
    }

    public function test_a_fine_never_writes_its_stand_in_name_over_the_real_one(): void
    {
        $existing = $this->record();

        $this->fineRow();

        $this->assertSame('S.B.K House', $existing->refresh()->name,
            'The register holds the premises name an inspector recorded.');
        $this->assertSame('Commercial Building', $existing->use_type);
    }

    public function test_a_fine_on_a_shared_parcel_finds_the_building_by_its_owner(): void
    {
        $sbk     = $this->record();
        $blessed = $this->record(['name' => 'BH Blessed House', 'owner' => 'NYIRAMANA Anne']);

        $this->assertSame($blessed->id,
            $this->fineRow(['name' => 'NYIRAMANA Anne', 'owner' => 'NYIRAMANA Anne'])->id);

        $this->assertSame($sbk->id, $this->fineRow()->id);
        $this->assertSame(2, Entity::onParcel(self::PARCEL)->count());
    }

    public function test_a_fine_naming_no_known_owner_on_a_shared_parcel_lands_on_neither(): void
    {
        $sbk     = $this->record();
        $blessed = $this->record(['name' => 'BH Blessed House', 'owner' => 'NYIRAMANA Anne']);

        /* Three buildings on the parcel and an owner matching none of
           them. Picking one would put the fine on the wrong building,
           so it gets a record of its own for the unit to reconcile. */
        $created = $this->fineRow(['name' => 'UNKNOWN TRADER', 'owner' => 'UNKNOWN TRADER']);

        $this->assertNotSame($sbk->id, $created->id);
        $this->assertNotSame($blessed->id, $created->id);
        $this->assertSame('S.B.K House', $sbk->refresh()->name);
        $this->assertSame('BH Blessed House', $blessed->refresh()->name);
    }

    public function test_a_fine_fills_only_what_the_register_is_missing(): void
    {
        $existing = $this->record(['telephone' => '']);

        $this->fineRow(['telephone' => '0788777777', 'use_type' => 'Shop']);

        $existing->refresh();
        $this->assertSame('0788777777', $existing->telephone,
            'A blank the sheet can fill is filled.');
        $this->assertSame('Commercial Building', $existing->use_type,
            'What an inspector recorded is not overwritten by the sheet.');
    }

    private function officer(): User
    {
        return User::factory()->create(['must_change_password' => false]);
    }
}
