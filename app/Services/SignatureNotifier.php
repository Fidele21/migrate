<?php

namespace App\Services;

use App\Mail\SignatureRequested;
use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Mail;

/**
 * Tells the next person a report is waiting on them.
 *
 * A report is signed by several officers in turn and then approved. Nothing
 * told anybody their turn had come: it sat in an inbox they had no reason to
 * open, and the document waited on somebody who did not know it was waiting.
 *
 * Sent when a colleague signs, so it arrives with a reason rather than as a
 * standing reminder. Two audiences, and only ever one of them at a time:
 *
 *   while inspectors are still outstanding, they are asked to sign
 *   once the last of them signs, the Director is told it is ready to approve
 *
 * A failure to send is reported and swallowed. The signature has already been
 * recorded by the time this runs, and losing it to a mail server problem
 * would be a far worse outcome than an email that did not arrive - the work
 * is in the platform either way, and the inbox still shows it.
 */
class SignatureNotifier
{
    /**
     * Notify whoever the report now waits on.
     *
     * @param  Document  $report   the report just signed
     * @param  User      $signer   who signed it
     * @param  Collection<int, User>  $outstanding  inspectors yet to sign
     * @param  Collection<int, User>  $approvers    who may approve once they have
     * @return int  how many were told
     */
    public function afterSigning(
        Document $report,
        User $signer,
        Collection $outstanding,
        Collection $approvers,
    ): int {
        /* Whoever is still to sign comes first. The approver is not told
           while anybody is outstanding, because they cannot act yet and a
           message they cannot act on teaches them to ignore the next one. */
        $recipients = $outstanding->isNotEmpty() ? $outstanding : $approvers;

        $names = $outstanding->pluck('name')->all();
        $told  = 0;

        foreach ($recipients as $recipient) {
            if ($recipient->id === $signer->id || ! $recipient->email) {
                continue;
            }

            if ($this->send($report, $recipient, $signer, $names, $outstanding->isEmpty())) {
                $told++;
            }
        }

        return $told;
    }

    /** @param array<int, string> $outstandingNames */
    private function send(
        Document $report,
        User $recipient,
        User $signer,
        array $outstandingNames,
        bool $isApprover,
    ): bool {
        try {
            Mail::to($recipient->email)->send(new SignatureRequested(
                recipient:    $recipient,
                report:       $report,
                signedByName: $signer->name,
                openUrl:      $this->urlFor($report),
                premises:     $this->premisesFor($report),
                outstanding:  $outstandingNames,
                isApprover:   $isApprover,
            ));

            return true;
        } catch (\Throwable $e) {
            report($e);

            return false;
        }
    }

    /** Where the signature is actually given. */
    private function urlFor(Document $report): string
    {
        if ($report->type === \App\Models\CombinedReport::TYPE) {
            return route('combined.show', $report->id);
        }

        return $report->inspection_id
            ? route('inspection.show', $report->inspection_id)
            : route('mybox');
    }

    /** What the report is about, in one line an inbox can show. */
    private function premisesFor(Document $report): string
    {
        if ($report->type === \App\Models\CombinedReport::TYPE) {
            $combined = \App\Models\CombinedReport::find($report->id);

            return ($combined?->title ?: 'Combined inspection report')
                 . ' — ' . ($combined?->inspections()->count() ?? 0) . ' premises';
        }

        return $report->inspection?->entity?->name ?: 'Premises not named';
    }
}
