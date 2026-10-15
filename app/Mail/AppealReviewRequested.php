<?php

namespace App\Mail;

use App\Models\FineAppeal;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Asks an officer to review and respond to an appeal.
 *
 * Sent once, when the Secretary records the appeal, to whoever
 * conducted the inspection the fine rests on and to the district's
 * Director of Inspection. Carries no findings and no evidence - only
 * which premises, which fine, and a link - the same discipline
 * SignatureRequested already follows for the same reason: an inbox is
 * not the place to publish what an inspection found.
 */
class AppealReviewRequested extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $recipient,
        public FineAppeal $appeal,
        public string $openUrl,
        public string $premises,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'City of Kigali — an appeal needs your response',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.appeal-review-requested',
        );
    }
}
