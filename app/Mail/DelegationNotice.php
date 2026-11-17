<?php

namespace App\Mail;

use App\Models\RoleDelegation;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Where a handover of office stands, to one of the people it concerns.
 *
 * One mailable for all four moments rather than four near-identical
 * classes. They carry the same facts - which office, which two officers,
 * which days - and differ only in the sentence at the top and who is
 * being written to, so the difference is a parameter rather than a class.
 *
 * A request is the one that actually needs answering, so it is the only
 * one that offers a button.
 */
class DelegationNotice extends Mailable
{
    use Queueable, SerializesModels;

    /** A colleague is being asked to stand in. */
    public const REQUESTED = 'requested';

    /** The officer who asked is being told the answer. */
    public const ANSWERED = 'answered';

    /** The rank above is being kept informed, with nothing to do. */
    public const NOTED = 'noted';

    /** It has been ended before its last day. */
    public const ENDED = 'ended';

    public function __construct(
        public User $recipient,
        public RoleDelegation $delegation,
        public string $kind,
        public ?User $actor = null,
    ) {
    }

    public function envelope(): Envelope
    {
        $office = $this->delegation->office;

        return new Envelope(subject: 'City of Kigali — ' . match ($this->kind) {
            self::REQUESTED => 'request to cover ' . $office,
            self::ANSWERED  => $this->delegation->status === RoleDelegation::ACCEPTED
                                    ? $office . ' cover accepted'
                                    : $office . ' cover declined',
            self::NOTED     => $office . ' cover arrangement',
            default         => $office . ' cover ended',
        });
    }

    public function content(): Content
    {
        return new Content(view: 'emails.delegation-notice', with: [
            'lead'    => $this->lead(),
            'openUrl' => route('delegation.index'),
        ]);
    }

    /** The sentence that says why this message arrived. */
    private function lead(): string
    {
        $d        = $this->delegation;
        $office   = $d->office;
        $away     = $d->delegator?->name ?? 'A colleague';
        $standIn  = $d->delegate?->name ?? 'a colleague';

        return match ($this->kind) {
            self::REQUESTED => $away . ' is away for the period below and has asked you to act '
                . $office . '. It takes effect only once you accept, and ends on the last day.',

            self::ANSWERED => $d->status === RoleDelegation::ACCEPTED
                ? $standIn . ' has accepted and will act ' . $office . ' for this period.'
                : $standIn . ' has declined. The office is not covered.',

            self::NOTED => $standIn . ' will act ' . $office . ' while ' . $away
                . ' is away. For information only.',

            default => ($this->actor?->name ?? 'An officer')
                . ' has ended this cover early. ' . $office . ' returns to ' . $away . '.',
        };
    }
}
