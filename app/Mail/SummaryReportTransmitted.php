<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Mail\Attachment;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The inspection Summary, addressed to the office above the unit.
 *
 * Carries the sheet as a PDF and, in the body, only the headline total
 * of each table. That is deliberate: an inbox is not where a summary of
 * eleven columns is read, and a mail that reprints it gives nobody a
 * reason to open the file that says which districts the figures fell in.
 *
 * Unlike every other mail this platform sends, this one carries findings
 * rather than a link to them. It is addressed to offices that are
 * entitled to the whole city's figures and asked for them weekly — the
 * City Manager, with the Vice Mayor and the Director of Inspection copied
 * in. See config/reports.php, which is where who that is gets decided,
 * and which is also the one place to change it.
 *
 * The PDF travels as raw bytes rather than as a path. Nothing is written
 * to disk for it: it is built for this send, attached, and gone. A
 * summary is a working document, not a record that has to prove itself
 * years later — the sealed reports it counts are that, and ReportSealer
 * keeps them.
 */
class SummaryReportTransmitted extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        /** The window the figures were read over, as a reader would say it. */
        public string $periodLabel,
        /** Place and period together, as printed on the file itself. */
        public string $scopeLine,
        /** @var list<array{label: string, total: int}> */
        public array $tables,
        /** Who pressed Transmit; null where the schedule sent it. */
        public ?string $sentBy,
        /** The sheet itself. Not serialised to disk - see the note above. */
        public string $pdf = '',
        public string $fileName = 'inspection-summary.pdf',
        /* Back to the live Summary under the same scope, with the panel
           already open - see SummaryReport::summaryUrl(). What makes this
           a report rather than a statement: the reader can open any
           figure in the attachment and see the inspections behind it. */
        public string $summaryUrl = '',
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'City of Kigali — Inspection Summary, ' . $this->periodLabel,
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.summary-report',
        );
    }

    /** @return list<Attachment> */
    public function attachments(): array
    {
        return [
            Attachment::fromData(fn () => $this->pdf, $this->fileName)
                ->withMime('application/pdf'),
        ];
    }
}
