<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\TeamAccountLinker;
use Illuminate\Console\Command;

/**
 * Link one typed name to one account, on somebody's say-so.
 *
 * team:link-accounts handles the names that differ only in how they were
 * written - case, spacing, accents, a title, the word order. What it will not
 * do is accept a name spelled differently: "BIMENYIMANA Erneste" against the
 * account "BIMENYIMANA Ernest". Matching those automatically would mean
 * accepting any two names a letter apart, and two Rwandan surnames can be a
 * letter apart and belong to two people.
 *
 * So the judgement is left to somebody who knows the unit, and this is how
 * they record it. One name, one account, stated deliberately, with the rows
 * counted first.
 */
class LinkTeamName extends Command
{
    protected $signature = 'team:link-name
        {name : The name as typed on the team, in quotes}
        {account : The officer\'s e-mail address}
        {--commit : Write the links. Without this nothing is changed}';

    protected $description = 'Link a misspelled team name to an officer account';

    public function handle(TeamAccountLinker $linker): int
    {
        $name  = (string) $this->argument('name');
        $email = (string) $this->argument('account');

        $account = User::where('email', $email)->first();

        if (! $account) {
            $this->error("No account with the address {$email}.");

            return self::FAILURE;
        }

        $rows = $linker->rowsNamed($name);

        if ($rows->isEmpty()) {
            $this->warn("No unlinked team rows are named \"{$name}\".");
            $this->line('Either the name is spelled differently on the rows, or they are');
            $this->line('already linked. team:link-accounts lists what is left.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->info('Rows named "' . $name . '"');
        $this->table(['', ''], [
            ['Unlinked rows', $rows->count()],
            ['Would link to', $account->name . '  <' . $account->email . '>'],
            ['Account status', $account->is_active ? 'active' : 'INACTIVE'],
        ]);

        /* Named rather than counted: one wrong instruction here attaches
           somebody's signature rights to another officer's work, and the
           inspections are the way to notice. */
        $this->line('Inspections affected: '
            . $rows->pluck('inspection_id')->unique()->sort()->implode(', '));

        if (! $this->option('commit')) {
            $this->newLine();
            $this->line('Nothing was written. Add --commit to link these.');

            return self::SUCCESS;
        }

        $this->newLine();
        $this->warn('This says the person named on those rows is ' . $account->name . '.');
        $this->warn('It makes them entitled to sign the reports for those inspections.');

        if (! $this->confirm('Link ' . $rows->count() . ' rows to ' . $account->name . '?', false)) {
            $this->line('Stopped. Nothing was written.');

            return self::FAILURE;
        }

        $done = $linker->linkTo($rows, $account);

        $this->info('Linked ' . $done . ' ' . \Illuminate\Support\Str::plural('row', $done)
            . ' to ' . $account->name . '.');

        return self::SUCCESS;
    }
}
