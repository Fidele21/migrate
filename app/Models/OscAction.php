<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What the One Stop Center did about an incompliant desk review.
 *
 * The review itself is the Inspection Unit's finding and is never
 * touched from here. This is the Center's answer to it, written by the
 * officer who acted, on the date they acted, with what they did stated
 * in words - and that is deliberately the whole of it. The Center was
 * previously answering refused files by email and telephone, so the
 * platform could show a hundred incompliant reviews and nothing at all
 * about which of them anybody had dealt with.
 *
 * One row settles one review: the Center's decision is either the permit
 * is revoked or it is modified, never both and never neither, so a review
 * carries at most one resolved action. A corrected report reaches this
 * table as a new review from the Unit, not as a second row here.
 */
class OscAction extends Model
{
    protected $fillable = [
        'inspection_id', 'permit_id', 'upi', 'action', 'detail',
        'acted_on', 'resolved', 'actor_id', 'actor_role',
    ];

    protected function casts(): array
    {
        return [
            'acted_on' => 'date',
            'resolved' => 'boolean',
        ];
    }

    /** The decision recorded when a permit already granted is withdrawn on the finding. */
    public const PERMIT_REVOKED = 'permit_revoked';

    /** The decision recorded when the permit is amended rather than withdrawn. */
    public const PERMIT_MODIFICATION = 'permit_modification';

    /**
     * What the Center can decide about an incompliant review, and what
     * each of the two means.
     *
     * Exactly two, because that is the whole of the decision this office
     * is asked for: the file did not comply, and the only question left
     * is whether the permit already granted is withdrawn outright or
     * amended to fit what was actually found. Both settle the matter -
     * there is no interim step kept here, because there is no third way
     * to leave it standing.
     */
    public const ACTIONS = [
        self::PERMIT_REVOKED => [
            'label'  => 'Permit cancelled (revoked)',
            'note'   => 'The permit already granted is withdrawn on this finding.',
            'closes' => true,
        ],
        self::PERMIT_MODIFICATION => [
            'label'  => 'Permit modification',
            'note'   => 'The permit stands, amended to fit what the review actually found.',
            'closes' => true,
        ],
    ];

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(Inspection::class);
    }

    public function permit(): BelongsTo
    {
        return $this->belongsTo(OscPermit::class, 'permit_id');
    }

    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'actor_id');
    }

    public function label(): string
    {
        return self::ACTIONS[$this->action]['label'] ?? $this->action;
    }

    /** The codes a form may submit. */
    public static function codes(): array
    {
        return array_keys(self::ACTIONS);
    }
}
