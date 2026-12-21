<?php

namespace App\Mail;

use App\Models\OwnerInvitation;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an owner the response period is nearly over.
 *
 * Sent once, a few days before the deadline, by owners:remind. Once and
 * not daily: a deadline that emails every morning is a deadline people
 * filter, and the Unit has to be able to say it gave one reminder rather
 * than harassed a business.
 *
 * It carries no link. There is no link to carry - only a hash of the
 * token is stored, by design, and nothing here can recover one. So the
 * reminder asks the owner to use the message they were already sent,
 * which has the useful side effect that a reminder intercepted on its own
 * is worth nothing at all.
 */
class OwnerInvitationReminder extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public OwnerInvitation $invitation)
    {
    }

    public function envelope(): Envelope
    {
        $days = $this->invitation->daysLeft();

        return new Envelope(
            subject: 'City of Kigali — '
                   . ($days <= 1 ? 'last day' : $days . ' days left')
                   . ' to respond to the inspection of '
                   . ($this->invitation->entity?->fullName() ?: 'your premises'),
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.owner-invitation-reminder');
    }
}
