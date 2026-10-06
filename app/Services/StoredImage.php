<?php

namespace App\Services;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Storage;

/**
 * Finding a stored image, whichever disk it is on.
 *
 * The platform keeps images in two places and has to, because they are two
 * different kinds of thing:
 *
 *   the letterhead and the signature images are part of how a document
 *   looks and sit on the public disk
 *
 *   an inspection photograph is evidence and sits on the private disk,
 *   served only through the application after an authorisation check
 *
 * The reports embed all of them. They read the bytes off disk rather than
 * linking to them, because a PDF or a Word file opened on another machine
 * cannot reach a path on this server - which is also why the production
 * photograph fault showed on the website but not in the reports.
 *
 * Rather than teach four report views which image belongs to which disk,
 * they ask for the disk that actually holds the file. That also carries
 * the photographs taken before they became private: those are still on the
 * public disk and are still found, so no report loses evidence because a
 * file has not been moved yet.
 */
final class StoredImage
{
    /**
     * The disks searched, in order.
     *
     * Private first: a photograph that has been moved is read from its new
     * home even if a copy was left behind on the public disk.
     */
    public const DISKS = ['local', 'public'];

    /** The name of the disk holding this file, or null if none does. */
    public static function diskNameFor(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        foreach (self::DISKS as $disk) {
            if (Storage::disk($disk)->exists($path)) {
                return $disk;
            }
        }

        return null;
    }

    /**
     * The disk itself, ready to read from.
     *
     * Returns the public disk when the file is nowhere, so a caller that
     * goes straight on to exists() gets a false rather than an error on a
     * null - which is how the report views are written.
     */
    public static function diskFor(?string $path): Filesystem
    {
        return Storage::disk(self::diskNameFor($path) ?? 'public');
    }
}
