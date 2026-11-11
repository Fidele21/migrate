<?php

namespace App\Services;

use App\Models\CombinedReport;

/**
 * The combined report as a landscape PDF.
 *
 * Landscape because the table has five columns and one of them is a
 * photograph: on A4 portrait the findings and recommendations are squeezed
 * into a few words a line, which is unreadable for the column that carries
 * the substance.
 *
 * Signed the same way a single report is - the signature covers the file's
 * own bytes and is embedded in it - so a combined report proves itself in any
 * PDF reader without this platform being involved.
 */
class CombinedReportPdf
{
    public function __construct(private CertificateSigner $signer)
    {
    }

    /**
     * Build it, signed where a certificate and password are supplied.
     *
     * @param  array{verifyToken?: string, sealedAt?: \Illuminate\Support\Carbon,
     *               certificate?: \App\Models\UserCertificate|null, password?: string|null,
     *               officer?: \App\Models\User|null}  $seal
     */
    public function build(CombinedReport $report, array $seal = []): string
    {
        $pdf = new \TCPDF('L', 'mm', 'A4', true, 'UTF-8');

        $pdf->SetCreator('City of Kigali IDMS (Inspection Data Management System)');
        $pdf->SetAuthor($seal['officer']->name ?? 'City of Kigali');
        $pdf->SetTitle($report->title ?: 'Combined inspection report');
        $pdf->SetSubject('Combined inspection report — ' . $report->subjectLabel());

        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->setFooterData();
        $pdf->SetMargins(10, 10, 10);
        $pdf->SetAutoPageBreak(true, 12);
        $pdf->setCellHeightRatio(1.15);
        $pdf->SetFont('dejavuserif', '', 8);

        /* Before the first page: TCPDF reserves the signature's space as it
           lays the file out, and setSignature called afterwards is silently
           ignored - leaving a document that looks sealed and proves nothing. */
        if (($seal['certificate'] ?? null) && ($seal['password'] ?? null) !== null) {
            $pem = $this->signer->pemFor($seal['certificate'], $seal['password']);

            $pdf->setSignature(
                $pem['cert'],
                $pem['key'],
                '',
                $pem['chain'] ? implode("\n", $pem['chain']) : '',
                2,
                [
                    'Name'        => $seal['officer']->name ?? $seal['certificate']->subject_name,
                    'Location'    => 'Kigali, Rwanda',
                    'Reason'      => 'Combined inspection report approved and sealed',
                    'ContactInfo' => isset($seal['verifyToken'])
                                        ? url('/verify/' . $seal['verifyToken'])
                                        : (string) config('app.url'),
                ]
            );

            unset($pem['key'], $pem);
        }

        $pdf->AddPage();

        /* Whole rows, as on the single-inspection report: the listing
           carries a photograph in every row and those are exactly the rows
           a page boundary cuts in half. See PdfHtml. */
        $pdf->writeHTML(
            PdfHtml::rowsStayWhole($this->html($report, $seal)),
            true, false, true, false, ''
        );

        return $pdf->Output('combined.pdf', 'S');
    }

    /** @param array<string, mixed> $seal */
    private function html(CombinedReport $report, array $seal): string
    {
        return view('combined.report-pdf', [
            'report'      => $report->load(['inspections.entity', 'inspections.photos',
                                            'inspections.faults.fault', 'inspections.team',
                                            'signatures.signer']),
            'verifyToken' => $seal['verifyToken'] ?? null,
            'sealedAt'    => $seal['sealedAt'] ?? null,
        ])->render();
    }
}
