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
 * Asks an officer for the signature a report is waiting on.
 *
 * A report is signed by several people in turn, and nothing told the next one
 * their turn had come. It sat in an inbox nobody had a reason to open, and the
 * document waited on somebody who did not know it was waiting.
 *
 * Sent when a colleague signs, so it arrives with a reason: somebody has just
 * signed, and you are among those still to sign. It carries no findings - only
 * which report, which premises, and a link - because an inbox is not the place
 * to publish what an inspection found.
 */
class SignatureRequested extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $recipient,
        public Document $report,
        public string $signedByName,
        public string $openUrl,
        public string $premises,
        /** Whose signature the report is still waiting on, this one included. */
        public array $outstanding = [],
        /** True where this person signs last and seals it. */
        public bool $isApprover = false,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->isApprover
                ? 'City of Kigali — a report is ready for your approval'
                : 'City of Kigali — your signature is needed on an inspection report',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.signature-requested',
        );
    }
}
