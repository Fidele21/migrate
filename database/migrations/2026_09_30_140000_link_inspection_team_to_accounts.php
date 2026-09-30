<?php

use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Link team members to the accounts they belong to.
 *
 * A team row records who attended an inspection, and it was only ever storing
 * a typed name. The consequences ran further than they look:
 *
 *   the report screen told an officer "No account — cannot sign" beside their
 *   own name, when in fact they could
 *
 *   signatureProgress() counts only linked rows, so with 27 of 589 linked it
 *   believed almost every report had nobody outstanding - which made the
 *   Director-signs-last rule inert, letting a report be sealed before a
 *   single inspector had signed it
 *
 *   an inbox and an email asking somebody to sign have nobody to address
 *
 * 352 of the 562 unlinked rows carry a name that matches an account exactly.
 * They are linked here. The rest name people with no account - contractors,
 * representatives of other institutions - and are left as they are, which is
 * a fact about them rather than a failure of matching.
 *
 * Matching is deliberately narrow. Names are compared with case and spacing
 * normalised, and a reordered name ("Emmanuel NSABIMANA" against the account
 * "NSABIMANA Emmanuel") only when the same words match exactly one account.
 * Linking the wrong account would let somebody sign for work they never did,
 * which is worse than leaving a row unlinked.
 */
return new class extends Migration
{
    public function up(): void
    {
        $accounts = User::query()->get(['id', 'name']);

        $byExact  = [];
        $bySorted = [];

        foreach ($accounts as $account) {
            $exact = $this->normalise($account->name);

            if ($exact === '') {
                continue;
            }

            $byExact[$exact][]  = $account->id;
            $bySorted[$this->sorted($account->name)][] = $account->id;
        }

        $linked = 0;

        foreach (DB::table('inspection_team')->whereNull('user_id')->get() as $row) {
            $id = $this->resolve($row->name, $byExact, $bySorted);

            if ($id === null) {
                continue;
            }

            DB::table('inspection_team')->where('id', $row->id)->update(['user_id' => $id]);
            $linked++;
        }

        if ($linked > 0 && app()->runningInConsole()) {
            echo "  Linked {$linked} team members to their accounts.\n";
        }
    }

    /**
     * There is no down().
     *
     * Unlinking would restore a state in which the platform cannot tell who
     * may sign, and nothing else depends on these rows having been null.
     */
    public function down(): void
    {
    }

    /** @param array<string, array<int>> $byExact @param array<string, array<int>> $bySorted */
    private function resolve(?string $name, array $byExact, array $bySorted): ?int
    {
        $exact = $this->normalise((string) $name);

        if ($exact === '') {
            return null;
        }

        if (isset($byExact[$exact]) && count($byExact[$exact]) === 1) {
            return $byExact[$exact][0];
        }

        $sorted = $this->sorted((string) $name);

        /* Only where the words identify exactly one account. Two officers
           sharing a name would both match, and guessing between them is
           precisely the mistake worth avoiding. */
        if (isset($bySorted[$sorted]) && count($bySorted[$sorted]) === 1) {
            return $bySorted[$sorted][0];
        }

        return null;
    }

    private function normalise(string $name): string
    {
        return trim(mb_strtolower(preg_replace('/\s+/', ' ', $name) ?? ''));
    }

    private function sorted(string $name): string
    {
        $words = array_filter(explode(' ', $this->normalise($name)));
        sort($words);

        return implode(' ', $words);
    }
};
