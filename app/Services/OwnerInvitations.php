<?php

namespace App\Services;

use App\Mail\OwnerInvitationIssued;
use App\Mail\OwnerInvitationOtp;
use App\Mail\OwnerInvitationReminder;
use App\Mail\OwnerResponseSubmitted;
use App\Models\Inspection;
use App\Models\OwnerInvitation;
use App\Models\OwnerInvitationEvent;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

/**
 * Issuing, reminding, revoking and extending an owner invitation.
 *
 * Everything that changes the standing of an invitation goes through
 * here. The controllers decide who may ask; this decides what actually
 * happens and makes sure the audit trail says so.
 *
 * Two rules run through all of it.
 *
 * ONE TRANSACTION PER ACT. An invitation that exists with no event
 * recorded against it, or an event recorded for a revocation that did not
 * take, is worse than a failure - it is a record that disagrees with
 * itself, found months later by somebody who cannot tell which half is
 * true. So the row and its audit line are written together or not at all.
 *
 * MAIL IS OUTSIDE THE TRANSACTION, AND ITS FAILURE IS NOT THE ACT'S
 * FAILURE. A mail server that is down must not roll back a revocation:
 * the invitation is dead either way, and an officer who pressed Revoke
 * and got an error will press it again. The send is attempted after the
 * commit and its outcome is recorded as its own event, so "we revoked it
 * and could not tell them" is a thing the trail can say - which is the
 * honest answer and the one a dispute needs.
 */
class OwnerInvitations
{
    /**
     * Invite an owner to answer one inspection.
     *
     * Returns the invitation. The token exists only inside this method
     * and inside the mail it hands to the queue: it is never returned,
     * never stored, and never logged. An officer who needs to re-send
     * issues a fresh invitation, which is the only path there is.
     */
    public function issue(
        Inspection $inspection,
        User $officer,
        string $email,
        \DateTimeInterface $respondsBy,
        ?string $recipientName = null,
        ?string $recipientRole = null,
    ): OwnerInvitation {
        [$token, $hash] = OwnerInvitation::mintToken();

        $invitation = DB::transaction(function () use (
            $inspection, $officer, $email, $respondsBy, $recipientName, $recipientRole, $hash
        ) {
            $invitation = OwnerInvitation::create([
                'inspection_id'  => $inspection->id,
                'entity_id'      => $inspection->entity_id,
                'email'          => mb_strtolower(trim($email)),
                'recipient_name' => $recipientName,
                'recipient_role' => $recipientRole,
                'token_hash'     => $hash,
                'responds_by'    => $respondsBy,
                /* The link outlives the deadline by the grace period, so
                   an owner who answered on the last night can still read
                   what they sent. It never outlives it by more.

                   Carbon::parse rather than clone-and-modify: the caller
                   may hand us a DateTimeImmutable, on which modify()
                   returns a new object and changes nothing - which would
                   silently set the link's expiry to the deadline itself
                   and quietly remove the grace period. */
                'expires_at'     => Carbon::parse($respondsBy)
                    ->addDays((int) config('owner_portal.grace_days', 7)),
                'status'         => OwnerInvitation::PENDING,
                'created_by'     => $officer->id,
            ]);

            $invitation->record(
                OwnerInvitationEvent::ISSUED,
                OwnerInvitationEvent::OFFICER,
                $officer,
                [
                    'email'       => $invitation->email,
                    'responds_by' => $invitation->responds_by->toDateTimeString(),
                    'inspection'  => $inspection->id,
                    'premises'    => $inspection->entity?->fullName(),
                ],
            );

            return $invitation;
        });

        $this->send(
            $invitation,
            new OwnerInvitationIssued($invitation, $this->linkFor($invitation, $token), $officer),
            OwnerInvitationEvent::ISSUED,
        );

        return $invitation;
    }

    /**
     * Send the owner a code to prove the address is theirs.
     *
     * The link proves possession of a URL, and URLs get forwarded. This is
     * what turns "somebody has this link" into "the registered address
     * answered", which is the whole basis on which any finding is shown.
     *
     * Returns false where a code was asked for too soon - that is not an
     * error, it is the throttle working, and the caller says so politely.
     */
    public function sendOtp(OwnerInvitation $invitation): bool
    {
        if ($invitation->otpResendTooSoon()) {
            return false;
        }

        $code = $invitation->issueOtp();

        $invitation->record(OwnerInvitationEvent::OTP_SENT, OwnerInvitationEvent::OWNER, null, [
            'expires_at' => $invitation->otp_expires_at?->toDateTimeString(),
        ]);

        /* Not queued. Everything else here can wait a minute in a queue;
           a verification code cannot, because the owner is sitting in
           front of the form waiting for it, and a queue worker that has
           stopped would present as a portal that simply does not work.
           Mail::send rather than ->queue() for that reason alone. */
        try {
            Mail::to($invitation->email)->send(new OwnerInvitationOtp($invitation, $code));
        } catch (\Throwable $e) {
            report($e);

            $invitation->record(
                OwnerInvitationEvent::MAIL_FAILED,
                OwnerInvitationEvent::SYSTEM,
                null,
                ['stage' => 'otp', 'error' => $this->errorLine($e)],
            );

            return false;
        }

        return true;
    }

    /**
     * Remind an owner that the deadline is coming.
     *
     * Once per invitation - see config/owner_portal.php on why not daily -
     * and never for one already answered, revoked or past its date. The
     * reminded_at stamp is written inside the transaction before the mail
     * is attempted, so a send that fails halfway through a sweep of forty
     * invitations cannot cause the same owner to be reminded twice on the
     * next run.
     */
    public function remind(OwnerInvitation $invitation): bool
    {
        if (! $invitation->mayAcceptWork() || $invitation->reminded_at !== null) {
            return false;
        }

        DB::transaction(function () use ($invitation) {
            $invitation->forceFill(['reminded_at' => now()])->save();

            $invitation->record(
                OwnerInvitationEvent::REMINDED,
                OwnerInvitationEvent::SYSTEM,
                null,
                ['days_left' => $invitation->daysLeft()],
            );
        });

        /* No token, and none can be recovered - see OwnerInvitation. So
           the reminder carries the deadline and the premises and asks the
           owner to use the link they were already sent. A reminder with a
           fresh link would mean minting a second credential for the same
           invitation, which doubles what has to be invalidated on
           revocation for no gain. */
        return $this->send(
            $invitation,
            new OwnerInvitationReminder($invitation),
            OwnerInvitationEvent::REMINDED,
        );
    }

    /**
     * Withdraw an invitation.
     *
     * Immediate and final. The next request the portal sees is refused by
     * OwnerInvitation::mayBeRead(), whatever session the holder has open:
     * the middleware re-reads the invitation on every request rather than
     * trusting what the session said when it was opened, so a revocation
     * takes effect mid-visit and not at the next sign-in.
     */
    public function revoke(OwnerInvitation $invitation, User $officer, string $reason): void
    {
        DB::transaction(function () use ($invitation, $officer, $reason) {
            $invitation->forceFill([
                'revoked_at'     => now(),
                'revoked_by'     => $officer->id,
                'revoked_reason' => $reason,
                'status'         => OwnerInvitation::REVOKED,
            ])->save();

            $invitation->record(
                OwnerInvitationEvent::REVOKED,
                OwnerInvitationEvent::OFFICER,
                $officer,
                ['reason' => $reason],
            );
        });
    }

    /**
     * Record an owner's request for more time.
     *
     * Records it and nothing else. The deadline does not move because it
     * was asked about - a period a business can extend by asking is not a
     * period - and the officers holding owner.invite are told so that an
     * ignored request is a visible one.
     */
    public function requestExtension(OwnerInvitation $invitation, int $days, string $reason): void
    {
        DB::transaction(function () use ($invitation, $days, $reason) {
            $invitation->forceFill([
                'extension_requested_at' => now(),
                'extension_days'         => $days,
                'extension_reason'       => $reason,
            ])->save();

            $invitation->record(
                OwnerInvitationEvent::EXTENSION_ASKED,
                OwnerInvitationEvent::OWNER,
                null,
                ['days' => $days, 'reason' => $reason],
            );
        });
    }

    /**
     * An officer's answer to that request.
     *
     * Granting moves both dates: the deadline the owner was asked to meet
     * and the link's own life, which has to stay the grace period behind
     * it or an extension would hand them more time to answer than the link
     * is alive for.
     *
     * The days granted may be fewer than the days asked for. An officer
     * reading "I need three months" is entitled to answer "you have two
     * weeks", and that is a grant rather than a refusal.
     */
    public function decideExtension(
        OwnerInvitation $invitation,
        User $officer,
        bool $granted,
        ?int $days = null,
        ?string $note = null,
    ): void {
        DB::transaction(function () use ($invitation, $officer, $granted, $days, $note) {
            $changes = [
                'extension_decided_at' => now(),
                'extension_decided_by' => $officer->id,
                'extension_outcome'    => $granted ? 'granted' : 'refused',
            ];

            if ($granted) {
                $days = max(1, (int) ($days ?: $invitation->extension_days));

                $changes['extension_days'] = $days;
                $changes['responds_by']    = $invitation->responds_by->copy()->addDays($days);
                $changes['expires_at']     = $invitation->expires_at->copy()->addDays($days);

                /* An invitation whose deadline had already passed when the
                   extension was granted has to come back out of the
                   expired reading. The status column is a convenience, but
                   a list that still says "expired unanswered" about an
                   invitation somebody has just been given a fortnight on
                   is a list that will be acted upon. */
                if (! in_array($invitation->status, OwnerInvitation::FINAL_STATUSES, true)) {
                    $changes['status'] = $invitation->verified_at
                        ? OwnerInvitation::VERIFIED
                        : ($invitation->first_opened_at
                            ? OwnerInvitation::OPENED
                            : OwnerInvitation::PENDING);
                }
            }

            $invitation->forceFill($changes)->save();

            $invitation->record(
                $granted
                    ? OwnerInvitationEvent::EXTENSION_GRANTED
                    : OwnerInvitationEvent::EXTENSION_REFUSED,
                OwnerInvitationEvent::OFFICER,
                $officer,
                array_filter([
                    'days'            => $granted ? $days : null,
                    'note'            => $note,
                    'new_responds_by' => $granted
                        ? $invitation->fresh()->responds_by->toDateTimeString()
                        : null,
                ]),
            );
        });
    }

    /**
     * The owner has formally answered. Tell whoever has to read it.
     *
     * The officer who issued the invitation, and the inspector who
     * conducted the visit where that is somebody else. Both, because the
     * two are routinely different people and a response that lands only
     * with the senior office is a response the inspector who recorded the
     * fault does not know exists.
     */
    public function notifySubmission(OwnerInvitation $invitation): int
    {
        $recipients = collect([
            $invitation->createdBy,
            $invitation->inspection?->inspector,
        ])->filter()->unique('id')->filter(fn (User $u) => (bool) $u->email);

        $told = 0;

        foreach ($recipients as $recipient) {
            try {
                Mail::to($recipient->email)->send(
                    new OwnerResponseSubmitted($invitation, $recipient)
                );
                $told++;
            } catch (\Throwable $e) {
                /* Reported and swallowed. The response is in the platform
                   and on the officer's review queue either way; losing a
                   submission to a mail server problem would be a far worse
                   outcome than a notification that did not arrive. */
                report($e);
            }
        }

        return $told;
    }

    /* ==============================================================
       Sending, and saying what happened
       ============================================================== */

    /**
     * Send one mail and record the outcome either way.
     *
     * The failure is swallowed deliberately. By the time this runs the act
     * it accompanies has already been committed, and throwing here would
     * present an officer who had successfully issued an invitation with an
     * error page suggesting they had not.
     */
    private function send(OwnerInvitation $invitation, $mailable, string $stage): bool
    {
        try {
            Mail::to($invitation->email)->send($mailable);

            $invitation->record(
                OwnerInvitationEvent::MAIL_SENT,
                OwnerInvitationEvent::SYSTEM,
                null,
                ['stage' => $stage, 'to' => $invitation->email],
            );

            return true;
        } catch (\Throwable $e) {
            report($e);

            $invitation->record(
                OwnerInvitationEvent::MAIL_FAILED,
                OwnerInvitationEvent::SYSTEM,
                null,
                ['stage' => $stage, 'error' => $this->errorLine($e)],
            );

            return false;
        }
    }

    /**
     * The address the owner follows.
     *
     * Built from APP_URL where there is no request to infer it from - a
     * scheduled send has none - which is the same dependency the weekly
     * Summary's link has, and the same failure: an APP_URL still pointing
     * at localhost sends a link nobody outside the server can follow.
     */
    private function linkFor(OwnerInvitation $invitation, string $token): string
    {
        return route('owner.portal.open', ['token' => $token]);
    }

    /**
     * A mail failure, reduced to something safe to keep.
     *
     * The class and a trimmed message. Not the whole exception: these go
     * into an audit table that officers read, and an SMTP failure's
     * message has been known to echo the credentials it failed with.
     */
    private function errorLine(\Throwable $e): string
    {
        return class_basename($e) . ': ' . mb_substr($e->getMessage(), 0, 180);
    }
}
