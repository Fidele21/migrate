<?php

namespace App\Services;

use App\Mail\AssignmentGiven;
use App\Models\Assignment;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Tells an assignment's holders that work has been given to them.
 *
 * Sent once, right after the assignment (or a share passed down from
 * one) is created - a Director told their district's petrol stations
 * are theirs, or an Inspector told a station is theirs to visit. A
 * holder's own account is never mailed about an assignment they gave
 * out themselves, since that is something they already know they did.
 *
 * A failure to send is reported and swallowed, the same rule
 * SignatureNotifier follows: the assignment has already been recorded
 * by the time this runs, and losing it to a mail problem would be a
 * far worse outcome than a message that did not arrive - the work is
 * in the platform either way, and the Assignments list still shows it.
 */
class AssignmentNotifier
{
    /**
     * @param  \Illuminate\Support\Collection<int, User>  $members  every
     *         holder of the assignment just created
     * @return int  how many were told
     */
    public function sent(Assignment $assignment, \Illuminate\Support\Collection $members, User $assignedBy): int
    {
        try {
            $typeName = \App\Http\Controllers\InspectionTypeController::resolve($assignment->type_code)['name'];
        } catch (\Throwable $e) {
            $typeName = \Illuminate\Support\Str::headline($assignment->type_code);
        }

        $told = 0;

        foreach ($members as $member) {
            if (! $member->email || $member->id === $assignedBy->id) {
                continue;
            }

            try {
                Mail::to($member->email)->send(new AssignmentGiven(
                    recipient:      $member,
                    assignment:     $assignment,
                    typeName:       $typeName,
                    assignedByName: $assignedBy->name,
                    openUrl:        route('assignment.show', $assignment),
                ));

                $told++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $told;
    }
}
