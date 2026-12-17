<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DirectorMarks;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * A Director's review marking, in full.
 *
 * Two readers, one screen. mine() is what the card on My Box opens -
 * the Director reading their own. show() is what the Monitor screen's
 * Directors panel opens, for the offices above them. The screen itself
 * is the same either way because the question is: every review given,
 * when the report arrived, the hour it was owed by, when it was closed
 * and what that one review scored. Only the voice changes, which the
 * view takes as $mine.
 *
 * It is the detail behind a percentage, which is the point of having
 * it - neither a Director checking their own figure nor a Chief
 * Inspector reading theirs should have to take it on faith.
 *
 * Every figure on either screen opens this one narrowed to exactly what
 * it counted - see SETS. A Senior Inspector who reads "4 late" wants
 * those four reports, not a table of ninety with four of them in it,
 * and the figure that says four is the obvious thing to click.
 */
class DirectorMarkController extends Controller
{
    /**
     * The sets a figure can open, and what each one narrows to.
     *
     * The key is what travels in the query string, so it is short and
     * stable; the label is what the screen says it is showing. 'all' is
     * the whole marking and is what the screen opens as.
     *
     * Each set answers exactly one figure on the Monitor panel and one
     * tile on this screen, which is what keeps a number and the table
     * it opens from ever disagreeing: there is one list, narrowed, not
     * a second query written to match.
     */
    public const SETS = [
        'all'     => 'Every review',
        'ontime'  => 'Reviewed on time',
        'late'    => 'Reviewed late',
        'waiting' => 'Still waiting',
        'overdue' => 'Past one o\'clock',
    ];

    /** The reader's own marking. */
    public function mine(Request $request)
    {
        /** @var User $user */
        $user = auth()->user();

        abort_unless($user->can('report.approve'), 403,
            'This marking is of the reviews an office closes on reports sent up for sealing, '
            . 'which is not work this account does.');

        return $this->render($user, true, $request);
    }

    /**
     * One Director's marking, read by an office above them.
     *
     * Scoped the way the Monitor screen itself is: whoever oversees
     * Directors at all - User::supervisesDirectors() - and, for a
     * district-bound reader, only their own district's. A Director is
     * not among them; theirs is mine() above, and another district's
     * Director is a peer rather than a supervisor.
     */
    public function show(Request $request, User $director)
    {
        /** @var User $user */
        $user = auth()->user();

        abort_unless($user->supervisesDirectors(), 403,
            "A Director's review marking is read by the offices above them. "
            . 'Your own is on My Box.');

        abort_unless($director->hasRole('Director of Inspection'), 404);

        abort_unless($user->isCityWide() || $user->district_id === $director->district_id, 403,
            'This Director is outside the district you cover.');

        return $this->render($director, false, $request);
    }

    private function render(User $director, bool $mine, Request $request)
    {
        $mark = DirectorMarks::forDirector($director);

        /* An unknown set is read as the whole marking rather than as an
           error: a stale bookmark or a hand-edited address should show
           the marking, not a page saying it could not. */
        $set = $request->query('set');
        $set = isset(self::SETS[$set]) ? $set : 'all';

        return view('staff.director', [
            'director' => $director,
            'mine'     => $mine,
            'mark'     => $mark,
            'set'      => $set,
            'sets'     => self::SETS,
            'reviews'  => $this->narrowReviews($mark['reviews'], $set),
            'waiting'  => $this->narrowWaiting($mark['pending'], $set),
            /* Whether each table is this set's business at all. A set
               that asks about reviews already closed has nothing to say
               about what is still waiting, and an empty table under a
               live heading reads as a fault in the page rather than as
               an answer. */
            'showsReviews' => in_array($set, ['all', 'ontime', 'late'], true),
            'showsWaiting' => in_array($set, ['all', 'waiting', 'overdue'], true),
        ]);
    }

    /** @param  Collection<int, array<string, mixed>>  $reviews */
    private function narrowReviews(Collection $reviews, string $set): Collection
    {
        return match ($set) {
            'ontime' => $reviews->where('periodsLate', 0)->values(),
            'late'   => $reviews->where('periodsLate', '>', 0)->values(),
            default  => $reviews,
        };
    }

    /** @param  Collection<int, array<string, mixed>>  $pending */
    private function narrowWaiting(Collection $pending, string $set): Collection
    {
        return match ($set) {
            'overdue' => $pending->where('isOverdue', true)->values(),
            default   => $pending,
        };
    }
}
