<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * What a premises owner says about one finding, and what an inspector
 * made of it.
 *
 * One row, two voices, deliberately. The owner writes `compliance` and
 * `explanation`; an inspector writes `decision` and `decision_note`. The
 * owner can never write the second pair - nothing in the portal's
 * validated input names those columns - and an inspector never rewrites
 * the first: a disagreement is recorded as a rejection with a note, not
 * by correcting what the business said. What the business said is the
 * record.
 *
 * Nothing here is a compliance status. `compliance` is the owner's claim
 * about a finding, and reads as such everywhere it is shown. The
 * official status of the premises lives on the inspection and changes
 * only when an inspector changes it through the inspection workflow -
 * see OwnerResponseReviewController, which sends an officer there rather
 * than writing it from the review screen.
 */
class OwnerResponse extends Model
{
    /* ---- What the owner is answering about ---- */

    /** A checklist item that did not comply, by inspection_answers id. */
    public const SUBJECT_ANSWER = 'answer';

    /** A fault recorded at the visit, by inspection_faults id. */
    public const SUBJECT_FAULT = 'fault';

    /** The covering statement. One per invitation, no subject id. */
    public const SUBJECT_OVERALL = 'overall';

    /* ---- The owner's claim ---- */
    public const COMPLIED     = 'complied';
    public const IN_PROGRESS  = 'in_progress';
    public const NOT_COMPLIED = 'not_complied';
    public const DISPUTED     = 'disputed';
    public const NOT_APPLICABLE = 'na';

    /**
     * What each claim means and how it reads.
     *
     * The wording matters more here than it looks. These labels appear in
     * a portal read by a business owner who may be reading about a fine,
     * and on a review screen read by the officer who recorded the fault.
     * Both have to recognise their own position in the words.
     */
    public const CLAIMS = [
        self::COMPLIED => [
            'label' => 'Put right',
            'note'  => 'The requirement is now met. Attach what shows it.',
            'tone'  => 'good',
        ],
        self::IN_PROGRESS => [
            'label' => 'Being put right',
            'note'  => 'Work is under way. Say by when it will be done.',
            'tone'  => 'fair',
        ],
        self::NOT_COMPLIED => [
            'label' => 'Not yet put right',
            'note'  => 'Accepted, and not yet done. Say why.',
            'tone'  => 'weak',
        ],
        self::DISPUTED => [
            'label' => 'I disagree with this finding',
            'note'  => 'Explain what you believe is wrong about it. '
                     . 'The finding itself stands unless an inspector changes it.',
            'tone'  => 'weak',
        ],
        self::NOT_APPLICABLE => [
            'label' => 'Does not apply to this premises',
            'note'  => 'Explain why it does not apply.',
            'tone'  => 'fair',
        ],
    ];

    /* ---- The inspector's decision ---- */
    public const ACCEPTED = 'accepted';
    public const REJECTED = 'rejected';
    public const CLARIFY  = 'clarify';

    public const DECISIONS = [
        self::ACCEPTED => ['label' => 'Accepted',               'tone' => 'good'],
        self::REJECTED => ['label' => 'Rejected',               'tone' => 'weak'],
        self::CLARIFY  => ['label' => 'Clarification requested', 'tone' => 'fair'],
    ];

    /**
     * The inspector's half is not fillable, on purpose.
     *
     * Everything an owner submits reaches a model through fill() or
     * update() somewhere, and one careless array merge is all it would
     * take for a request to carry its own decision. Leaving these out of
     * $fillable means that merge cannot write them however the request is
     * shaped; recordDecision() below sets them explicitly, which is the
     * only path there is.
     */
    protected $fillable = [
        'owner_invitation_id', 'inspection_id',
        'subject_type', 'subject_id',
        'compliance', 'explanation', 'expected_by',
    ];

    protected function casts(): array
    {
        return [
            'expected_by' => 'date',
            'decided_at'  => 'datetime',
        ];
    }

    public function invitation(): BelongsTo
    {
        return $this->belongsTo(OwnerInvitation::class, 'owner_invitation_id');
    }

    public function inspection(): BelongsTo
    {
        return $this->belongsTo(Inspection::class);
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }

    public function evidence(): HasMany
    {
        return $this->hasMany(OwnerEvidence::class, 'owner_response_id')->orderBy('id');
    }

    /** How the owner's claim reads. Blank where they have not answered yet. */
    public function claimLabel(): string
    {
        return self::CLAIMS[$this->compliance]['label'] ?? 'No answer';
    }

    public function claimTone(): string
    {
        return self::CLAIMS[$this->compliance]['tone'] ?? 'muted';
    }

    public function decisionLabel(): ?string
    {
        return self::DECISIONS[$this->decision]['label'] ?? null;
    }

    public function decisionTone(): string
    {
        return self::DECISIONS[$this->decision]['tone'] ?? 'muted';
    }

    public function isDecided(): bool
    {
        return $this->decision !== null;
    }

    /**
     * Record an inspector's decision on this response.
     *
     * The only path that writes the inspector's half. Takes the officer
     * rather than reading auth() so that the caller - which has already
     * authorised them - is the one that says who it was.
     */
    public function recordDecision(string $decision, ?string $note, User $officer): void
    {
        abort_unless(array_key_exists($decision, self::DECISIONS), 422,
            'That is not a decision this platform records.');

        $this->forceFill([
            'decision'      => $decision,
            'decision_note' => $note,
            'decided_by'    => $officer->id,
            'decided_at'    => now(),
        ])->save();
    }
}
