<?php

namespace App\Services;

use App\Models\InspectionPhoto;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

/**
 * Stores an inspection photograph at a size worth keeping.
 *
 * A phone camera produces eight to twelve megabytes a shot, and three of
 * those on a field connection is a slow upload and a large backup for no
 * gain: nothing in an inspection file is read at twelve megapixels. Every
 * photograph is therefore re-encoded to a long edge of 1600 pixels as a
 * JPEG, which keeps a cracked wall or a missing guard rail perfectly
 * legible at a few hundred kilobytes.
 *
 * Two things this deliberately gets right:
 *
 *   Orientation. A phone writes the picture in the sensor's orientation and
 *   records how to turn it in EXIF. Resizing without reading that leaves
 *   every portrait photograph on its side - a bug nobody notices until an
 *   inspector complains their evidence looks wrong.
 *
 *   Memory. GD works on uncompressed pixels, so a three megabyte file can
 *   need fifty megabytes of memory. The requirement is measured from the
 *   dimensions first, and the original is kept as it is rather than risk
 *   exhausting the process mid-request.
 */
class PhotoStore
{
    /** Longest edge kept, in pixels. */
    public const MAX_EDGE = 1600;

    /** JPEG quality. 82 is visually clean and roughly a third the size of 95. */
    public const QUALITY = 82;

    /** Bytes per pixel GD needs, plus room for the destination image. */
    private const BYTES_PER_PIXEL = 5;

    /**
     * Store an uploaded photograph, compressed, and report what happened.
     *
     * Written to the private disk - storage/app/private - because an
     * inspection photograph is evidence. These went to the public disk,
     * which the web server reads straight off the filesystem, so anybody
     * holding the address could open one without signing in. They are
     * served by InspectionPhotoController now, which asks who is looking
     * before sending any bytes.
     *
     * The stored path keeps its shape - inspections/{id}/{file} - so a
     * photograph taken before this change is still found where it is. See
     * InspectionPhoto::disk().
     *
     * @return array{path: string, bytes: int, original_bytes: int, compressed: bool}
     */
    public function store(UploadedFile $file, string $directory): array
    {
        $originalBytes = (int) $file->getSize();
        $compressed    = $this->compress($file->getRealPath());

        if ($compressed === null) {
            /* Not an image GD can work with, or too large to process safely.
               Kept as it arrived: an uncompressed photograph is worth more
               than no photograph. */
            $path = $file->store($directory, InspectionPhoto::PRIVATE_DISK);

            return [
                'path'           => $path,
                'bytes'          => $originalBytes,
                'original_bytes' => $originalBytes,
                'compressed'     => false,
            ];
        }

        $path = $directory . '/' . uniqid('', true) . '.jpg';
        Storage::disk(InspectionPhoto::PRIVATE_DISK)->put($path, $compressed);

        return [
            'path'           => $path,
            'bytes'          => strlen($compressed),
            'original_bytes' => $originalBytes,
            'compressed'     => true,
        ];
    }

    /**
     * Re-encode an image file, or null if it cannot be done safely.
     */
    private function compress(string $path): ?string
    {
        if (! is_readable($path) || ! extension_loaded('gd')) {
            return null;
        }

        $info = @getimagesize($path);

        if ($info === false) {
            return null;   // not an image at all
        }

        [$width, $height] = $info;
        $type = $info[2] ?? null;

        if ($width < 1 || $height < 1 || ! $this->canAfford($width, $height)) {
            return null;
        }

        $source = $this->read($path, $type);

        if ($source === null) {
            return null;
        }

        try {
            $source = $this->applyExifOrientation($source, $path, $type);

            /* Dimensions are re-read: orientation may have swapped them. */
            $width  = imagesx($source);
            $height = imagesy($source);

            [$targetWidth, $targetHeight] = $this->fit($width, $height);

            $target = imagecreatetruecolor($targetWidth, $targetHeight);

            /* A PNG or WebP may carry transparency, which becomes black in a
               JPEG. Filled white so a screenshot does not arrive as a dark
               rectangle. */
            $white = imagecolorallocate($target, 255, 255, 255);
            imagefilledrectangle($target, 0, 0, $targetWidth, $targetHeight, $white);

            imagecopyresampled($target, $source, 0, 0, 0, 0,
                $targetWidth, $targetHeight, $width, $height);

            ob_start();
            imagejpeg($target, null, self::QUALITY);
            $bytes = (string) ob_get_clean();

            imagedestroy($target);

            return $bytes === '' ? null : $bytes;
        } catch (\Throwable $e) {
            report($e);

            return null;
        } finally {
            if (isset($source) && $source instanceof \GdImage) {
                imagedestroy($source);
            }
        }
    }

    /** Target dimensions, never enlarging a photograph that is already small. */
    private function fit(int $width, int $height): array
    {
        $longest = max($width, $height);

        if ($longest <= self::MAX_EDGE) {
            return [$width, $height];
        }

        $scale = self::MAX_EDGE / $longest;

        return [
            max(1, (int) round($width * $scale)),
            max(1, (int) round($height * $scale)),
        ];
    }

    /**
     * Is there memory to decode an image this size?
     *
     * Raises the limit for this request where it can, because the default is
     * comfortably under what a modern phone photograph needs, and refuses
     * rather than letting the process die holding the inspector's form.
     */
    private function canAfford(int $width, int $height): bool
    {
        $needed = $width * $height * self::BYTES_PER_PIXEL;
        $limit  = $this->memoryLimitBytes();

        if ($limit < 0) {
            return true;   // no limit set
        }

        $headroom = $limit - memory_get_usage(true);

        if ($needed < $headroom) {
            return true;
        }

        /* Ask for what is required plus the memory already in use. */
        $wanted = (int) ceil(($needed + memory_get_usage(true)) / 1048576) + 32;

        @ini_set('memory_limit', $wanted . 'M');

        return $this->memoryLimitBytes() < 0
            || ($this->memoryLimitBytes() - memory_get_usage(true)) > $needed;
    }

    private function memoryLimitBytes(): int
    {
        $value = trim((string) ini_get('memory_limit'));

        if ($value === '' || $value === '-1') {
            return -1;
        }

        $unit   = strtolower(substr($value, -1));
        $number = (int) $value;

        return match ($unit) {
            'g' => $number * 1073741824,
            'm' => $number * 1048576,
            'k' => $number * 1024,
            default => $number,
        };
    }

    private function read(string $path, ?int $type): ?\GdImage
    {
        $image = match ($type) {
            IMAGETYPE_JPEG => @imagecreatefromjpeg($path),
            IMAGETYPE_PNG  => @imagecreatefrompng($path),
            IMAGETYPE_WEBP => function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false,
            IMAGETYPE_GIF  => @imagecreatefromgif($path),
            default        => false,
        };

        return $image instanceof \GdImage ? $image : null;
    }

    /**
     * Turn the image the way the camera was held.
     *
     * Only JPEG carries EXIF orientation, and only some do. Anything
     * unreadable is left alone rather than guessed at.
     */
    private function applyExifOrientation(\GdImage $image, string $path, ?int $type): \GdImage
    {
        if ($type !== IMAGETYPE_JPEG || ! function_exists('exif_read_data')) {
            return $image;
        }

        $exif = @exif_read_data($path);

        $orientation = (int) ($exif['Orientation'] ?? 0);

        if ($orientation < 2 || $orientation > 8) {
            return $image;
        }

        /* 2, 4, 5 and 7 are mirrored as well as rotated. */
        $rotated = match ($orientation) {
            2 => $image,
            3 => imagerotate($image, 180, 0),
            4 => imagerotate($image, 180, 0),
            5, 6 => imagerotate($image, -90, 0),
            7, 8 => imagerotate($image, 90, 0),
            default => $image,
        };

        if (! $rotated instanceof \GdImage) {
            return $image;
        }

        if ($rotated !== $image) {
            imagedestroy($image);
        }

        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($rotated, IMG_FLIP_HORIZONTAL);
        }

        return $rotated;
    }
}
