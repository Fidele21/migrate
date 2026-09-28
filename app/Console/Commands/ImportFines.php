<?php

namespace App\Console\Commands;

use App\Models\Fine;
use App\Models\FineImport;
use App\Models\User;
use App\Services\FineImporter;
use Illuminate\Console\Command;

/**
 * Loads the paper fine register from a spreadsheet.
 *
 * Reports by default and writes only when told to. Seventeen hundred rows
 * is too many to check by eye and too many to load hopefully, so the report
 * comes first: which premises were matched, which faults the schedule
 * recognises, and every row whose figure disagrees with what the schedule
 * prescribes.
 *
 * A command rather than an upload for the first load: seventeen hundred
 * rows means several thousand inserts, which through a web request risks a
 * timeout halfway. The smaller monthly files can go through the browser.
 */
class ImportFines extends Command
{
    protected $signature = 'fines:import
        {file : Path to the CSV exported from the sheet}
        {--commit : Write the fines. Without this nothing is changed}
        {--as= : Email of the officer to record the import against}
        {--due=letter_plus_week : letter_plus_week (issued date + 7 days), import_plus, or none}
        {--confirmed : Load them already owed, skipping review in the browser}
        {--note= : A note kept with the batch}';

    protected $description = 'Load fines recorded on paper from a CSV, reporting first';

    public function handle(FineImporter $importer): int
    {
        $path = $this->argument('file');

        if (! is_readable($path)) {
            $this->error("Cannot read {$path}");

            return self::FAILURE;
        }

        if ($previous = FineImport::alreadyLoaded($path)) {
            $this->warn('This exact file was already loaded on '
                . $previous->created_at->format('j M Y H:i')
                . ' as batch ' . $previous->id . ', creating ' . $previous->fines_created . ' fines.');

            if ($this->option('commit') && ! $this->confirm('Load it again anyway?', false)) {
                return self::FAILURE;
            }
        }

        $report = $importer->preview($path);

        $this->reportOn($report);

        if (! $this->option('commit')) {
            $this->newLine();
            $this->line('Nothing was written. Add --commit to load these fines.');

            return self::SUCCESS;
        }

        $actor = $this->actor();

        if (! $actor) {
            return self::FAILURE;
        }

        if ($report['fines_created'] === 0) {
            $this->error('No row can be loaded. Nothing to do.');

            return self::FAILURE;
        }

        $arriveAs = $this->option('confirmed') ? Fine::CONFIRMED : Fine::PROPOSED;

        $this->newLine();
        $this->warn('About to create ' . $report['fines_created'] . ' '
            . $arriveAs . ' fines totalling '
            . number_format($report['total_amount']) . ' RWF, against ' . $actor->name . '.');

        $this->warn($arriveAs === Fine::CONFIRMED
            ? 'Confirmed means the Recovery Officer will begin collecting them at once.'
            : 'Proposed means nothing is owed yet: review them in the browser, then confirm.');

        if (! $this->confirm('Go ahead?', false)) {
            $this->line('Stopped. Nothing was written.');

            return self::FAILURE;
        }

        $batch = $importer->import($path, $actor, [
            'due_rule' => $this->option('due'),
            'note'     => $this->option('note'),
            'status'   => $arriveAs,
        ]);

        $this->newLine();
        $this->info('Loaded as batch ' . $batch->id . '.');
        $this->table(['', ''], [
            ['Fines created',    number_format($batch->fines_created)],
            ['Premises created', number_format($batch->entities_created)],
            ['Rows skipped',     number_format($batch->rows_skipped)],
            ['Total',            number_format($batch->total_amount) . ' RWF'],
        ]);

        return self::SUCCESS;
    }

    private function actor(): ?User
    {
        $email = $this->option('as');

        if (! $email) {
            $this->error('Say who is loading these, with --as=email. Every fine records who raised it.');

            return null;
        }

        $user = User::where('email', $email)->first();

        if (! $user) {
            $this->error("No account with the address {$email}.");

            return null;
        }

        return $user;
    }

    private function reportOn(array $r): void
    {
        $this->newLine();
        $this->info('What this file holds');
        $this->table(['', ''], [
            ['Rows read',              number_format($r['rows_read'])],
            ['Fines that would load',  number_format($r['fines_created'])],
            ['Rows that cannot',       number_format(count($r['problems']))],
            ['Repeated rows',          number_format($r['duplicates'])],
            ['Rows with a letter ref', number_format($r['matched_letters'])],
            ['Rows on several faults',  number_format($r['multi_fault'])],
            ['Action but no money',     number_format($r['no_amount'])],
            ['Figures not trusted',     number_format(count($r['suspect_amounts']))],
            ['Total',                  number_format($r['total_amount']) . ' RWF'],
        ]);

        if ($r['unmatched_faults']) {
            $this->newLine();
            $this->warn('Fault text the schedule does not recognise. These rows load, but with no');
            $this->warn('fault attached, so the register cannot price or explain them:');
            $rows = [];
            arsort($r['unmatched_faults']);
            foreach (array_slice($r['unmatched_faults'], 0, 15, true) as $text => $count) {
                $rows[] = [$count, \Illuminate\Support\Str::limit($text, 80)];
            }
            $this->table(['Rows', 'Text in the sheet'], $rows);

            if (count($r['unmatched_faults']) > 15) {
                $this->line('  ...and ' . (count($r['unmatched_faults']) - 15) . ' more.');
            }
        }

        if ($r['amount_disputes']) {
            $this->newLine();
            $this->warn('Figures that disagree with the sanction schedule (' . count($r['amount_disputes']) . ').');
            $this->warn('The sheet figure is what would be loaded, because that is what was served:');
            $rows = [];
            foreach (array_slice($r['amount_disputes'], 0, 15) as $d) {
                $rows[] = [
                    $d['line'], $d['upi'] ?: '—', $d['category'] ?: '—',
                    number_format($d['sheet']), number_format($d['schedule']),
                ];
            }
            $this->table(['Line', 'UPI', 'Category', 'Sheet', 'Schedule'], $rows);

            if (count($r['amount_disputes']) > 15) {
                $this->line('  ...and ' . (count($r['amount_disputes']) - 15) . ' more.');
            }
        }

        if ($r['suspect_amounts']) {
            $this->newLine();
            $this->error('Figures that cannot be read, so these rows are refused. Correct them in the');
            $this->error('sheet and load again — guessing what was meant would charge the wrong amount:');
            $rows = [];
            foreach (array_slice($r['suspect_amounts'], 0, 15) as $x) {
                $rows[] = [$x['line'], $x['upi'] ?: '—', $x['raw']];
            }
            $this->table(['Line', 'UPI', 'In the sheet'], $rows);
        }

        if ($r['no_amount']) {
            $this->newLine();
            $this->line($r['no_amount'] . ' rows record an action with no money owed — a building');
            $this->line('ordered removed, works stopped. They are enforcement history rather than');
            $this->line('debts, so they are not loaded into the fine register.');
        }

        if ($r['problems']) {
            $this->newLine();
            $this->error('Rows that cannot be loaded (' . count($r['problems']) . '):');
            $rows = [];
            foreach (array_slice($r['problems'], 0, 20) as $p) {
                $rows[] = [$p['line'], $p['upi'] ?: '—', $p['reason']];
            }
            $this->table(['Line', 'UPI', 'Why'], $rows);

            if (count($r['problems']) > 20) {
                $this->line('  ...and ' . (count($r['problems']) - 20) . ' more.');
            }
        }
    }
}
