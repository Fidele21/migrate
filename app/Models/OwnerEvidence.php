<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

/**
 * A photograph or document uploaded by a premises owner.
 *
 * Held as evidence, which on this platform means the private disk and no
 * public URL - the same rule InspectionPhoto follows, and the same
 * reasoning: these files are about a named business, and a file served
 * straight off disk is readable by anybody who is sent the address.
 *
 * The owner's own evidence is readable by the owner who uploaded it, for
 * as long as their invitation is live, and by the officers who may review
 * the inspection. Both routes go through OwnerEvidenceController, which
 * asks the question before sending bytes; nothing here builds a URL that
 * bypasses it.
 */
class OwnerEvidence extends Model
{
    protected $table = 'owner_evidence';

    protected $fillable = [
        'owner_invitation_id', 'owner_response_id', 'disk', 'path',
        'original_name', 'mime', 'size_bytes', 'sha256', 'scan_verdict', 'caption',
    ];

    protected function casts(): array
    {
        return ['size_bytes' => 'integer'];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(OwnerInvitation::class, 'owner_invitation_id');
    }

    public function response(): BelongsTo
    {
        return $this->belongsTo(OwnerResponse::class, 'owner_response_id');
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    public function exists(): bool
    {
        return Storage::disk($this->disk)->exists($this->path);
    }

    /** The size as a reader sees it. */
    public function sizeLabel(): string
    {
        $bytes = (int) $this->size_bytes;

        return $bytes >= 1048576
            ? number_format($bytes / 1048576, 1) . ' MB'
            : max(1, (int) round($bytes / 1024)) . ' KB';
    }

    /**
     * Where an officer asks for this file.
     *
     * The owner's own view asks at a different address - one scoped to
     * their token - because the two readers are authorised by entirely
     * different things and sharing one endpoint between them would mean
     * one endpoint holding both rules. See OwnerEvidenceController.
     */
    public function officerUrl(): string
    {
        return route('owner.evidence.show', [
            'invitation' => $this->owner_invitation_id,
            'evidence'   => $this->id,
        ]);
    }

    protected static function booted(): void
    {
        /* Remove the file when the record goes. An owner who deletes a
           photograph from their draft meant to delete the photograph, not
           to leave it on the City's disk unreferenced. */
        static::deleting(function (self $evidence) {
            Storage::disk($evidence->disk)->delete($evidence->path);
        });
    }
}
