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
 * Tells an officer a report has been sent back to be corrected.
 *
 * It carries the reason, because that is the whole content of the
 * message: a report is back and this is what is wrong with it. And it
 * says plainly that signatures already given have been set aside, since
 * an officer who signed last week will otherwise assume their part is
 * done - see ReportSignatureController::returnForCorrection().
 */
class ReportReturnedForCorrection extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $recipient,
        public Document $report,
        public string $returnedBy,
        public string $returnedRole,
        public string $reason,
        public string $premises,
        public string $openUrl,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'City of Kigali — report returned for correction',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.report-returned-for-correction',
        );
    }
}
