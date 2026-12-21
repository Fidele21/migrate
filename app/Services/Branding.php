<?php

namespace App\Services;

/**
 * The City's mark, in the two forms the platform needs it.
 *
 * It lives in public/images and ships with the code, not in the storage
 * folder. Storage is deployment state - it is not in the repository, is not
 * copied by a pull, and is excluded from backups on some machines. A document
 * that lost its letterhead because a folder had not been uploaded would be an
 * avoidable embarrassment on a document served on a business.
 *
 * Two forms because they are read at different sizes and in different places:
 * a URL for the interface, where the browser fetches it; and base64 for a
 * document, where a path to this server means nothing once the file is opened
 * on somebody else's machine.
 */
class Branding
{
    private const LOGO    = 'images/cok-logo.png';
    private const LOGO_SM = 'images/cok-logo-sm.png';

    /**
     * The city photograph the sign-in page opens with, if one has been
     * put there.
     *
     * Any of these names, first one found, so a photograph can be
     * dropped in without touching code or a deployment - which is the
     * point: the City's own picture of itself is not something this
     * repository should be choosing. Several extensions because
     * whoever exports it will export whatever their tool offers, and
     * being told "wrong file type" for a photograph is a silly way to
     * lose an afternoon. WebP first where it exists: the same view at
     * a third of the bytes, on a page served before anyone has signed
     * in and often over a phone connection.
     *
     * Null until then, and the page draws its own artwork instead -
     * see resources/views/auth/login.blade.php, which never shows a
     * broken frame.
     */
    public static function cityscape(): ?string
    {
        return self::cityscapes()[0] ?? null;
    }

    /**
     * Every city photograph there is, in the order they will be shown.
     *
     * The sign-in page turns slowly through them, so one picture is a
     * still page and six are the city as somebody actually knows it -
     * a hillside in the morning, the centre at dusk, a market street.
     * Drop them in public/images/kigali/ and they are picked up: no
     * list to maintain here, because a list in code is a list that goes
     * stale the first time somebody adds a photograph and does not know
     * it has to be registered.
     *
     * Sorted by name, so the order is something the City controls by
     * what it calls the files (01-..., 02-...) rather than whatever
     * order the filesystem happens to hand back.
     *
     * The single images/kigali.jpg is still honoured, and comes first:
     * it was the one name this page answered to before there was a
     * folder, and an installation that already has one should not lose
     * it to a refactor.
     *
     * @return list<string>
     */
    public static function cityscapes(): array
    {
        $shots = [];

        foreach ([
            'images/kigali.webp',
            'images/kigali.jpg',
            'images/kigali.jpeg',
            'images/kigali.png',
            'images/kigali-city.jpg',
        ] as $file) {
            if (is_file(public_path($file))) {
                $shots[] = asset($file);
                break;
            }
        }

        $dir = public_path('images/kigali');

        if (is_dir($dir)) {
            $found = glob($dir . '/*.{jpg,jpeg,png,webp,JPG,JPEG,PNG,WEBP}', GLOB_BRACE) ?: [];
            sort($found, SORT_NATURAL | SORT_FLAG_CASE);

            foreach ($found as $path) {
                $shots[] = asset('images/kigali/' . basename($path));
            }
        }

        return array_values(array_unique($shots));
    }

    /** For the interface. Small: the sidebar and the sign-in card. */
    public static function url(bool $small = true): ?string
    {
        $file = $small ? self::LOGO_SM : self::LOGO;

        return is_file(public_path($file)) ? asset($file) : null;
    }

    /**
     * For a document, embedded.
     *
     * Read once per request at most - a report embeds it on every page and
     * re-reading the file each time is work for nothing.
     */
    public static function embedded(bool $small = false): ?string
    {
        static $cache = [];

        $file = $small ? self::LOGO_SM : self::LOGO;

        if (array_key_exists($file, $cache)) {
            return $cache[$file];
        }

        $path = public_path($file);

        if (! is_file($path)) {
            return $cache[$file] = null;
        }

        return $cache[$file] = 'data:image/png;base64,' . base64_encode((string) file_get_contents($path));
    }

    /**
     * The mark as a file on this machine.
     *
     * For writers that open the image themselves rather than taking it
     * inline - PhpWord reads a path, where TCPDF is happy with base64.
     * Null where the file is gone, so a caller can head its document
     * with text alone rather than a broken frame.
     */
    public static function logoPath(bool $small = false): ?string
    {
        $path = public_path($small ? self::LOGO_SM : self::LOGO);

        return is_file($path) ? $path : null;
    }

    /** The wide letterhead artwork as a file, on the same reasoning. */
    public static function letterheadPath(): ?string
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('public');

        if (! $disk->exists('branding/letterhead.png') || $disk->size('branding/letterhead.png') > 2_000_000) {
            return null;
        }

        $path = $disk->path('branding/letterhead.png');

        return is_file($path) ? $path : null;
    }

    /**
     * A signer's mark, as a URL on screen and embedded in a document.
     *
     * The same reasoning as the City's own logo: a path to this server is
     * meaningless once the file is opened on somebody else's machine, and a
     * letter that arrives with a broken image where a signature should be
     * looks forged rather than merely untidy.
     *
     * Null where the file is gone, so the caller can print the name alone
     * rather than an empty frame.
     */
    public static function signature(?string $storagePath, bool $embed = false): ?string
    {
        if (! filled($storagePath)) {
            return null;
        }

        $disk = \Illuminate\Support\Facades\Storage::disk('public');

        if (! $disk->exists($storagePath)) {
            return null;
        }

        if (! $embed) {
            return $disk->url($storagePath);
        }

        $mime = match (strtolower(pathinfo($storagePath, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'gif'         => 'image/gif',
            default       => 'image/png',
        };

        return 'data:' . $mime . ';base64,' . base64_encode($disk->get($storagePath));
    }

    /**
     * The wide letterhead artwork, where the City has supplied one.
     *
     * Kept separate from the mark: the letterhead is the full-width banner
     * used on printed stationery, and an installation may have one without
     * the other. Null where it has not been uploaded, and the caller falls
     * back to the mark and typeset text.
     */
    public static function letterhead(): ?string
    {
        $disk = \Illuminate\Support\Facades\Storage::disk('public');

        if (! $disk->exists('branding/letterhead.png') || $disk->size('branding/letterhead.png') > 2_000_000) {
            return null;
        }

        return 'data:image/png;base64,' . base64_encode($disk->get('branding/letterhead.png'));
    }
}
