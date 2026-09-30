<?php

namespace App\Console\Commands;

use App\Services\TeamAccountLinker;
use Illuminate\Console\Command;

/**
 * Link typed team names to the accounts they belong to.
 *
 * Run it after enrolling officers. A name typed into a team before that
 * person had an account leaves a row the platform cannot connect to anybody,
 * and an officer it cannot connect to is one it cannot count as owing a
 * signature - so a report can be approved while somebody named on it has not
 * signed.
 *
 * Reports by default and writes only when told to, because it changes who is
 * entitled to sign documents that have already been issued.
 */
class LinkTeamAccounts extends Command
{
    protected $signature = 'team:link-accounts
        {--commit : Write the links. Without this nothing is changed}';

    protected $description = 'Match typed inspection team names to officer accounts';

    public function handle(TeamAccountLinker $linker): int
    {
        $report = $linker->preview();

        $this->newLine();
        $this->info('Inspection team rows');
        $this->table(['', ''], [
            ['Total',                 number_format($report['total'])],
            ['Already linked',        number_format($report['linked_already'])],
            ['Would be linked now',   number_format($report['link']->count())],
            ['Name shared by several accounts', number_format($report['ambiguous']->sum('rows'))],
            ['No account of that name',         number_format($report['unknown']->sum('rows'))],
        ]);

        if ($report['link']->isNotEmpty()) {
            $this->newLine();
            $this->info('To be linked');

            $rows = $report['link']
                ->groupBy('name')
                ->map(fn ($g, $name) => [$name, $g->first()['account'], $g->count(), $g->first()['how']])
                ->values()
                ->all();

            $this->table(['Name on the team', 'Account', 'Rows', 'Matched by'], $rows);
        }

        if ($report['ambiguous']->isNotEmpty()) {
            $this->newLine();
            $this->warn('Left alone — more than one account carries this name, and guessing');
            $this->warn('between them would let somebody sign for work they never did:');

            foreach ($report['ambiguous'] as $case) {
                $this->line('  ' . $case['name'] . '  (' . $case['rows'] . ' '
                    . \Illuminate\Support\Str::plural('row', $case['rows']) . ')');

                foreach ($case['accounts'] as $account) {
                    $this->line('      #' . $account->id . '  ' . $account->email
                        . ($account->is_active ? '' : '  [inactive]'));
                }
            }

            $this->line('  Rename or deactivate the accounts that should not match, then run again.');
        }

        if ($report['unknown']->isNotEmpty()) {
            $this->newLine();
            $this->line('No account of that name (' . $report['unknown']->count()
                . ' distinct, ' . $report['unknown']->sum('rows') . ' rows). These are mostly');
            $this->line('people from outside the City — Police, REMA, contractors — who attended');
            $this->line('but do not sign. Showing the ten most frequent:');

            foreach ($report['unknown']->take(10) as $case) {
                $this->line('  ' . str_pad((string) $case['rows'], 4, ' ', STR_PAD_LEFT)
                    . '  ' . $case['name']);
            }
        }

        if ($report['link']->isEmpty()) {
            $this->newLine();
            $this->info('Nothing to link.');

            return self::SUCCESS;
        }

        if (! $this->option('commit')) {
            $this->newLine();
            $this->line('Nothing was written. Add --commit to link these.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->warn('Linking changes who the platform treats as entitled to sign, including on');
        $this->warn('reports already issued.');

        if (! $this->confirm('Link ' . $report['link']->count() . ' rows?', false)) {
            $this->line('Stopped. Nothing was written.');

            return self::FAILURE;
        }

        $done = $linker->apply($report['link']);

        $this->newLine();
        $this->info('Linked ' . number_format($done) . ' team '
            . \Illuminate\Support\Str::plural('row', $done) . '.');

        return self::SUCCESS;
    }
}
