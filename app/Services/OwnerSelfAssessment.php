<?php

namespace App\Services;

use App\Models\Inspection;
use App\Models\OwnerInvitation;
use App\Models\OwnerResponse;
use App\Support\ComplianceBand;

/**
 * The mark a premises owner earns on their own answers.
 *
 * WHAT THIS IS, AND WHAT IT IS CAREFULLY NOT
 *
 * It is a self-assessment. The owner has gone through the same checklist
 * an inspector would use on a follow-up visit, answered each requirement,
 * and this is what that comes to as a percentage and a band. It is
 * arithmetic on what the business says about itself.
 *
 * It is not the City's compliance mark and must never be shown as one.
 * The official figure is on the inspection - earned_score, possible_score
 * and compliance, written by Inspection::recalculate() from an
 * inspector's answers - and it changes when an inspector changes it and at
 * no other time. Everything that displays this calls it the owner's
 * self-assessment, and shows the inspection's own mark beside it so the
 * two are read together rather than confused. A business that marked
 * itself 100% has told us something useful; it has not become compliant.
 *
 * WHY IT IS COMPUTED THE SAME WAY
 *
 * Identical arithmetic to Inspection::recalculate(): earned weight over
 * possible weight, counting only Yes and No, honouring the prohibition
 * rule through OwnerResponse::complied(). Not because the two figures
 * should agree - the whole point is that they usually will not - but
 * because a comparison between two numbers calculated differently is
 * meaningless. An owner reading "the inspector made it 66%, you make it
 * 94%" is entitled to assume the same sum was done twice.
 *
 * WHERE IT APPLIES
 *
 * Only where a score means anything at all:
 * Inspection::scoreIsMeaningful(), which excludes desk reviews and
 * construction. In practice that leaves the categories the Unit asked for
 * - occupied buildings, petrol stations and the hygiene chapters - and it
 * is asked of that existing rule rather than of a list of codes repeated
 * here, so a category added to the platform tomorrow needs no change in
 * this file.
 */
class OwnerSelfAssessment
{
    /**
     * The owner's mark, or null where a score means nothing here.
     *
     * Null rather than zero, and the templates check for it: a desk review
     * showing "0%" would be read as a catastrophic result rather than as
     * "this category is not scored".
     *
     * @return null|array{
     *     earned: float, possible: float, percentage: float, answered: int,
     *     total: int, band: array, official: null|array
     * }
     */
    public function for(OwnerInvitation $invitation): ?array
    {
        $inspection = $invitation->inspection;

        if (! $inspection || ! $inspection->scoreIsMeaningful()) {
            return null;
        }

        $rows = $invitation->responses()
            ->where('subject_type', OwnerResponse::SUBJECT_ITEM)
            ->with('item')
            ->get();

        $earned   = 0.0;
        $possible = 0.0;
        $answered = 0;

        foreach ($rows as $row) {
            /* Not applicable earns nothing and is asked of nothing - it
               leaves the denominator alone, exactly as it does for an
               inspector. An owner marking half the checklist N/A does not
               thereby score 100%; they score on what is left, and the
               answered count below is what tells a reader how much of the
               checklist that was. */
            if (! in_array($row->status, ['yes', 'no'], true)) {
                continue;
            }

            $weight = (float) ($row->item?->max_score ?? 0);

            if ($weight <= 0) {
                continue;
            }

            $possible += $weight;
            $answered++;

            if ($row->complied()) {
                $earned += $weight;
            }
        }

        $percentage = $possible > 0 ? round(100 * $earned / $possible, 2) : 0.0;

        return [
            'earned'     => round($earned, 2),
            'possible'   => round($possible, 2),
            'percentage' => $percentage,
            'answered'   => $answered,
            'total'      => $this->itemsOnTemplate($inspection),
            'band'       => ComplianceBand::for($percentage),
            'official'   => $this->official($inspection),
        ];
    }

    /**
     * The City's own mark on the same premises, for showing beside it.
     *
     * Read off the inspection rather than recalculated: that figure was
     * settled on the day, against the checklist version in force then, and
     * recomputing it here could produce a different number from the one on
     * the report the business was served.
     *
     * A siting violation is carried through, because it is the one finding
     * a percentage cannot express - a petrol station in a wetland zoning
     * is a permanent closure whatever it scores, and an owner must not be
     * shown "Improvement notice" where the band is actually permanent. See
     * Inspection::band().
     *
     * @return null|array{percentage: float, band: array, date: ?string}
     */
    private function official(Inspection $inspection): ?array
    {
        if ($inspection->possible_score <= 0) {
            return null;
        }

        return [
            'percentage' => (float) $inspection->compliance,
            'band'       => $inspection->band(),
            'date'       => $inspection->inspection_date?->format('j F Y'),
        ];
    }

    /**
     * How many requirements the checklist carries in total.
     *
     * Shown as the denominator of "answered 54 of 70", which is the figure
     * that stops a mark earned on six answers from reading like a mark
     * earned on the whole checklist.
     */
    private function itemsOnTemplate(Inspection $inspection): int
    {
        $template = $inspection->template;

        if (! $template) {
            return 0;
        }

        return (int) $template->sections()->withCount('items')->get()->sum('items_count');
    }

    /**
     * Has the owner answered enough of the checklist for the mark to mean
     * anything?
     *
     * A percentage calculated from four of seventy requirements is a true
     * percentage and a misleading one. The portal still shows it - hiding
     * a figure from somebody who has just earned it is its own kind of
     * dishonesty - but says plainly how much of the checklist it rests on,
     * and this is what decides whether that warning appears.
     */
    public function isRepresentative(?array $assessment): bool
    {
        if (! $assessment || $assessment['total'] < 1) {
            return false;
        }

        return $assessment['answered'] >= (int) ceil($assessment['total'] * 0.8);
    }
}
