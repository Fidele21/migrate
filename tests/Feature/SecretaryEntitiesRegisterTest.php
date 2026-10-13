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
 * The Secretary's own register of entities - every premises entered
 * into the platform, searchable by owner, UPI, name or location, not
 * only through the inspection type registers. See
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

    public function test_an_inspector_may_not_view_the_entities_register(): void
    {
        $inspector = User::factory()->create(['is_active' => true]);
        $inspector->assignRole('Inspector');

        $this->actingAs($inspector)->get(route('secretary.entities'))->assertForbidden();
    }

    public function test_the_secretary_sees_every_entered_entity(): void
    {
        $this->entity(['name' => 'FIRST PLACE']);
        $this->entity(['name' => 'SECOND PLACE']);

        $html = $this->actingAs($this->secretary())->get(route('secretary.entities'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('FIRST PLACE', $html);
        $this->assertStringContainsString('SECOND PLACE', $html);
    }

    public function test_filtering_by_owner_and_upi(): void
    {
        $this->entity(['name' => 'KEPT', 'owner' => 'MUKIZA JEAN', 'upi' => '1/01/01/01/000001']);
        $this->entity(['name' => 'DROPPED', 'owner' => 'NIYONSENGA PAUL', 'upi' => '1/02/02/02/000002']);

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
        $this->entity(['name' => 'IN GASABO', 'district' => 'Gasabo', 'sector' => 'Kinyinya', 'cell' => 'Kinyinya I']);
        $this->entity(['name' => 'IN KICUKIRO', 'district' => 'Kicukiro', 'sector' => 'Gahanga', 'cell' => 'Karembure']);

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

    /** An entity carrying a fine shows a reference link to its letter. */
    public function test_an_entity_with_a_fine_shows_its_reference_as_a_link(): void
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
        ]);

        $fine = Fine::create([
            'entity_id' => $entity->id, 'inspection_id' => $inspection->id, 'document_id' => $letter->id,
            'status' => Fine::CONFIRMED, 'amount' => 50000, 'currency' => 'RWF',
            'reason' => 'Non-compliance', 'case_reference' => 'CASE-REF-001',
            'proposed_by' => $secretary->id, 'proposed_at' => now(),
        ]);

        $html = $this->actingAs($secretary)->get(route('secretary.entities'))
            ->assertOk()->getContent();

        $this->assertStringContainsString(route('letter.show', $letter), $html);
        $this->assertStringContainsString('CASE-REF-001', $html);
    }
}
