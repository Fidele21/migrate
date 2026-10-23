<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class FinePayment extends Model
{
    use SoftDeletes;

    public const UPDATED_AT = null;

    protected $fillable = [
        'fine_id', 'amount', 'paid_on', 'method', 'reference', 'note', 'recorded_by',
        'confirmed_by', 'confirmed_at', 'edited_by', 'edited_at', 'edit_reason',
        'deleted_by', 'delete_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount'       => 'decimal:2',
            'paid_on'      => 'date',
            'created_at'   => 'datetime',
            'confirmed_at' => 'datetime',
            'edited_at'    => 'datetime',
        ];
    }

    public function fine(): BelongsTo      { return $this->belongsTo(Fine::class); }
    public function recorder(): BelongsTo  { return $this->belongsTo(User::class, 'recorded_by'); }
    public function confirmer(): BelongsTo { return $this->belongsTo(User::class, 'confirmed_by'); }
    public function editor(): BelongsTo    { return $this->belongsTo(User::class, 'edited_by'); }
    public function deleter(): BelongsTo   { return $this->belongsTo(User::class, 'deleted_by'); }

    /**
     * Entered by an Assistant Recovery Officer and not yet reviewed -
     * it does not yet count towards what the fine has collected. See
     * Fine::refreshSettlement().
     */
    public function isPending(): bool
    {
        return $this->confirmed_at === null;
    }
}
