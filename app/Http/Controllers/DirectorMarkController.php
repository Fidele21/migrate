<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\DirectorMarks;

/**
 * The Director's own marking, in full.
 *
 * What the card on My Box opens. The card states the figure; this
 * states what it was made of - every review given, when the report
 * arrived, the hour it was owed by, when it was closed and what that
 * one review scored - so a Director reads their own mark rather than
 * being handed a percentage to take on faith.
 *
 * Their own, and nobody else's. StaffPerformanceController is the
 * screen an office reads other people's marks from, and it is scoped to
 * whoever supervises the person being marked; this one is scoped to
 * the reader, so there is no district check to make. It is open to
 * anybody who approves reports - the Director of Inspection, and an
 * officer standing in for one, who is marked on the reviews they
 * themselves closed.
 */
class DirectorMarkController extends Controller
{
    public function mine()
    {
        /** @var User $user */
        $user = auth()->user();

        abort_unless($user->can('report.approve'), 403,
            'This marking is of the reviews an office closes on reports sent up for sealing, '
            . 'which is not work this account does.');

        $mark = DirectorMarks::forDirector($user);

        return view('staff.director', [
            'director' => $user,
            'mark'     => $mark,
            'reviews'  => $mark['reviews'],
            'waiting'  => $mark['pending'],
        ]);
    }
}
