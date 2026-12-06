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

class ChecklistExportSmokeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_the_current_checklist_downloads_as_csv(): void
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code' => 'building', 'stage' => null, 'name' => 'Occupied Building Checklist',
            'version' => 1, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id' => $templateId, 'section_number' => 1, 'title' => 'Statutory Compliance',
            'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('checklist_items')->insert([
            'section_id' => $sectionId, 'item_code' => '1.1', 'label' => 'Fire extinguishers present & serviced',
            'max_score' => 10, 'sort_order' => 1, 'allows_na' => true, 'is_prohibition' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $template = ChecklistTemplate::find($templateId);

        $response = $this->actingAs($user)->get(route('checklist.export', $template));

        $response->assertOk();
        $response->assertHeader('content-type', 'text/csv; charset=utf-8');

        $csv = $response->streamedContent();
        $this->assertStringContainsString('Occupied Building Checklist', $csv);
        $this->assertStringContainsString('Fire extinguishers present & serviced', $csv);
    }

    public function test_a_completed_inspection_offers_the_same_export(): void
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code' => 'building', 'stage' => null, 'name' => 'Occupied Building Checklist',
            'version' => 1, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);
        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id' => $templateId, 'section_number' => 1, 'title' => 'Statutory Compliance',
            'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);
        DB::table('checklist_items')->insert([
            'section_id' => $sectionId, 'item_code' => '1.1', 'label' => 'Fire extinguishers present & serviced',
            'max_score' => 10, 'sort_order' => 1, 'allows_na' => true, 'is_prohibition' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'PREMISES 12345', 'upi' => '1/03/03/03/123456',
            'owner' => 'MURERWA ANNET', 'telephone' => '0788123456',
            'district' => 'Gasabo', 'sector' => 'Remera',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building', 'template_id' => $templateId,
            'inspection_date' => now()->toDateString(), 'inspector_id' => $user->id,
            'inspector_name' => $user->name, 'district_id' => $user->district_id,
            'status' => 'completed', 'compliance' => 80,
        ]);

        $response = $this->actingAs($user)->get(route('inspection.show', $inspection));

        $response->assertOk();
        $response->assertSee('Export checklist (CSV)');
        $response->assertSee(route('checklist.export', $templateId), false);
    }
}
