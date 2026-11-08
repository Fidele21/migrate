<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Inspection;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Which of an officer's visits still owe a return trip, and by when.
 *
 * "Follow-up required" is not a flag anybody sets. It falls out of what
 * the record already says, which is why it is worked out here rather
 * than stored: a premises owes a return visit when the City has asked
 * something of it and nobody has yet been back to see whether it was
 * done.
 *
 * Three things can ask it, in descending order of how hard the evidence
 * is:
 *
 *  - A letter the officer's visit produced, issued with a deadline on
 *    it (documents.deadline_date). That date is a promise the City
 *    made in writing, and it is the strongest claim on an officer's
 *    diary there is.
 *  - A follow-up date written on the visit itself - wastewater records
 *    carry one (inspections.wastewater_followup_date). Read the same
 *    way as a letter deadline, because it is the same kind of fact:
 *    somebody wrote down when to come back.
 *  - A score short of the compliant line with nothing scheduled at
 *    all. Weaker, and deliberately last: nobody promised a date, but a
 *    premises at 41% is not a premises to leave alone.
 *
 * That third claim is only made where there is a score to make it on.
 * A visit whose checklist was answered "not applicable" throughout -
 * or not answered at all - carries compliance 0 because nothing was
 * ever scored, not because everything failed. Every such record on
 * this installation sits at exactly 0%, and reading one as "scored 0%,
 * worst of the lot" would put the emptiest records at the top of an
 * officer's worklist and the genuinely failing ones underneath them.
 *
 * So "scored" means at least one answer of yes or no - the two
 * statuses a score is actually computed from (see
 * InspectionStats::COMPLIED); na and blank are not findings. A
 * deadline still counts on an unscored visit, because a deadline is a
 * fact about the letter and not about the score.
 *
 * Anything already revisited drops out. A later completed inspection of
 * the same premises discharges the claim whoever made it - if a
 * colleague went back, the trip has been made, and a list that still
 * demanded it would be sending an officer to do work already done.
 */
final class FollowUpsDue
{
    /** A deadline this near counts as due rather than merely coming. */
    public const SOON_WITHIN_DAYS = 14;

    /**
     * Where the compliant line sits. Taken from the bands the rest of
     * the app reads, so this list and the colours on the map agree
     * about which premises are short - see InspectionStats::BANDS.
     */
    public static function shortOf(): float
    {
        return (float) InspectionStats::BANDS['fair'][0];
    }

    /** The three claims, worst first, with how each one is drawn. */
    public const TIERS = [
        'overdue' => ['label' => 'Past its deadline', 'tone' => 'poor'],
        'due'     => ['label' => 'Due now',          'tone' => 'weak'],
        'short'   => ['label' => 'Scored short',     'tone' => 'fair'],
    ];

    /**
     * @param  array  $filters  district / sector / cell / type / upi / from / to,
     *                          exactly as the dashboard's own filter line gives them.
     * @return Collection<int, array{
     *   inspection: Inspection, entity: \App\Models\Entity, tier: string,
     *   compliance: float, due: ?\Illuminate\Support\Carbon, days: ?int,
     *   because: string, typeCode: string,
     * }>
     */
    public static function forOfficer(User $user, array $filters = []): Collection
    {
        $today = now()->startOfDay();

        /* The officer's own latest visit to each premises. Latest,
           because a return trip answers where the premises stands now -
           an older visit of theirs to the same place is not a second
           thing to go and check. */
        $own = Inspection::forOfficer($user)
            ->where('status', 'completed')
            ->when($filters['district'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('district', $v)))
            ->when($filters['sector'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('sector', $v)))
            ->when($filters['cell'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('cell', $v)))
            ->when($filters['type'] ?? null, fn ($q, $v) => is_array($v)
                ? $q->whereIn('type_code', $v)
                : $q->where('type_code', $v))
            ->when($filters['upi'] ?? null, fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('upi', 'like', "%{$v}%")))
            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('inspection_date', '<=', $v))
            ->with('entity')
            /* One subquery for the whole list rather than a count per
               row: this decides whether a visit has a score at all.
               Only yes and no are counted - they are what a score is
               computed from, and a checklist answered "not applicable"
               throughout produced no score however many rows it
               wrote. */
            ->withCount(['answers as scored_answers_count' => fn ($q) => $q->whereIn('status', ['yes', 'no'])])
            ->orderByDesc('inspection_date')
            ->orderByDesc('id')
            ->get()
            ->filter(fn (Inspection $i) => $i->entity !== null)
            ->unique('entity_id')
            ->values();

        if ($own->isEmpty()) {
            return collect();
        }

        /* Has anybody been back since? Asked once for the whole list
           rather than per row - a worklist that cost one query per
           premises would be the slowest panel on the page. */
        $revisited = Inspection::query()
            ->whereIn('entity_id', $own->pluck('entity_id'))
            ->where('status', 'completed')
            ->selectRaw('entity_id, MAX(inspection_date) as last_date')
            ->groupBy('entity_id')
            ->pluck('last_date', 'entity_id');

        /* The deadline the officer's own letters put on each visit. The
           latest of them where a visit produced more than one, because
           the last word the City gave is the date it has to honour. */
        $deadlines = Schema::hasTable('documents')
            ? Document::query()
                ->where('type', 'letter')
                ->whereIn('inspection_id', $own->pluck('id'))
                ->whereIn('status', [Document::APPROVED, Document::ISSUED])
                ->whereNotNull('deadline_date')
                ->selectRaw('inspection_id, MAX(deadline_date) as deadline')
                ->groupBy('inspection_id')
                ->pluck('deadline', 'inspection_id')
            : collect();

        $shortOf = self::shortOf();

        return $own
            ->map(function (Inspection $i) use ($revisited, $deadlines, $today, $shortOf) {
                /* Somebody has been back. Whoever it was, the trip has
                   been made and this is not work any more. */
                $last = $revisited[$i->entity_id] ?? null;

                if ($last && Carbon::parse($last)->startOfDay()->gt($i->inspection_date)) {
                    return null;
                }

                $compliance = (float) $i->compliance;

                $due = $deadlines[$i->id] ?? $i->wastewater_followup_date;
                $due = $due ? Carbon::parse($due)->startOfDay() : null;

                if ($due) {
                    $days = (int) $today->diffInDays($due, false);

                    if ($days < 0) {
                        return self::row($i, 'overdue', $compliance, $due, $days,
                            abs($days) . ' ' . Str::plural('day', abs($days)) . ' past the deadline given');
                    }

                    if ($days <= self::SOON_WITHIN_DAYS) {
                        return self::row($i, 'due', $compliance, $due, $days,
                            $days === 0
                                ? 'the deadline given falls today'
                                : 'deadline in ' . $days . ' ' . Str::plural('day', $days));
                    }

                    /* Scheduled, but not yet. Nothing to do about it
                       today, so it is not put on a worklist that is
                       meant to be worked through. */
                    return null;
                }

                /* Nothing scheduled. Short of the line is still a
                   reason to go back; at or above it is not - and a
                   visit that was never scored is neither. */
                return $i->scored_answers_count > 0 && $compliance < $shortOf
                    ? self::row($i, 'short', $compliance, null, null,
                        'scored ' . round($compliance, 1) . '%, with no return visit since')
                    : null;
            })
            ->filter()
            /* Worst claim first, and within a claim the most pressing:
               the longest overdue, then the soonest due, then the
               lowest score. */
            ->sortBy([
                fn ($a, $b) => array_search($a['tier'], array_keys(self::TIERS))
                           <=> array_search($b['tier'], array_keys(self::TIERS)),
                fn ($a, $b) => ($a['days'] ?? $a['compliance']) <=> ($b['days'] ?? $b['compliance']),
            ])
            ->values();
    }

    /** How many are owed, by claim - the figure the dashboard leads with. */
    public static function tally(Collection $rows): array
    {
        return [
            'total'   => $rows->count(),
            'overdue' => $rows->where('tier', 'overdue')->count(),
            'due'     => $rows->where('tier', 'due')->count(),
            'short'   => $rows->where('tier', 'short')->count(),
        ];
    }

    private static function row(
        Inspection $i,
        string $tier,
        float $compliance,
        $due,
        ?int $days,
        string $because,
    ): array {
        return [
            'inspection' => $i,
            'entity'     => $i->entity,
            'typeCode'   => $i->type_code,
            'tier'       => $tier,
            'compliance' => $compliance,

            /* Whether that percentage means anything. A visit nothing
               was scored on is not a visit that scored nothing, and the
               row says so rather than printing 0%. */
            'scored'     => ($i->scored_answers_count ?? 0) > 0,
            'due'        => $due,
            'days'       => $days,
            'because'    => $because,
        ];
    }
}
