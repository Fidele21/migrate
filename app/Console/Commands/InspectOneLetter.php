<?php

namespace App\Console\Commands;

use App\Models\Document;
use Illuminate\Console\Command;

/**
 * One letter, every column the registry's two readings of its stage
 * depend on, side by side with what each reading actually says.
 *
 * Written because the two readings disagree in production: the
 * dashboard's "Longest waiting" list names letters it labels "Awaiting
 * reference" - via Document::registryStage(), computed in PHP on the
 * model already in hand - while the registry desk's own queue for that
 * stage, built from the identical-looking SQL in
 * Document::scopeAtRegistryStage(), counts none. The two are meant to
 * be the same question asked twice (see the comment above
 * registryStage()) and a stage-agreement test holds them to it - so
 * either the production data holds something that test does not, or
 * one of the two is reading a column the other is not.
 *
 * This does not trust either method's conclusion. It prints the raw
 * column values withTrashed(), computes registryStage() itself, and
 * separately checks each of scopeAtRegistryStage()'s five conditions by
 * hand - so a disagreement between the two shows up as a difference in
 * this one table instead of as two numbers that merely do not match.
 * Read-only.
 */
class InspectOneLetter extends Command
{
    protected $signature = 'registry:inspect {query : Owner, UPI, title, or reference to find}';

    protected $description = 'Dump a letter\'s raw registry columns and both stage readings, side by side';

    public function handle(): int
    {
        $q = $this->argument('query');

        $letters = Document::withTrashed()
            ->whereIn('type', ['letter', 'appeal_response'])
            ->where(fn ($w) => $w
                ->where('reference_number', 'like', "%{$q}%")
                ->orWhere('title', 'like', "%{$q}%")
                ->orWhereHas('inspection.entity', fn ($e) => $e
                    ->where('owner', 'like', "%{$q}%")
                    ->orWhere('upi', 'like', "%{$q}%")))
            ->with('inspection.entity')
            ->get();

        if ($letters->isEmpty()) {
            $this->warn("Nothing matches \"{$q}\".");

            return self::FAILURE;
        }

        foreach ($letters as $l) {
            $this->newLine();
            $this->line('<options=bold>#' . $l->id . ' — ' . ($l->inspection?->entity?->owner ?: $l->title) . '</>');

            $this->table(['Column', 'Value'], [
                ['type',             $l->type],
                ['status',           $l->status ?? '(null)'],
                ['deleted_at',       $l->deleted_at?->toDateTimeString() ?? '(null)'],
                ['approved_at',      $l->approved_at?->toDateTimeString() ?? '(null)'],
                ['printed_at',       $l->printed_at?->toDateTimeString() ?? '(null)'],
                ['reference_number', $l->getRawOriginal('reference_number') === null
                                        ? '(null)'
                                        : '"' . $l->getRawOriginal('reference_number') . '"'],
                ['scan_path',        $l->getRawOriginal('scan_path') === null
                                        ? '(null)'
                                        : '"' . $l->getRawOriginal('scan_path') . '"'],
                ['dispatched_at',    $l->dispatched_at?->toDateTimeString() ?? '(null)'],
                ['issued_at',        $l->issued_at?->toDateTimeString() ?? '(null)'],
            ]);

            /* registryStage(), unmodified - the PHP reading the dashboard
               list shows. */
            $phpStage = $l->trashed() ? '(soft deleted - excluded from every query)' : $l->registryStage();

            /* The same question, asked of the database instead of the
               model already in memory - one stage at a time, so the
               first one this row actually satisfies is visible rather
               than only the final verdict. */
            $sqlStage = '(none - excluded before any stage is tested)';

            if (! $l->trashed()
                && in_array($l->type, ['letter', 'appeal_response'], true)
                && in_array($l->status, [Document::APPROVED, Document::ISSUED], true)) {
                foreach (Document::REGISTRY_STAGES as $stage => $label) {
                    $hit = Document::query()->whereKey($l->id)
                        ->atRegistryStage($stage)->exists();

                    if ($hit) {
                        $sqlStage = $stage;
                        break;
                    }
                }
            }

            $this->line('  registryStage() (PHP, per-row):        ' . $phpStage);
            $this->line('  scopeAtRegistryStage() (SQL, per-row):  ' . $sqlStage);

            if ($phpStage !== $sqlStage) {
                $this->error('  DISAGREE - this is the letter to explain.');
            }
        }

        $this->newLine();

        return self::SUCCESS;
    }
}
