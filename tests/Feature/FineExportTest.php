<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The fine register as a spreadsheet - the same "a proposal is not a
 * debt" rule the register listing already applies to a Recovery
 * Officer (FineController::collectorOnly()), carried over to the
 * export so the two never disagree about what the Recovery Officer is
 * working from.
 */
class FineExportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function officer(string $role): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function fine(string $status, string $name): Fine
    {
        $inspector = $this->officer('Inspector');

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => $name, 'owner' => 'OWNER OF ' . $name,
            'district' => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(),
            'inspector_id' => $inspector->id, 'inspector_name' => $inspector->name,
            'district_id' => $inspector->district_id, 'status' => 'completed', 'compliance' => 60,
        ]);

        return Fine::create([
            'entity_id' => $entity->id, 'inspection_id' => $inspection->id,
            'district_id' => $inspection->district_id,
            'status' => $status, 'amount' => 100000, 'currency' => 'RWF',
            'reason' => 'Non-compliance', 'proposed_by' => $inspector->id, 'proposed_at' => now(),
        ]);
    }

    public function test_a_recovery_officer_does_not_see_proposed_fines_in_the_export(): void
    {
        $this->fine(Fine::PROPOSED, 'STILL PROPOSED');
        $this->fine(Fine::CONFIRMED, 'ALREADY CONFIRMED');

        $response = $this->actingAs($this->officer('Recovery Officer'))->get(route('fine.export'));
        $response->assertOk();

        $csv = $response->streamedContent();

        $this->assertStringNotContainsString('STILL PROPOSED', $csv);
        $this->assertStringContainsString('ALREADY CONFIRMED', $csv);
    }

    public function test_someone_who_confirms_fines_still_sees_proposed_ones_in_the_export(): void
    {
        $this->fine(Fine::PROPOSED, 'STILL PROPOSED');
        $this->fine(Fine::CONFIRMED, 'ALREADY CONFIRMED');

        $response = $this->actingAs($this->officer('Chief Inspector'))->get(route('fine.export'));
        $response->assertOk();

        $csv = $response->streamedContent();

        $this->assertStringContainsString('STILL PROPOSED', $csv);
        $this->assertStringContainsString('ALREADY CONFIRMED', $csv);
    }
}
