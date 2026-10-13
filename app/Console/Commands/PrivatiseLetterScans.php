<?php

namespace App\Console\Commands;

use App\Models\Document;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Move scanned, signed letters off the public disk.
 *
 * A scan is the signed-and-stamped copy the Secretary uploads once the
 * Chief Inspector has approved a letter, and until now it was a public
 * file: written to storage/app/public and served straight off it, so
 * anybody holding the address could open a signed letter naming a
 * business and what it was told to do - no sign-in, no district, no
 * part in the case.
 *
 * New scans are written privately, served only through
 * LetterController::scan() after the same policy check every other
 * route to a letter already asks. This moves the ones already uploaded,
 * which is what closes the hole: leaving them where they are means every
 * scan on the platform to date stays publicly readable.
 *
 * Nothing is lost if this is never run, and nothing breaks while it
 * runs. A scan is read from whichever disk holds it - see
 * Document::scanDisk() - so the two states coexist, and this copies,
 * verifies the copy byte for byte, and only then removes the original.
 * A file it cannot verify is left alone and reported.
 */
class PrivatiseLetterScans extends Command
{
    protected $signature = 'letters:privatise-scans
                            {--dry-run : Report what would move, and change nothing}
                            {--keep : Copy to the private disk but leave the public copy in place}';

    protected $description = 'Move scanned, signed letters from the public disk to the private disk';

    public function handle(): int
    {
        $public  = Storage::disk('public');
        $private = Storage::disk('local');

        $dryRun = (bool) $this->option('dry-run');
        $keep   = (bool) $this->option('keep');

        $moved = $already = $missing = $failed = 0;

        $letters = Document::withTrashed()->whereNotNull('scan_path')->get();

        if ($letters->isEmpty()) {
            $this->info('No letters have a scanned copy recorded.');

            return self::SUCCESS;
        }

        $this->info($dryRun
            ? "Examining {$letters->count()} scans. Nothing will be changed."
            : "Moving {$letters->count()} scans to the private disk.");

        $bar = $this->output->createProgressBar($letters->count());

        foreach ($letters as $letter) {
            $bar->advance();
            $path = $letter->scan_path;

            /* Already private. Nothing to do, however many times this is
               run - which is what makes it safe to re-run after a
               partial pass. */
            if ($private->exists($path)) {
                $already++;

                /* A copy left behind on the public disk is still
                   publicly readable, so it goes unless asked to stay. */
                if (! $dryRun && ! $keep && $public->exists($path)) {
                    $public->delete($path);
                }

                continue;
            }

            if (! $public->exists($path)) {
                $missing++;
                continue;
            }

            if ($dryRun) {
                $moved++;
                continue;
            }

            $bytes = $public->get($path);

            $private->put($path, $bytes);

            /* Verified before the original is touched. A truncated copy
               that then deleted its source would destroy the one record
               that a letter was actually served. */
            if (! $private->exists($path) || $private->get($path) !== $bytes) {
                $failed++;
                $this->newLine();
                $this->warn("  could not verify the copy of {$path} - left as it was");

                continue;
            }

            if (! $keep) {
                $public->delete($path);
            }

            $moved++;
        }

        $bar->finish();
        $this->newLine(2);

        $this->table(['', 'Scans'], [
            [$dryRun ? 'Would move' : 'Moved', $moved],
            ['Already private', $already],
            ['File not on either disk', $missing],
            ['Could not be verified', $failed],
        ]);

        if ($missing > 0) {
            $this->warn("{$missing} letters point at a scan that is on neither disk. "
                . 'Those files were already gone; the records are left alone so that '
                . 'nothing is quietly deleted from the registry.');
        }

        if ($dryRun) {
            $this->info('Nothing was changed. Run without --dry-run to move them.');
        } elseif ($keep) {
            $this->warn('The public copies were kept, so those scans are still '
                . 'readable by anybody holding the address. Re-run without --keep '
                . 'once you are satisfied.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
