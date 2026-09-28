<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A signing certificate belonging to one officer.
 *
 * Holds the public certificate in the clear, because anyone may need it to
 * check a signature, and the PKCS#12 bundle encrypted. The password that
 * opens the bundle is never stored: it is asked for at the moment of
 * signing and forgotten when the request ends.
 */
class UserCertificate extends Model
{
    protected $fillable = [
        'user_id', 'subject_name', 'subject_email', 'issuer_name',
        'serial_number', 'fingerprint', 'certificate_pem', 'bundle',
        'valid_from', 'valid_to', 'registered_at', 'revoked_at', 'revoked_reason',
    ];

    /* The bundle is hidden as well as encrypted: it should never reach a
       view, a log line or a JSON response by accident. */
    protected $hidden = ['bundle'];

    protected function casts(): array
    {
        return [
            /* Encrypted with the application key, which lives in the
               environment. A database taken on its own cannot be opened. */
            'bundle'        => 'encrypted',
            'valid_from'    => 'datetime',
            'valid_to'      => 'datetime',
            'registered_at' => 'datetime',
            'revoked_at'    => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function signatures(): HasMany
    {
        return $this->hasMany(DocumentSignature::class, 'certificate_id');
    }

    public function isExpired(): bool
    {
        return $this->valid_to !== null && $this->valid_to->isPast();
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    /** May this certificate be used to sign right now? */
    public function isUsable(): bool
    {
        if ($this->isRevoked() || $this->isExpired()) {
            return false;
        }

        return $this->valid_from === null || $this->valid_from->isPast();
    }

    /**
     * Why it cannot be used, in words a signer can act on.
     */
    public function unusableReason(): ?string
    {
        if ($this->isRevoked()) {
            return 'This certificate was withdrawn on '
                 . $this->revoked_at->format('j M Y') . '.';
        }

        if ($this->isExpired()) {
            return 'This certificate expired on '
                 . $this->valid_to->format('j M Y') . '. Register the renewed one.';
        }

        if ($this->valid_from && $this->valid_from->isFuture()) {
            return 'This certificate is not valid until '
                 . $this->valid_from->format('j M Y') . '.';
        }

        return null;
    }

    /** Days remaining, so a renewal can be chased before signing stops. */
    public function daysUntilExpiry(): ?int
    {
        return $this->valid_to ? now()->diffInDays($this->valid_to, false) : null;
    }
}
