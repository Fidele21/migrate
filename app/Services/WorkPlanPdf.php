<?php

namespace App\Services;

/**
 * The work plan as a landscape PDF.
 *
 * Landscape because the plan is nine columns wide and three of them
 * carry names - on A4 portrait "Hygiene in Factories, Workshops,
 * Garages & Car Washes" and a three-officer team break across four
 * lines each and the table stops being readable.
 *
 * Unsigned, unlike a report or a combined report: a work plan is a
 * statement of intent that the unit prints, marks up and pins up, not
 * a finding that has to prove itself years later. What proves itself is
 * the sealed report for each visit, and the plan points at those.
 */
class WorkPlanPdf
{
    /**
     * @param  array{period: \App\Support\PlanPeriod, scope: string,
     *               filters: array<string, mixed>, sort: string,
     *               rows: \Illuminate\Support\Collection, summary: array<string, int>,
     *               officer: \App\Models\User|null}  $plan
     */
    public function build(array $plan): string
    {
        $pdf = new \TCPDF('L', 'mm', 'A4', true, 'UTF-8');

        $pdf->SetCreator('City of Kigali IDMS (Inspection Data Management System)');
        $pdf->SetAuthor($plan['officer']->name ?? 'City of Kigali');
        $pdf->SetTitle('Work plan — ' . $plan['period']->label);
        $pdf->SetSubject('Inspection work plan, ' . $plan['period']->span);

        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(true);
        $pdf->setFooterData();
        $pdf->SetMargins(8, 8, 8);
        $pdf->SetAutoPageBreak(true, 10);
        $pdf->setCellHeightRatio(1.15);
        $pdf->SetFont('dejavusans', '', 7);

        $pdf->AddPage();
        $pdf->writeHTML($this->html($plan), true, false, true, false, '');

        return $pdf->Output('work-plan.pdf', 'S');
    }

    /** @param array<string, mixed> $plan */
    private function html(array $plan): string
    {
        return view('work-plan-pdf', $plan + ['printedAt' => now()])->render();
    }
}
