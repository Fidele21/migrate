<?php

namespace App\Models;

use App\Support\Kigali;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * An invitation for one premises owner to answer one inspection.
 *
 * This object is a credential, and nearly everything unusual about it
 * follows from that.
 *
 * THE TOKEN IS NEVER STORED. What goes in the email is a 32-byte random
 * string; what goes in the database is its SHA-256. The application can
 * check a token it is handed and cannot produce one it was not - so a
 * database dump, a backup, a reporting replica or a stray log line is not
 * a set of working keys. A lost link is re-issued and never recovered,
 * which is a deliberate inconvenience: there is no code path here that
 * could be tricked into printing one.
 *
 * EXPIRY IS A DATE, NOT A STATUS. `status` is a convenience for lists and
 * is only ever as current as the last thing that wrote it. Every guard
 * below asks the clock instead. If the scheduler stops, if owners:remind
 * is never installed, if a row says "verified" six months after its
 * deadline - the portal still refuses it, because nothing about refusing
 * depends on a job having run.
 *
 * ACCEPTING WORK AND BEING READABLE ARE DIFFERENT QUESTIONS. At the
 * deadline the portal stops taking drafts, uploads and submissions. For a
 * short grace period afterwards the owner can still open what they sent -
 * see config/owner_portal.php - because somebody who submitted at
 * midnight on the last day should be able to look at their own answer the
 * next morning, and a page that has gone blank reads like the City lost
 * it.
 *
 * ONE INSPECTION, NAMED ON THE ROW. inspection_id and entity_id are read
 * from here and never derived from anything a visitor sends. That is what
 * makes an invitation structurally incapable of reaching a second
 * inspection: there is no request shape that changes which inspection
 * this row names.
 */
class OwnerInvitation extends Model
{
    /* ---- Where it has got to ---- */
    public const PENDING   = 'pending';
    public const OPENED    = 'opened';
    public const VERIFIED  = 'verified';
    public const SUBMITTED = 'submitted';
    public const EXPIRED   = 'expired';
    public const REVOKED   = 'revoked';

    public const STATUSES = [
        self::PENDING   => ['label' => 'Sent, not opened',    'tone' => 'muted'],
        self::OPENED    => ['label' => 'Opened',              'tone' => 'fair'],
        self::VERIFIED  => ['label' => 'Owner signed in',     'tone' => 'fair'],
        self::SUBMITTED => ['label' => 'Answered',            'tone' => 'good'],
        self::EXPIRED   => ['label' => 'Expired unanswered',  'tone' => 'weak'],
        self::REVOKED   => ['label' => 'Revoked',             'tone' => 'weak'],
    ];

    /** Nothing in the application moves a row out of one of these. */
    public const FINAL_STATUSES = [self::SUBMITTED, self::REVOKED];

    /**
     * Everything that decides access is kept out of $fillable.
     *
     * status is in the list because the issuing service sets it on
     * create; nothing else that matters is. The OTP columns, the
     * timestamps, the revocation and the extension are all written by the
     * named methods below, so no mass assignment anywhere - now or in
     * three years - can verify an address, move a deadline or un-revoke
     * an invitation.
     */
    protected $fillable = [
        'inspection_id', 'entity_id', 'email', 'recipient_name', 'recipient_role',
        'token_hash', 'responds_by', 'expires_at', 'status', 'created_by',
    ];

    /** Neither secret is ever serialised into a response or a log. */
    protected $hidden = ['token_hash', 'otp_hash'];

    protected function casts(): array
    {
        return [
            'responds_by'            => 'datetime',
            'expires_at'             => 'datetime',
            'otp_expires_at'         => 'datetime',
            'otp_sent_at'            => 'datetime',
            'first_opened_at'        => 'datetime',
            'verified_at'            => 'datetime',
            'submitted_at'           => 'datetime',
            'reminded_at'            => 'datetime',
            'revoked_at'             => 'datetime',
            'extension_requested_at' => 'datetime',
            'extension_decided_at'   => 'datetime',
            'otp_attempts'           => 'integer',
            'extension_days'         => 'integer',
        ];
    }

    /* ==============================================================
       Relations
       ============================================================== */

    public function inspection(): BelongsTo { return $this->belongsTo(Inspection::class); }
    public function entity(): BelongsTo     { return $this->belongsTo(Entity::class); }
    public function createdBy(): BelongsTo  { return $this->belongsTo(User::class, 'created_by'); }
    public function revokedBy(): BelongsTo  { return $this->belongsTo(User::class, 'revoked_by'); }

    public function extensionDecidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'extension_decided_by');
    }

    public function responses(): HasMany
    {
        return $this->hasMany(OwnerResponse::class, 'owner_invitation_id');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(OwnerEvidence::class, 'owner_invitation_id')->orderBy('id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(OwnerInvitationEvent::class, 'owner_invitation_id')
                    ->orderByDesc('created_at')->orderByDesc('id');
    }

    /* ==============================================================
       The token
       ============================================================== */

    /**
     * A fresh token, and the hash to store for it.
     *
     * random_bytes() and not Str::random(), though the two happen to use
     * the same source today: this is the key to an inspection file, and
     * the line that generates it should say in its own right that it is
     * cryptographic rather than depend on a helper's implementation
     * staying that way.
     *
     * Base64url rather than hex, so the link is 43 characters instead of
     * 64 - the same 256 bits either way, and these are read off one
     * screen and opened on another.
     *
     * @return array{0: string, 1: string}  the raw token, then its hash
     */
    public static function mintToken(): array
    {
        $raw = rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');

        return [$raw, self::hashToken($raw)];
    }

    /** How a token becomes the thing the database holds. */
    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    /**
     * The invitation a token names, or null.
     *
     * Null and never an exception: the caller turns every miss into the
     * same 404, because a token that names nothing has to look exactly
     * like a token that names something private. Any difference between
     * the two - a different page, a different status code, a different
     * response worth measuring - is a way to ask this platform whether a
     * given link was ever issued.
     */
    public static function byToken(?string $token): ?self
    {
        if (! is_string($token) || $token === '' || strlen($token) > 128) {
            return null;
        }

        return static::where('token_hash', self::hashToken($token))->first();
    }

    /* ==============================================================
       May it be used?

       Asked of the clock, never of the status column. See the class
       docblock for why.
       ============================================================== */

    public function isRevoked(): bool   { return $this->revoked_at !== null; }
    public function isSubmitted(): bool { return $this->submitted_at !== null; }

    /** Past the date the owner was asked to answer by. */
    public function isPastDeadline(): bool
    {
        return $this->responds_by !== null && $this->responds_by->isPast();
    }

    /** Past the point at which the link stops answering at all. */
    public function hasExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    /**
     * May the owner still save, upload or submit?
     *
     * The single question every write in the portal asks. Four ways to
     * fail and each of them is final from the owner's side: an answer
     * already submitted is not edited, a revoked invitation is dead, and
     * a deadline that has passed is a deadline.
     */
    public function mayAcceptWork(): bool
    {
        return ! $this->isRevoked()
            && ! $this->isSubmitted()
            && ! $this->isPastDeadline()
            && ! $this->hasExpired();
    }

    /** May the owner open the portal at all, even read-only? */
    public function mayBeRead(): bool
    {
        return ! $this->isRevoked() && ! $this->hasExpired();
    }

    /**
     * Why the portal is closed, in the words the owner is shown.
     *
     * One sentence per reason, and each of them says what to do next. A
     * closed door with no explanation sends somebody to the Unit's
     * switchboard; this is the cheaper answer for everybody.
     */
    public function closedReason(): ?string
    {
        return match (true) {
            $this->isRevoked() => 'This invitation has been withdrawn by the Inspection Unit. '
                . 'If you believe that is a mistake, contact the officer who wrote to you.',

            $this->isSubmitted() => 'You have already submitted your response to this inspection. '
                . 'It is with the Inspection Unit, and you can still read what you sent.',

            $this->hasExpired() => 'This invitation has expired and can no longer be opened. '
                . 'Contact the Inspection Unit if you still need to respond.',

            $this->isPastDeadline() => 'The period for responding to this inspection closed on '
                . $this->deadlineLabel() . '. You can still read the findings, '
                . 'but nothing further can be added.',

            default => null,
        };
    }

    /* ==============================================================
       The remaining period, as the portal states it
       ============================================================== */

    /** Whole days left before the deadline. Negative once it has passed. */
    public function daysLeft(): int
    {
        return (int) Kigali::today()->diffInDays(
            $this->responds_by->copy()->timezone(Kigali::ZONE)->startOfDay(),
            false
        );
    }

    /** The deadline as a reader in Kigali sees it. */
    public function deadlineLabel(): string
    {
        return $this->responds_by->copy()->timezone(Kigali::ZONE)->format('j F Y');
    }

    /**
     * "6 days left", in one line.
     *
     * Required to be on every portal screen, so it is stated once here
     * rather than assembled in three templates that will drift apart.
     */
    public function remainingLabel(): string
    {
        if ($this->isSubmitted()) {
            return 'Submitted on ' . $this->submitted_at->copy()
                ->timezone(Kigali::ZONE)->format('j F Y') . '.';
        }

        $days = $this->daysLeft();

        return match (true) {
            $days < 0   => 'The response period closed on ' . $this->deadlineLabel() . '.',
            $days === 0 => 'Today is the last day to respond, by ' . $this->deadlineLabel() . '.',
            $days === 1 => 'One day left. Your response is due by ' . $this->deadlineLabel() . '.',
            default     => $days . ' days left. Your response is due by ' . $this->deadlineLabel() . '.',
        };
    }

    /** Close enough to the deadline that the portal should say so loudly. */
    public function isUrgent(): bool
    {
        return ! $this->isSubmitted() && $this->daysLeft() <= 3;
    }

    public function statusLabel(): string
    {
        return self::STATUSES[$this->currentStatus()]['label'] ?? $this->currentStatus();
    }

    public function statusTone(): string
    {
        return self::STATUSES[$this->currentStatus()]['tone'] ?? 'muted';
    }

    /**
     * The status as it actually stands, not as it was last written.
     *
     * An invitation whose deadline passed last night is expired whether
     * or not anything has run since. Officers' lists read this rather
     * than the column, so a stopped scheduler shows the truth.
     */
    public function currentStatus(): string
    {
        return match (true) {
            $this->isRevoked()      => self::REVOKED,
            $this->isSubmitted()    => self::SUBMITTED,
            $this->isPastDeadline() => self::EXPIRED,
            default                 => $this->status,
        };
    }

    /* ==============================================================
       Proving the address
       ============================================================== */

    /**
     * Issue a one-time code and return it for sending.
     *
     * Returned rather than mailed from here: a model that sends email is
     * a model that cannot be tested without a mail fake, and the service
     * that calls this is the thing that knows whether a send succeeded.
     * The plain code exists only inside that one call stack - what is
     * stored is a hash, for the same reason the token is.
     */
    public function issueOtp(): string
    {
        $length = (int) config('owner_portal.otp.length', 6);

        /* random_int, not rand or mt_rand. A predictable code on a
           verification step is the same defect as a predictable token. */
        $code = str_pad((string) random_int(0, (10 ** $length) - 1), $length, '0', STR_PAD_LEFT);

        $this->forceFill([
            'otp_hash'       => Hash::make($code),
            'otp_expires_at' => now()->addMinutes((int) config('owner_portal.otp.ttl_minutes', 10)),
            'otp_sent_at'    => now(),
            /* Attempts reset with the code. The limit is "guesses at this
               code", not "guesses ever" - otherwise an owner who mistyped
               five times last week could never get in again. The resend
               throttle below is what stops that becoming unlimited
               guessing overall. */
            'otp_attempts'   => 0,
        ])->save();

        return $code;
    }

    /** Too many wrong guesses at the current code. */
    public function otpIsLocked(): bool
    {
        return $this->otp_attempts >= (int) config('owner_portal.otp.max_attempts', 5);
    }

    /** A new code may not be asked for yet. */
    public function otpResendTooSoon(): bool
    {
        $wait = (int) config('owner_portal.otp.resend_seconds', 60);

        return $this->otp_sent_at !== null
            && $this->otp_sent_at->copy()->addSeconds($wait)->isFuture();
    }

    /**
     * Check a code the owner typed.
     *
     * Every failure costs an attempt, including a code that has expired:
     * a submission against a dead code is still a guess, and not counting
     * it would leave a window in which guessing is free.
     *
     * A correct code is consumed. The hash is cleared on the way out, so
     * the same code cannot be replayed - by the owner on a second device,
     * by anybody who read it over their shoulder, or from a request
     * captured in a proxy log.
     */
    public function verifyOtp(string $code): bool
    {
        if ($this->otp_hash === null || $this->otpIsLocked()) {
            return false;
        }

        if ($this->otp_expires_at === null || $this->otp_expires_at->isPast()) {
            $this->increment('otp_attempts');

            return false;
        }

        if (! Hash::check($code, $this->otp_hash)) {
            $this->increment('otp_attempts');

            return false;
        }

        $this->forceFill([
            'otp_hash'       => null,
            'otp_expires_at' => null,
            'otp_attempts'   => 0,
            'verified_at'    => $this->verified_at ?? now(),
            'status'         => in_array($this->status, self::FINAL_STATUSES, true)
                                    ? $this->status
                                    : self::VERIFIED,
        ])->save();

        return true;
    }

    /* ==============================================================
       Marking what happened
       ============================================================== */

    /**
     * Note that the link has been followed.
     *
     * Returns true only the first time, so the caller can record one
     * "opened" event rather than one per page load. An owner refreshing
     * the landing screen eleven times should not fill the audit trail
     * with eleven identical lines and bury the attempt that matters.
     */
    public function markOpened(): bool
    {
        $first   = $this->first_opened_at === null;
        $changes = [];

        if ($first) {
            $changes['first_opened_at'] = now();
        }

        if ($this->status === self::PENDING) {
            $changes['status'] = self::OPENED;
        }

        if ($changes) {
            $this->forceFill($changes)->save();
        }

        return $first;
    }

    /**
     * Write one line to the audit trail.
     *
     * Everything goes through here, so that no caller has to remember to
     * attach the request it arrived on - which is the detail that gets
     * forgotten, and the detail a dispute turns on.
     */
    public function record(
        string $event,
        string $actorType = OwnerInvitationEvent::OWNER,
        ?User $actor = null,
        array $detail = [],
        ?Request $request = null,
    ): OwnerInvitationEvent {
        /* A scheduled sweep arrives from nowhere in particular. request()
           still answers in a console process - with an empty Request whose
           ip() is the loopback or nothing at all - and recording that as
           the address an event came from would be a small untruth in a
           table whose only value is that it contains none. */
        $request ??= app()->runningInConsole() ? null : request();

        return $this->events()->create([
            'event'      => $event,
            'actor_type' => $actorType,
            'actor_id'   => $actor?->id,
            'ip_address' => $request?->ip(),
            /* Truncated to the column rather than left to be rejected by
               the database: a long agent string must never be the reason
               an audit row fails to be written. */
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 255) : null,
            'detail'     => $detail ?: null,
        ]);
    }

    /* ==============================================================
       Asking for more time
       ============================================================== */

    public function hasOpenExtensionRequest(): bool
    {
        return $this->extension_requested_at !== null
            && $this->extension_decided_at === null;
    }

    /**
     * May the owner ask for more time?
     *
     * Once, and not after the period has closed. An extension asked for
     * after the deadline is a reopening, which is a different decision
     * and takes a fresh invitation.
     */
    public function mayRequestExtension(): bool
    {
        return $this->mayAcceptWork()
            && $this->extension_requested_at === null;
    }

    /* ==============================================================
       Scopes
       ============================================================== */

    /* ==============================================================
       Which officers may read this at all

       Stated once, here, in two forms that have to agree: the question
       asked of one row, and the same question asked as a query. Three
       controllers and one listing ask it - the invitation screens, the
       review screen and the evidence endpoint - and a district rule
       copied into four places is a district rule that will be four
       slightly different rules within a year.

       The rule itself is not novel: it is the one the inspection lists,
       the dashboard and InspectionPhotoController already apply.
       City-wide viewers read everything, a district viewer reads their own
       district, and the officers who conducted the visit read their own
       work wherever it was. The last clause is why the inspector who
       recorded a fault can read the owner's answer to it.

       Reading, note, and not acting. Issuing and withdrawing an
       invitation take owner.invite on top of this; see
       OwnerInvitationController.
       ============================================================== */

    /** May this officer read this invitation? */
    public function readableBy(?User $officer): bool
    {
        if (! $officer || ! $officer->is_active || ! $this->inspection) {
            return false;
        }

        if ($officer->can('inspection.view.all')) {
            return true;
        }

        if ($officer->can('inspection.view.district')
            && $officer->coversDistrict($this->inspection->district_id)) {
            return true;
        }

        return $this->inspection->conductedBy($officer);
    }

    /**
     * The same rule as a query.
     *
     * forOfficer() is the scope that already expresses "conducted by",
     * team membership and all, so the third clause is its clause rather
     * than a second opinion about what conducting an inspection means.
     */
    public function scopeVisibleTo($query, User $officer)
    {
        if (! $officer->is_active) {
            return $query->whereRaw('1 = 0');
        }

        /* A city-wide account holding the district grant covers every
           district - that is exactly what User::coversDistrict() answers
           for isCityWide(), and the query has to agree with it or the
           same officer would be admitted by the single-row check and
           shown an empty list. */
        if ($officer->can('inspection.view.all')
            || ($officer->can('inspection.view.district') && $officer->isCityWide())) {
            return $query;
        }

        return $query->whereHas('inspection', function ($inspection) use ($officer) {
            $inspection->where(function ($w) use ($officer) {
                if ($officer->can('inspection.view.district')) {
                    $w->where('district_id', $officer->district_id);

                    /* An officer standing in for a district office reads
                       that district's queue too, or the office has been
                       handed over in name only - the same allowance
                       User::coversDistrict() makes for the single-row
                       check above. */
                    $acting = $officer->actingDelegation();

                    if ($acting && $acting->district_id !== null) {
                        $w->orWhere('district_id', $acting->district_id);
                    }
                }

                $w->orWhere(fn ($own) => $own->forOfficer($officer));
            });
        });
    }

    /** Still live: not revoked, not answered, deadline not passed. */
    public function scopeLive($query)
    {
        return $query->whereNull('revoked_at')
                     ->whereNull('submitted_at')
                     ->where('responds_by', '>', now());
    }

    /** Waiting on an officer: answered, with responses nobody has decided. */
    public function scopeAwaitingReview($query)
    {
        return $query->whereNotNull('submitted_at')
            ->whereHas('responses', fn ($q) => $q->whereNull('decision'));
    }
}
