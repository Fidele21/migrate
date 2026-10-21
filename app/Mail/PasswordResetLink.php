<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Carries a self-service password reset link.
 *
 * Replaces Laravel's own ResetPasswordNotification - see
 * User::sendPasswordResetNotification() - so this arrives in the same
 * branded template as AccountCredentials rather than the framework's
 * plain-text default. The link itself is still Laravel's own signed,
 * hashed, time-limited token (config/auth.php, 'passwords.users');
 * only the email around it is this app's own.
 */
class PasswordResetLink extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public User $user,
        public string $token,
    ) {
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'City of Kigali — reset your password',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.password-reset',
            with: [
                'resetUrl' => route('password.reset', [
                    'token' => $this->token,
                    'email' => $this->user->email,
                ]),
                'expiresMinutes' => config('auth.passwords.users.expire', 60),
            ],
        );
    }
}
