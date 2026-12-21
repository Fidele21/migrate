<?php

namespace App\Models;

use App\Support\ComplianceBand;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A site visit.
 *
 * An inspection is bound to the checklist version it was assessed under,
 * so its score can always be reproduced exactly as it stood on the day.
 * Editing a checklist weight afterwards creates a new version; it does
 * not rewrite what was already found.
 *
 * Where the premises is — district, sector, cell, coordinates — belongs
 * to the entity, not to the visit. A petrol station does not move
 * between inspections.
 */
class Inspection extends Model
{
    use SoftDeletes;

    public const DRAFT     = 'draft';
    public const COMPLETED = 'completed';

    /**
     * What the inspection team decided, set directly rather than read
     * off the score - asked for after their own recommendations, on
     * the same form.
     *
     * More than the four ComplianceBand reaches by percentage: a
     * score-based "Improvement notice and fine" was always one band,
     * because a mark alone cannot say whether a fine follows an
     * improvement notice or not. The team now says which.
     *
     * One of them is recorded on every completed inspection - the
     * decision is what settles whether a letter is owed at all, so an
     * inspection cannot be completed without one. See
     * InspectionController::validated() and letterIsRequired().
     */
    public const DECISION_COMPLIANT          = 'compliant';

    /**
     * Met in part - some of what was required is in place, some is not.
     *
     * Only offered on a substructure-stage construction inspection (see
     * SUBSTRUCTURE_DECISIONS): foundation work is either there or it
     * isn't for most of what the checklist asks, but a site can still be
     * found partly short of it. Substructure work is never answered by
     * a letter regardless of which of its four decisions is recorded -
     * see letterNeverApplies() - so this carries no sanction of its own.
     */
    public const DECISION_PARTIAL_COMPLY     = 'partial_comply';

    /**
     * Not compliant, with nothing further named.
     *
     * The team found the requirements unmet and says so, without the
     * finding itself carrying a particular sanction - either because
     * what follows is stated in the letter, or because one of the codes
     * below is chosen alongside it. Every code except Compliant may be
     * combined with it: "incompliant and a fine" is one decision stated
     * in two parts, which is how the unit writes it.
     */
    public const DECISION_INCOMPLIANT        = 'incompliant';
    public const DECISION_IMPROVEMENT_LETTER = 'improvement';
    public const DECISION_FINE               = 'fine';
    public const DECISION_REMOVAL            = 'removal';
    public const DECISION_TEMPORARY_CLOSURE  = 'temporary_closure';
    public const DECISION_PERMANENT_CLOSURE  = 'permanent_closure';

    /** Label, short form and tone for each - the same shape ComplianceBand's own entries carry. */
    public const DECISIONS = [
        self::DECISION_COMPLIANT => [
            'label' => 'Compliant', 'short' => 'Compliant', 'colour' => '#4CAF50', 'tone' => 'good',
            'note'  => 'Decided by the inspection team: no action required.',
        ],
        self::DECISION_PARTIAL_COMPLY => [
            'label' => 'Partial Comply', 'short' => 'Partial', 'colour' => '#F39C12', 'tone' => 'fair',
            'note'  => 'Decided by the inspection team: some of what is required is met, some is not. '
                     . 'Substructure only - no letter follows, see letterNeverApplies().',
        ],
        self::DECISION_INCOMPLIANT => [
            'label' => 'Incompliant', 'short' => 'Incompliant', 'colour' => '#E57373', 'tone' => 'weak',
            'note'  => 'Decided by the inspection team: the requirements are not met. '
                     . 'What is required is stated in the letter the report travels with.',
        ],
        self::DECISION_IMPROVEMENT_LETTER => [
            'label' => 'Improvement letter', 'short' => 'Improvement', 'colour' => '#64B5F6', 'tone' => 'fair',
            'note'  => 'Decided by the inspection team: corrective action required, no penalty.',
        ],
        self::DECISION_FINE => [
            'label' => 'Fine', 'short' => 'Fine', 'colour' => '#F39C12', 'tone' => 'weak',
            'note'  => 'Decided by the inspection team: corrective action required, penalty applies.',
        ],
        self::DECISION_REMOVAL => [
            'label' => 'Removal', 'short' => 'Removal', 'colour' => '#D35400', 'tone' => 'poor',
            'note'  => 'Decided by the inspection team: the structure or works must be removed.',
        ],
        self::DECISION_TEMPORARY_CLOSURE => [
            'label' => 'Temporary closure', 'short' => 'T. Closure', 'colour' => '#E74C3C', 'tone' => 'poor',
            'note'  => 'Decided by the inspection team: operations suspended until corrected.',
        ],
        self::DECISION_PERMANENT_CLOSURE => [
            'label' => 'Permanent closure', 'short' => 'P. Closure', 'colour' => '#B71C1C', 'tone' => 'poor',
            'note'  => 'Decided by the inspection team: the premises should not operate.',
        ],
    ];

    /**
     * The decisions a desk review may record: it complies, or it does not.
     *
     * A desk review is a judgement on a file, not on a premises. Nobody
     * stands anywhere: an officer reads an application and says whether
     * what was submitted meets the requirements. The sanctions below -
     * a fine, a closure, a removal order - have nothing to act upon,
     * because nothing has yet been built or opened, so offering them
     * invites a decision that could not be carried out. The reviewer
     * chooses between the two answers the review actually has.
     *
     * The codes are the platform's own rather than a second vocabulary:
     * a desk review bands, counts and reports as Compliant or
     * Incompliant like everything else.
     */
    public const DESK_REVIEW_DECISIONS = [
        self::DECISION_COMPLIANT,
        self::DECISION_INCOMPLIANT,
    ];

    /**
     * The decisions a substructure-stage construction inspection may
     * record.
     *
     * Foundation work is buried and finished before superstructure
     * begins - see the migration that added the stage column - so there
     * is nothing left standing for a fine, a closure or an improvement
     * letter to act on once the visit is over. What is left to say is
     * whether the foundation met the requirements, partly met them, or
     * did not - and, where it did not, whether what is already in the
     * ground has to come out. None of the four is ever answered by a
     * letter; see letterNeverApplies().
     */
    public const SUBSTRUCTURE_DECISIONS = [
        self::DECISION_COMPLIANT,
        self::DECISION_PARTIAL_COMPLY,
        self::DECISION_INCOMPLIANT,
        self::DECISION_REMOVAL,
    ];

    /**
     * The decisions that order something done to the premises itself.
     *
     * A removal, a temporary closure, a permanent closure. Every other
     * finding describes what was met and what was not, or what is owed
     * for it; these three say the works come down or the doors shut, and
     * they are the only ones whose consequence is visible from the
     * street.
     *
     * Grouped and named because the One Stop Center is asked about
     * exactly these three at its counter, and about nothing else that
     * has no money in it. "What is owed on this plot" the fine register
     * answers. "May this place still open, and is what stands here
     * coming down" was answered by a telephone call to the Unit until
     * the Center could read these for itself - see
     * App\Services\OscRegister::ISSUE_KINDS, which offers them as a
     * kind of issue of their own.
     *
     * A set, not a ranking. DECISION_SEVERITY is the ranking and holds
     * these three at its top end; this is the three, in the order the
     * platform states them.
     */
    public const ORDER_DECISIONS = [
        self::DECISION_REMOVAL,
        self::DECISION_TEMPORARY_CLOSURE,
        self::DECISION_PERMANENT_CLOSURE,
    ];

    /**
     * The decisions a category - and, for construction, a stage - may
     * choose from, in the same shape and order as DECISIONS itself - so
     * the form offering the choice and the validator accepting it read
     * one list, not two.
     *
     * @return array<string, array<string, string>>
     */
    public static function decisionsFor(?string $typeCode, ?string $stage = null): array
    {
        if ($typeCode === 'desk_review') {
            return array_intersect_key(self::DECISIONS, array_flip(self::DESK_REVIEW_DECISIONS));
        }

        if ($typeCode === 'construction' && strtolower((string) $stage) === 'substructure') {
            return array_intersect_key(self::DECISIONS, array_flip(self::SUBSTRUCTURE_DECISIONS));
        }

        return self::DECISIONS;
    }

    /**
     * Severity order, weakest first.
     *
     * More than one decision may now be chosen for the same inspection -
     * a fine alongside a removal order, say. band() and deliberation()
     * still owe the rest of the platform one answer, so where several
     * apply the most severe of them is the one shown; this is what
     * "most severe" means.
     */
    public const DECISION_SEVERITY = [
        self::DECISION_COMPLIANT,
        /* Short of compliant but short of plain incompliant too - see
           SUBSTRUCTURE_DECISIONS. */
        self::DECISION_PARTIAL_COMPLY,
        /* Least severe of the findings that are not compliant: it says
           the requirements are unmet and no more, so where a specific
           sanction is chosen alongside it that sanction is the headline
           - "incompliant and removal" bands as a removal. */
        self::DECISION_INCOMPLIANT,
        self::DECISION_IMPROVEMENT_LETTER,
        self::DECISION_FINE,
        self::DECISION_REMOVAL,
        self::DECISION_TEMPORARY_CLOSURE,
        self::DECISION_PERMANENT_CLOSURE,
    ];

    /**
     * Set by a caller that has answered the siting question in bulk;
     * null means nobody has, and hasSitingViolation() asks for itself.
     * Not an attribute - it is never stored, never mass-assigned, and
     * never part of the record.
     */
    public ?bool $sitingVerdict = null;

    /**
     * The permit the One Stop Center gave for this file, and where the
     * review stands with that office - both hung on the row by
     * App\Services\OscRegister for a whole page at once.
     *
     * Declared properties for the same reason $sitingVerdict above is
     * one: assigning to an undeclared property on an Eloquent model
     * makes it an attribute, and an attribute is something the model
     * will try to persist. Neither of these is stored, neither is mass
     * assignable, and neither is part of the record.
     */
    public ?OscPermit $oscPermit = null;
    public ?string $oscStanding = null;

    protected $fillable = [
        'import_id',
        'case_reference',
        'entity_id',
        'template_id',
        'type_code',
        'inspection_date',
        'visit_type',
        'previous_inspection_id',
        'visit_number',
        'status',
        'inspector_id',
        'inspector_name',
        'district_id',
        'observations',
        'recommendations',
        'decision',
        'original_decision',
        'decision_appeal_id',
        'decided_at',
        'decided_by',
        /* The team's answer to whether this premises owes a letter -
           asked only of a plain Incompliant finding, see
           letterIsOptional(). Null where it was never asked. */
        'letter_required',
        'owner_recommendations',
        'owner_rep_name',
        'earned_score',
        'possible_score',
        'compliance',
        'legacy_id',
        'deleted_by',
        'deleted_reason',
        'stage',
        'permit_number',
        'permit_expiry',
        'contractor',
        'supervisor',
        'building_status',
        'dwelling_unit',
        'has_physical_plan',
        'building_category',
        'on_main_corridor',
        'corridor_road',
        'application_number',
        'permit_issued_on',
        'reviewed_on',

        /* Wastewater — none of these could ever be saved before this
           line existed. Mass assignment silently drops any key not
           listed here; there is no error to point at when it happens,
           which is exactly what cost an entire night tracing one
           missing field. */
        'occupation_permit_number',
        'occupation_permit_year',
        'manager_name',
        'manager_telephone',
        'wastewater_system_type',
        'wastewater_system_type_other',
        'stp_type',
        'stp_type_other',
        'design_capacity_m3',
        'population_served',
        'water_consumption_m3',
        'year_constructed',
        'last_maintenance_date',
        'last_desludging_date',
        'desludging_frequency',
        'operational_status',
        'stp_general_condition',
        'effluent_test_date',
        'laboratory_name',
        'final_discharge_point',
        'septic_tank_type',
        'septic_chamber_count',
        'septic_tank_material',
        'septic_tank_capacity',
        'septic_year_installed',
        'distance_to_foundation_m',
        'septic_tank_location',
        'absorption_field_condition',
        'effluent_disposal_method',
        'desludging_provider',
        'tank_adequacy',
        'septic_observations',
        'non_compliances',
        'non_compliances_other',
        'key_findings',
        'environmental_risks',
        'wastewater_compliance_status',
        'decision_taken',
        'wastewater_fine_amount',
        'wastewater_compliance_deadline',
        'wastewater_followup_date',
    ];

       protected function casts(): array
    {
        return [
            'inspection_date' => 'date',
            'earned_score'    => 'decimal:2',
            'possible_score'  => 'decimal:2',
            'compliance'      => 'decimal:2',
            /* Several decisions may now apply to one inspection - a fine
               alongside a removal order, say - so this is a set of codes,
               not one. Stored as JSON; nothing downstream reads the
               column directly, only through this cast. */
            'decision'          => 'array',
            'original_decision' => 'array',
            /* Three states, not two: true, false, and null for "the
               team was never asked" - which letterIsRequired() reads as
               required. A boolean cast leaves null as null (it is a
               primitive cast), so the third state survives the cast;
               nothing may give this column a default. */
            'letter_required'   => 'boolean',
            'decided_at'        => 'datetime',
            'permit_expiry'     => 'date',
            'has_physical_plan' => 'boolean',
            'on_main_corridor' => 'boolean',
            'permit_issued_on' => 'date',
            'reviewed_on'      => 'date',

            /* Without these, the blade partial's optional($inspection
               ->last_maintenance_date)->format(...) calls would fatal
               the moment any of these actually held a value — optional()
               guards against null, not against a plain, uncast string. */
            'last_maintenance_date'          => 'date',
            'last_desludging_date'           => 'date',
            'effluent_test_date'             => 'date',
            'wastewater_compliance_deadline' => 'date',
            'wastewater_followup_date'       => 'date',
            'non_compliances'                => 'array',
        ];
    }

    /* ==============================================================
       Relations
       ============================================================== */

    public function entity(): BelongsTo   { return $this->belongsTo(Entity::class); }
    public function template(): BelongsTo { return $this->belongsTo(ChecklistTemplate::class, 'template_id'); }
    public function inspector(): BelongsTo{ return $this->belongsTo(User::class, 'inspector_id'); }
    public function previous(): BelongsTo { return $this->belongsTo(Inspection::class, 'previous_inspection_id'); }

    public function answers(): HasMany { return $this->hasMany(InspectionAnswer::class); }

    public function team(): HasMany
    {
        return $this->hasMany(InspectionTeamMember::class)
            ->orderByDesc('is_lead')
            ->orderBy('id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(InspectionPhoto::class)->orderBy('id');
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /* ==============================================================
       State
       ============================================================== */

    public function isFollowUp(): bool { return $this->visit_type === 'followup'; }
    public function isDraft(): bool    { return $this->status === self::DRAFT; }
    public function isComplete(): bool { return $this->status === self::COMPLETED; }

    /* ==============================================================
       Scoring
       ============================================================== */

    /**
     * Recompute the score from the recorded answers.
     *
     * Items marked not applicable are excluded from both the earned and
     * the possible total, so a requirement that does not apply neither
     * helps nor penalises.
     *
     * A prohibition item is scored the other way about: it asks whether
     * something forbidden is present — a kitchen at a petrol station —
     * so "no" earns the points. Scoring it the usual way would award
     * marks for the hazard itself.
     *
     * The result is stored rather than computed on demand, because a
     * report must reproduce the figure arrived at on the day, not one
     * recalculated under a later version of the checklist.
     */
    public function recalculate(): void
    {
        $earned   = 0.0;
        $possible = 0.0;

        foreach ($this->answers()->with('item')->get() as $answer) {
            if (! in_array($answer->status, ['yes', 'no'], true)) {
                continue;
            }

            $item = $answer->item;

            if (! $item) {
                continue;
            }

            $weight    = (float) $item->max_score;
            $possible += $weight;

            $complied = $item->is_prohibition
                ? $answer->status === 'no'
                : $answer->status === 'yes';

            if ($complied) {
                $earned += $weight;
            }
        }

        $this->earned_score   = round($earned, 2);
        $this->possible_score = round($possible, 2);
        $this->compliance     = $possible > 0 ? round(100 * $earned / $possible, 2) : 0;

        $this->save();
    }
    
        /**
     * The Wastewater Management Inspection detail record, where this
     * inspection is one. One row per inspection — held here rather than
     * on the shared answers table, since nothing about this category is
     * a checklist item with a score.
     */
    public function wastewaterInspection(): \Illuminate\Database\Eloquent\Relations\HasOne
    {
        return $this->hasOne(\App\Models\WastewaterInspection::class);
    }

    /** How many checklist items are still unanswered. */
    public function unanswered(): int
    {
        if (! $this->template) {
            return 0;
        }

        $total = $this->template->sections()
            ->withCount('items')->get()->sum('items_count');

        return max(0, $total - $this->answers()->whereNotNull('status')->count());
    }
    
    public function fines(): HasMany
    {
        return $this->hasMany(\App\Models\Fine::class);
    }

    /* ==============================================================
       What the score means
       ============================================================== */

    /**
     * The consequence this score carries.
     *
     * Held in ComplianceBand so the thresholds are defined once. They
     * decide what happens to a premises, so they must not be restated in
     * each view that displays them.
     */
        /**
     * Items where the requirement is about where the station physically
     * sits, not how it is run. Plot size, clearance from power lines,
     * distance from sensitive areas — none of these can be corrected by
     * better housekeeping, and a station sited wrongly does not become
     * rightly sited by scoring well elsewhere. Failing any one of them
     * means permanent closure regardless of the overall percentage.
     */
    public const PETROL_SITING_ITEMS = [51, 55, 56];
    public const PETROL_WETLAND_ZONING_CODES = ['W2', 'W3', 'W4', 'W5', 'WB'];

    /**
     * The decisions actually recorded, valid codes only - never null,
     * so every caller can iterate it without first checking.
     *
     * @return array<int, string>
     */
    public function decisions(): array
    {
        return collect((array) $this->decision)
            ->filter(fn ($d) => isset(self::DECISIONS[$d]))
            ->values()
            ->all();
    }

    public function hasDecision(string $code): bool
    {
        return in_array($code, $this->decisions(), true);
    }

    /**
     * Whichever removal or closure this inspection ordered.
     *
     * More than one may stand at once - the decision is a set, and a
     * removal alongside a temporary closure is one finding stated in two
     * parts - so this answers with all of them rather than with the
     * severest. A caller that needs one word has band() and
     * deliberation() for that.
     *
     * In ORDER_DECISIONS' own order rather than the order they happen to
     * sit in the column: a screen listing them must not reorder itself
     * because two inspectors ticked the same two boxes in a different
     * sequence.
     *
     * @return array<int, string>
     */
    public function orders(): array
    {
        $recorded = $this->decisions();

        return array_values(array_filter(
            self::ORDER_DECISIONS,
            fn (string $code) => in_array($code, $recorded, true)
        ));
    }

    /** Did this inspection order a removal or a closure at all? */
    public function ordersSomething(): bool
    {
        return $this->orders() !== [];
    }

    /**
     * An appeal's outcome becomes the recorded decision.
     *
     * Called only from FineAppeal::applyOutcome(), itself reached only
     * at the response letter's approval - so decisions() never shows a
     * revised decision before the City has actually signed off on it.
     */
    public function applyAppealDecision(FineAppeal $appeal): void
    {
        if (empty($appeal->proposed_decision)) {
            return;
        }

        /* What the sealed report states, kept before it is replaced.
           Kept only the first time: the signed PDF says what it has
           always said however many appeals follow it, so a second
           appeal amends the current decision without rewriting what the
           report is on record as stating.

           The seal itself is never reopened. A report is an account of
           what was found on a date, not a running balance, and its
           signature covers bytes that re-rendering would invalidate.
           The amendment travels alongside it instead - see
           decisionAmendmentNote(), which every fresh rendering prints. */
        if ($this->original_decision === null) {
            $this->original_decision = $this->decisions();
        }

        $this->decision           = $appeal->proposed_decision;
        $this->decision_appeal_id = $appeal->id;
        $this->save();
    }

    /** Whether an appeal has changed the decision the sealed report states. */
    public function decisionAmendedOnAppeal(): bool
    {
        return $this->decision_appeal_id !== null && $this->original_decision !== null;
    }

    /* ==============================================================
       A desk review that goes back to its reviewer
       ============================================================== */

    /**
     * Is this desk review waiting on a decision from its reviewer?
     *
     * Two ways in, and they are the same state: nobody can act until
     * the Unit says whether the submission complies.
     *
     * It decided nothing. Sealed, completed, and recording no finding
     * either way - 180 of the One Stop Center's 644 are in exactly this
     * state. The Center cannot withhold a permit on it and the owner
     * cannot be told anything, so it goes back.
     *
     * Or the Center has answered it. The Unit refused the file, the
     * Center recorded what it did about it and marked the matter closed,
     * and the question now is whether the submission complies after
     * all. Only the office that read the file may answer that, so it
     * goes back too - and if the answer is still incompliant, recording
     * it moves decided_at forward and the file returns to the Center's
     * worklist. That is the loop, and decided_at is what closes it.
     *
     * Asked of a loaded row here and of the database in
     * OscRegister::standingQuery() and
     * DeskReviewDecisions::awaitingQuery(); all three have to agree, so
     * the conditions are stated in the same order in each.
     */
    public function awaitsReviewerDecision(): bool
    {
        if ($this->type_code !== 'desk_review' || ! $this->hasSealedReport()) {
            return false;
        }

        if ($this->status !== self::COMPLETED) {
            return false;
        }

        if (! $this->statesCompliance()) {
            return true;
        }

        return $this->hasDecision(self::DECISION_INCOMPLIANT)
            && $this->answeredSinceTheDecision();
    }

    /**
     * Does the recorded decision say anything about compliance?
     *
     * A decision of 'fine' alone does not, and neither does an empty
     * set or a null. The same question OscRegister asks the database
     * with LIKE '%compliant%', which matches both codes because one
     * contains the other.
     */
    public function statesCompliance(): bool
    {
        return $this->hasDecision(self::DECISION_COMPLIANT)
            || $this->hasDecision(self::DECISION_INCOMPLIANT);
    }

    /**
     * Has the Center closed its part since the decision was recorded?
     *
     * An OSC action answers the finding in front of it, not one since
     * revised - so an action acted on before the current decision is
     * not an answer to it. Where decided_at is null there is no
     * decision to be before, and any closing action counts: that is the
     * state of every review on the register at the moment this column
     * was added, and the backfill dates the rest.
     */
    public function answeredSinceTheDecision(): bool
    {
        return static::query()
            ->whereKey($this->getKey())
            ->answeredSinceDecision()
            ->exists();
    }

    /**
     * The reviewer's decision, recorded.
     *
     * The seal is never reopened, exactly as it is not for an appeal.
     * A report is an account of what was found on a date, not a running
     * balance, and its signature covers bytes that re-rendering would
     * invalidate. So what the sealed report states is kept the first
     * time the decision moves away from it, and the amendment travels
     * alongside the file instead - see decisionAmendmentNote().
     *
     * @param  array<int, string>  $decisions
     */
    public function recordReviewerDecision(array $decisions, User $reviewer): void
    {
        $decisions = collect($decisions)
            ->filter(fn ($d) => in_array($d, self::DESK_REVIEW_DECISIONS, true))
            ->unique()
            ->values()
            ->all();

        if ($decisions === []) {
            return;
        }

        /* Kept only the first time, for the same reason the appeal path
           keeps it only once: the signed PDF says what it has always
           said however many times the decision is revisited after it. */
        if ($this->original_decision === null && $this->decisions() !== []) {
            $this->original_decision = $this->decisions();
        }

        $this->decision   = $decisions;
        $this->decided_at = now();
        $this->decided_by = $reviewer->id;
        $this->save();
    }

    /**
     * The decision as the sealed report states it.
     *
     * @return array<int, string>
     */
    public function originalDecisions(): array
    {
        return collect((array) $this->original_decision)
            ->filter(fn ($d) => isset(self::DECISIONS[$d]))
            ->values()
            ->all();
    }

    /**
     * The line a reader needs when a fresh rendering disagrees with the
     * signed report in their hand.
     *
     * Printed wherever the decision is drawn from the database - the
     * report preview, the Word and PDF exports, the inspection screen -
     * because the sealed file itself cannot be changed to say it, and a
     * reader with no way to account for the difference is entitled to
     * assume the worse explanation.
     */
    public function decisionAmendmentNote(): ?string
    {
        /* Two ways the live decision can differ from the sealed one: an
           appeal the City answered, and a desk review its reviewer was
           asked to decide again. Both keep original_decision, both
           leave the seal alone, and a reader holding the signed paper
           is owed the same sentence either way - which is why this is
           one method and not two. */
        if ($this->original_decision === null) {
            return null;
        }

        $was = collect($this->originalDecisions())
            ->map(fn ($d) => self::DECISIONS[$d]['label'])
            ->implode(', ');

        $sealed = $this->report()?->sealed_at?->format('j F Y');

        $why = $this->decisionAmendedOnAppeal()
            ? 'Amended on appeal #' . $this->decision_appeal_id . '.'
            : 'Decided again by the reviewer'
              . ($this->decided_at ? ' on ' . $this->decided_at->format('j F Y') : '') . '.';

        return $why . ' '
            . ($sealed ? "The report sealed {$sealed} states " : 'The sealed report states ')
            . ($was !== '' ? $was : 'no decision')
            . ', which stands as the account of what was found on the day of the visit.';
    }

    public function band(): array
    {
        /* The team's own decision, where they made one, wins outright -
           "instead of" the score, not alongside it. A siting violation
           and a low mark are still worth knowing, but they no longer
           get the last word once a decision is recorded.

           More than one may be chosen now; the most severe carries the
           band, but every one of them is still kept under 'decisions'
           for callers - the report among them - that owe the reader
           the whole picture, not just its headline. */
        if ($chosen = $this->decisions()) {
            $top = collect($chosen)
                ->sortBy(fn ($d) => array_search($d, self::DECISION_SEVERITY, true))
                ->last();

            return self::DECISIONS[$top] + ['key' => $top, 'decisions' => $chosen];
        }

        if ($this->hasSitingViolation()) {
            return ComplianceBand::BANDS['permanent'] + [
                'key'  => 'permanent',
                'note' => 'Siting requirement not met — the location itself '
                        . 'does not comply, whatever the overall score.',
            ];
        }

        return ComplianceBand::for((float) $this->compliance);
    }

    /**
     * Whether a petrol station failed one of the siting requirements —
     * plot size, power line clearance, or distance from sensitive areas.
     * Checked only for petrol stations; every other category is judged
     * on its score alone.
     */
        public function hasSitingViolation(): bool
    {
        /* A verdict a caller already worked out for a whole set of
           inspections at once (see InspectionStats::inScope). The two
           lookups below cost one query each, per inspection, which is
           nothing for a single report and ruinous for a list of five
           hundred. Handing the answer in here keeps band(),
           isCompliant() and deliberation() exactly as they are while
           costing such a caller nothing at all. */
        if ($this->sitingVerdict !== null) {
            return $this->sitingVerdict;
        }

        if ($this->type_code !== 'petrol') {
            return false;
        }

        /* Every zoning the premises spans, not just the primary one.
           A premises can sit across a Master Plan boundary, and a
           station whose wetland zoning was the officer's second choice
           is sited just as wrongly as one whose wetland zoning came
           first. Asked of the set. */
        if ($this->entity?->hasWetlandZoning()) {
            return true;
        }

        return $this->answers()
            ->whereIn('item_id', self::PETROL_SITING_ITEMS)
            ->where('status', 'no')
            ->exists();
    }

    /** ['Improvement notice and fine', 'weak'] — label and tone. */
    public function deliberation(): array
    {
        $band = $this->band();

        return [$band['label'], $band['tone']];
    }

        public function isCompliant(): bool
    {
        /* Asked through band() rather than decided separately, so this
           can never disagree with what band() itself just said.

           Compliant must stand alone: it means nothing else applies, so
           it is never read as true merely because it happens to be one
           of several codes chosen. */
        if ($chosen = $this->decisions()) {
            return $chosen === [self::DECISION_COMPLIANT];
        }

        if ($this->hasSitingViolation()) {
            return false;
        }

        return ComplianceBand::isCompliant((float) $this->compliance);
    }

    /* ==============================================================
       Who may act on it
       ============================================================== */

    /**
     * Was this inspection carried out by the given officer?
     *
     * A report or letter may only be drafted and edited by an officer who
     * was there. A supervisor may verify, return and sign — but writing
     * findings for a site one did not visit is a different thing, and the
     * platform should not permit it.
     *
     * The name is matched as well as the account, because team members
     * were recorded by name before every officer had an account.
     */
    public function conductedBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        $onTeam = $this->team()
            ->where(function ($q) use ($user) {
                $q->where('user_id', $user->id)
                  ->orWhereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($user->name))]);
            })
            ->exists();

        if ($onTeam) {
            return true;
        }

        /* Recording an inspection is not the same as conducting one.

           This used to return true for inspector_id outright, which meant an
           officer entering a colleague's findings counted as having been on
           the visit: they were named on the report as an inspector and asked
           to sign for work they had not seen. Conducting the inspection is
           now stated on the form - the recorder appears on the team if, and
           only if, they were chosen.

           The recorder still stands where there is no team to read: a draft
           saved before anyone was named, and the inspections recorded before
           the team became a list of accounts. Without this, those records
           would have nobody who could edit or sign them at all. */
        return $this->inspector_id === $user->id
            && ! $this->team()->exists();
    }

    /**
     * The same question as conductedBy(), asked of a list.
     *
     * conductedBy() answers it for one record and is what the edit and
     * signature checks use. Every listing asked something different -
     * "inspector_id is me" - so an officer who was on the visit but whose
     * colleague typed the record in had the right to edit work that never
     * appeared on their own dashboard, in their drafts, or in their
     * completed count. The team has equal rights over the work; now the
     * lists say so too.
     *
     * The two definitions must stay in step, which a test asserts by
     * running both over the same records.
     *
     * Named forOfficer() rather than conductedBy() because a scope cannot
     * share a name with a real method: PHP resolves Inspection::conductedBy()
     * to the instance method above and never reaches the scope at all.
     */
    public function scopeForOfficer($query, User $user)
    {
        $name = mb_strtolower(trim($user->name));

        return $query->where(function ($q) use ($user, $name) {
            $q->whereHas('team', fn ($t) => $t
                    ->where('user_id', $user->id)
                    ->orWhereRaw('LOWER(TRIM(name)) = ?', [$name]))

                /* The recorder stands only where there is no team to read:
                   a draft saved before anybody was named, and the records
                   made before the team became a list of accounts. */
                ->orWhere(fn ($r) => $r
                    ->where('inspector_id', $user->id)
                    ->whereDoesntHave('team'));
        });
    }

    /**
     * The same question asked of several officers at once: carried out
     * by any one of them.
     *
     * One inspection, not one per officer - a visit two of them made
     * together comes back once, however many of them are named, so a
     * figure counted from this is a count of work rather than of
     * credits. Nobody named means nobody conducted it, which is no
     * inspections rather than all of them.
     *
     * @param  iterable<\App\Models\User>  $users
     */
    public function scopeForAnyOfficer($query, $users)
    {
        $users = collect($users);

        if ($users->isEmpty()) {
            return $query->whereRaw('1 = 0');
        }

        return $query->where(function ($q) use ($users) {
            foreach ($users as $user) {
                $q->orWhere(fn ($inner) => $inner->forOfficer($user));
            }
        });
    }

    /** The officer recorded as leading the visit. */
    public function lead(): ?InspectionTeamMember
    {
        return $this->team->firstWhere('is_lead', true) ?? $this->team->first();
    }

    /* ==============================================================
       Documents
       ============================================================== */

    /** The report for this inspection, if one has been drafted. */
    public function report(): ?Document
    {
        /* Off the loaded documents where they are loaded, for the same
           reason accompanyingLetter() does it: My Box asks this of
           every row it lists, and a query a row is a query a row. */
        if ($this->relationLoaded('documents')) {
            return $this->documents->where('type', 'report')->sortByDesc('id')->first();
        }

        return $this->documents()->where('type', 'report')->latest('id')->first();
    }

    /* Whether the Director has closed the report is hasSealedReport(),
       further down. There were two methods asking it - reportIsSigned()
       as well - and the letter rule asked the one whose name read as
       "the officers have signed", which is a different question and is
       now reportSignedByTeam(). */

    /**
     * Have the officers who conducted the visit signed the report?
     *
     * The Director's approval is not asked for here, and that is the
     * point. Drafting used to wait on the seal, which meant the letter
     * could not be started until the Director had signed - so the
     * Director signed the report, the letter was then written, and the
     * Director saw the two documents days apart. The letter is now
     * written on the team's own signatures, and reaches the Director
     * with the report it belongs to.
     *
     * See Document::teamHasSigned() for what counts as the team having
     * signed - a sealed report included, since it cannot have sealed
     * without them.
     */
    public function reportSignedByTeam(): bool
    {
        return (bool) $this->report()?->teamHasSigned();
    }

    /**
     * A letter from this inspection that has already gone to the owner.
     *
     * Either recorded as issued or actually dispatched; the registry sets
     * the second and the workflow the first, and a letter that has one
     * without the other has still been served.
     */
    public function servedLetter(): ?Document
    {
        return $this->documents()
            ->where('type', 'letter')
            ->where(fn ($q) => $q
                ->where('status', Document::ISSUED)
                ->orWhereNotNull('dispatched_at'))
            ->latest('id')
            ->first();
    }

    /**
     * The letter standing against this inspection right now, if any.
     *
     * Soft-deleted letters do not count - that is what discarding one is
     * for, see LetterController::destroy() - so this is the one answer to
     * "is a letter already in progress here", for both a letter still
     * being drafted and one already served: at most one may ever stand at
     * once. A second letter against the same findings would cite the same
     * visit twice.
     */
    public function activeLetter(): ?Document
    {
        return $this->documents()->where('type', 'letter')->latest('id')->first();
    }

    /**
     * Categories whose findings are never answered by a letter.
     *
     * A desk review is the one of them. It answers an application, and
     * the answer is the report: the applicant is told the outcome of the
     * review, not ordered to put right something on a site nobody
     * visited. There is no premises to serve, no deadline to run and no
     * corrective action to demand - so a desk review that found the
     * application wanting owes no letter either, and its report seals on
     * the Director's signature alone.
     */
    public const LETTERLESS_TYPES = ['desk_review'];

    /**
     * What the unit calls this kind of inspection.
     *
     * Read from config/inspection_types, which is where the platform
     * declares its categories - the sidebar, the router and the per-type
     * dashboards all come from there, and so should a document heading.
     *
     * It was written out by hand in three places instead: the
     * inspection page's breadcrumb and the headings of the two report
     * documents, each naming two or three categories and defaulting
     * everything else to a building. A desk review is not a building,
     * and its report was headed as one.
     */
    public function typeName(): string
    {
        foreach (config('inspection_types.groups', []) as $group) {
            if (isset($group['types'][$this->type_code]['name'])) {
                return $group['types'][$this->type_code]['name'];
            }
        }

        /* A record whose category has since been taken out of the config
           still has to print as something. Its own code, tidied, says
           more than a category it does not belong to. */
        return Str::headline((string) $this->type_code);
    }

    /**
     * Is this a category - or, for construction, a stage - whose report
     * is the whole answer?
     *
     * Substructure work is buried and finished before superstructure
     * begins (see SUBSTRUCTURE_DECISIONS); there is nothing standing
     * for a letter to require of anyone, whichever of its four
     * decisions was recorded, so it is letterless exactly as a desk
     * review is - and, via mayBeFined(), fineless with it.
     */
    public function letterNeverApplies(): bool
    {
        return self::letterNeverAppliesTo($this->type_code, $this->stage);
    }

    /* ==============================================================
       How a queue names this kind of work
       ============================================================== */

    /**
     * The kind of work this is, as a queue should band it.
     *
     * Usually the category's own name. Construction is the exception,
     * and the unit's own vocabulary is the reason: "Ongoing
     * Construction" covers two visits that have almost nothing in
     * common. Superstructure is the ongoing inspection proper - works
     * standing above ground, scored against the permit, answerable by
     * a letter. Substructure is the foundation inspection: buried and
     * finished before superstructure begins, never answered by a letter
     * whatever it decides (see letterNeverApplies()), and chosen from
     * four decisions of its own rather than the full set.
     *
     * Banding the two together put foundation visits and ongoing ones
     * in one pile, which is not how the officers work through them. So
     * the stage decides the name, and a queue grouped by this shows
     * "Foundation Inspection" and "Ongoing Inspection" apart.
     *
     * Static and taking the parts rather than reading $this, because
     * the queues group documents - a report or a letter, each reaching
     * its inspection - and one of them has no inspection at all.
     */
    public static function categoryLabelFor(?string $typeCode, ?string $stage = null): string
    {
        if ($typeCode === null || $typeCode === '') {
            return 'Other';
        }

        if ($typeCode === 'construction') {
            return strtolower(trim((string) $stage)) === 'substructure'
                ? 'Foundation Inspection'
                : 'Ongoing Inspection';
        }

        try {
            return \App\Http\Controllers\InspectionTypeController::resolve($typeCode)['name'];
        } catch (\Throwable $e) {
            return Str::headline($typeCode);
        }
    }

    /** The same, asked of a record. */
    public function categoryLabel(): string
    {
        return self::categoryLabelFor($this->type_code, $this->stage);
    }

    /**
     * Does a percentage mean anything on this inspection?
     *
     * Not on a desk review, and not on a construction visit of either
     * stage. A desk review reads an application against a checklist of
     * what the file must contain; a construction visit checks works in
     * progress against the approved permit. Both record what is present
     * and what is not, and in neither case does the proportion stand
     * for the quality of anything - a foundation is laid correctly or
     * it is not, and 62% of a permit's conditions is not a grade.
     *
     * The figure is still computed and still stored, because the
     * checklist is still answered and the record is still a record.
     * What this governs is whether a screen prints it as a mark, where
     * printing it invites a reader to compare two things that do not
     * compare.
     */
    public static function scoreIsMeaningfulFor(?string $typeCode): bool
    {
        return ! in_array($typeCode, ['desk_review', 'construction'], true);
    }

    /** The same, asked of a record. */
    public function scoreIsMeaningful(): bool
    {
        return self::scoreIsMeaningfulFor($this->type_code);
    }

    /**
     * The same question asked of a category and a stage alone.
     *
     * Needed because the inspection form has to ask it before there is a
     * record to ask it of - and asks it of a different field: the stage
     * is chosen in building_status on the form and lands in the stage
     * column on the record. The rule itself lives here once, so the
     * form, the validator and the model cannot come apart.
     */
    public static function letterNeverAppliesTo(?string $typeCode, ?string $stage): bool
    {
        if ($typeCode === 'construction' && strtolower(trim((string) $stage)) === 'substructure') {
            return true;
        }

        return in_array($typeCode, self::LETTERLESS_TYPES, true);
    }

    /**
     * Can money ever be owed on this inspection?
     *
     * A fine is not raised by a fault being recorded. It is proposed on
     * the sealed report, confirmed by the Secretary against the letter
     * that served it, and paid against that letter's reference - see
     * ProposedFine and FineController::confirm(). Every step after the
     * first runs through the letter.
     *
     * So a category that is never answered by a letter can carry no
     * fine: a figure raised there could not be confirmed, served or
     * collected, and would sit in the Secretary's queue for ever.
     *
     * Asked of the same list the letter rule reads, so the two cannot
     * come apart: wherever a letter never follows, nor does a fine.
     *
     * A desk review no longer records a fault at all - the schedule does
     * not reach it, see config('construction.fault_schedules') - so what
     * this governs is the rows recorded before that. They keep their
     * place in the record, because a record is a record, and they are
     * shown everywhere without their figures.
     */
    public function mayBeFined(): bool
    {
        if ($this->letterNeverApplies()) {
            return false;
        }

        /* And where the team themselves said no letter follows. The
           symmetry above is the whole point of this method: wherever
           there is no letter there is no money, whether the category
           never had one or the team decided this premises did not need
           one. A figure raised here could not be confirmed or served
           either way.

           InspectionController::validated() refuses the waiver while
           priced faults are recorded, so in practice there is nothing
           for this to withdraw; it stands for the records waived before
           that rule, and so that the two cannot come apart. */
        return ! $this->letterWaived();
    }

    /**
     * Does this inspection owe a letter at all?
     *
     * A compliant finding closes the matter by itself: there is nothing
     * to require of the owner, so no letter is drafted and the report
     * seals on its own. Every other finding is an instruction to
     * somebody, and the instruction travels on paper - except where the
     * category has nobody to instruct, see LETTERLESS_TYPES.
     *
     * With one question left to the officers who were there. Where the
     * team found the requirements unmet and named nothing further, they
     * say whether this premises has to be written to; a plain
     * Incompliant finding is the one case the platform cannot settle
     * from the record alone. See letterIsOptional(), which is where
     * that question is bounded, and which answers it for nobody else -
     * a sanction, a desk review and a substructure visit are each
     * decided as they always were.
     *
     * Asked through isCompliant() rather than reading the decision here,
     * so this cannot disagree with what the rest of the platform calls
     * compliant - Compliant standing alone where the team recorded a
     * decision, and the score where an older inspection has none.
     */
    public function letterIsRequired(): bool
    {
        if ($this->letterNeverApplies()) {
            return false;
        }

        if ($this->isCompliant()) {
            return false;
        }

        /* And, where the question was theirs to answer, what the team
           answered. Null is not "no": it is an inspection the question
           was never put to - every record made before the question
           existed - and those owe a letter exactly as they always did.
           See letterIsOptional() for when it is put at all. */
        if ($this->letterIsOptional()) {
            return $this->letter_required !== false;
        }

        return true;
    }

    /**
     * Is the letter the inspection team's to decide on?
     *
     * Not every incompliant finding leaves the question open. It is open
     * exactly where the team found the requirements unmet and named
     * nothing further: the premises is short of what is required, and
     * whether the owner has to be written to is a judgement about this
     * particular premises that nobody at a desk can make. The fault may
     * have been put right while the officers stood there, or already be
     * covered by a letter served the month before, and drafting a second
     * one to satisfy the platform is paperwork pretending to be
     * enforcement.
     *
     * It is not open in the other three cases:
     *
     *   a compliant finding, which requires nothing of anybody - there
     *   is no letter to waive, so there is no question to ask
     *
     *   a category never answered by a letter: a desk review, and a
     *   substructure visit whichever of its four decisions it recorded.
     *   These are unchanged by any of this - see letterNeverApplies()
     *
     *   a finding that names a sanction - an improvement letter, a fine,
     *   a removal order, a closure. The letter is how the sanction is
     *   served: it states what is required, the Secretary confirms the
     *   fine against it, and the payment is collected on its reference.
     *   A team choosing one of those has already said a letter follows,
     *   so they are not asked twice and cannot answer no
     *
     * Asked of decisions() rather than of the score, so this follows
     * what the team actually recorded. An older inspection with no
     * decision at all has nothing to read, and keeps the behaviour it
     * has always had: a letter.
     */
    public function letterIsOptional(): bool
    {
        return self::letterIsOptionalForDecision(
            $this->type_code, $this->stage, $this->decisions()
        );
    }

    /**
     * The same question asked of a category, a stage and a decision set.
     *
     * The one statement of the rule, because three readers need it and
     * two of them have no record to read: the inspection form, which has
     * to know whether to show the question while the decision is still
     * being chosen, and InspectionController::validated(), which has to
     * hold the submit to it. letterIsOptional() above is this asked of a
     * saved inspection.
     *
     * The decision set is filtered here rather than by each caller - the
     * form hands over whatever old() held and the validator whatever was
     * posted, and an unknown code in either must not read as a decision.
     *
     * @param  array<int, string>  $decisions
     */
    public static function letterIsOptionalForDecision(
        ?string $typeCode, ?string $stage, array $decisions
    ): bool {
        if (self::letterNeverAppliesTo($typeCode, $stage)) {
            return false;
        }

        $recorded = collect($decisions)
            ->filter(fn ($d) => isset(self::DECISIONS[$d]))
            ->unique()
            ->values()
            ->all();

        return $recorded === [self::DECISION_INCOMPLIANT];
    }

    /**
     * Did the team decide this premises needs no letter?
     *
     * The waiver itself, as against the question being open. Read by
     * letterIsRequired() and by mayBeFined(), which must agree.
     */
    public function letterWaived(): bool
    {
        return $this->letterIsOptional() && $this->letter_required === false;
    }


    /**
     * The letter this report travels to the Director with.
     *
     * A discarded letter is gone (soft-deleted, see
     * LetterController::destroy()) and a cancelled one has been
     * withdrawn, so neither accompanies anything.
     */
    public function accompanyingLetter(): ?Document
    {
        /* Read off the loaded documents where they have been loaded.
           Two queues ask this of every row they list - My Box's
           signature list and the dashboard's Inbox count, both through
           sealRefusal() - and a query per row is a query per row. The
           filtering is the same either way, so the answer is the same;
           only the number of round trips differs. */
        if ($this->relationLoaded('documents')) {
            return $this->documents
                ->where('type', 'letter')
                ->where('status', '!=', Document::CANCELLED)
                ->sortByDesc('id')
                ->first();
        }

        return $this->documents()
            ->where('type', 'letter')
            ->where('status', '!=', Document::CANCELLED)
            ->latest('id')
            ->first();
    }

    /** Has the letter left the inspector's hands and reached the Director? */
    public function letterHasReachedDirector(): bool
    {
        $letter = $this->accompanyingLetter();

        return $letter !== null
            && ! in_array($letter->status, [Document::DRAFT, Document::RETURNED], true);
    }

    /**
     * Why this report cannot be sealed yet - null where it can be.
     *
     * The rule is that no report is sealed without the letter that
     * answers it. The Director's signature is the City adopting the
     * findings, and adopting findings that require something of an owner
     * while the requirement itself is still being typed is how a case
     * sits for a week with nothing served on anybody. The two now arrive
     * together: the Director reads the report and the letter it carries,
     * seals the one and verifies the other.
     *
     * There are two exceptions, and in both there is simply no letter to
     * wait for, so the report seals alone: a compliant finding, and a
     * category that is never answered by a letter at all - a desk
     * review, see LETTERLESS_TYPES. Both are reached through
     * letterIsRequired(), so this rule has one source and not three.
     *
     * Asked here rather than in the controller because the signing
     * screen has to say the same thing before offering the button - the
     * Director should be told what is outstanding, not refused after
     * typing their certificate password.
     */
    public function sealRefusal(): ?string
    {
        if (! $this->letterIsRequired()) {
            return null;
        }

        $letter = $this->accompanyingLetter();

        if (! $letter) {
            return 'This inspection was not found compliant, so a letter has to accompany '
                 . 'its report. The officers who conducted it draft the letter from the '
                 . 'inspection and submit it; the report is sealed with the letter in front '
                 . 'of you, not before it exists.';
        }

        if (in_array($letter->status, [Document::DRAFT, Document::RETURNED], true)) {
            return 'The letter for this inspection is still with the inspector ('
                 . ($letter->status === Document::RETURNED ? 'returned for revision' : 'draft')
                 . '). It has to be submitted before the report can be sealed, so that the '
                 . 'report and the letter answering it are approved together.';
        }

        return null;
    }

    /**
     * May this officer raise a letter from this inspection?
     *
     * One definition, because there were two: the inspection page showed
     * the Draft Letter button only for an officer on the visit and only
     * once the report was sealed, while the controller behind it asked for
     * neither - so the rule the unit could see and the rule the platform
     * enforced were different rules, and the looser one was the one that
     * counted.
     *
     * The rule is the stricter of the two, with one addition:
     *
     *   a letter is owed at all. A compliant finding requires nothing of
     *   the owner, and a desk review is answered by its report and by
     *   nothing else - in neither case is there a letter to write, and
     *   in neither case may one be started. See letterIsRequired()
     *
     *   the inspection is completed, and every officer who conducted it
     *   has signed its report. Not sealed: the Director's signature is
     *   no longer what opens this. Waiting for it meant the letter was
     *   written after the report had already been approved, and the
     *   Director was asked to adopt findings before seeing what would be
     *   required of the owner on the strength of them. The team's own
     *   signatures are enough to write from - they are the officers who
     *   were there - and the letter then goes up with the report, which
     *   cannot seal without it (see sealRefusal())
     *
     *   the officer was on the visit - or is the Director of Inspection
     *   for that district, which is new. The Director held the right to
     *   draft and was refused for not having been there, so a letter
     *   nobody on the team got round to writing could not be written
     *
     *   and no letter already stands against this inspection - served or
     *   still on its way there. What was sent was sent, and a draft not
     *   yet sent is still the one answer this inspection has; a second
     *   letter would cite the same visit twice. Discarding the one in the
     *   way is what reopens this, see activeLetter()
     */
    public function letterMayBeDraftedBy(?User $user): bool
    {
        if (! $user || ! $user->can('document.draft')) {
            return false;
        }

        if (! $this->letterIsRequired()) {
            return false;
        }

        if ($this->status !== self::COMPLETED || ! $this->reportSignedByTeam()) {
            return false;
        }

        if ($this->activeLetter()) {
            return false;
        }

        if ($this->conductedBy($user)) {
            return true;
        }

        return $user->can('report.approve')
            && $user->coversDistrict($this->district_id);
    }

    /** Has the report been signed by the team and the Director? */
    public function hasSealedReport(): bool
    {
        return (bool) $this->report()?->sealed_at;
    }

    /* --------------------------------------------------------------
       How far the finding itself has got
       -------------------------------------------------------------- */

    /**
     * The stages a finding passes through, in order.
     *
     * Not the `stage` column. That one is a fact about what was looked
     * at - the phase of the works on a construction visit, the kind of
     * file on a desk review. This is a fact about the record of it: is
     * it still being written, is it decided, has it been signed off.
     *
     * The One Stop Center is the office that needs both. An order to
     * close a premises reads very differently depending on whether the
     * Unit has sealed it or is still drafting it, and a counter told
     * only "permanent closure" would quote a draft at an owner as though
     * the matter were settled. So every screen that shows a finding
     * outside the Unit shows the stage beside it rather than using the
     * stage to decide whether to show the finding at all.
     *
     * Four, not three. 'reported' sits between decided and sealed
     * because a report standing with a reviewer is further along than
     * one not yet written and short of one signed: what it means at the
     * counter is "decided, and being checked".
     */
    public const FINDING_STAGES = [
        'draft'     => 'Still in draft',
        'completed' => 'Decided, not signed off',
        'reported'  => 'Report with a reviewer',
        'sealed'    => 'Signed off',
    ];

    /** Which of FINDING_STAGES this inspection stands at. */
    public function findingStage(): string
    {
        if ($this->status !== self::COMPLETED) {
            return 'draft';
        }

        $report = $this->report();

        return match (true) {
            ! $report                 => 'completed',
            (bool) $report->sealed_at => 'sealed',
            /* Written but not submitted, sent back to be rewritten, or
               cancelled outright: in none of the three is anybody
               checking it, so the finding has not left the Unit's own
               desk and 'reported' would overstate where it stands. */
            in_array($report->status, [Document::DRAFT, Document::RETURNED, Document::CANCELLED], true)
                                      => 'completed',
            default                   => 'reported',
        };
    }

    /** That stage in words a counter can read out. */
    public function findingStageLabel(): string
    {
        return self::FINDING_STAGES[$this->findingStage()];
    }

    public function letters(): HasMany
    {
        return $this->documents()->where('type', 'letter');
    }

    /* ==============================================================
       Location — held on the premises, read through it here
       ============================================================== */

    public function districtName(): ?string { return $this->entity?->district; }
    public function sector(): ?string       { return $this->entity?->sector; }
    public function cell(): ?string         { return $this->entity?->cell; }

    /** 'Gasabo · Gatsata · Nyamabuye' */
    public function locationLabel(): string
    {
        $parts = array_filter([
            $this->entity?->district,
            $this->entity?->sector,
            $this->entity?->cell,
        ]);

        return $parts ? implode(' · ', $parts) : '—';
    }

    public function hasCoordinates(): bool
    {
        return filled($this->entity?->latitude) && filled($this->entity?->longitude);
    }

    /* ==============================================================
       Scopes
       ============================================================== */

    /**
     * Has the One Stop Center closed its part since the decision stood?
     *
     * The one definition of it, because three things read it and they
     * must not drift: the portal's "Pending" tab, the portal's
     * worklist of files still to answer, and the Unit's own queue of
     * reviews waiting on a decision. The portal's figures went wrong
     * once from exactly that kind of drift - see the note at the head
     * of App\Services\OscRegister.
     *
     * An OSC action answers the finding that stood in front of it. One
     * acted on before the current decision answers a finding since
     * revised, so it is not an answer to this one - which is what lets
     * a reviewer re-decide a file and have it return to the Center's
     * worklist rather than reading as answered for ever.
     *
     * A null decided_at means no decision has been dated, and then any
     * closing action counts. That is every review on the register at
     * the moment the column was added; the migration dates the rest.
     */
    public function scopeAnsweredSinceDecision($query, bool $answered = true, ?string $action = null)
    {
        $clause = fn ($a) => $a
            ->where('resolved', true)
            ->when($action, fn ($w) => $w->where('action', $action))
            ->where(fn ($w) => $w
                ->whereNull('inspections.decided_at')
                ->orWhereColumn('osc_actions.created_at', '>=', 'inspections.decided_at'));

        return $answered
            ? $query->whereHas('oscActions', $clause)
            : $query->whereDoesntHave('oscActions', $clause);
    }

    public function scopeCompleted($query)
    {
        return $query->where('status', self::COMPLETED);
    }

    /**
     * Inspections that ordered a removal or a closure.
     *
     * The one place the three codes of ORDER_DECISIONS are matched,
     * because the decision is a JSON set stored in a varchar - see the
     * inspection_decision_is_a_set migration - so LIKE is the only way
     * to ask the database for one code, and this platform has been
     * caught by that before. What makes it safe here is that none of
     * the three is a substring of another or of any other decision:
     * 'temporary_closure' and 'permanent_closure' differ at the front,
     * and 'removal' appears nowhere else. 'compliant' is the code that
     * may never be matched this way on its own; the head of
     * App\Services\OscRegister has that story.
     *
     * Any kind of inspection, and any stage of its own record. A caller
     * that wants a narrower set says so - the One Stop Center
     * deliberately does not, because an order being drafted is still an
     * order the Center needs to know is coming.
     */
    public function scopeOrdering($query)
    {
        return $query->where(function ($w) {
            foreach (self::ORDER_DECISIONS as $code) {
                $w->orWhere('decision', 'like', '%' . $code . '%');
            }
        });
    }

    public function scopeOfType($query, string $code)
    {
        return $query->where('type_code', $code);
    }

    /** Inspections an officer may see: their own district, or all. */
    public function scopeVisibleTo($query, User $user)
    {
        return $user->isCityWide()
            ? $query
            : $query->where('district_id', $user->district_id);
    }

    public function scopeBetween($query, $from, $to)
    {
        return $query
            ->when($from, fn ($q) => $q->whereDate('inspection_date', '>=', $from))
            ->when($to,   fn ($q) => $q->whereDate('inspection_date', '<=', $to));
    }

    /* ==============================================================
       Display
       ============================================================== */

    /** 'Second visit', 'First visit'. */
    public function visitLabel(): string
    {
        return match ((int) $this->visit_number) {
            0, 1    => 'First visit',
            2       => 'Second visit',
            3       => 'Third visit',
            default => 'Visit ' . $this->visit_number,
        };
    }
        /**
     * Contraventions recorded at this inspection.
     *
     * Distinct from the checklist: a fault is a specific breach with a
     * penalty from the schedule, not a requirement that was scored.
     */
    public function faults(): HasMany
    {
        return $this->hasMany(InspectionFault::class);
    }

    /**
     * The premises owner's invitations to answer this inspection.
     *
     * The owner's own follow-up, written from outside the platform with
     * no account behind it - see App\Models\OwnerInvitation. Nothing
     * reached through here can alter this inspection: an owner's answer
     * is a row of its own that an inspector reads and decides on, and
     * where it changes the official finding that change is made on this
     * record in the ordinary way, carrying its own reason.
     *
     * Several over time is ordinary. An invitation that expired
     * unanswered, or was withdrawn because it went to the wrong address,
     * is followed by another; only one is ever live at once - see
     * OwnerInvitationController::store().
     */
    public function ownerInvitations(): HasMany
    {
        return $this->hasMany(OwnerInvitation::class)->orderByDesc('created_at');
    }

    /**
     * What the One Stop Center did about this review.
     *
     * Only a desk review ever carries any: it is the Center's answer to
     * a file the Inspection Unit refused, written from the OSC portal
     * and never from an inspection screen. The finding itself is not
     * touched by it - see App\Models\OscAction.
     */
    public function oscActions(): HasMany
    {
        return $this->hasMany(OscAction::class)->orderByDesc('acted_on')->orderByDesc('id');
    }

    /** What the schedule says is owed for the faults found. */
    public function fineTotal(): float
    {
        return (float) $this->faults->sum('amount');
    }
}