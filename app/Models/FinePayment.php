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

    /**
     * May this officer be the one who makes this payment count?
     *
     * Two questions, and the second is the one the permission cannot
     * ask. fine.payment.confirm says the office confirms payments at
     * all - the Recovery Officer, city-wide, and the District Revenue
     * Officer, who confirms the money collected in their own district
     * and nobody else's. Which it is lives on the account as
     * district_id, exactly as every other district narrowing in the
     * platform does (see User::coversDistrict()), rather than as a
     * second permission the two roles would have to be kept apart by.
     *
     * A fine with no district on record - a paper row whose district
     * never resolved - is nobody's but a city-wide officer's.
     * coversDistrict() already answers it that way: there is nothing
     * for a district-bound account to match against, so it is left to
     * the Recovery Officer rather than handed to whichever district
     * happens to open it first.
     */
    public function mayBeConfirmedBy(User $user): bool
    {
        return $user->can('fine.payment.confirm')
            && $user->coversDistrict($this->fine?->district_id);
    }

    /**
     * Only the payments this officer may actually confirm.
     *
     * The query form of mayBeConfirmedBy() above, for the two places
     * that need a worklist rather than a yes/no on one row - the
     * register's "awaiting confirmation" panel and the recovery
     * dashboard's chart of the same. Stated here so the panel, the
     * chart and the confirming action can never disagree about whose
     * district a payment belongs to.
     */
    public function scopeAwaitingConfirmationBy($query, User $user)
    {
        return $query->whereNull('confirmed_at')
            ->when(! $user->isCityWide(), fn ($q) => $q->whereHas(
                'fine', fn ($f) => $f->where('district_id', $user->district_id)
            ));
    }
}
