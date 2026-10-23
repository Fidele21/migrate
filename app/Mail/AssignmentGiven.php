<?php

namespace App\Mail;

use App\Models\Assignment;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an officer work has been given to them.
 *
 * An assignment used to sit quietly until its holder happened to open
 * the Assignments page and noticed it - the same silence
 * SignatureRequested exists to fix on the report side. Sent once, the
 * moment the assignment (or a share passed down from one) is created,
 * so a Director knows there is work to dispatch and an Inspector knows
 * there is a visit to make without having to go looking for it.
 */
class AssignmentGiven extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $recipient,
        public Assignment $assignment,
        public string $typeName,
        public string $assignedByName,
        public string $openUrl,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'City of Kigali — ' . $this->typeName . ' work assigned to you',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.assignment-given',
        );
    }
}
