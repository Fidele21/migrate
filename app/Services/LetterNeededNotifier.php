<?php

namespace App\Services;

use App\Mail\LetterNeededOnReport;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Tells an inspection's officers their report is waiting on its letter.
 *
 * Sent the moment the last officer who conducted the visit signs the
 * report, which is the moment the letter becomes theirs to write - see
 * Inspection::letterMayBeDraftedBy(). It used to be sent after the
 * Director sealed, because that is when drafting used to open; the
 * report now cannot seal until the letter has reached the Director, so
 * a notice sent then would arrive after the thing it asks for was
 * already done.
 *
 * An inspection found compliant requires nothing of the owner and so
 * needs no letter - see Inspection::letterIsRequired() - and this never
 * sends for one. Sent once, and never again once a letter exists for
 * the same inspection: whoever gets to it first is enough.
 */
class LetterNeededNotifier
{
    /** @return int  how many officers were told */
    public function notify(Document $report): int
    {
        $inspection = $report->inspection;

        if (! $inspection) {
            return 0;
        }

        if (! $inspection->letterIsRequired()) {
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
                Mail::to($officer->email)->send(new LetterNeededOnReport(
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
