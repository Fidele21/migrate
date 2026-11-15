<?php

namespace App\Services;

use App\Models\Fine;
use App\Models\Inspection;
use App\Support\FiscalPeriod;
use Carbon\Carbon;
use Illuminate\Support\Facades\Schema;

/**
 * One way of asking the fine register a scoped question.
 *
 * Lifted out of DashboardController, where it was private and
 * therefore unreachable by anything else - which is fine until a
 * second screen needs the same register under the same rules. The
 * Vue recovery dashboard is that second screen, and a copy of these
 * two would have drifted from the originals within a release.
 *
 * The controller still calls them by their old names; they are
 * one-line delegations now. Nothing about what they return changed.
 */
class FineQuery
{
    /**
     * Fines within this dashboard's own district, sector and period.
     *
     * Scoped by the premises the fine stands against, not by activity:
     * a fine is a debt owed on a plot, and the register holds some that
     * came off paper with no inspection behind them at all. Narrowing
     * these by the chosen activity would quietly drop those, and a
     * figure that moves when an unrelated filter is touched is worse
     * than one that stays still.
     */
    public function inScope(array $filters)
    {
        if (! Schema::hasTable('fines')) {
            return collect();
        }

        return Fine::with('entity')
            ->when($filters['district'] ?? null,
                fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('district', $v)))
            ->when($filters['sector'] ?? null,
                fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('sector', $v)))
            ->when($filters['cell'] ?? null,
                fn ($q, $v) => $q->whereHas('entity', fn ($e) => $e->where('cell', $v)))

            /* The three narrowings a fine can only answer through the
               visit that raised it: which activity it was, whether that
               site stood on a main corridor, and what it scored.
               Imported paper-register fines carry no inspection at all
               (see Fine::$fillable), so any of these three leaves them
               out - which is right. A fine nobody can trace to a petrol
               inspection is not a petrol fine. */
            ->when($filters['type'] ?? null,
                fn ($q, $v) => $q->whereHas('inspection', fn ($i) => $i->where('type_code', $v)))
            ->when($filters['corridor'] ?? null,
                fn ($q) => $q->whereHas('inspection', fn ($i) => $i->where('on_main_corridor', true)))
            ->when($filters['band'] ?? null, function ($q, $v) {
                [$from, $under] = InspectionStats::BANDS[$v] ?? [null, null];

                $q->whereHas('inspection', function ($i) use ($from, $under) {
                    if ($from !== null) {
                        $i->where('compliance', '>=', $from);
                    }

                    if ($under !== null) {
                        $i->where('compliance', '<', $under);
                    }
                });
            })

            ->when($filters['from'] ?? null, fn ($q, $v) => $q->whereDate('proposed_at', '>=', $v))
            ->when($filters['to'] ?? null, fn ($q, $v) => $q->whereDate('proposed_at', '<=', $v))
            ->get();
    }

    /**
     * The financial year of the earliest inspection, so the period
     * selector offers only years that could hold records.
     */
    public function earliestYear(): int
    {
        $first = Inspection::min('inspection_date');

        return $first
            ? FiscalPeriod::yearOf(Carbon::parse($first))
            : FiscalPeriod::yearOf();
    }
}
