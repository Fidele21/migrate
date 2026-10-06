<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\InspectionPhoto;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * An inspection photograph is evidence, and is held as evidence.
 *
 * Two faults, one cause. Photographs were written to the public disk and
 * linked straight off it:
 *
 *   anybody holding the address could open one - no sign-in, no district,
 *   no part in the inspection. A photograph of the inside of a private
 *   premises was readable by whoever was forwarded a URL
 *
 *   and on the production server they could not be opened at all, because
 *   the public disk is reached through public/storage and that symlink had
 *   been committed to the repository as an ordinary directory - so a
 *   deployment created an empty folder where the link belonged. The
 *   reports still showed their photographs, because a report reads the
 *   bytes off the filesystem and embeds them, which made the fault look
 *   like a display problem rather than a missing path
 *
 * They are served through the application now, from the private disk,
 * after an authorisation check. Photographs taken before the change are
 * still found on the public disk, so nothing already recorded stops
 * opening while they are moved across.
 */
class PrivatePhotoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake(InspectionPhoto::PRIVATE_DISK);
        Storage::fake(InspectionPhoto::LEGACY_DISK);
    }

    /* ==============================================================
       Not a public file any more
       ============================================================== */

    /** The address of a photograph is a route, not a path on the disk. */
    public function test_a_photograph_is_addressed_through_the_application(): void
    {
        [$inspection, $photo] = $this->photographed();

        $this->assertSame(
            route('inspection.photo', ['inspection' => $inspection->id, 'photo' => $photo->id]),
            $photo->url()
        );

        $this->assertStringNotContainsString('/storage/', $photo->url(),
            'a photograph must not be served off the public disk');
    }

    /** And a stranger who is not signed in gets nothing. */
    public function test_a_visitor_who_is_not_signed_in_is_turned_away(): void
    {
        [$inspection, $photo] = $this->photographed();

        $this->get(route('inspection.photo', [$inspection->id, $photo->id]))
            ->assertRedirect(route('login'));
    }

    /**
     * Nor an officer from another district.
     *
     * This is the case that was open to the whole internet: an inspector
     * in Gasabo, or anybody at all, could read a Kicukiro premises'
     * photographs by address.
     */
    public function test_an_officer_from_another_district_is_refused(): void
    {
        [$inspection, $photo] = $this->photographed();

        $outsider = $this->officer('HABIMANA Jean', 'GASABO');

        $this->actingAs($outsider)
            ->get(route('inspection.photo', [$inspection->id, $photo->id]))
            ->assertForbidden();
    }

    /* ==============================================================
       And still reaches the people whose work it is
       ============================================================== */

    /** The officer who took it. */
    public function test_the_officer_who_conducted_the_inspection_may_see_it(): void
    {
        [$inspection, $photo, $inspector] = $this->photographed();

        $this->actingAs($inspector)
            ->get(route('inspection.photo', [$inspection->id, $photo->id]))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
    }

    /** A colleague who was on the visit, though they did not record it. */
    public function test_a_colleague_on_the_team_may_see_it(): void
    {
        [$inspection, $photo, $inspector] = $this->photographed();

        $colleague = $this->officer('MUKAMANA Claire');
        $inspection->team()->create(['user_id' => $colleague->id, 'name' => $colleague->name]);

        $this->actingAs($colleague)
            ->get(route('inspection.photo', [$inspection->id, $photo->id]))
            ->assertOk();
    }

    /** And the reviewers, who have to look at the evidence to approve it. */
    public function test_a_reviewer_may_see_it(): void
    {
        [$inspection, $photo] = $this->photographed();

        $chief = $this->officer('Chief', 'KICUKIRO', 'Chief Inspector');

        $this->actingAs($chief)
            ->get(route('inspection.photo', [$inspection->id, $photo->id]))
            ->assertOk();
    }

    /* ==============================================================
       It is the photograph it says it is
       ============================================================== */

    /**
     * A photograph cannot be fetched through somebody else's inspection.
     *
     * Without this, an officer entitled to one inspection could read any
     * photograph on the platform by pairing its id with theirs.
     */
    public function test_a_photograph_cannot_be_fetched_through_another_inspection(): void
    {
        [, $photo] = $this->photographed();

        [$other, , $otherOfficer] = $this->photographed('OTHER PREMISES');

        $this->actingAs($otherOfficer)
            ->get(route('inspection.photo', [$other->id, $photo->id]))
            ->assertNotFound();
    }

    /** A record whose file has gone says so rather than serving nothing. */
    public function test_a_missing_file_is_reported_as_missing(): void
    {
        [$inspection, $photo, $inspector] = $this->photographed();

        Storage::disk(InspectionPhoto::PRIVATE_DISK)->delete($photo->path);

        $this->actingAs($inspector)
            ->get(route('inspection.photo', [$inspection->id, $photo->id]))
            ->assertNotFound();
    }

    /* ==============================================================
       Nothing already taken stops opening
       ============================================================== */

    /**
     * A photograph still on the public disk is found and served.
     *
     * Every photograph taken before this change is there. Reading only the
     * private disk would have emptied the evidence from every inspection
     * on the platform the moment this deployed.
     */
    public function test_a_photograph_left_on_the_public_disk_is_still_served(): void
    {
        [$inspection, $photo, $inspector] = $this->photographed(legacy: true);

        $this->assertSame(InspectionPhoto::LEGACY_DISK, $photo->disk());
        $this->assertTrue($photo->isLegacy());

        $this->actingAs($inspector)
            ->get(route('inspection.photo', [$inspection->id, $photo->id]))
            ->assertOk();
    }

    /** The reports read it from wherever it is, which is why they worked. */
    public function test_a_report_finds_the_photograph_on_either_disk(): void
    {
        foreach ([false, true] as $legacy) {
            [, $photo] = $this->photographed(legacy: $legacy);

            $this->assertNotNull($photo->bytes(),
                'a report must be able to read the bytes off whichever disk holds them');
            $this->assertNotNull($photo->absolutePath());
            $this->assertGreaterThan(0, $photo->sizeInBytes());
        }
    }

    /* ==============================================================
       Moving the ones already taken
       ============================================================== */

    /** The command moves them, and says what it did. */
    public function test_the_command_moves_a_public_photograph_to_the_private_disk(): void
    {
        [, $photo] = $this->photographed(legacy: true);

        $before = Storage::disk(InspectionPhoto::LEGACY_DISK)->get($photo->path);

        $this->artisan('photos:privatise')->assertSuccessful();

        Storage::disk(InspectionPhoto::PRIVATE_DISK)->assertExists($photo->path);
        Storage::disk(InspectionPhoto::LEGACY_DISK)->assertMissing($photo->path);

        $this->assertSame($before, $photo->fresh()->bytes(),
            'the photograph must survive the move byte for byte');
    }

    /** A dry run changes nothing. */
    public function test_a_dry_run_moves_nothing(): void
    {
        [, $photo] = $this->photographed(legacy: true);

        $this->artisan('photos:privatise', ['--dry-run' => true])->assertSuccessful();

        Storage::disk(InspectionPhoto::LEGACY_DISK)->assertExists($photo->path);
        Storage::disk(InspectionPhoto::PRIVATE_DISK)->assertMissing($photo->path);
    }

    /** And running it twice is as safe as running it once. */
    public function test_the_command_can_be_run_again(): void
    {
        [, $photo] = $this->photographed(legacy: true);

        $this->artisan('photos:privatise')->assertSuccessful();
        $this->artisan('photos:privatise')->assertSuccessful();

        Storage::disk(InspectionPhoto::PRIVATE_DISK)->assertExists($photo->path);
        $this->assertNotNull($photo->fresh()->bytes());
    }

    /**
     * A copy left on the public disk is cleared out.
     *
     * The point of the exercise is that a photograph stops being publicly
     * readable. A private copy with the public original still beside it
     * achieves nothing at all.
     */
    public function test_a_copy_left_on_the_public_disk_is_removed(): void
    {
        [, $photo] = $this->photographed();

        /* As though a previous pass had copied without deleting. */
        Storage::disk(InspectionPhoto::LEGACY_DISK)
            ->put($photo->path, Storage::disk(InspectionPhoto::PRIVATE_DISK)->get($photo->path));

        $this->artisan('photos:privatise')->assertSuccessful();

        Storage::disk(InspectionPhoto::LEGACY_DISK)->assertMissing($photo->path);
        Storage::disk(InspectionPhoto::PRIVATE_DISK)->assertExists($photo->path);
    }

    /* ==============================================================
       Deleting
       ============================================================== */

    /** Removing the record removes the file, from whichever disk. */
    public function test_deleting_a_record_removes_the_file_from_either_disk(): void
    {
        foreach ([false, true] as $legacy) {
            [, $photo] = $this->photographed(legacy: $legacy);

            $disk = $photo->disk();
            $path = $photo->path;

            $photo->delete();

            Storage::disk($disk)->assertMissing($path);
        }
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(
        string $name, string $district = 'KICUKIRO', string $role = 'Inspector'
    ): User {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /**
     * An inspection with one photograph on it.
     *
     * @return array{0: Inspection, 1: InspectionPhoto, 2: User}
     */
    private function photographed(string $premises = 'HARRINGTON GOLF', bool $legacy = false): array
    {
        $inspector = $this->officer('UWIKUNDA Idesbald ' . fake()->unique()->numberBetween(1, 9999));

        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => $premises . ' ' . fake()->unique()->numberBetween(1, 9999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district'  => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => 'completed',
        ]);

        $inspection->team()->create([
            'user_id' => $inspector->id,
            'name'    => $inspector->name,
            'is_lead' => true,
        ]);

        $path = 'inspections/' . $inspection->id . '/' . fake()->unique()->lexify('??????????') . '.jpg';

        Storage::disk($legacy ? InspectionPhoto::LEGACY_DISK : InspectionPhoto::PRIVATE_DISK)
            ->put($path, $this->jpeg());

        $photo = InspectionPhoto::create([
            'inspection_id' => $inspection->id,
            'path'          => $path,
            'original_name' => 'photo.jpg',
            'sort_order'    => 1,
        ]);

        return [$inspection->fresh(), $photo->fresh(), $inspector];
    }

    /** A small real JPEG, so mime detection has something to detect. */
    private function jpeg(): string
    {
        $image = imagecreatetruecolor(40, 30);
        imagefill($image, 0, 0, imagecolorallocate($image, 120, 140, 160));

        ob_start();
        imagejpeg($image, null, 80);
        $bytes = (string) ob_get_clean();
        imagedestroy($image);

        return $bytes;
    }
}
