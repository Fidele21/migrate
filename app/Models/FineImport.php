<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One loading of fines recorded on paper.
 *
 * Kept so a batch can be told apart from work raised in the platform, and
 * undone as a batch if it was wrong.
 */
class FineImport extends Model
{
    protected $fillable = [
        'user_id', 'filename', 'file_hash', 'rows_read', 'fines_created',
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

    public function inspections(): HasMany
    {
        return $this->hasMany(Inspection::class, 'import_id');
    }

    /** Has this exact file been loaded before? */
    public static function alreadyLoaded(string $path): ?self
    {
        return static::where('file_hash', hash_file('sha256', $path))->first();
    }
}
