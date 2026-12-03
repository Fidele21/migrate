<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\DocumentTransition;
use Illuminate\Console\Command;

/**
 * Why a Letter Registry queue reads nought.
 *
 * Asked of the two middle steps - "Awaiting reference" and "Awaiting
 * signed copy" - which on the live register both stand at zero while
 * hundreds sit in Issued. There are two quite different reasons a queue
 * can be empty, and the registry screen cannot tell them apart:
 *
 *   the Secretary is keeping up, and a letter printed this morning was
 *     referenced, scanned and dispatched before anyone looked; or
 *
 *   the letters never came through the registry at all. A reviewer
 *     holding document.issue sees "Record as Issued" on an approved
 *     letter (letter/review.blade.php), and
 *     LetterWorkflowController::issue() writes the status and issued_at
 *     and no registry column whatever. That letter lands straight in
 *     Issued, carrying no reference number and no signed copy on file,
 *     and - because every earlier stage excludes a letter already
 *     called issued - it can never be reached from the registry desk
 *     again.
 *
 * The first is a desk working well. The second is a letter served on an
 * owner with no number from the register book against it and no
 * stamped copy in the archive, which is the thing the registry exists
 * to prevent.
 *
 * Which one it is, is a question about the data and not about the code,
 * so this asks the data. Read-only: it changes nothing and is safe on a
 * live host.
 */
class WhyARegistryQueueIsEmpty extends Command
{
    protected $signature = 'registry:why {--list=0 : Also list this many letters issued outside the registry}';

    protected $description = 'Report why a Letter Registry queue stands at nought';

    public function handle(): int
    {
        $registry = fn () => Document::inTheRegistry();

        $this->newLine();
        $this->line('<options=bold>The registry, stage by stage</>');
        $this->newLine();

        foreach (Document::REGISTRY_STAGES as $stage => $label) {
            $this->line(sprintf('  %-22s %s',
                $label, $registry()->atRegistryStage($stage)->count()));
        }

        /* Issued, split by the road it took. dispatched_at is written by
           SecretaryController::dispatch() and by nothing else, so it is
           the only honest mark of a letter this desk actually sent. */
        $dispatched = $registry()->atRegistryStage('issued')
            ->whereNotNull('dispatched_at')->count();

        $elsewhere = $registry()->atRegistryStage('issued')
            ->whereNull('dispatched_at')->count();

        $this->newLine();
        $this->line('<options=bold>How the issued letters were issued</>');
        $this->newLine();
        $this->line(sprintf('  %-34s %s', 'Dispatched from the registry desk', $dispatched));
        $this->line(sprintf('  %-34s %s', 'Recorded as issued elsewhere', $elsewhere));

        /* What those letters are missing. Counted over the whole issued
           queue rather than over the second group alone: a letter can
           have been dispatched from this desk and still predate the
           columns, and the question being answered is how many served
           letters have no number and no signed copy - not which button
           was pressed. */
        $noReference = $registry()->atRegistryStage('issued')
            ->where(fn ($q) => $q->whereNull('reference_number')->orWhere('reference_number', ''))
            ->count();

        $noScan = $registry()->atRegistryStage('issued')
            ->where(fn ($q) => $q->whereNull('scan_path')->orWhere('scan_path', ''))
            ->count();

        $noPrint = $registry()->atRegistryStage('issued')
            ->whereNull('printed_at')->count();

        $this->newLine();
        $this->line('<options=bold>What the issued letters carry</>');
        $this->newLine();
        $this->line(sprintf('  %-34s %s', 'Never recorded as printed', $noPrint));
        $this->line(sprintf('  %-34s %s', 'No reference number', $noReference));
        $this->line(sprintf('  %-34s %s', 'No signed copy on file', $noScan));

        /* Who pressed it. The transition row is the only record of the
           act - issue() writes no registry column to read it off. */
        if ($elsewhere > 0) {
            $ids = $registry()->atRegistryStage('issued')
                ->whereNull('dispatched_at')->pluck('id');

            $actors = DocumentTransition::whereIn('document_id', $ids)
                ->where('to_status', Document::ISSUED)
                ->with('actor')
                ->get()
                ->groupBy(fn ($t) => $t->actor?->name ?? 'unknown')
                ->map->count()
                ->sortDesc();

            $this->newLine();
            $this->line('<options=bold>Who recorded them as issued</>');
            $this->newLine();

            foreach ($actors as $name => $count) {
                $this->line(sprintf('  %-34s %s', $name, $count));
            }

            if ($actors->isEmpty()) {
                $this->line('  No transition row at all - carried in from the old system.');
            }
        }

        $this->newLine();
        $this->line('<options=bold>Reading</>');
        $this->newLine();

        if ($elsewhere === 0 && $noReference === 0) {
            $this->info('  Every issued letter came through the registry and carries a');
            $this->info('  reference. The two middle queues stand at nought because the');
            $this->info('  desk is keeping up, not because anything is broken.');
        } else {
            $this->warn(sprintf(
                '  %d of %d issued letters never passed the registry desk.',
                $elsewhere, $dispatched + $elsewhere));
            $this->warn('  They went from Approved to Issued on the reviewer\'s "Record as');
            $this->warn('  Issued" button, which writes no registry column - so they were');
            $this->warn('  never in "Awaiting reference" or "Awaiting signed copy" to be');
            $this->warn('  counted, and cannot be put back into them: every earlier stage');
            $this->warn('  excludes a letter already called issued.');
        }

        if ((int) $this->option('list') > 0) {
            $rows = $registry()->atRegistryStage('issued')
                ->whereNull('dispatched_at')
                ->with('inspection.entity')
                ->latest('issued_at')
                ->limit((int) $this->option('list'))
                ->get();

            $this->newLine();

            if ($rows->isEmpty()) {
                $this->line('  Nothing to list: no letter was issued outside the registry.');

                return self::SUCCESS;
            }

            $this->table(
                ['ID', 'Title', 'Owner', 'Reference', 'Issued'],
                $rows->map(fn ($l) => [
                    $l->id,
                    \Illuminate\Support\Str::limit($l->title, 40),
                    \Illuminate\Support\Str::limit($l->inspection?->entity?->owner ?? '—', 24),
                    $l->reference_number ?: '—',
                    $l->issued_at?->format('Y-m-d') ?? '—',
                ])->all()
            );
        }

        $this->newLine();

        return self::SUCCESS;
    }
}
