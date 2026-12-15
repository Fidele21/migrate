<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

class Fine extends Model
{
    use SoftDeletes;

    public const PROPOSED  = 'proposed';
    public const CONFIRMED = 'confirmed';
    public const PART_PAID = 'part_paid';
    public const PAID      = 'paid';
    public const WAIVED    = 'waived';
    public const CANCELLED = 'cancelled';

    protected $fillable = [
        'import_id', 'removal_ordered',
        'inspection_id', 'document_id', 'entity_id', 'district_id', 'reference',
        'status', 'amount', 'amount_paid', 'currency', 'reason', 'legal_basis',
        'due_date', 'proposed_by', 'proposed_at', 'confirmed_by', 'confirmed_at',
        'confirm_note', 'settled_at', 'recorded_by', 'payment_reference',
        'payment_method', 'payment_note','case_reference',
        /* What the paper register recorded, for a fine loaded from it. No
           inspection is created for those rows, so these are where the
           category and the two dates live. */
        'issued_on', 'inspected_on', 'building_category',
        'evidence_path', 'evidence_name', 'evidence_uploaded_at', 'evidence_uploaded_by',
        /* The signed letter that waived the fine - a different document
           from the served one above, and never a replacement for it.
           See FineOverrideController::waiverLetter(). */
        'waiver_path', 'waiver_name', 'waiver_uploaded_at', 'waiver_uploaded_by',
    ];

    protected function casts(): array
    {
        return [
            'amount'       => 'decimal:2',
            'amount_paid'  => 'decimal:2',
            'due_date'     => 'date',
            'issued_on'    => 'date',
            'inspected_on' => 'date',
            'evidence_uploaded_at' => 'datetime',
            'waiver_uploaded_at'   => 'datetime',
            'proposed_at'  => 'datetime',
            'confirmed_at' => 'datetime',
            'settled_at'   => 'datetime',
        ];
    }

    public function entity(): BelongsTo     { return $this->belongsTo(Entity::class); }
    public function import(): BelongsTo     { return $this->belongsTo(FineImport::class, 'import_id'); }
    public function inspection(): BelongsTo { return $this->belongsTo(Inspection::class); }
    public function document(): BelongsTo   { return $this->belongsTo(Document::class); }
    public function proposer(): BelongsTo   { return $this->belongsTo(User::class, 'proposed_by'); }
    public function confirmer(): BelongsTo  { return $this->belongsTo(User::class, 'confirmed_by'); }

    public function payments(): HasMany
    {
        return $this->hasMany(FinePayment::class)->orderByDesc('paid_on');
    }

    public function appeals(): HasMany
    {
        return $this->hasMany(FineAppeal::class)->orderByDesc('filed_on');
    }

    /**
     * Corrections made to this fine after it was confirmed.
     *
     * Insert-only rows, newest first - who changed what, from what, and
     * why. Written by FineOverrideController alone, which is the only
     * route that may change a confirmed fine at all.
     */
    public function amendments(): HasMany
    {
        return $this->hasMany(FineAmendment::class)->orderByDesc('created_at')->orderByDesc('id');
    }

    /**
     * What makes two fines the same enforcement decision.
     *
     * The same rule FineImporter::fingerprint() applies inside a single
     * sheet, applied here across the whole register - because the importer
     * only ever compared a file against itself. Load the same register
     * twice, or type in a letter somebody else already loaded, and nothing
     * noticed. This is what the duplicate list groups by.
     *
     * One letter served on one premises is one decision, however many rows
     * record it. Where no letter reference was kept there is nothing to
     * group by, so the premises, the visit and the figure stand in for it -
     * without that fallback every unreferenced fine would collapse into one.
     */
    public function duplicateKey(): string
    {
        $reference = \App\Services\FineImporter::flatten($this->case_reference);

        if ($reference !== '') {
            return 'ref|' . $reference . '|' . $this->entity_id;
        }

        return implode('|', [
            'row', $this->entity_id,
            $this->inspected_on?->toDateString() ?? '',
            number_format((float) $this->amount, 2, '.', ''),
        ]);
    }

    public function outstanding(): float
    {
        return max(0, (float) $this->amount - (float) $this->amount_paid);
    }

    public function evidenceUploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'evidence_uploaded_by');
    }

    public function waiverUploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'waiver_uploaded_by');
    }

    /**
     * Is the signed letter that waived this fine on file?
     *
     * Asked before a fine may be waived through
     * FineOverrideController. A reason recorded in the platform is not
     * what the City would be asked to produce if a waiver of six
     * million francs were ever questioned; the signed letter is.
     *
     * Fines waived before this was required - through
     * FineController::adjust(), or by an appeal's outcome - have none,
     * and are not retrospectively broken by it: nothing reads this
     * except the correction form, which asks for the letter only when
     * it is the one doing the waiving.
     */
    public function hasWaiverLetter(): bool
    {
        return $this->waiver_path !== null && $this->waiver_path !== '';
    }

    /**
     * The enforcement letter that carries this fine, wherever it can be
     * found.
     *
     * Once the Secretary assigns a reference, the letter is this fine's
     * own document - SecretaryController sets document_id at that point -
     * and is returned directly. Before that, a fine proposed from an
     * inspection's faults has no document_id yet, but the letter already
     * exists: it is being drafted and reviewed against the same
     * inspection, so it is found there instead.
     *
     * Null for a fine with neither - a paper import has no platform
     * letter at all, only the scanned one. See hasEvidence().
     *
     * Read off the loaded collection where the caller has eager-loaded
     * it - the fine register asks this of every proposal it lists, and
     * one query per row is a query per row however few rows carry an
     * inspection today. The same document either way: both take the
     * newest letter by id.
     */
    public function letter(): ?Document
    {
        if ($this->document && $this->document->type === 'letter') {
            return $this->document;
        }

        if (! $this->inspection) {
            return null;
        }

        if ($this->inspection->relationLoaded('documents')) {
            return $this->inspection->documents
                ->where('type', 'letter')
                ->sortByDesc('id')
                ->first();
        }

        return $this->inspection->documents()->where('type', 'letter')->latest('id')->first();
    }

    /**
     * The day the letter carrying this fine was issued.
     *
     * Two registers, one question. A fine loaded from the paper books
     * carries the date written on the letter itself, in issued_on -
     * there is no platform document behind it to ask. A fine raised
     * here has one, and its issued_at is the day the Secretary
     * actually sent it out (see LetterWorkflowController::dispatch()).
     *
     * Read off already-loaded relations wherever they are loaded -
     * $this->inspection->documents is the collection, not the query
     * builder letter() uses - so a whole register can be dated in two
     * eager loads rather than two queries per fine.
     *
     * Null where no letter has been issued yet: a fine whose letter is
     * still being drafted has not been served on anybody, and dating
     * it would put a debt on the books before the owner was told of
     * it. registeredOn() below decides what to do about that.
     */
    public function letterIssuedOn(): ?\Illuminate\Support\Carbon
    {
        if ($this->issued_on) {
            return $this->issued_on;
        }

        if ($this->document && $this->document->type === 'letter' && $this->document->issued_at) {
            return $this->document->issued_at;
        }

        return $this->inspection?->documents
            ->where('type', 'letter')
            ->whereNotNull('issued_at')
            ->sortByDesc('issued_at')
            ->first()?->issued_at;
    }

    /**
     * When this fine entered the register, for anything that reads the
     * register across time.
     *
     * The letter's issue date is the answer, because that is the day
     * the premises was told what it owes - the act that creates the
     * debt. confirmed_at stands in only where no letter has been
     * issued at all: it is when the fine became payable here, which is
     * the nearest thing to a registration date the platform still
     * holds, and leaving those fines out of the trend entirely would
     * quietly shrink every total on it.
     */
    public function registeredOn(): ?\Illuminate\Support\Carbon
    {
        return $this->letterIssuedOn() ?? $this->confirmed_at;
    }

    /**
     * Is the letter that served this fine attached?
     *
     * Asked before a fine is confirmed. A row somebody typed is not proof
     * that a business was told what it owes; the signed letter is, and
     * without it there is nothing to show the business or a court.
     */
    public function hasEvidence(): bool
    {
        return $this->evidence_path !== null && $this->evidence_path !== '';
    }

    /**
     * Does any letter exist for this fine at all - the City's own
     * document, or a scanned one attached by hand?
     *
     * The single gate asked before a fine becomes payable, whatever
     * route it is confirmed through. A fine raised from an inspection
     * has its letter as a Document, found by letter(); a fine loaded
     * from paper or typed in has it as a scan, attached separately
     * because there is no platform document to point at. Either is a
     * letter; a proposal with neither is not confirmed, because there
     * would be nothing to produce if the figure were ever disputed.
     */
    public function hasLetter(): bool
    {
        return $this->hasEvidence() || $this->letter() !== null;
    }

    /**
     * The same question as hasLetter(), asked of the register rather
     * than of one fine.
     *
     * hasLetter() reads three places, two of them relations, and a
     * register of ten thousand rows cannot be loaded into PHP to be
     * asked row by row - that is what put the fine index out of memory.
     * These two put the identical question to the database, so the
     * figures and the list that opens from them agree with the single
     * fine's own answer on its own page.
     *
     * Kept beside hasLetter() deliberately: a letter that becomes
     * findable somewhere new has to be added in both, and they are
     * three lines apart.
     */
    public function scopeWithLetter(Builder $query): void
    {
        $query->where(fn (Builder $w) => $w
            ->where(fn (Builder $e) => $e
                ->whereNotNull('evidence_path')->where('evidence_path', '<>', ''))
            ->orWhereHas('document', fn ($d) => $d->where('type', 'letter'))
            ->orWhereHas('inspection.documents', fn ($d) => $d->where('type', 'letter')));
    }

    /** The other half of the register: no letter anywhere. */
    public function scopeWithoutLetter(Builder $query): void
    {
        $query
            ->where(fn (Builder $e) => $e
                ->whereNull('evidence_path')->orWhere('evidence_path', ''))
            ->whereDoesntHave('document', fn ($d) => $d->where('type', 'letter'))
            ->whereDoesntHave('inspection.documents', fn ($d) => $d->where('type', 'letter'));
    }

    /**
     * Where to send someone who wants to read this fine's letter, and
     * the reference to show for it - or null where there is nothing to
     * offer them.
     *
     * One answer, used everywhere a fine's reference appears: its own
     * page, and its row in the register. The reference shown is the
     * letter's own - case_reference, what the business was actually
     * quoted, "as is on letter" rather than the platform's internal
     * tracking number - falling back to the Document's reference_number,
     * and then to the fine's own reference, so the link is never left
     * with nothing to say.
     *
     * Once a letter has been scanned back in, that is what a reference
     * opens - the stamped proof itself, straight away, not the working
     * page behind it. Before that, the letter's own page is offered
     * instead, so there is still something to follow while it is in
     * progress. Either way a Document is offered only to someone who
     * may actually open it, through the same policy the letter page
     * itself asks. A scan from the paper register (no Document at all)
     * is offered to anyone who may view fines at all - which is the
     * same permission already required to have reached this page - so
     * the Recovery Officer sees it exactly as a Secretary does.
     *
     * 'kind' says which: 'document' is a page in the platform, opened the
     * normal way; 'scan' is a raw file, worth opening in a new tab so
     * following it does not navigate away from the fine.
     *
     * @return array{url: string, reference: string, kind: string}|null
     */
    public function letterLink(?User $viewer): ?array
    {
        if (! $viewer) {
            return null;
        }

        if (($letter = $this->letter()) && $viewer->can('view', $letter)) {
            $reference = $this->case_reference ?: $letter->reference_number ?: $this->reference;

            if ($letter->hasScan()) {
                return [
                    'url'       => route('letter.scan', $letter),
                    'reference' => $reference,
                    'kind'      => 'scan',
                ];
            }

            return [
                'url'       => route('letter.show', $letter),
                'reference' => $reference,
                'kind'      => 'document',
            ];
        }

        if ($this->hasEvidence() && $viewer->can('fine.view')) {
            return [
                'url'       => route('fine.import.fine.evidence', $this),
                'reference' => $this->case_reference ?: $this->reference,
                'kind'      => 'scan',
            ];
        }

        return null;
    }

    public function isPayable(): bool
    {
        return in_array($this->status, [self::CONFIRMED, self::PART_PAID], true);
    }

    public function isOverdue(): bool
    {
        return $this->isPayable()
            && $this->due_date
            && $this->due_date->isPast();
    }

    /**
     * Recalculate status from what has actually been received.
     *
     * A payment an Assistant Recovery Officer entered sits unconfirmed
     * until a Recovery Officer reviews it (see FinePayment::isPending()),
     * so it is left out here - it is not yet owed to be subtracted.
     */
    public function refreshSettlement(): void
    {
        $paid = (float) $this->payments()->whereNotNull('confirmed_at')->sum('amount');
        $this->amount_paid = $paid;

        if ($paid <= 0) {
            $this->status = self::CONFIRMED;
            $this->settled_at = null;
        } elseif ($paid + 0.001 >= (float) $this->amount) {
            $this->status = self::PAID;
            $this->settled_at = $this->settled_at ?? now();
        } else {
            $this->status = self::PART_PAID;
            $this->settled_at = null;
        }

        $this->save();
    }

    public static function statusTone(string $status): string
    {
        return match ($status) {
            self::PAID      => 'good',
            self::PART_PAID => 'weak',
            self::CONFIRMED => 'poor',
            self::WAIVED, self::CANCELLED => 'na',
            default         => 'fair',
        };
    }
    
        /**
     * Whether the amount may still be adjusted or the fine waived.
     *
     * The window opens when the report is sealed — before that the faults
     * themselves can be corrected, which is the proper remedy — and
     * closes when the letter is signed, because from that point the
     * figure has been stated to the premises.
     *
     * Adjusting after service would leave the City holding one number and
     * the owner holding another.
     */
    public function isAdjustable(): bool
    {
        $inspection = $this->inspection;

        if (! $inspection || ! $inspection->hasSealedReport()) {
            return false;
        }

        if ($this->letterSigned()) {
            return false;
        }

        return in_array($this->status, [self::PROPOSED, self::CONFIRMED], true);
    }

    /**
     * Whether the enforcement letter carrying this fine has been signed.
     *
     * A letter that has been signed states the figure. Whether it has
     * physically been served is a separate question the platform cannot
     * answer, so the signature is taken as the point of no return - the
     * same point Document::isFrozen() already marks for every other
     * reader of a letter (status APPROVED or ISSUED).
     *
     * This read sealed_at before, a column only a report's own
     * signing (ReportSealer, ReportSignatureController) ever sets -
     * never a letter's, so this was never actually true for one and
     * this check never fired: a fine stayed "adjustable" and
     * unappealable forever, letter or no letter.
     */
    public function letterSigned(): bool
    {
        if ($this->document && $this->document->isFrozen()) {
            return true;
        }

        return $this->inspection
            ? $this->inspection->documents()
                ->where('type', 'letter')
                ->whereIn('status', [Document::APPROVED, Document::ISSUED])
                ->exists()
            : false;
    }

    /**
     * Whether an appeal may still be filed against this fine.
     *
     * Two conditions, and the second is the unit's rule rather than a
     * technical one. A fine whose letter was never signed has stated
     * nothing to appeal against. A fine the owner has begun paying has
     * been answered in the way that settles it - paying is accepting the
     * figure, and what remains open to that owner is the recovery
     * officers' own discretion, not an appeal that would reopen a sum
     * already part-collected.
     *
     * Nothing else closes the route. A fine standing alongside a closure
     * or a removal order is appealable exactly like any other, so long as
     * no money has come in against it.
     */
    public function isAppealable(): bool
    {
        if (! $this->letterSigned()) {
            return false;
        }

        /* Any payment at all, confirmed or still waiting on a Recovery
           Officer - entering one is the act that counts here, and a
           payment pending review is still an owner who has begun to pay. */
        if ((float) $this->amount_paid > 0 || $this->payments()->exists()) {
            return false;
        }

        return ! in_array($this->status,
            [self::PAID, self::PART_PAID, self::WAIVED, self::CANCELLED], true);
    }

    /** The reason a fine was reduced or waived, where it was. */
    public function wasAdjusted(): bool
    {
        return $this->original_amount !== null
            && (float) $this->original_amount !== (float) $this->amount;
    }

    /** Who reduced or waived the fine, where anyone did. */
    public function adjuster(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(User::class, 'adjusted_by');
    }

    /**
     * An appeal's outcome becomes the fine's figure.
     *
     * Not a call into adjust()/isAdjustable() - that gate exists
     * precisely to forbid this once the letter is signed, for every
     * other route. An appeal is the one deliberate exception to it,
     * reached only once FineAppeal::applyOutcome() is itself reached
     * only at Document::APPROVED. The audit fields are the same ones
     * adjust() writes, so a reduction looks the same in the record
     * however it was reached.
     */
    public function applyAppealOutcome(FineAppeal $appeal, User $actor): void
    {
        $this->forceFill([
            'original_amount' => $this->original_amount ?? $this->amount,
            'amount'          => $appeal->proposed_amount,
            'adjusted_by'     => $actor->id,
            'adjusted_at'     => now(),
            'adjust_reason'   => "Appeal #{$appeal->id}: {$appeal->proposal_reason}",
        ])->save();

        /* A fine lifted altogether is not a fine of nought francs still
           sitting in the arrears list waiting to be chased. WAIVED is
           what the register already means by that, and statusTone()
           already reads it as nothing owed. */
        if ((float) $appeal->proposed_amount <= 0.0) {
            $this->forceFill(['status' => self::WAIVED, 'settled_at' => now()])->save();

            return;
        }

        /* A reduction can land below what has already been received -
           Fine::isAppealable() forbids an appeal once payment has begun,
           but not a payment recorded while one was already open. The
           status then has to be read again against the new figure, or a
           fine now settled in full stays part_paid for good.
           Only where money has actually come in: a reduction must never
           quietly confirm a fine that is still only proposed. */
        if ($this->payments()->whereNotNull('confirmed_at')->exists()) {
            $this->refreshSettlement();
        }
    }
}
