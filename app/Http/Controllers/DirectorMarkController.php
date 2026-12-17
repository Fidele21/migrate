<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DirectorMarks;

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
 */
class DirectorMarkController extends Controller
{
    /** The reader's own marking. */
    public function mine()
    {
        /** @var User $user */
        $user = auth()->user();

        abort_unless($user->can('report.approve'), 403,
            'This marking is of the reviews an office closes on reports sent up for sealing, '
            . 'which is not work this account does.');

        return $this->render($user, true);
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
    public function show(User $director)
    {
        /** @var User $user */
        $user = auth()->user();

        abort_unless($user->supervisesDirectors(), 403,
            "A Director's review marking is read by the offices above them. "
            . 'Your own is on My Box.');

        abort_unless($director->hasRole('Director of Inspection'), 404);

        abort_unless($user->isCityWide() || $user->district_id === $director->district_id, 403,
            'This Director is outside the district you cover.');

        return $this->render($director, false);
    }

    private function render(User $director, bool $mine)
    {
        $mark = DirectorMarks::forDirector($director);

        return view('staff.director', [
            'director' => $director,
            'mine'     => $mine,
            'mark'     => $mark,
            'reviews'  => $mark['reviews'],
            'waiting'  => $mark['pending'],
        ]);
    }
}
