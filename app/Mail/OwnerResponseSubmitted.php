<?php

namespace App\Mail;

use App\Models\OwnerInvitation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells an officer that a premises owner has answered.
 *
 * Goes to the officer who issued the invitation and to the inspector who
 * conducted the visit, which are routinely two different people. Both,
 * because a response that lands only with the senior office is a response
 * the inspector who recorded the fault does not know exists - and they
 * are the person who has to decide whether the photograph attached to it
 * actually shows the wall that was cracked.
 *
 * This one goes to a colleague with an account, so unlike the mail the
 * owner receives it may safely say what was answered: how many findings,
 * how many disputed, and the mark they gave themselves. Not the owner's
 * words themselves -
 * those are read on the review screen, behind a sign-in, where they can
 * be acted on rather than only read.
 */
class OwnerResponseSubmitted extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public OwnerInvitation $invitation,
        public User $recipient,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'City of Kigali — '
                   . ($this->invitation->entity?->fullName() ?: 'A premises owner')
                   . ' has responded to an inspection',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.owner-response-submitted',
            with: [
                'reviewUrl' => route('owner.review', $this->invitation->id),
                'disputed'  => $this->invitation->responses
                    ->where('compliance', \App\Models\OwnerResponse::DISPUTED)->count(),
                /* Requirements and faults alike. A checklist answer sets
                   `status` and a fault answer sets `compliance`, so
                   counting either column alone would report a seventy-item
                   checklist as nothing answered at all. */
                'answered'  => $this->invitation->responses
                    ->where('subject_type', '!=', \App\Models\OwnerResponse::SUBJECT_OVERALL)
                    ->filter(fn ($r) => $r->status !== null || $r->compliance !== null)
                    ->count(),
                /* The mark the owner gave themselves, which is the line
                   an inspector actually opens this for: a premises that
                   self-assessed at 97% against an inspection that scored
                   62% has made a claim worth going to look at. Null where
                   the category is not scored at all. */
                'mark'      => app(\App\Services\OwnerSelfAssessment::class)
                                   ->for($this->invitation),
            ],
        );
    }
}
