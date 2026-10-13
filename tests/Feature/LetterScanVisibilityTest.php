<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The stamped copy is a status, not an action - read by anyone who may
 * view the letter at all, not only the Secretary. A fine's own
 * reference link sends a Director, a Recovery Officer, anyone who may
 * view the letter, to this same page: the whole "Registry and
 * dispatch" section used to sit behind letter.reference, held only by
 * the Secretary, so every one of those other viewers opened the
 * letter and found no sign the scan they were told about existed.
 * See resources/views/letter/show.blade.php.
 */
class LetterScanVisibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
    }

    private function user(string $role, string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function letterWithScan(): Document
    {
        $inspector = $this->user('Inspector');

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

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::APPROVED, 'district_id' => $inspection->district_id,
            'title' => $entity->name, 'created_by' => $inspector->id,
        ]);

        Storage::disk('local')->put('letters/' . $letter->id . '/scan.pdf', 'scan');

        $letter->forceFill([
            'scan_path' => 'letters/' . $letter->id . '/scan.pdf',
        ])->save();

        return $letter->fresh();
    }

    public function test_a_recovery_officer_sees_the_stamped_copy_link(): void
    {
        $letter = $this->letterWithScan();

        $this->actingAs($this->user('Recovery Officer'))
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee(route('letter.scan', $letter), false)
            ->assertDontSee('Open the Registry');
    }

    public function test_a_chief_inspector_sees_the_stamped_copy_link(): void
    {
        $letter = $this->letterWithScan();

        $this->actingAs($this->user('Chief Inspector'))
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee(route('letter.scan', $letter), false);
    }

    public function test_the_secretary_sees_both_the_scan_and_the_registry_link(): void
    {
        $letter = $this->letterWithScan();

        $this->actingAs($this->user('Secretary'))
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee(route('letter.scan', $letter), false)
            ->assertSee('Open the Registry');
    }
}
