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
 * Invites a premises owner to answer an inspection.
 *
 * This message carries a working key to an inspection file, which makes
 * it the most sensitive mail this platform sends, and shapes everything
 * about it.
 *
 * It names no finding. Not the score, not the decision, not a single
 * checklist item, not an amount. An inbox is not a place to publish what
 * was found at a named business: this mail passes through at least two
 * mail servers the City does not run, may sit on a phone in a preview
 * pane on a café table, and may have been forwarded by an employee who
 * has since left. It says which premises, which visit, and by when - and
 * everything else is behind the link, behind a code sent separately.
 *
 * It says plainly that a code will follow. An owner who clicks a link
 * from a government address and is then asked for a code has every
 * reason to suspect a fraud, and will either abandon it or telephone the
 * Unit. Saying so in advance is the difference between a verification
 * step and an alarm.
 *
 * The link is passed in rather than read off the invitation, because the
 * invitation does not have it: only its hash is stored. See
 * App\Models\OwnerInvitation - the raw token exists inside the issuing
 * call and inside this object, and nowhere else.
 */
class OwnerInvitationIssued extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public OwnerInvitation $invitation,
        public string $portalUrl,
        public User $issuedBy,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'City of Kigali — you are invited to respond to an inspection of '
                   . ($this->invitation->entity?->fullName() ?: 'your premises'),

            /* Replies go to the officer who issued it, not to the
               platform's own unattended address. An owner who has a
               question about an inspection should be able to answer the
               email they were sent, and the Unit should not have to
               discover weeks later that they tried. */
            replyTo: $this->issuedBy->email
                ? [new \Illuminate\Mail\Mailables\Address(
                    $this->issuedBy->email, $this->issuedBy->name
                )]
                : [],
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.owner-invitation');
    }
}
