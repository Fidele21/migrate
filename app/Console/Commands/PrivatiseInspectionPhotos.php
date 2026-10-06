<?php

namespace App\Console\Commands;

use App\Models\InspectionPhoto;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Move inspection photographs off the public disk.
 *
 * A photograph is evidence of what was found at a premises, and until now
 * it was a public file: written to storage/app/public and served straight
 * off it by the web server, so anybody holding the address could open one
 * without signing in, without covering the district and without having had
 * any part in the inspection.
 *
 * New photographs are written privately. This moves the ones already
 * taken, which is what closes the hole: leaving them where they are means
 * every photograph on the platform to date stays publicly readable.
 *
 * Nothing is lost if this is never run, and nothing breaks while it runs.
 * A photograph is read from whichever disk holds it, so the two states
 * coexist - and this copies, verifies the copy byte for byte, and only
 * then removes the original. A file it cannot verify is left alone and
 * reported.
 */
class PrivatiseInspectionPhotos extends Command
{
    protected $signature = 'photos:privatise
                            {--dry-run : Report what would move, and change nothing}
                            {--keep : Copy to the private disk but leave the public copy in place}';

    protected $description = 'Move inspection photographs from the public disk to the private disk';

    public function handle(): int
    {
        $public  = Storage::disk(InspectionPhoto::LEGACY_DISK);
        $private = Storage::disk(InspectionPhoto::PRIVATE_DISK);

        $dryRun = (bool) $this->option('dry-run');
        $keep   = (bool) $this->option('keep');

        $moved = $already = $missing = $failed = 0;

        $total = InspectionPhoto::count();

        if ($total === 0) {
            $this->info('No inspection photographs are recorded.');

            return self::SUCCESS;
        }

        $this->info($dryRun
            ? "Examining {$total} photographs. Nothing will be changed."
            : "Moving {$total} photographs to the private disk.");

        $bar = $this->output->createProgressBar($total);

        InspectionPhoto::query()->chunkById(200, function ($photos) use (
            $public, $private, $dryRun, $keep, $bar,
            &$moved, &$already, &$missing, &$failed
        ) {
            foreach ($photos as $photo) {
                $bar->advance();

                /* Already private. Nothing to do, however many times this
                   is run - which is what makes it safe to re-run after a
                   partial pass. */
                if ($private->exists($photo->path)) {
                    $already++;

                    /* A copy left behind on the public disk is still
                       publicly readable, so it goes unless asked to stay. */
                    if (! $dryRun && ! $keep && $public->exists($photo->path)) {
                        $public->delete($photo->path);
                    }

                    continue;
                }

                if (! $public->exists($photo->path)) {
                    $missing++;
                    continue;
                }

                if ($dryRun) {
                    $moved++;
                    continue;
                }

                $bytes = $public->get($photo->path);

                $private->put($photo->path, $bytes);

                /* Verified before the original is touched. A truncated
                   copy that then deleted its source would destroy
                   evidence, and a photograph is not something to lose to
                   a full disk. */
                if (! $private->exists($photo->path)
                    || $private->get($photo->path) !== $bytes) {
                    $failed++;
                    $this->newLine();
                    $this->warn("  could not verify the copy of {$photo->path} - left as it was");

                    continue;
                }

                if (! $keep) {
                    $public->delete($photo->path);
                }

                $moved++;
            }
        });

        $bar->finish();
        $this->newLine(2);

        $this->table(['', 'Photographs'], [
            [$dryRun ? 'Would move' : 'Moved', $moved],
            ['Already private', $already],
            ['File not on either disk', $missing],
            ['Could not be verified', $failed],
        ]);

        if ($missing > 0) {
            $this->warn("{$missing} records point at a file that is on neither disk. "
                . 'Those photographs were already gone; the records are left alone '
                . 'so that nothing is quietly deleted from the register.');
        }

        if ($dryRun) {
            $this->info('Nothing was changed. Run without --dry-run to move them.');
        } elseif ($keep) {
            $this->warn('The public copies were kept, so those photographs are still '
                . 'readable by anybody holding the address. Re-run without --keep '
                . 'once you are satisfied.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
