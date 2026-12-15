<?php

namespace App\Services;

use App\Mail\ReportReturnedForCorrection;
use App\Models\CombinedReport;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Tells a team their report has come back to be corrected.
 *
 * A returned report is work that has moved onto somebody's desk without
 * anything happening on their screen: the signing chain closed, the
 * report became editable again, and nothing the team does in the
 * ordinary course would tell them. Worse than a signature nobody was
 * asked for, because a report sitting corrected-but-unsubmitted blocks
 * the letter, the fine and the seal behind it.
 *
 * Who hears it is decided by the controller that returned the report -
 * the officers who conducted the visit, and anybody whose signature was
 * set aside and is being asked for it again - because a single report
 * and a combined one answer "whose work is this" differently and only
 * they can say. See ReportSignatureController::toCorrect().
 *
 * A failure to send is reported and swallowed, the same as every other
 * notice on this platform. The return has already been recorded by the
 * time this runs, and losing it to a mail server would be a far worse
 * outcome than an email that did not arrive - the report is back in the
 * team's hands either way, and My Box shows it.
 */
class ReportReturnedNotifier
{
    /**
     * @param  Collection<int, User>  $recipients  who to tell
     * @return int  how many were told
     */
    public function notify(Document $report, User $returnedBy, string $reason,
                           Collection $recipients): int
    {
        $told = 0;

        foreach ($recipients as $recipient) {
            if (! $recipient->email || $recipient->id === $returnedBy->id) {
                continue;
            }

            try {
                Mail::to($recipient->email)->send(new ReportReturnedForCorrection(
                    recipient:     $recipient,
                    report:        $report,
                    returnedBy:    $returnedBy->name,
                    returnedRole:  $returnedBy->position
                                       ?: $returnedBy->roles->pluck('name')->first()
                                       ?: 'Inspection Unit',
                    reason:        $reason,
                    premises:      $this->premisesFor($report),
                    openUrl:       $this->urlFor($report),
                ));

                $told++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $told;
    }

    /**
     * Where the correction is actually made.
     *
     * The inspection, not the report document: what has to change is
     * usually the record the report is drawn from - the findings, the
     * photographs, the premises - and the report screen sits on it.
     */
    private function urlFor(Document $report): string
    {
        if ($report->type === CombinedReport::TYPE) {
            return route('combined.show', $report->id);
        }

        return $report->inspection_id
            ? route('inspection.show', $report->inspection_id)
            : route('mybox');
    }

    /** What the report is about, in one line. */
    private function premisesFor(Document $report): string
    {
        if ($report->type === CombinedReport::TYPE) {
            $combined = CombinedReport::find($report->id);

            return ($combined?->title ?: 'Combined inspection report')
                 . ' — ' . ($combined?->inspections()->count() ?? 0) . ' premises';
        }

        return $report->inspection?->entity?->name ?: 'Premises not named';
    }
}
