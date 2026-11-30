<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One correction made to a letter's registry entry.
 *
 * Insert only. UPDATED_AT is disabled for the same reason
 * DocumentTransition disables it: a row that can be modified is not an
 * audit trail, and this one exists to answer "the reference on this
 * letter is not the one I remember - who changed it, and why".
 *
 * See the migration that creates the table, and
 * SecretaryController::amendReference()/replaceScan().
 */
class LetterAmendment extends Model
{
    public const UPDATED_AT = null;

    public const REFERENCE = 'reference';
    public const SCAN      = 'scan';

    protected $fillable = [
        'document_id', 'field', 'old_value', 'new_value',
        'superseded_path', 'reason', 'actor_id', 'actor_role', 'ip_address',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function document(): BelongsTo { return $this->belongsTo(Document::class); }
    public function actor(): BelongsTo    { return $this->belongsTo(User::class, 'actor_id'); }

    /** What this correction changed, in the registry's own words. */
    public function label(): string
    {
        return match ($this->field) {
            self::REFERENCE => 'Reference corrected',
            self::SCAN      => 'Signed copy replaced',
            default         => 'Entry corrected',
        };
    }

    /**
     * Which disk the displaced scan is on, or null where there is no
     * file to find. Resolved the same way Document::scanDisk() resolves
     * the current one, so a copy displaced before letter scans moved to
     * the private disk is still located.
     */
    public function supersededDisk(): ?string
    {
        return \App\Services\StoredImage::diskNameFor($this->superseded_path);
    }

    public function hasSupersededFile(): bool
    {
        return $this->supersededDisk() !== null;
    }
}
