<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a premises owner says about one finding, and what an inspector
 * made of it.
 *
 * One row, two voices, deliberately. The owner writes `status`,
 * `compliance` and `explanation`; an inspector writes `decision` and
 * `decision_note`. The owner can never write the second pair - nothing in
 * the portal's validated input names those columns - and an inspector
 * never rewrites the first: a disagreement is recorded as a rejection
 * with a note, not by correcting what the business said. What the
 * business said is the record.
 *
 * TWO VOCABULARIES, BECAUSE THERE ARE TWO KINDS OF THING TO ANSWER.
 * A checklist requirement is answered `status` - Yes, No or Not
 * applicable - exactly as an inspector answers it on a follow-up visit,
 * and it carries the item's weight, so these rows are what the owner's
 * self-assessed mark is calculated from. A recorded fault carries no
 * weight and is answered `compliance`, by agreeing with it or contesting
 * it. See CLAIMS.
 *
 * NONE OF IT IS A VISIT, AND NONE OF IT IS THE CITY'S MARK. These rows
 * never reach inspection_answers and never create an inspections row: a
 * visit is something an inspector carried out, and only an inspector
 * records one. The mark calculated from them is the owner's
 * self-assessment, labelled as such on every screen that shows it. The
 * official compliance of the premises lives on the inspection and changes
 * only when an inspector changes it through the inspection workflow - see
 * OwnerResponseReviewController, which sends an officer there rather than
 * writing it from the review screen.
 */
class OwnerResponse extends Model
{
    /* ---- What the owner is answering about ---- */

    /**
     * A checklist requirement, by checklist_items id.
     *
     * Keyed to the item and not to the inspector's answer to it, for two
     * reasons: the owner is offered every item on the template, including
     * ones the inspector never answered and which therefore have no
     * inspection_answers row to point at; and a checklist item is the
     * stable identity of a requirement, which is what the inspector's own
     * follow-up form keys its fields on. The two forms now name the same
     * things in the same way.
     */
    public const SUBJECT_ITEM = 'item';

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
     * What each claim means and how it reads. FAULTS ONLY.
     *
     * A checklist item is answered Yes, No or Not applicable, the way an
     * inspector answers it - see `status` below. A fault is not a
     * checklist item: it carries no weight, scores nothing, and is
     * answered by agreeing with it or contesting it. So the two halves of
     * the owner's form speak differently on purpose, and this vocabulary
     * belongs to the fault half.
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
        'status', 'compliance', 'explanation', 'expected_by',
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

    /**
     * The checklist requirement this row answers, where it answers one.
     *
     * Null on a fault row and on the covering statement, which have no
     * item behind them. Needed because the mark is earned weight over
     * possible weight and the weight lives on the item.
     */
    public function item(): BelongsTo
    {
        return $this->belongsTo(ChecklistItem::class, 'subject_id');
    }

    /* ==============================================================
       Answering a checklist requirement
       ============================================================== */

    public function isChecklistItem(): bool
    {
        return $this->subject_type === self::SUBJECT_ITEM;
    }

    /**
     * Did the owner's own answer comply?
     *
     * The same rule InspectionAnswer::complied() applies, and deliberately
     * the same words: most items ask whether something required is
     * present, so "yes" complies; a prohibition item asks whether
     * something forbidden is present - a kitchen at a petrol station - so
     * "no" complies. Two copies of this rule that disagreed would mean an
     * owner's mark and an inspector's mark could not be compared, which is
     * the one thing the mark is for.
     */
    public function complied(): bool
    {
        if (! in_array($this->status, ['yes', 'no'], true)) {
            return false;
        }

        return $this->item?->is_prohibition
            ? $this->status === 'no'
            : $this->status === 'yes';
    }

    /** How the owner's own answer reads. */
    public function verdict(): string
    {
        return match (true) {
            $this->status === null  => 'Not answered',
            $this->status === 'na'  => 'Not applicable',
            $this->complied()       => 'Complies',
            default                 => 'Does not comply',
        };
    }

    public function verdictTone(): string
    {
        return match (true) {
            $this->status === null => 'muted',
            $this->status === 'na' => 'muted',
            $this->complied()      => 'good',
            default                => 'weak',
        };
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
