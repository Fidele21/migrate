<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Collection;

/**
 * One report covering many premises over a period.
 *
 * A unit inspects thirty petrol stations in a quarter and has to answer for
 * the lot in one document: what was found at each, what was recommended, and
 * who did the work. Producing thirty separate reports answers a different
 * question.
 *
 * It is a Document, deliberately. Signing, sealing, the frozen PDF and the
 * public verification page all work here without being written a second time,
 * and there is one set of rules about what a signature means rather than two
 * that could drift apart.
 *
 * Two rules distinguish it from a single report:
 *
 *   who may draw one up — an officer who inspected at least one of the
 *   premises in it. A report about work you had no part in is somebody
 *   else's report.
 *
 *   when the Director may seal it — not until every inspector whose work it
 *   covers has signed. A combined report speaks for all of them, so none of
 *   them should find their findings published under a signature they never
 *   gave.
 */
class CombinedReport extends Document
{
    protected $table = 'documents';

    public const TYPE = 'combined_report';

    protected static function booted(): void
    {
        static::addGlobalScope('combined', fn (Builder $q) => $q->where('type', self::TYPE));

        static::creating(function (self $report) {
            $report->type ??= self::TYPE;
        });
    }

    protected function casts(): array
    {
        return array_merge(parent::casts(), [
            'period_from' => 'date',
            'period_to'   => 'date',
        ]);
    }

    /**
     * This is a document, and its children say so.
     *
     * Eloquent builds a foreign key from the class name, so every relation
     * inherited from Document - signatures, transitions, assets - would look
     * for combined_report_id and find nothing. The rows are documents; the
     * key is document_id.
     */
    public function getForeignKey(): string
    {
        return 'document_id';
    }

    /** The inspections this report draws on, in the order it presents them. */
    public function inspections(): BelongsToMany
    {
        /* The keys are named because the pivot points at documents, not at a
           combined_reports table: Eloquent would otherwise look for
           combined_report_id from the class name and find nothing. */
        return $this->belongsToMany(
                Inspection::class, 'combined_report_inspections', 'document_id', 'inspection_id'
            )
            ->withPivot('position')
            ->withTimestamps()
            ->orderBy('combined_report_inspections.position');
    }

    /**
     * Every officer whose work this report covers.
     *
     * The lead inspector of each visit and everybody recorded on its team:
     * a report that names only the lead would publish somebody's findings
     * without naming them.
     */
    public function inspectors(): Collection
    {
        $ids = collect();

        foreach ($this->inspections as $inspection) {
            $ids->push($inspection->inspector_id);

            foreach ($inspection->team as $member) {
                $ids->push($member->user_id
                    ?: User::where('name', $member->name)->value('id'));
            }
        }

        return User::whereIn('id', $ids->filter()->unique())->orderBy('name')->get();
    }

    /** Did this officer take part in any of the work covered? */
    public function wasInspectedBy(?User $user): bool
    {
        if (! $user) {
            return false;
        }

        return $this->inspections->contains(fn ($i) => $i->conductedBy($user));
    }

    /** Those whose signature the report is still waiting for. */
    public function outstandingInspectors(): Collection
    {
        $signed = $this->signatures()->pluck('signer_id');

        return $this->inspectors()->reject(fn ($u) => $signed->contains($u->id))->values();
    }

    /**
     * May the Director close this report?
     *
     * Only once every inspector it speaks for has signed. Sealing before that
     * would publish their findings under an approval they had no part in.
     */
    public function readyForDirector(): bool
    {
        return $this->inspectors()->isNotEmpty() && $this->outstandingInspectors()->isEmpty();
    }

    /**
     * May this person send it back to be corrected?
     *
     * The same rule a single report answers - see
     * Document::returnableBy() - asked of this report's own idea of who
     * took part. The inherited version reads $this->inspection, and a
     * combined report has none: it covers many, which is the point of
     * it. Everything else about returning one is identical, and lives
     * where it does for a single report.
     */
    public function returnableBy($user): bool
    {
        if (! $user || ! $user->is_active) {
            return false;
        }

        if ($this->sealed_at || $this->signature_stage !== 'pending_signatures') {
            return false;
        }

        return $this->wasInspectedBy($user)
            || ($user->can('report.approve') && $user->coversDistrict($this->district_id));
    }

    /** The premises covered, for a listing that need not load every visit. */
    public function entities(): Collection
    {
        return $this->inspections->map->entity->filter()->unique('id')->values();
    }

    public function periodLabel(): string
    {
        if (! $this->period_from || ! $this->period_to) {
            return 'Period not stated';
        }

        return $this->period_from->format('j F Y') . ' to ' . $this->period_to->format('j F Y');
    }

    public function subjectLabel(): string
    {
        return match ($this->subject_type_code) {
            'petrol'       => 'Petrol Station',
            'construction' => 'Ongoing Construction',
            'waste_water'  => 'Wastewater Management',
            'building'     => 'Building',
            default        => 'Inspection',
        };
    }
}
