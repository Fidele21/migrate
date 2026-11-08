<?php

namespace App\Mail;

use App\Models\Document;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an inspector a signed report is waiting on its letter.
 *
 * A report finding a premises not compliant is not the end of the
 * matter - an enforcement letter still has to be drafted, and it now
 * travels to the Director with the report rather than following it, so
 * the moment the team finishes signing is the moment this is owed. A
 * compliant finding needs no letter at all (see
 * Inspection::letterIsRequired()), so this is only ever sent for the
 * other kind, and only once - see LetterNeededNotifier, which checks a
 * letter does not already exist before sending it.
 */
class LetterNeededOnReport extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $recipient,
        public Document $report,
        public string $premises,
        public float $compliance,
        public string $openUrl,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'City of Kigali — report signed, its letter is needed',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.letter-needed-on-report',
        );
    }
}
