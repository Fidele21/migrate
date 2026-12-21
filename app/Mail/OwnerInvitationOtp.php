<?php

namespace App\Mail;

use App\Models\OwnerInvitation;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The code that proves the address belongs to whoever opened the link.
 *
 * Deliberately NOT Queueable. Every other mail on this platform can wait
 * in a queue; this one cannot. The owner is sitting in front of the form
 * waiting for it, and a stopped queue worker would present as a portal
 * that simply does not work - with nothing on the screen to suggest that
 * the fault is ours rather than theirs.
 *
 * Carries the code and nothing else of substance: no link, no finding, no
 * premises detail beyond its name. A verification mail that also carried
 * the link would hand a single intercepted message both halves of the
 * credential, which is the entire reason there are two.
 */
class OwnerInvitationOtp extends Mailable
{
    use SerializesModels;

    public function __construct(
        public OwnerInvitation $invitation,
        public string $code,
    ) {
    }

    public function envelope(): Envelope
    {
        /* The code is not in the subject line. A subject appears on a lock
           screen, in a notification, and in the preview pane of whoever is
           standing behind you. */
        return new Envelope(
            subject: 'City of Kigali — your verification code',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.owner-otp');
    }
}
