<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One thing that happened to an owner invitation.
 *
 * Insert only. UPDATED_AT is disabled because a row that can be modified
 * is not an audit trail - the same rule DocumentTransition states.
 *
 * Written through OwnerInvitation::record(), never constructed directly
 * by a controller, so that every event carries the request it arrived on
 * without each caller having to remember to attach it.
 */
class OwnerInvitationEvent extends Model
{
    public const UPDATED_AT = null;

    /* ---- The officer's acts ---- */
    public const ISSUED            = 'issued';
    public const MAIL_SENT         = 'mail_sent';
    public const MAIL_FAILED       = 'mail_failed';
    public const REMINDED          = 'reminded';
    public const REVOKED           = 'revoked';
    public const EXTENSION_GRANTED = 'extension_granted';
    public const EXTENSION_REFUSED = 'extension_refused';
    public const RESPONSE_DECIDED  = 'response_decided';
    public const EVIDENCE_READ     = 'evidence_read';

    /* ---- The owner's acts ---- */
    public const OPENED            = 'opened';
    public const OTP_SENT          = 'otp_sent';
    public const OTP_VERIFIED      = 'otp_verified';
    public const OTP_FAILED        = 'otp_failed';
    public const OTP_LOCKED        = 'otp_locked';
    public const DRAFT_SAVED       = 'draft_saved';
    public const EVIDENCE_UPLOADED = 'evidence_uploaded';
    public const EVIDENCE_REMOVED  = 'evidence_removed';
    public const SUBMITTED         = 'submitted';
    public const EXTENSION_ASKED   = 'extension_asked';

    /* ---- Refusals, which are evidence too ---- */
    public const ACCESS_REFUSED    = 'access_refused';

    /* ---- The scheduler ---- */
    public const EXPIRED           = 'expired';

    public const OFFICER = 'officer';
    public const OWNER   = 'owner';
    public const SYSTEM  = 'system';

    protected $fillable = [
        'owner_invitation_id', 'event', 'actor_type', 'actor_id',
        'ip_address', 'user_agent', 'detail',
    ];

    protected function casts(): array
    {
        return [
            'detail'     => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(OwnerInvitation::class, 'owner_invitation_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    /** How the event reads on the review screen's history. */
    public function label(): string
    {
        return match ($this->event) {
            self::ISSUED            => 'Invitation issued',
            self::MAIL_SENT         => 'Invitation email sent',
            self::MAIL_FAILED       => 'Invitation email could not be sent',
            self::REMINDED          => 'Reminder sent',
            self::OPENED            => 'Link opened',
            self::OTP_SENT          => 'Verification code sent',
            self::OTP_VERIFIED      => 'Address verified',
            self::OTP_FAILED        => 'Wrong verification code',
            self::OTP_LOCKED        => 'Verification locked after too many attempts',
            self::DRAFT_SAVED       => 'Draft saved',
            self::EVIDENCE_UPLOADED => 'Evidence uploaded',
            self::EVIDENCE_REMOVED  => 'Evidence removed',
            self::SUBMITTED         => 'Response submitted',
            self::EXTENSION_ASKED   => 'More time requested',
            self::EXTENSION_GRANTED => 'More time granted',
            self::EXTENSION_REFUSED => 'More time refused',
            self::RESPONSE_DECIDED  => 'Inspector decided a response',
            self::EVIDENCE_READ     => 'Evidence opened by an officer',
            self::REVOKED           => 'Invitation revoked',
            self::ACCESS_REFUSED    => 'Access refused',
            self::EXPIRED           => 'Invitation expired',
            default                 => ucfirst(str_replace('_', ' ', $this->event)),
        };
    }
}
