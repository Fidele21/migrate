<?php

namespace App\Console\Commands;

use App\Models\Document;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Find a letter that was printed and then disappeared.
 *
 * The desk reported a narrower symptom than an empty queue: a letter
 * marked printed should surface in "Awaiting reference" next, and some
 * do not - not there, and not in any of the other four stages either.
 *
 * scopeAtRegistryStage() only ever sees what scopeInTheRegistry() hands
 * it first: type in ('letter','appeal_response') and status in
 * ('approved','issued'). A letter that still satisfies the five-column
 * test for 'reference' - printed, no reference number yet, not issued -
 * but has left that type/status pair, or been soft deleted, matches
 * none of the five stages. It is not slow. It is gone from every count
 * on the desk, while the row itself still sits in the table.
 *
 * This looks past scopeInTheRegistry() with withTrashed() to find rows
 * exactly like that, and says which of the three gates is holding each
 * one out: soft deleted, wrong status, or wrong type. Read-only.
 */
class FindLettersLostFromTheRegistry extends Command
{
    protected $signature = 'registry:lost
                            {--list=20 : How many to show per cause}
                            {--search= : Narrow to a reference, title, or owner}';

    protected $description = 'Find printed letters that have dropped out of every registry stage';

    public function handle(): int
    {
        $base = fn () => Document::withTrashed()
            ->whereNotNull('printed_at')
            ->where(fn ($q) => $q->whereNull('reference_number')->orWhere('reference_number', ''))
            ->when($this->option('search'), fn ($q, $v) => $q->where(fn ($w) => $w
                ->where('reference_number', 'like', "%{$v}%")
                ->orWhere('title', 'like', "%{$v}%")
                ->orWhereHas('inspection.entity', fn ($e) => $e
                    ->where('owner', 'like', "%{$v}%")
                    ->orWhere('upi', 'like', "%{$v}%"))));

        $deleted = $base()->whereNotNull('deleted_at');

        /* Two separate queries rather than one OR, because the two
           gates - type and status - want to be reported apart: a letter
           outside ('letter','appeal_response') was never a letter the
           registry owns, which is a different fault from one that was
           and fell out of ('approved','issued') afterwards. */
        $wrongType = $base()->whereNull('deleted_at')
            ->whereNotIn('type', ['letter', 'appeal_response']);

        $wrongStage = $base()->whereNull('deleted_at')
            ->whereIn('type', ['letter', 'appeal_response'])
            ->whereNotIn('status', [Document::APPROVED, Document::ISSUED]);

        $this->newLine();
        $this->line('<options=bold>Printed letters with no reference number, by why they are hidden</>');
        $this->newLine();
        $this->line(sprintf('  %-34s %s', 'Soft deleted', $deleted->count()));
        $this->line(sprintf('  %-34s %s', 'Wrong type (not letter/appeal_response)', $wrongType->count()));
        $this->line(sprintf('  %-34s %s', 'Wrong status (not approved/issued)', $wrongStage->count()));

        $groups = [
            'Soft deleted'  => $deleted,
            'Wrong type'    => $wrongType,
            'Wrong status'  => $wrongStage,
        ];

        $limit = (int) $this->option('list');

        foreach ($groups as $label => $query) {
            $rows = $query->with('inspection.entity')->latest('printed_at')->limit($limit)->get();

            if ($rows->isEmpty()) {
                continue;
            }

            $this->newLine();
            $this->line("<options=bold>{$label}</>");
            $this->newLine();

            $this->table(
                ['ID', 'Title', 'Owner', 'Type', 'Status', 'Printed', 'Deleted'],
                $rows->map(fn ($l) => [
                    $l->id,
                    Str::limit($l->title, 36),
                    Str::limit($l->inspection?->entity?->owner ?? '—', 20),
                    $l->type,
                    $l->status ?? '—',
                    $l->printed_at?->format('Y-m-d') ?? '—',
                    $l->deleted_at?->format('Y-m-d') ?? '—',
                ])->all()
            );
        }

        if ($deleted->count() + $wrongType->count() + $wrongStage->count() === 0) {
            $this->newLine();
            $this->info('  No printed, unreferenced letter sits outside the registry\'s own');
            $this->info('  scope. If one is still missing from the screen, it is not this -');
            $this->info('  check the district filter, and whether its printed_at really is set.');
        }

        $this->newLine();

        return self::SUCCESS;
    }
}
