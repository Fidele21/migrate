<?php

namespace App\Services;

use App\Jobs\RenderImportedLetter;
use App\Models\Document;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * An imported letter, on the screen, as the file actually reads.
 *
 * LetterFile::wording() reads a .docx back as bare paragraph text, which
 * is honest but thin: the tables, the numbered lists, the bold, the
 * letterhead and anything in an image are all dropped, and the screen has
 * to say so and send the reviewer to Word. A .doc it cannot read at all,
 * so the reviewer is told the letter "can only be read in Word" and the
 * platform holds a letter it cannot show.
 *
 * That is the wrong way round. An imported letter is still a letter the
 * City serves, approves and keeps, and a reviewer should be able to read
 * the whole of it on the screen they approve from.
 *
 * So the file is converted, by LibreOffice, to the HTML the screen shows -
 * which handles .doc as readily as .docx, and keeps the tables, the lists
 * and the formatting. The file itself is untouched and is still the
 * letter: this is a rendering of it, cached beside it, and it is thrown
 * away and made again whenever the file changes.
 *
 * Where LibreOffice is not installed this returns null throughout and the
 * screen falls back to the paragraph text it has always shown. The feature
 * is an improvement on that fallback, never a requirement for it: a letter
 * must stay readable on a machine that has no converter.
 */
final class LetterRender
{
    /** Where a rendering is kept, under the same directory as the letter. */
    private const DIR = 'letters';

    /**
     * How long the converter is given before it is killed.
     *
     * Measured rather than guessed, and the measurement was a surprise: on
     * a developer's machine LibreOffice took 15 seconds to convert a
     * two-paragraph letter, and 10 to 25 seconds across repeated runs with
     * its profile already built. It is the start that costs, not the
     * conversion, and reusing the profile barely helps.
     *
     * This was originally 10 seconds, on the assumption that a cold start
     * was a second or two. Every conversion therefore timed out and every
     * imported letter fell back to paragraph text, with the cause recorded
     * only in the log.
     *
     * Ninety seconds is slow enough never to kill work that would have
     * finished and short enough to give up on a converter that has hung.
     * It is not a page's worth of patience - nothing waits on this during a
     * request; see the queued job that calls it.
     */
    private const TIMEOUT = 90;

    /**
     * The letter as HTML, or null where it cannot be rendered.
     *
     * Null is an ordinary answer, not a failure: no converter installed,
     * no file held, a file the converter cannot read, a letter that is not
     * an import at all. Every caller falls back on the paragraph text, so
     * the distinction between "could not" and "has not" is not one the
     * screen needs to draw.
     */
    public static function html(Document $letter): ?string
    {
        if (! LetterFile::isImported($letter)) {
            return null;
        }

        if (LetterFile::path($letter) === null) {
            return null;
        }

        $cached = self::cachePath($letter);

        if ($cached !== null && Storage::disk('local')->exists($cached)) {
            return Storage::disk('local')->get($cached) ?: null;
        }

        /* Not rendered yet, and this is a page render: nothing converts
           here. LibreOffice takes ten to twenty-five seconds to start on
           the machines this was measured on, which is not a wait to put a
           reviewer through - and the screen has the paragraph text to fall
           back on meanwhile.
           So the work is queued and null returned. The next view has it. */
        self::queueFor($letter);

        return null;
    }

    /**
     * Convert now and keep the result. The job's entry point, not a page's.
     *
     * @return bool  whether there is now a rendering to show
     */
    public static function make(Document $letter): bool
    {
        if (! LetterFile::isImported($letter)) {
            return false;
        }

        $source = LetterFile::path($letter);

        if ($source === null) {
            return false;
        }

        $cached = self::cachePath($letter);

        if ($cached !== null && Storage::disk('local')->exists($cached)) {
            return true;
        }

        $html = self::convert($source);

        if ($html === null) {
            return false;
        }

        $html = self::sanitise($html);

        if ($html === null) {
            return false;
        }

        if ($cached === null) {
            /* Nothing to key a rendering on, so nothing can be kept. The
               letter still reads as paragraph text. */
            return false;
        }

        /* Previous renderings of this letter go, so a letter imported twice
           does not leave the first file's rendering on disk for ever under
           a hash nothing will ask for again. */
        self::forget($letter, keep: basename($cached));

        Storage::disk('local')->put($cached, $html);

        return true;
    }

    /**
     * Ask for this letter to be rendered, once.
     *
     * Guarded by a short-lived lock rather than a column: three reviewers
     * opening the same freshly imported letter at once would otherwise
     * queue three conversions of it, each taking LibreOffice the better
     * part of half a minute. The lock outlives the conversion, and expires
     * on its own so a job lost to a restart is asked for again rather than
     * blocked for ever.
     */
    public static function queueFor(Document $letter): void
    {
        /* Nothing to queue where there is no converter. Without this, an
           installation that has never had LibreOffice would push a job for
           every view of every imported letter, each one certain to fail,
           and the screen would look exactly the same either way. */
        if (! self::available()) {
            return;
        }

        $key = 'letter-render:' . $letter->id . ':'
             . substr((string) $letter->letter_file_hash, 0, 16);

        if (! Cache::add($key, true, now()->addMinutes(5))) {
            return;
        }

        RenderImportedLetter::dispatch($letter->id);
    }

    /** Whether a rendering can be had at all, for a screen choosing what to show. */
    public static function available(): bool
    {
        return self::binary() !== null;
    }

    /**
     * Throw away what is cached for this letter.
     *
     * Called where the held file changes - an import, or an import given
     * up - so a rendering can never outlive the file it was made from. The
     * hash in the name makes a stale rendering unreachable in any case;
     * this is what stops it sitting on disk.
     */
    public static function forget(Document $letter, ?string $keep = null): void
    {
        $dir = self::DIR . '/' . $letter->id;

        foreach (Storage::disk('local')->files($dir) as $file) {
            if (str_starts_with(basename($file), 'preview-')
                && basename($file) !== $keep) {
                Storage::disk('local')->delete($file);
            }
        }
    }

    /**
     * Where this letter's rendering is kept.
     *
     * Named for the digest of the file it was made from, so a replaced
     * file asks for a name that does not exist yet and is converted again.
     * Null where the letter carries no digest, in which case nothing is
     * cached and every view converts - correct, if slow, and it cannot
     * serve a rendering of a file that is no longer there.
     */
    private static function cachePath(Document $letter): ?string
    {
        return blank($letter->letter_file_hash)
            ? null
            : self::DIR . '/' . $letter->id . '/preview-'
                . substr((string) $letter->letter_file_hash, 0, 32) . '.html';
    }

    /**
     * Hand the file to LibreOffice and read back what it writes.
     *
     * Converted into a directory of its own, because LibreOffice names its
     * output after the input and writes any embedded images beside it: a
     * shared directory would have two letters' conversions overwriting one
     * another under the same name.
     *
     * The profile directory is forced too. Without it LibreOffice uses the
     * web server user's home, which on a server is often unwritable, and
     * it then exits without converting and without saying why.
     */
    private static function convert(string $source): ?string
    {
        $binary = self::binary();

        if ($binary === null) {
            return null;
        }

        $work = self::workspace();

        if ($work === null) {
            return null;
        }

        try {
            $process = new Process([
                $binary,
                '--headless',
                '--norestore',
                '--nolockcheck',
                '--nodefault',
                '-env:UserInstallation=' . self::fileUrl($work . '/profile'),
                '--convert-to', 'html:HTML (StarWriter)',
                '--outdir', $work,
                $source,
            ], $work);

            $process->setTimeout(self::TIMEOUT);
            $process->run();

            if (! $process->isSuccessful()) {
                report(new \RuntimeException(
                    'LibreOffice could not convert a letter: ' . $process->getErrorOutput()
                ));

                return null;
            }

            $written = glob($work . '/*.html') ?: [];

            return $written === [] ? null : (file_get_contents($written[0]) ?: null);
        } catch (ProcessTimedOutException $e) {
            report($e);

            return null;
        } catch (\Throwable $e) {
            report($e);

            return null;
        } finally {
            self::sweep($work);
        }
    }

    /**
     * A local path as the file:// URL LibreOffice's -env: switch wants.
     *
     * Windows and Linux do not agree on what goes after the scheme. A
     * Windows path carries its own drive letter, so it follows the three
     * slashes whole: file:///C:/Users/.../profile. A Linux path already
     * starts with the separator, so joining it to three slashes gives
     * file:////tmp/... - four - which LibreOffice does not read as a path
     * at all; it then falls back to the web server user's home, which on a
     * server is usually unwritable, and exits without converting and
     * without saying why.
     */
    private static function fileUrl(string $path): string
    {
        return 'file:///' . ltrim(str_replace('\\', '/', $path), '/');
    }

    /** A directory of this conversion's own, removed when it is done. */
    private static function workspace(): ?string
    {
        $work = rtrim(sys_get_temp_dir(), '/\\')
              . DIRECTORY_SEPARATOR . 'letter-render-' . bin2hex(random_bytes(8));

        return mkdir($work, 0700, true) || is_dir($work) ? $work : null;
    }

    /** Take the workspace back down, conversion or no conversion. */
    private static function sweep(?string $work): void
    {
        if ($work === null || ! is_dir($work)) {
            return;
        }

        $items = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($work, \FilesystemIterator::SKIP_DOTS),
            \RecursiveIteratorIterator::CHILD_FIRST
        );

        foreach ($items as $item) {
            $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
        }

        @rmdir($work);
    }

    /**
     * The converter, where there is one.
     *
     * Configured first, so an administrator can name an unusual path;
     * otherwise the places LibreOffice installs itself. Checked for being
     * there rather than assumed, because the fallback depends on knowing.
     */
    private static function binary(): ?string
    {
        $configured = config('letters.preview.binary');

        if (filled($configured)) {
            return is_file($configured) ? $configured : null;
        }

        foreach ((array) config('letters.preview.search', []) as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /* ==============================================================
       What is safe to put on the screen
       ============================================================== */

    /**
     * The converter's output reduced to the letter.
     *
     * LibreOffice writes a whole document - doctype, head, its own styles,
     * sometimes script - and none of that belongs inside a page that
     * already has a letterhead, a sidebar and a stylesheet of its own. So
     * the body is taken and the rest left.
     *
     * Then it is stripped. This is a file an officer uploaded, converted
     * by a tool that will faithfully carry across whatever was in it, and
     * it is about to be rendered unescaped on a screen where a Director, a
     * Senior Inspector and the Chief Inspector will read it. Script, event
     * handlers, anything that loads from off the page, and anything that
     * could reach outside the letter's own box all come out. What is left
     * is text, structure and the images the file carried inline.
     */
    private static function sanitise(string $html): ?string
    {
        $body = self::bodyOf($html);

        if ($body === null) {
            return null;
        }

        /* Elements that execute, navigate, load or frame. Taken out whole,
           with their content: nothing inside a <script> is letter text. */
        $body = preg_replace(
            '#<(script|style|iframe|object|embed|applet|form|link|meta|base)\b[^>]*>.*?</\1\s*>#is',
            '', $body
        ) ?? $body;

        $body = preg_replace(
            '#<(script|style|iframe|object|embed|applet|form|link|meta|base)\b[^>]*/?>#is',
            '', $body
        ) ?? $body;

        /* on* handlers, in either quoting style or none. */
        $body = preg_replace('#\son[a-z]+\s*=\s*"[^"]*"#i', '', $body) ?? $body;
        $body = preg_replace("#\son[a-z]+\s*=\s*'[^']*'#i", '', $body) ?? $body;
        $body = preg_replace('#\son[a-z]+\s*=\s*[^\s>]+#i', '', $body) ?? $body;

        /* javascript: and data: in anything that navigates. An inline
           image is data: too, and is wanted - so src is left alone and
           href, which only ever navigates here, is not. */
        $body = preg_replace('#\shref\s*=\s*(["\']?)\s*(?:javascript|vbscript|data)\s*:[^"\'>]*\1#i',
            ' href="#"', $body) ?? $body;

        /* An absolute image is a request to a third party made from a
           reviewer's browser the moment the letter is opened, and a letter
           the City holds should not be telling anyone when it is read. The
           inline images LibreOffice writes are untouched by this. */
        $body = preg_replace('#\ssrc\s*=\s*(["\']?)\s*(?:https?:)?//[^"\'>]*\1#i',
            ' src=""', $body) ?? $body;

        $body = trim($body);

        return $body === '' ? null : $body;
    }

    /**
     * What is between <body> and </body>, or the whole thing if it has no
     * body at all - a converter writing a fragment is not an error.
     */
    private static function bodyOf(string $html): ?string
    {
        if (trim($html) === '') {
            return null;
        }

        if (preg_match('#<body\b[^>]*>(.*)</body\s*>#is', $html, $m)) {
            return $m[1];
        }

        /* An opening tag with nothing closing it, which a truncated
           conversion can leave. Everything after it is still the letter. */
        if (preg_match('#<body\b[^>]*>(.*)$#is', $html, $m)) {
            return $m[1];
        }

        return $html;
    }
}
