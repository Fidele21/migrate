<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One correction made to a confirmed fine.
 *
 * Insert only. UPDATED_AT is disabled for the same reason
 * LetterAmendment and DocumentTransition disable it: a row that can be
 * modified is not an audit trail, and this one exists to answer "this
 * fine is not the figure I remember - who changed it, and why".
 *
 * One row per field changed, so a correction that touched the paid
 * amount and the premises name reads as the two separate facts it is
 * rather than as a diff nobody can search.
 *
 * See the migration that creates the table, and FineOverrideController.
 */
class FineAmendment extends Model
{
    public const UPDATED_AT = null;

    /** The fine removed altogether, rather than a field within it. */
    public const DELETED = 'deleted';

    protected $fillable = [
        'fine_id', 'field', 'old_value', 'new_value',
        'reason', 'actor_id', 'actor_role', 'ip_address',
    ];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function fine(): BelongsTo  { return $this->belongsTo(Fine::class); }
    public function actor(): BelongsTo { return $this->belongsTo(User::class, 'actor_id'); }

    /**
     * What this correction changed, in the register's own words.
     *
     * The column names are the platform's; these are what the office
     * calls the same things - "Fine" for the amount, "Faults" for the
     * reason text, as the register's own forms label them.
     */
    public function label(): string
    {
        return match ($this->field) {
            'amount'            => 'Fine amount corrected',
            'amount_paid'       => 'Paid amount corrected',
            'status'            => 'Status changed',
            'due_date'          => 'Due date corrected',
            'issued_on'         => 'Letter date corrected',
            'inspected_on'      => 'Inspection date corrected',
            'reason'            => 'Faults corrected',
            'legal_basis'       => 'Action taken corrected',
            'case_reference'    => 'Letter reference corrected',
            'building_category' => 'Building category corrected',
            'removal_ordered'   => 'Removal order changed',
            'premises_name'     => 'Premises name corrected',
            'premises_owner'    => 'Owner corrected',
            'waiver_letter'     => 'Waiver letter attached',
            self::DELETED       => 'Fine deleted',
            default             => 'Entry corrected',
        };
    }

    /** How a stored value reads on the page, blanks included. */
    public function was(): string { return $this->display($this->old_value); }
    public function now(): string { return $this->display($this->new_value); }

    private function display(?string $value): string
    {
        return ($value === null || $value === '') ? '—' : $value;
    }
}
