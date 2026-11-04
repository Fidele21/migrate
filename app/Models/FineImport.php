<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;

/**
 * One loading of fines recorded on paper.
 *
 * Kept so a batch can be told apart from work raised in the platform, and
 * undone as a batch if it was wrong.
 */
class FineImport extends Model
{
    protected $fillable = [
        'user_id', 'filename', 'file_hash', 'stored_path', 'rows_read', 'fines_created',
        'rows_skipped', 'entities_created', 'total_amount', 'report', 'note',
    ];

    protected function casts(): array
    {
        return [
            'report'       => 'array',
            'total_amount' => 'decimal:2',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function fines(): HasMany
    {
        return $this->hasMany(Fine::class, 'import_id');
    }

    /*
     * There is deliberately no inspections() here. Loading the register
     * creates fines and nothing else: an inspection in this platform means
     * somebody went and looked at a building, and stub rows standing in for
     * paper fines made the dashboard count visits that never happened. The
     * import_id column stays on inspections so the migration that removed
     * those stubs can be relied upon and re-run.
     */

    /** Money recorded against anything in this batch. */
    public function payments(): HasManyThrough
    {
        return $this->hasManyThrough(FinePayment::class, Fine::class, 'import_id', 'fine_id');
    }

    /** Appeals filed against anything in this batch. */
    public function appeals(): HasManyThrough
    {
        return $this->hasManyThrough(FineAppeal::class, Fine::class, 'import_id', 'fine_id');
    }

    /** Has this exact file been loaded before? */
    public static function alreadyLoaded(string $path): ?self
    {
        return static::where('file_hash', hash_file('sha256', $path))->first();
    }

    /**
     * Why this batch can no longer be deleted, or null if it still can.
     *
     * A wrongly loaded sheet should be removable whole - that is the point
     * of recording which batch a fine came from. But two things happen to a
     * fine after it is loaded that are nobody's to erase: a payment, which
     * is money the city received and a receipt somebody holds, and an
     * appeal, which is a business stating its case and being answered.
     * Where either exists the batch stays, and the fines that should not
     * have been loaded are removed or cancelled one at a time instead.
     *
     * Read by FineImportController, both to show the officer whether the
     * batch can go and to refuse the deletion if it cannot.
     */
    public function cannotBeDeletedBecause(): ?string
    {
        if ($this->payments()->exists()) {
            return 'Payments have been recorded against fines in this batch. '
                 . 'Deleting it would erase money the city has taken in, so the batch stays. '
                 . 'Cancel the individual fines that should not have been loaded.';
        }

        if ($this->appeals()->exists()) {
            return 'A business has appealed a fine in this batch. '
                 . 'An appeal and its response are a record of what the city decided, '
                 . 'so the batch stays. Cancel the individual fines that should not '
                 . 'have been loaded.';
        }

        return null;
    }
}
