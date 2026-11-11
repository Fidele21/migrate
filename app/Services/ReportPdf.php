<?php

namespace App\Services;

use App\Models\Inspection;
use App\Models\User;
use App\Models\UserCertificate;

/**
 * The inspection report as a PDF, optionally carrying its own signature.
 *
 * A PDF signature is not a signature over a finished file: it covers a byte
 * range with a hole in it, and the signature is written into that hole. So it
 * cannot be made beforehand and attached - the PDF writer has to do the
 * signing while it assembles the document. That is why the private key comes
 * this far in, and why it comes as a string in memory rather than a file.
 *
 * What this buys, which the previous export could not: the document proves
 * itself. Adobe reads the signature, names the signer, and says whether the
 * file has been altered - without anybody visiting a website, and without
 * anybody being asked to trust the City of Kigali's servers. The old export
 * was HTML with a .doc extension, a format with nowhere to put a signature at
 * all.
 */
class ReportPdf
{
    public function __construct(
        private ReportRenderer $renderer,
        private CertificateSigner $signer,
    ) {
    }

    /**
     * Build the PDF.
     *
     * With a certificate and password, the result carries an embedded PKCS#7
     * signature over its own bytes. Without them it is the same document
     * unsigned - which is what an inspector previews before signing, so that
     * what they approve is what they have read.
     *
     * @param  array{verifyToken?: string, sealedAt?: \Illuminate\Support\Carbon}  $seal
     */
    public function build(
        Inspection $inspection,
        array $seal = [],
        ?UserCertificate $certificate = null,
        ?string $password = null,
        ?User $signer = null,
    ): string {
        $pdf = new \TCPDF('P', 'mm', 'A4', true, 'UTF-8');

        $pdf->SetCreator('City of Kigali IDMS (Inspection Data Management System)');
        $pdf->SetAuthor($signer?->name ?: 'City of Kigali');
        $pdf->SetTitle('Inspection report — ' . ($inspection->entity->name ?? 'premises'));
        $pdf->SetSubject('Inspection report');

        /* TCPDF's own header and footer would fight the document's own
           letterhead, and its footer is where the verification line belongs. */
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->setFooterData();

        /* Narrower margins than the default and a tighter line, because a
           report runs to several pages and every millimetre of padding is
           paid for in paper. */
        $pdf->SetMargins(14, 11, 14);
        $pdf->SetAutoPageBreak(true, 13);
        $pdf->setCellHeightRatio(1.15);

        /* A serif, to match the Merriweather the Word report is set in, and a
           Unicode one so the em dashes, degree signs and Kinyarwanda the
           report actually contains survive. The core fonts are Latin-1 and
           would mangle them. */
        $pdf->SetFont('dejavuserif', '', 8.5);

        if ($certificate && $password !== null) {
            $this->sign($pdf, $certificate, $password, $signer, $seal);
        }

        $pdf->AddPage();

        /* A table row is drawn whole or moved to the next page entire.
           Without this TCPDF cuts a row where the page ends - the name and
           the position on one page, the signature box on the next, borders
           drawn around both halves. See PdfHtml. */
        $pdf->writeHTML(
            PdfHtml::rowsStayWhole($this->renderer->pdfHtml($inspection, $seal)),
            true, false, true, false, ''
        );

        /* 'S' returns the document as a string. Nothing is written to disk
           here: the caller decides where a sealed report belongs. */
        return $pdf->Output('report.pdf', 'S');
    }

    /**
     * Attach the signature settings before the document is written.
     *
     * Order matters and is easy to get wrong: TCPDF reserves the signature's
     * space as it lays out the file, so setSignature has to be called before
     * the first page is added. Called afterwards it is silently ignored and
     * the PDF comes out unsigned, which is the worst possible failure - a
     * document that looks sealed and proves nothing.
     */
    private function sign(
        \TCPDF $pdf,
        UserCertificate $certificate,
        string $password,
        ?User $signer,
        array $seal,
    ): void {
        $pem = $this->signer->pemFor($certificate, $password);

        $pdf->setSignature(
            $pem['cert'],
            $pem['key'],
            '',
            /* The issuing chain travels inside the document, so a reader can
               build a path to the authority instead of being told the
               certificate is untrusted. */
            $pem['chain'] ? implode("\n", $pem['chain']) : '',
            2,
            [
                'Name'        => $signer?->name ?: $certificate->subject_name,
                'Location'    => 'Kigali, Rwanda',
                'Reason'      => 'Inspection report approved and sealed',
                'ContactInfo' => isset($seal['verifyToken'])
                                    ? url('/verify/' . $seal['verifyToken'])
                                    : (string) config('app.url'),
            ]
        );

        /* The key has done its work. Holding it any longer serves nothing. */
        unset($pem['key'], $pem);
    }
}
