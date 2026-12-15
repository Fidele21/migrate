<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A signature bound to the exact content that was signed.
 *
 * content_hash is a SHA-256 of the document at the moment of signing.
 * If the document is altered afterwards the hash no longer matches,
 * and the alteration becomes detectable.
 */
class DocumentSignature extends Model
{
    public const CREATED_AT = 'signed_at';
    public const UPDATED_AT = null;

    protected $fillable = [
        'document_id', 'signer_id', 'certificate_id', 'signer_role', 'signer_name',
        'content_hash', 'signature_method', 'signature_path', 'ip_address', 'stage', 'position', 'remark',
        'signature_value', 'signature_algorithm', 'signed_at',
        /* Set aside when the report went back to be corrected. See
           Document::signatures(), which reads past these. */
        'voided_at', 'voided_by',
    ];

    protected function casts(): array
    {
        return ['signed_at' => 'datetime', 'voided_at' => 'datetime'];
    }

    public function document(): BelongsTo { return $this->belongsTo(Document::class); }
    public function signer(): BelongsTo   { return $this->belongsTo(User::class, 'signer_id'); }
    public function voidedBy(): BelongsTo { return $this->belongsTo(User::class, 'voided_by'); }

    /**
     * Was this signature set aside?
     *
     * It was given, and the record says so. What it no longer does is
     * stand: the report it covered went back to be corrected, so the
     * content it was a statement about is gone, and the officer is
     * asked for the signature again on what replaced it.
     */
    public function isVoided(): bool
    {
        return $this->voided_at !== null;
    }

    public function certificate(): BelongsTo
    {
        return $this->belongsTo(UserCertificate::class, 'certificate_id');
    }

    /** Does this signature still match the document as it stands now? */
    public function isIntact(): bool
    {
        return hash_equals($this->content_hash, $this->document->computeHash());
    }

    /** Was this made with a certificate rather than a registered image? */
    public function isCryptographic(): bool
    {
        return $this->signature_value !== null && $this->certificate_id !== null;
    }

    /**
     * Is the signature itself sound, not merely the hash?
     *
     * isIntact() asks whether the document still matches the hash recorded
     * at signing — but that hash sits in this same database, so anyone able
     * to write here could keep the two in step. This asks the stronger
     * question, and answers it using only the public certificate: did the
     * holder of that private key sign exactly these bytes?
     *
     * Null where there is nothing cryptographic to check, so that a
     * registered-image signature is never reported as having failed.
     */
    public function isVerified(): ?bool
    {
        if (! $this->isCryptographic() || ! $this->certificate) {
            return null;
        }

        return app(\App\Services\CertificateSigner::class)
            ->verify($this->certificate, $this->document->computeHash(), $this->signature_value);
    }
}
