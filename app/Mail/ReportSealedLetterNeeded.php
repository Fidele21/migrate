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
 * Tells an inspector a sealed report is waiting on its letter.
 *
 * A report finding a premises not compliant is not the end of the
 * matter - an enforcement letter still has to be drafted and served,
 * and nothing told the inspector that moment had arrived. A compliant
 * finding needs no letter at all (see ComplianceBand::isCompliant()),
 * so this is only ever sent for the other kind, and only once - see
 * ReportSealedNotifier, which checks a letter does not already exist
 * before sending it.
 */
class ReportSealedLetterNeeded extends Mailable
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
            subject: 'City of Kigali — report sealed, a letter is needed',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.report-sealed-letter-needed',
        );
    }
}
