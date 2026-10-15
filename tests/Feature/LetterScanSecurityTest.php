<?php

namespace Tests\Feature;

use App\Console\Commands\PrivatiseLetterScans;
use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A scanned, signed letter is not a public file.
 *
 * It used to be written to the public disk and linked straight off it -
 * storage/letters/{id}/{file} - so anybody holding that address could
 * open a signed letter naming a business and what it was told to do.
 * No sign-in, no district, no part in the case.
 *
 * It is written to the private disk now and served only through
 * LetterController::scan(), which asks the same policy every other
 * route to a letter already asks. A scan uploaded before this change is
 * still on the public disk until letters:privatise-scans moves it; both
 * are read so nothing stops opening because of where it happens to be.
 */
class LetterScanSecurityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
        Storage::fake('local');
    }

    private function secretary(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Secretary');

        return $user->fresh();
    }

    private function letter(): Document
    {
        $inspector = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $inspector->assignRole('Inspector');

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'HARRINGTON PLAZA',
            'upi' => '1/03/03/03/000712012', 'owner' => 'MURERWA ANNET',
            'district' => 'Kicukiro', 'sector' => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => '2026-09-11', 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 61,
        ]);

        return Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement',
            'inspection_id' => $inspection->id, 'status' => Document::ISSUED,
            'district_id' => $inspection->district_id, 'title' => $entity->name,
            'reference_number' => '435/07.01.14/26', 'created_by' => $inspector->id,
        ])->fresh();
    }

    /** A stranger with no permission or role.*/
    private function stranger(): User
    {
        $user = User::factory()->create([
            'is_active' => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    public function test_uploading_a_scan_writes_to_the_private_disk_not_the_public_one(): void
    {
        $secretary = $this->secretary();
        $letter    = $this->letter();

        $this->actingAs($secretary)
            ->post(route('secretary.scan', $letter), [
                'scan' => UploadedFile::fake()->create('signed.pdf', 200, 'application/pdf'),
            ])
            ->assertRedirect();

        $letter->refresh();

        Storage::disk('local')->assertExists($letter->scan_path);
        Storage::disk('public')->assertMissing($letter->scan_path);
    }

    public function test_someone_permitted_to_view_the_letter_can_open_its_scan(): void
    {
        $letter = $this->letter();
        $this->putScan($letter, 'local');

        $this->actingAs($this->secretary())
            ->get(route('letter.scan', $letter))
            ->assertOk();
    }

    /** The whole point: nobody reaches it without going through this check. */
    public function test_a_stranger_cannot_open_the_scan(): void
    {
        $letter = $this->letter();
        $this->putScan($letter, 'local');

        $this->actingAs($this->stranger())
            ->get(route('letter.scan', $letter))
            ->assertForbidden();
    }

    /**
     * A colleague at the same district desk, neither the creator nor on
     * the inspection's own team, can still open it - the Archive list
     * already shows them this same letter by district alone, and a 403
     * on opening what the list just showed them is the gap this fixes.
     * A stranger in another district, above, is still refused.
     */
    public function test_a_same_district_colleague_can_open_the_scan_too(): void
    {
        $letter = $this->letter();
        $this->putScan($letter, 'local');

        $colleague = User::factory()->create([
            'is_active'   => true,
            'district_id' => $letter->district_id,
        ]);
        $colleague->assignRole('Inspector');

        $this->actingAs($colleague->fresh())
            ->get(route('letter.scan', $letter))
            ->assertOk();
    }

    public function test_an_unauthenticated_request_cannot_open_the_scan(): void
    {
        $letter = $this->letter();
        $this->putScan($letter, 'local');

        $this->get(route('letter.scan', $letter))->assertRedirect(route('login'));
    }

    /** A scan from before this change is still found and still served. */
    public function test_a_legacy_scan_still_on_the_public_disk_is_still_served(): void
    {
        $letter = $this->letter();
        $this->putScan($letter, 'public');

        $this->assertSame('public', $letter->scanDisk());

        $this->actingAs($this->secretary())
            ->get(route('letter.scan', $letter))
            ->assertOk();
    }

    public function test_privatise_command_moves_a_legacy_scan_and_removes_the_public_copy(): void
    {
        $letter = $this->letter();
        $this->putScan($letter, 'public', 'legacy-bytes');

        $this->artisan(PrivatiseLetterScans::class)->assertSuccessful();

        Storage::disk('local')->assertExists($letter->scan_path);
        $this->assertSame('legacy-bytes', Storage::disk('local')->get($letter->scan_path));
        Storage::disk('public')->assertMissing($letter->scan_path);
    }

    public function test_privatise_command_dry_run_changes_nothing(): void
    {
        $letter = $this->letter();
        $this->putScan($letter, 'public', 'legacy-bytes');

        $this->artisan(PrivatiseLetterScans::class, ['--dry-run' => true])->assertSuccessful();

        Storage::disk('public')->assertExists($letter->scan_path);
        Storage::disk('local')->assertMissing($letter->scan_path);
    }

    private function putScan(Document $letter, string $disk, string $contents = 'pdf-bytes'): void
    {
        $path = 'letters/' . $letter->id . '/signed.pdf';
        Storage::disk($disk)->put($path, $contents);
        $letter->forceFill(['scan_path' => $path])->save();
    }
}
