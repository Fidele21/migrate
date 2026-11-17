<?php

namespace App\Services;

use App\Mail\DelegationNotice;
use App\Models\RoleDelegation;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Tells people about a handover of office.
 *
 * Three moments: the colleague asked, the officer told what they
 * answered, and both told where a handover ends early. The rank above is
 * copied on an acceptance, because an office changing hands is something
 * a supervisor should know without having been asked to approve it - the
 * handover already sits in the leave letter they signed.
 *
 * A failure to send is reported and swallowed, the rule AssignmentNotifier
 * and SignatureNotifier both follow: the handover is already recorded by
 * the time this runs, and losing it to a mail problem would be far worse
 * than a message that did not arrive. Both officers see it on the
 * Handovers screen either way.
 */
class DelegationNotifier
{
    /** Ask the colleague. */
    public function requested(RoleDelegation $delegation): void
    {
        $this->send($delegation->delegate, DelegationNotice::REQUESTED, $delegation);
    }

    /** Tell the officer what their colleague said. */
    public function answered(RoleDelegation $delegation): void
    {
        $this->send($delegation->delegator, DelegationNotice::ANSWERED, $delegation);

        if ($delegation->status === RoleDelegation::ACCEPTED) {
            foreach ($this->supervisorsOf($delegation) as $supervisor) {
                $this->send($supervisor, DelegationNotice::NOTED, $delegation);
            }
        }
    }

    /** Tell the other party that it has ended early. */
    public function revoked(RoleDelegation $delegation, User $endedBy): void
    {
        $other = $endedBy->id === $delegation->delegator_id
            ? $delegation->delegate
            : $delegation->delegator;

        $this->send($other, DelegationNotice::ENDED, $delegation, $endedBy);
    }

    /**
     * Who should know that this office has changed hands.
     *
     * The stage above the one handed over - the Senior Inspector above a
     * Director, the Chief Inspector above the Senior - since that is who
     * the work climbs to and who will see an unfamiliar name signing it.
     * Nobody is listed above the Chief Inspector in the approval chain;
     * the Mayors read the record rather than act on it, so an empty list
     * there is correct and not an omission.
     */
    private function supervisorsOf(RoleDelegation $delegation): \Illuminate\Support\Collection
    {
        $above = match ($delegation->office) {
            'Director of Inspection' => 'Senior Inspector',
            'Senior Inspector'       => 'Chief Inspector',
            default                  => null,
        };

        if (! $above) {
            return collect();
        }

        return User::role($above)->where('is_active', true)->get();
    }

    private function send(?User $recipient, string $kind, RoleDelegation $delegation, ?User $actor = null): void
    {
        if (! $recipient || ! $recipient->email) {
            return;
        }

        try {
            Mail::to($recipient->email)->send(
                new DelegationNotice($recipient, $delegation, $kind, $actor)
            );
        } catch (\Throwable $e) {
            report($e);
        }
    }
}
