<?php

namespace App\Services;

use App\Mail\AppealReviewRequested;
use App\Models\FineAppeal;
use App\Models\User;
use Illuminate\Support\Facades\Mail;

/**
 * Who hears about an appeal, and telling them.
 *
 * The audience is exactly who FineAppeal::mayBeDraftedBy() would let
 * draft the response - the covering district's Director of Inspection,
 * and nobody else. The inspection's own team found the fault the appeal
 * disputes and has no part in answering it, so a notification never
 * reaches someone with no way to act on it.
 */
class AppealNotifier
{
    public function notify(FineAppeal $appeal): void
    {
        foreach ($this->audience($appeal) as $recipient) {
            try {
                Mail::to($recipient)->send(new AppealReviewRequested(
                    recipient: $recipient,
                    appeal: $appeal,
                    openUrl: route('appeal.show', $appeal),
                    premises: $appeal->fine->entity->name ?? 'the premises',
                ));
            } catch (\Throwable $e) {
                report($e);
            }
        }
    }

    /** @return \Illuminate\Support\Collection<int, User> */
    private function audience(FineAppeal $appeal): \Illuminate\Support\Collection
    {
        return User::role('Director of Inspection')
            ->where('is_active', true)
            ->where('district_id', $appeal->district_id)
            ->get();
    }
}
