<?php

namespace App\Services;

use App\Mail\ReportSealedLetterNeeded;
use App\Models\Document;
use App\Models\User;
use App\Support\ComplianceBand;
use Illuminate\Support\Facades\Mail;

/**
 * Tells an inspection's officers a sealed report is waiting on its
 * letter.
 *
 * A report finding a premises compliant closes the matter by itself -
 * see ComplianceBand::isCompliant() - so this never sends for one.
 * For a report that finds otherwise, nothing told the inspector that
 * drafting the letter was now theirs to do; it sat on the inspection
 * until somebody happened to open it. Sent once, right after the
 * report seals, and never again once a letter exists for the same
 * inspection - whoever gets to it first is enough.
 */
class ReportSealedNotifier
{
    /** @return int  how many officers were told */
    public function notify(Document $report): int
    {
        $inspection = $report->inspection;

        if (! $inspection) {
            return 0;
        }

        if (ComplianceBand::isCompliant((float) $inspection->compliance)) {
            return 0;
        }

        $alreadyDrafted = Document::where('inspection_id', $inspection->id)
            ->where('type', 'letter')
            ->where('status', '!=', Document::CANCELLED)
            ->exists();

        if ($alreadyDrafted) {
            return 0;
        }

        $premises = $inspection->entity?->name ?: 'Premises not named';
        $openUrl  = route('letter.create', $inspection);
        $told     = 0;

        foreach ($this->officers($inspection) as $officer) {
            if (! $officer->email) {
                continue;
            }

            try {
                Mail::to($officer->email)->send(new ReportSealedLetterNeeded(
                    recipient:  $officer,
                    report:     $report,
                    premises:   $premises,
                    compliance: (float) $inspection->compliance,
                    openUrl:    $openUrl,
                ));

                $told++;
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return $told;
    }

    /**
     * Who was actually on the visit, resolved through the team's
     * account link - the same rule ReportSignatureController reads
     * outstanding signers by. A team with nobody linked to an account
     * falls back to the inspection's own recorder, so an older
     * inspection with no team roster still reaches somebody.
     *
     * @return \Illuminate\Support\Collection<int, User>
     */
    private function officers(\App\Models\Inspection $inspection): \Illuminate\Support\Collection
    {
        $linked = $inspection->team()->whereNotNull('user_id')->pluck('user_id');

        if ($linked->isEmpty() && $inspection->inspector_id) {
            $linked = collect([$inspection->inspector_id]);
        }

        return User::whereIn('id', $linked->unique())->get();
    }
}
