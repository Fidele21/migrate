<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * The code that completes a sign-in, for an officer who chose to have
 * it emailed rather than read it from an authenticator app.
 *
 * Deliberately NOT Queueable, for the reason App\Mail\OwnerInvitationOtp
 * gives at more length: the person is sitting in front of the sign-in
 * screen waiting for it, and a stopped queue worker would present as a
 * platform that simply will not let anybody in.
 *
 * Carries the code and nothing else of substance. No link, in
 * particular: a single intercepted message must not hold both halves of
 * a credential, which is the whole reason there are two.
 */
class SignInCode extends Mailable
{
    use SerializesModels;

    public function __construct(
        public User $user,
        public string $code,
    ) {
    }

    public function envelope(): Envelope
    {
        /* The code is not in the subject line. A subject appears on a
           lock screen, in a notification, and in the preview pane of
           whoever is standing behind you. */
        return new Envelope(
            subject: 'City of Kigali — your sign-in code',
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.sign-in-code');
    }
}
