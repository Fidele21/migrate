<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Secretary's own register of entities - every premises with a
 * signed, scanned letter actually on file, searchable by owner, UPI,
 * name or location. A premises inspected but never issued such a
 * letter has nothing to show here yet - it belongs on the Letter
 * Registry's own steps until it does. See
 * SecretaryController::entities().
 */
class SecretaryEntitiesRegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function secretary(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Secretary');

        return $user->fresh();
    }

    /** An entity with a letter on file, but nothing scanned in yet. */
    private function entityAwaitingScan(array $overrides = []): Entity
    {
        $entity = Entity::create(array_merge([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'owner'     => 'MURERWA ANNET',
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
            'cell'      => 'Karembure',
        ], $overrides));

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $this->secretary()->id,
            'inspector_name' => 'Someone', 'district_id' => null,
            'status' => 'completed', 'compliance' => 60,
        ]);

        Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::APPROVED, 'title' => $entity->name, 'created_by' => $inspection->inspector_id,
        ]);

        return $entity;
    }

    /** An entity whose letter has actually been scanned and uploaded. */
    private function entityWithScannedLetter(array $overrides = []): Entity
    {
        $entity = Entity::create(array_merge([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'owner'     => 'MURERWA ANNET',
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
            'cell'      => 'Karembure',
        ], $overrides));

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $this->secretary()->id,
            'inspector_name' => 'Someone', 'district_id' => null,
            'status' => 'completed', 'compliance' => 60,
        ]);

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::APPROVED, 'title' => $entity->name, 'created_by' => $inspection->inspector_id,
        ]);
        $letter->forceFill(['scan_path' => 'letters/fake/' . uniqid() . '.pdf'])->save();

        return $entity;
    }

    public function test_an_inspector_may_not_view_the_entities_register(): void
    {
        $inspector = User::factory()->create(['is_active' => true]);
        $inspector->assignRole('Inspector');

        $this->actingAs($inspector)->get(route('secretary.entities'))->assertForbidden();
    }

    public function test_an_entity_with_no_scanned_letter_is_not_listed(): void
    {
        $this->entityAwaitingScan(['name' => 'STILL AWAITING SCAN']);

        $html = $this->actingAs($this->secretary())->get(route('secretary.entities'))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('STILL AWAITING SCAN', $html);
    }

    public function test_an_entity_with_no_letter_at_all_is_not_listed(): void
    {
        Entity::create([
            'type_code' => 'BUILDING', 'name' => 'NEVER LETTERED',
            'owner' => 'SOMEONE', 'district' => 'Kicukiro',
        ]);

        $html = $this->actingAs($this->secretary())->get(route('secretary.entities'))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('NEVER LETTERED', $html);
    }

    public function test_the_secretary_sees_every_entity_with_a_scanned_letter(): void
    {
        $this->entityWithScannedLetter(['name' => 'FIRST PLACE']);
        $this->entityWithScannedLetter(['name' => 'SECOND PLACE']);

        $html = $this->actingAs($this->secretary())->get(route('secretary.entities'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('FIRST PLACE', $html);
        $this->assertStringContainsString('SECOND PLACE', $html);
    }

    public function test_filtering_by_owner_and_upi(): void
    {
        $this->entityWithScannedLetter(['name' => 'KEPT', 'owner' => 'MUKIZA JEAN', 'upi' => '1/01/01/01/000001']);
        $this->entityWithScannedLetter(['name' => 'DROPPED', 'owner' => 'NIYONSENGA PAUL', 'upi' => '1/02/02/02/000002']);

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.entities', ['owner' => 'Mukiza']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('KEPT', $html);
        $this->assertStringNotContainsString('DROPPED', $html);

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.entities', ['upi' => '000002']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('DROPPED', $html);
        $this->assertStringNotContainsString('KEPT', $html);
    }

    public function test_filtering_by_district_sector_and_cell(): void
    {
        $this->entityWithScannedLetter(['name' => 'IN GASABO', 'district' => 'Gasabo', 'sector' => 'Kinyinya', 'cell' => 'Kinyinya I']);
        $this->entityWithScannedLetter(['name' => 'IN KICUKIRO', 'district' => 'Kicukiro', 'sector' => 'Gahanga', 'cell' => 'Karembure']);

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.entities', ['district' => 'Gasabo']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('IN GASABO', $html);
        $this->assertStringNotContainsString('IN KICUKIRO', $html);

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.entities', ['cell' => 'Karembure']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('IN KICUKIRO', $html);
        $this->assertStringNotContainsString('IN GASABO', $html);
    }

    public function test_filtering_by_premises_name(): void
    {
        $this->entityWithScannedLetter(['name' => 'HARRINGTON PLAZA']);
        $this->entityWithScannedLetter(['name' => 'KIGALI HEIGHTS']);

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.entities', ['name' => 'Harrington']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('HARRINGTON PLAZA', $html);
        $this->assertStringNotContainsString('KIGALI HEIGHTS', $html);
    }

    public function test_filtering_by_inspection_type(): void
    {
        $building = $this->entityWithScannedLetter(['name' => 'A BUILDING CASE']);

        $petrol = $this->entity(['name' => 'A PETROL CASE', 'type_code' => 'PETROL']);
        $inspection = Inspection::create([
            'entity_id' => $petrol->id, 'type_code' => 'petrol',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $this->secretary()->id,
            'inspector_name' => 'Someone', 'district_id' => null,
            'status' => 'completed', 'compliance' => 60,
        ]);
        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::APPROVED, 'title' => $petrol->name, 'created_by' => $inspection->inspector_id,
        ]);
        $letter->forceFill(['scan_path' => 'letters/fake/' . uniqid() . '.pdf'])->save();

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.entities', ['type' => 'petrol']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('A PETROL CASE', $html);
        $this->assertStringNotContainsString('A BUILDING CASE', $html);
    }

    public function test_filtering_by_fine_status(): void
    {
        $secretary = $this->secretary();

        $withFine    = $this->entity(['name' => 'OWES A FINE']);
        $withoutFine = $this->entity(['name' => 'OWES NOTHING']);

        foreach ([$withFine, $withoutFine] as $entity) {
            $inspection = Inspection::create([
                'entity_id' => $entity->id, 'type_code' => 'building',
                'inspection_date' => now()->toDateString(), 'inspector_id' => $secretary->id,
                'inspector_name' => $secretary->name, 'district_id' => null,
                'status' => 'completed', 'compliance' => 60,
            ]);
            $letter = Document::create([
                'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
                'status' => Document::APPROVED, 'title' => $entity->name, 'created_by' => $secretary->id,
            ]);
            $letter->forceFill(['scan_path' => 'letters/fake/' . uniqid() . '.pdf'])->save();

            if ($entity->is($withFine)) {
                Fine::create([
                    'entity_id' => $entity->id, 'inspection_id' => $inspection->id, 'document_id' => $letter->id,
                    'status' => Fine::CONFIRMED, 'amount' => 50000, 'currency' => 'RWF',
                    'reason' => 'Non-compliance', 'proposed_by' => $secretary->id, 'proposed_at' => now(),
                ]);
            }
        }

        $html = $this->actingAs($secretary)
            ->get(route('secretary.entities', ['fine' => 'with']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('OWES A FINE', $html);
        $this->assertStringNotContainsString('OWES NOTHING', $html);

        $html = $this->actingAs($secretary)
            ->get(route('secretary.entities', ['fine' => 'without']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('OWES NOTHING', $html);
        $this->assertStringNotContainsString('OWES A FINE', $html);
    }

    /**
     * The reference shown opens the scanned copy directly - not the
     * letter's own page - and there is no separate "View" button to
     * anywhere else, since this register points at proof already in
     * hand and nothing more.
     */
    public function test_an_entity_with_a_fine_shows_its_reference_opening_the_scan_directly(): void
    {
        $secretary = $this->secretary();
        $entity = $this->entity(['name' => 'FINED PREMISES']);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $secretary->id,
            'inspector_name' => $secretary->name, 'district_id' => null,
            'status' => 'completed', 'compliance' => 60,
        ]);

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::APPROVED, 'title' => $entity->name, 'created_by' => $secretary->id,
            'case_reference' => 'CASE-REF-001',
        ]);
        $letter->forceFill(['scan_path' => 'letters/fake/' . uniqid() . '.pdf'])->save();

        $fine = Fine::create([
            'entity_id' => $entity->id, 'inspection_id' => $inspection->id, 'document_id' => $letter->id,
            'status' => Fine::CONFIRMED, 'amount' => 50000, 'currency' => 'RWF',
            'reason' => 'Non-compliance', 'case_reference' => 'CASE-REF-001',
            'proposed_by' => $secretary->id, 'proposed_at' => now(),
        ]);

        $html = $this->actingAs($secretary)->get(route('secretary.entities'))
            ->assertOk()->getContent();

        $this->assertStringContainsString(route('letter.scan', $letter), $html);
        $this->assertStringNotContainsString('href="' . route('letter.show', $letter) . '"', $html);
        $this->assertStringNotContainsString(route('entity.show', $entity), $html);
        $this->assertStringContainsString('CASE-REF-001', $html);
    }

    private function entity(array $overrides = []): Entity
    {
        return Entity::create(array_merge([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'owner'     => 'MURERWA ANNET',
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
            'cell'      => 'Karembure',
        ], $overrides));
    }
}
