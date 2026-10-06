<?php

namespace Tests\Feature;

use App\Models\InspectionPhoto;
use App\Services\PhotoStore;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Photographs arrive at camera size and must be stored at a useful one.
 *
 * The sizes here are the ones a phone actually produces, because the point
 * of the exercise is that an inspector's twelve megapixel photograph stops
 * being rejected and stops filling the disk.
 */
class PhotoCompressionTest extends TestCase
{
    private PhotoStore $store;

    protected function setUp(): void
    {
        parent::setUp();
        /* Photographs are evidence and are written to the private disk
           now, served through the application rather than off the public
           disk. What this file tests - that a camera-sized photograph is
           stored at a useful size - is unchanged; only where it lands. */
        Storage::fake(InspectionPhoto::PRIVATE_DISK);
        $this->store = new PhotoStore();
    }

    /** A JPEG of given dimensions, with enough detail to resist compression. */
    private function photo(int $width, int $height, string $name = 'photo.jpg'): UploadedFile
    {
        $image = imagecreatetruecolor($width, $height);

        /* Flat colour compresses to almost nothing, which would make the
           test pass for the wrong reason. A band of noise across the top
           keeps it honest without painting every pixel, which on a twelve
           megapixel canvas is slow enough to stall the suite. */
        $band = min($height, 200);

        for ($y = 0; $y < $band; $y++) {
            for ($x = 0; $x < $width; $x += 2) {
                imagesetpixel($image, $x, $y,
                    imagecolorallocate($image, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
            }
        }

        $path = tempnam(sys_get_temp_dir(), 'ph') . '.jpg';
        imagejpeg($image, $path, 95);
        imagedestroy($image);

        return new UploadedFile($path, $name, 'image/jpeg', null, true);
    }

    public function test_a_large_photograph_is_reduced(): void
    {
        $file = $this->photo(4000, 3000);
        $before = $file->getSize();

        $result = $this->store->store($file, 'inspections/1');

        $this->assertTrue($result['compressed']);
        $this->assertLessThan($before, $result['bytes'], 'The stored photograph should be smaller.');
        Storage::disk(InspectionPhoto::PRIVATE_DISK)->assertExists($result['path']);

        /* The figure recorded is the stored one, not what was uploaded. */
        $this->assertSame(
            Storage::disk(InspectionPhoto::PRIVATE_DISK)->size($result['path']),
            $result['bytes']
        );
    }

    public function test_the_long_edge_is_capped(): void
    {
        $result = $this->store->store($this->photo(4000, 3000), 'inspections/1');

        [$width, $height] = getimagesizefromstring(
            Storage::disk(InspectionPhoto::PRIVATE_DISK)->get($result['path'])
        );

        $this->assertSame(PhotoStore::MAX_EDGE, max($width, $height));
        // Proportions kept: 4000x3000 is 4:3, so 1600x1200.
        $this->assertSame(1200, min($width, $height));
    }

    /** A portrait photograph must not come out landscape. */
    public function test_a_portrait_photograph_stays_portrait(): void
    {
        $result = $this->store->store($this->photo(3000, 4000), 'inspections/1');

        [$width, $height] = getimagesizefromstring(
            Storage::disk(InspectionPhoto::PRIVATE_DISK)->get($result['path'])
        );

        $this->assertLessThan($height, $width, 'A portrait photograph should stay taller than it is wide.');
        $this->assertSame(PhotoStore::MAX_EDGE, $height);
    }

    /** Nothing is gained by enlarging a small photograph. */
    public function test_a_small_photograph_is_not_enlarged(): void
    {
        $result = $this->store->store($this->photo(800, 600), 'inspections/1');

        [$width, $height] = getimagesizefromstring(
            Storage::disk(InspectionPhoto::PRIVATE_DISK)->get($result['path'])
        );

        $this->assertSame(800, $width);
        $this->assertSame(600, $height);
    }

    /** Whatever is stored must be a readable image. */
    public function test_the_stored_file_is_a_valid_jpeg(): void
    {
        $result = $this->store->store($this->photo(2400, 1800), 'inspections/1');

        $info = getimagesizefromstring(Storage::disk(InspectionPhoto::PRIVATE_DISK)->get($result['path']));

        $this->assertNotFalse($info);
        $this->assertSame(IMAGETYPE_JPEG, $info[2]);
        $this->assertStringEndsWith('.jpg', $result['path']);
    }

    /** A PNG with transparency must not become a black rectangle. */
    public function test_a_transparent_png_is_flattened_to_white(): void
    {
        $image = imagecreatetruecolor(1200, 900);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));

        $path = tempnam(sys_get_temp_dir(), 'ph') . '.png';
        imagepng($image, $path);
        imagedestroy($image);

        $result = $this->store->store(
            new UploadedFile($path, 'shot.png', 'image/png', null, true),
            'inspections/1'
        );

        $stored = imagecreatefromstring(Storage::disk(InspectionPhoto::PRIVATE_DISK)->get($result['path']));
        $corner = imagecolorsforindex($stored, imagecolorat($stored, 5, 5));
        imagedestroy($stored);

        $this->assertGreaterThan(200, $corner['red'], 'Transparency should flatten to white, not black.');
        $this->assertGreaterThan(200, $corner['green']);
        $this->assertGreaterThan(200, $corner['blue']);
    }

    /** A file that is not an image is kept rather than lost. */
    public function test_something_that_is_not_an_image_is_still_stored(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'ph') . '.jpg';
        file_put_contents($path, 'this is not an image');

        $result = $this->store->store(
            new UploadedFile($path, 'broken.jpg', 'image/jpeg', null, true),
            'inspections/1'
        );

        $this->assertFalse($result['compressed']);
        Storage::disk(InspectionPhoto::PRIVATE_DISK)->assertExists($result['path']);
    }

    /** Two photographs uploaded together must not overwrite each other. */
    public function test_each_photograph_gets_its_own_name(): void
    {
        $first  = $this->store->store($this->photo(1200, 900, 'a.jpg'), 'inspections/1');
        $second = $this->store->store($this->photo(1200, 900, 'a.jpg'), 'inspections/1');

        $this->assertNotSame($first['path'], $second['path']);
        Storage::disk(InspectionPhoto::PRIVATE_DISK)->assertExists($first['path']);
        Storage::disk(InspectionPhoto::PRIVATE_DISK)->assertExists($second['path']);
    }
}
