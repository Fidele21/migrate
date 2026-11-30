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
 * Several rows may hang off one review, because answering a refused file
 * takes several steps: the applicant is told, corrections come back, the
 * permit is withheld or given. The rows are kept in order and the latest
 * of them says where the matter stands; none of them replaces another.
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

    /**
     * What the Center can have done, and what each of them means.
     *
     * A closed list, because this is reported on: "what became of the
     * files we refused" is a question with countable answers, and free
     * text alone cannot be counted. The words the officer writes are
     * still required alongside - see the detail column - so the code
     * narrows the answer without standing in for it.
     *
     * 'closes' is what the action ordinarily settles. It only seeds the
     * form's own tick: whether the matter is actually finished is the
     * officer's judgement and is stored per row, since corrections can
     * arrive and still leave the file short.
     */
    public const ACTIONS = [
        'applicant_informed' => [
            'label'  => 'Applicant informed',
            'note'   => 'The applicant was told what the review found and what is required.',
            'closes' => false,
        ],
        'file_returned' => [
            'label'  => 'File returned for correction',
            'note'   => 'The submission went back to the applicant to be corrected.',
            'closes' => false,
        ],
        'corrections_received' => [
            'label'  => 'Corrections received',
            'note'   => 'The applicant resubmitted. What was missing has been supplied.',
            'closes' => false,
        ],
        'permit_withheld' => [
            'label'  => 'Permit withheld',
            'note'   => 'No permit issues until the review is satisfied.',
            'closes' => true,
        ],
        'permit_revoked' => [
            'label'  => 'Permit revoked',
            'note'   => 'A permit already granted was withdrawn on this finding.',
            'closes' => true,
        ],
        'referred_inspection' => [
            'label'  => 'Referred to the Inspection Unit',
            'note'   => 'Sent back for a site visit or a second reading of the file.',
            'closes' => false,
        ],
        'permit_issued' => [
            'label'  => 'Permit issued after correction',
            'note'   => 'The corrected submission met the requirements and the permit was given.',
            'closes' => true,
        ],
        'no_action' => [
            'label'  => 'No action required',
            'note'   => 'The finding does not bear on a permit this office holds.',
            'closes' => true,
        ],
        'other' => [
            'label'  => 'Other',
            'note'   => 'Stated in the report below.',
            'closes' => false,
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
