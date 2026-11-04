<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * An owner's appeal against a fine already served, and what is proposed
 * in response.
 *
 * The proposal stays here - not on the fine, not on the inspection -
 * until the response letter is approved. That is the whole point: a
 * drafter may change their mind, a reviewer may send it back, and none
 * of that may touch what the register shows until the Chief Inspector
 * has actually signed off on it. See applyOutcome().
 */
class FineAppeal extends Model
{
    public const OPEN      = 'open';
    public const RESPONDED = 'responded';
    public const WITHDRAWN = 'withdrawn';

    /**
     * What the Director found.
     *
     * Recorded, not inferred. Whether a figure moved is a separate
     * question from whether the appeal was allowed: a fine can be
     * correct to the franc and the appeal still deserve an answer
     * saying so, and an appeal allowed in part is not the same letter
     * to receive as one allowed outright. The response letter's wording
     * follows from this - see config('letters.appeal_bodies') - and the
     * arithmetic is checked against it rather than standing in for it.
     */
    public const UPHELD        = 'upheld';
    public const PARTLY_UPHELD = 'partly_upheld';
    public const REJECTED      = 'rejected';

    public const OUTCOMES = [
        self::UPHELD => [
            'label' => 'Allowed',
            'tone'  => 'good',
            'hint'  => 'The appeal succeeds: the fine is reduced or waived, or the '
                     . 'decision itself changes.',
        ],
        self::PARTLY_UPHELD => [
            'label' => 'Allowed in part',
            'tone'  => 'fair',
            'hint'  => 'Some grounds succeed and others do not. Part of the fine stands.',
        ],
        self::REJECTED => [
            'label' => 'Refused',
            'tone'  => 'weak',
            'hint'  => 'The grounds do not succeed. The fine and the decision stand '
                     . 'exactly as served - and the owner is still written to and told so.',
        ],
    ];

    protected $fillable = [
        'fine_id', 'district_id', 'appellant_name', 'appellant_contact',
        'grounds', 'filed_on',
        'evidence_path', 'evidence_name', 'evidence_uploaded_at', 'evidence_uploaded_by',
        'recorded_by', 'recorded_at', 'status', 'outcome',
        'response_document_id', 'proposed_amount', 'proposed_decision',
        'proposal_reason', 'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'filed_on'             => 'date',
            'evidence_uploaded_at' => 'datetime',
            'recorded_at'          => 'datetime',
            'applied_at'           => 'datetime',
            'proposed_amount'      => 'decimal:2',
            'proposed_decision'    => 'array',
        ];
    }

    public function fine(): BelongsTo             { return $this->belongsTo(Fine::class); }
    public function recorder(): BelongsTo         { return $this->belongsTo(User::class, 'recorded_by'); }
    public function evidenceUploader(): BelongsTo { return $this->belongsTo(User::class, 'evidence_uploaded_by'); }
    public function responseDocument(): BelongsTo { return $this->belongsTo(Document::class, 'response_document_id'); }

    public function hasEvidence(): bool
    {
        return $this->evidence_path !== null && $this->evidence_path !== '';
    }

    public function proposesChange(): bool
    {
        return $this->proposed_amount !== null || ! empty($this->proposed_decision);
    }

    /** Whether the appeal succeeded, in whole or in part. */
    public function wasAllowed(): bool
    {
        return in_array($this->outcome, [self::UPHELD, self::PARTLY_UPHELD], true);
    }

    /** Whether the fine is being lifted altogether rather than reduced. */
    public function waivesTheFine(): bool
    {
        return $this->proposed_amount !== null && (float) $this->proposed_amount <= 0.0;
    }

    public function outcomeLabel(): string
    {
        return self::OUTCOMES[$this->outcome]['label'] ?? '—';
    }

    public function outcomeTone(): string
    {
        return self::OUTCOMES[$this->outcome]['tone'] ?? 'na';
    }

    /**
     * May this officer draft the response?
     *
     * The Director of Inspection for this appeal's own district, and
     * nobody else - not the officers who found the fault, who have no
     * part in answering an appeal against it, and not a Director
     * covering a different district.
     */
    public function mayBeDraftedBy(?User $user): bool
    {
        if (! $user || ! $user->can('fine.appeal.respond')) {
            return false;
        }

        if ($this->status !== self::OPEN || $this->response_document_id !== null) {
            return false;
        }

        return $user->can('report.approve') && $user->coversDistrict($this->district_id);
    }

    /**
     * The drafted outcome becomes real.
     *
     * The single place fines.amount or inspections.decision change
     * because of an appeal - called once, from the moment the response
     * letter reaches Document::APPROVED, never before.
     */
    public function applyOutcome(User $actor): void
    {
        DB::transaction(function () use ($actor) {
            if ($this->proposed_amount !== null) {
                $this->fine->applyAppealOutcome($this, $actor);
            }

            if (! empty($this->proposed_decision)) {
                $this->fine->inspection?->applyAppealDecision($this);
            }

            $this->forceFill(['status' => self::RESPONDED, 'applied_at' => now()])->save();
        });
    }
}
