<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Matching typed team names to the accounts they belong to.
 *
 * A team row records who attended an inspection. Where the name was typed -
 * because that officer had no account at the time, or because the form was
 * filled in before they were enrolled - the row carries a name and no
 * account, and the platform then cannot tell that the person named is an
 * officer who may sign. The count of officers still to sign cannot see them,
 * so a report can be approved while somebody named on it has not signed.
 *
 * Accounts are created all the time, so this is not a one-off. It is written
 * to be run again whenever officers are enrolled, and to change nothing until
 * it is told to.
 *
 * Matching is deliberately narrow, because the cost of being wrong is not
 * symmetrical: an unlinked row is an inconvenience, while a row linked to the
 * wrong account lets somebody sign for work they never did. So a name is
 * linked only when it identifies exactly one account.
 */
class TeamAccountLinker
{
    /**
     * Work out what would be linked. Changes nothing.
     *
     * @return array{
     *   link: Collection<int, array{id:int,name:string,user_id:int,account:string,how:string,inspection_id:int}>,
     *   ambiguous: Collection<int, array{name:string,rows:int,accounts:Collection<int,User>}>,
     *   unknown: Collection<int, array{name:string,rows:int}>,
     *   linked_already: int,
     *   total: int,
     * }
     */
    public function preview(): array
    {
        $accounts = User::query()->get(['id', 'name', 'email', 'is_active']);

        $byExact  = $accounts->groupBy(fn ($u) => $this->normalise($u->name));
        $bySorted = $accounts->groupBy(fn ($u) => $this->sorted($u->name));

        $link      = collect();
        $ambiguous = collect();
        $unknown   = collect();

        foreach (DB::table('inspection_team')->whereNull('user_id')->get() as $row) {
            $name = (string) $row->name;

            $exact  = $this->normalise($name);
            $sorted = $this->sorted($name);

            if ($exact === '') {
                continue;
            }

            /* The name as written, then the same words in another order -
               "Emmanuel NSABIMANA" against the account "NSABIMANA Emmanuel".
               Either way it must point at exactly one account. */
            $matches = $byExact->get($exact) ?? $bySorted->get($sorted) ?? collect();
            $how     = $byExact->has($exact) ? 'name' : 'name, reordered';

            if ($matches->count() === 1) {
                $link->push([
                    'id'            => $row->id,
                    'inspection_id' => $row->inspection_id,
                    'name'          => $name,
                    'user_id'       => $matches->first()->id,
                    'account'       => $matches->first()->email,
                    'how'           => $how,
                ]);

                continue;
            }

            if ($matches->count() > 1) {
                $ambiguous->push(['name' => $name, 'accounts' => $matches]);

                continue;
            }

            $unknown->push(['name' => $name]);
        }

        return [
            'link'      => $link,
            /* Grouped, because the same name recurs across many inspections
               and a list of 40 identical lines tells nobody anything. */
            'ambiguous' => $this->group($ambiguous),
            'unknown'   => $this->group($unknown),
            'linked_already' => DB::table('inspection_team')->whereNotNull('user_id')->count(),
            'total'          => DB::table('inspection_team')->count(),
        ];
    }

    /**
     * Apply what preview() found, and nothing else.
     *
     * Only rows that are still unlinked are touched, so running it twice
     * changes nothing the second time, and a row somebody has since corrected
     * by hand is left alone.
     *
     * @param  Collection<int, array{id:int,user_id:int}>  $link
     * @return int  rows linked
     */
    public function apply(Collection $link): int
    {
        $done = 0;

        DB::transaction(function () use ($link, &$done) {
            foreach ($link as $row) {
                $done += DB::table('inspection_team')
                    ->where('id', $row['id'])
                    ->whereNull('user_id')
                    ->update(['user_id' => $row['user_id']]);
            }
        });

        return $done;
    }

    /**
     * Link every unlinked row carrying this name to a named account.
     *
     * For the cases no rule should decide: "BIMENYIMANA Erneste" and
     * "BIMENYIMANA Ernest" are one officer, and only somebody who knows the
     * unit can say so. Matching that automatically would mean accepting names
     * that differ by a letter, and two Rwandan surnames can differ by a letter
     * and belong to two people.
     *
     * Compared on the normalised name, so one instruction covers the same
     * misspelling however it was capitalised or spaced.
     *
     * @return array{rows: int, matched: Collection<int, object>}
     */
    public function rowsNamed(string $name): Collection
    {
        $target = $this->normalise($name);

        return DB::table('inspection_team')
            ->whereNull('user_id')
            ->get()
            ->filter(fn ($row) => $this->normalise((string) $row->name) === $target)
            ->values();
    }

    /**
     * Apply a name told to us rather than worked out.
     *
     * @param  Collection<int, object>  $rows
     */
    public function linkTo(Collection $rows, User $account): int
    {
        $done = 0;

        DB::transaction(function () use ($rows, $account, &$done) {
            foreach ($rows as $row) {
                $done += DB::table('inspection_team')
                    ->where('id', $row->id)
                    ->whereNull('user_id')
                    ->update(['user_id' => $account->id]);
            }
        });

        return $done;
    }

    /** @return Collection<int, array{name:string,rows:int,accounts:mixed}> */
    private function group(Collection $rows): Collection
    {
        return $rows->groupBy('name')
            ->map(fn ($group, $name) => [
                'name'     => $name,
                'rows'     => $group->count(),
                'accounts' => $group->first()['accounts'] ?? collect(),
            ])
            ->sortByDesc('rows')
            ->values();
    }

    /**
     * Titles written before a name, which are not part of it.
     *
     * "Eng. IGIHOZO Honorine" and "IGIHOZO Honorine" are one officer, and on
     * the live platform that difference alone stranded 47 team rows. Only
     * titles actually seen in the register are listed: inventing a longer
     * list would widen what the matcher accepts for no gain.
     *
     * Police ranks are here because the register uses them, not because those
     * officers are expected to have accounts - most do not, and stripping the
     * rank simply lets the name be judged on its own.
     */
    private const TITLES = [
        'eng', 'engineer', 'dr', 'prof', 'mr', 'mrs', 'ms', 'miss', 'hon',
        'sgt', 'cpl', 'insp', 'aip', 'cip', 'ssp', 'asp',
    ];

    /**
     * A name reduced to what identifies the person.
     *
     * Case, spacing, accents and a leading title are all ways the same name
     * gets written by different people on different days. None of them makes
     * it a different officer, and each of them was keeping real officers
     * unlinked: the accent in "MUKAMARIZA AIMÉE" alone accounted for 15 rows.
     *
     * What this does not do is guess. Two names that reduce to the same thing
     * still only link when exactly one account carries it.
     */
    private function normalise(string $name): string
    {
        $flat = mb_strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? ''));

        /* É and E are the same letter for this purpose. Str::ascii carries a
           transliteration table, where iconv depends on the machine's locale
           and quietly does nothing on some of them. */
        $flat = mb_strtolower(\Illuminate\Support\Str::ascii($flat));

        /* A title must be followed by a dot or a space, or "Engelbert" would
           lose its first three letters. */
        $titles = implode('|', self::TITLES);

        $flat = preg_replace('/^(' . $titles . ')(\.|\s)+\s*/', '', $flat) ?? $flat;

        return trim(preg_replace('/\s+/', ' ', $flat) ?? '');
    }

    private function sorted(string $name): string
    {
        $words = array_values(array_filter(explode(' ', $this->normalise($name))));
        sort($words);

        return implode(' ', $words);
    }
}
