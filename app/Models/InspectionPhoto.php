<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A photograph taken at an inspection.
 *
 * Evidence, and held as evidence. These used to be written to the public
 * disk and served straight off it, which had two consequences:
 *
 *   anybody with the address could open one. No sign-in, no district, no
 *   part in the inspection - a photograph of the inside of a private
 *   premises was readable by anyone who guessed or was forwarded a URL
 *
 *   and on the production server they could not be opened at all. The
 *   public disk is reached through public/storage, which is a symlink -
 *   and that symlink had been committed to the repository as an ordinary
 *   directory, so a deployment created an empty folder where the link
 *   should have been. The reports still showed their photographs, because
 *   a report reads the bytes off the filesystem and embeds them, so the
 *   fault looked like a display problem rather than a missing path.
 *
 * So a photograph lives on the private disk and is served by the
 * application, which asks who is looking first. Nothing about it is
 * reachable without going through Laravel.
 *
 * Two disks are read, not one. Photographs taken before this change are
 * still on the public disk, and they are still evidence: the file is found
 * wherever it actually is, so nothing taken in the past stops opening
 * because of where it was put. `photos:privatise` moves them over when
 * convenient; until it has run, both places work.
 */
class InspectionPhoto extends Model
{
    /** Where a photograph is written now: storage/app/private. */
    public const PRIVATE_DISK = 'local';

    /** Where photographs taken before this change still are. */
    public const LEGACY_DISK = 'public';

    protected $fillable = [
        'inspection_id', 'path', 'original_name', 'caption', 'sort_order', 'size_bytes',
    ];

    public function inspection(): BelongsTo { return $this->belongsTo(Inspection::class); }

    /* ==============================================================
       Where the file actually is
       ============================================================== */

    /**
     * The disk holding this photograph, or null if neither does.
     *
     * The private disk first, so a photograph that has been moved is read
     * from its new home even if a copy was left behind.
     */
    public function disk(): ?string
    {
        return \App\Services\StoredImage::diskNameFor($this->path);
    }

    public function exists(): bool
    {
        return $this->disk() !== null;
    }

    /** Still on the public disk, and so still reachable by address. */
    public function isLegacy(): bool
    {
        return $this->disk() === self::LEGACY_DISK;
    }

    /** The bytes, from wherever the file is. Null if it is gone. */
    public function bytes(): ?string
    {
        $disk = $this->disk();

        return $disk === null ? null : Storage::disk($disk)->get($this->path);
    }

    public function mimeType(): string
    {
        $disk = $this->disk();

        return ($disk === null ? null : Storage::disk($disk)->mimeType($this->path))
            ?: 'image/jpeg';
    }

    public function sizeInBytes(): int
    {
        $disk = $this->disk();

        return $disk === null ? 0 : (int) Storage::disk($disk)->size($this->path);
    }

    /** The file on this server, for a reader that wants a path. */
    public function absolutePath(): ?string
    {
        $disk = $this->disk();

        return $disk === null ? null : Storage::disk($disk)->path($this->path);
    }

    /* ==============================================================
       Reaching it
       ============================================================== */

    /**
     * Where to ask for this photograph.
     *
     * A route through the application rather than a path on the public
     * disk, so the request passes an authorisation check on its way to the
     * file. Every view that showed a photograph already called this, so
     * they went on working unchanged when it stopped being a public URL.
     */
    public function url(): string
    {
        return route('inspection.photo', [
            'inspection' => $this->inspection_id,
            'photo'      => $this->id,
        ]);
    }

    protected static function booted(): void
    {
        /* Remove the file when the record goes - from whichever disk holds
           it, which is the whole point of asking. Deleting only from the
           public disk would have left every privately held photograph on
           the server after its record was gone. */
        static::deleting(function (self $photo) {
            if ($disk = $photo->disk()) {
                Storage::disk($disk)->delete($photo->path);
            }
        });
    }
}
