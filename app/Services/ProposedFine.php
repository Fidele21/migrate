<?php

namespace App\Services;

use App\Models\Fine;
use App\Models\Inspection;

/**
 * The fine the faults carry, kept in step with them.
 *
 * A fault carries a sanction from the schedule in the Urban Planning Code;
 * recording one and then separately proposing a fine asked the officer to
 * do twice what the schedule decided once. So the proposal follows the
 * faults rather than being typed beside them.
 *
 * It is raised by the Director's signature on the report, not by the
 * inspection being completed. A completed inspection is one officer's
 * account of what they saw; the report the Director signs is the City's,
 * and the sanction follows that. Until the signature there is nothing the
 * City has said and so nothing to propose - though the officer sees what
 * the schedule would set on the inspection itself the whole way through.
 *
 * Lives here rather than on a controller because two things raise it: an
 * edit to the inspection, and the signature that seals the report. A
 * controller reaching into another controller for it would be the worse
 * arrangement.
 *
 * Nothing at all is raised where no letter answers the inspection. A
 * fine is confirmed against the letter that served it and collected on
 * that letter's reference, so on a desk review - which is answered by
 * its report - there is no money to propose. See
 * Inspection::mayBeFined().
 */
class ProposedFine
{
    /**
     * Bring the proposal into line with the faults now recorded.
     *
     * Does nothing where there is nothing to say yet: a draft inspection,
     * or a report the Director has not signed. A proposal already raised is
     * kept in step rather than withdrawn, because figures raised under the
     * earlier rule may already be before the Secretary and a deployment is
     * not the place to delete them.
     */
    public function sync(Inspection $inspection): void
    {
        /* A draft is not a finding. An inspector part-way through a
           checklist has not yet said anything the City would act on. */
        if ($inspection->status !== 'completed') {
            return;
        }

        /* And a category no letter answers carries no money at all. Every
           step after this one runs through the letter - the Secretary
           confirms the proposal against the letter that issued, and the
           payment is collected on its reference - so a figure raised on a
           desk review could never be confirmed, served or collected. Its
           faults are recorded with the sanctioned action and no amount;
           see Inspection::mayBeFined().

           A proposal already standing is left where it is rather than
           withdrawn here. It may be before the Secretary, and a
           deployment is not the place to delete what somebody is working
           on. */
        if (! $inspection->mayBeFined()) {
            return;
        }

        if (! $this->owed($inspection)) {
            return;
        }

        $inspection->load('faults.fault', 'entity');

        $priced = $inspection->faults->filter(fn ($f) => (float) $f->amount > 0);
        $total  = (float) $priced->sum('amount');

        $fine = $inspection->fines()->where('status', Fine::PROPOSED)->first();

        /* Nothing to fine. Any proposal raised by an earlier version of
           this inspection is withdrawn - the faults it rested on are no
           longer recorded. */
        if ($total <= 0) {
            $fine?->delete();

            return;
        }

        $payload = $this->payload($inspection, $total);

        if ($fine) {
            $fine->update($payload);

            return;
        }

        /* Not raised twice. A fine already confirmed or paid stands, and a
           new proposal beside it would double what the premises owes. */
        if ($inspection->fines()->exists()) {
            return;
        }

        $inspection->fines()->create($payload);
    }

    /**
     * Is there anything to propose yet?
     *
     * The Director's signature is what makes the findings the City's. A
     * proposal already standing is still maintained, whatever raised it.
     */
    private function owed(Inspection $inspection): bool
    {
        return $inspection->hasSealedReport()
            || $inspection->fines()->where('status', Fine::PROPOSED)->exists();
    }

    /** @return array<string, mixed> */
    private function payload(Inspection $inspection, float $total): array
    {
        return [
            'entity_id'         => $inspection->entity_id,
            'district_id'       => $inspection->district_id,
            'status'            => Fine::PROPOSED,
            'amount'            => $total,
            'building_category' => $inspection->building_category,
            'removal_ordered'   => $inspection->hasDecision(Inspection::DECISION_REMOVAL),
            'reason'            => 'Faults found at the inspection of '
                                . ($inspection->entity->name ?? 'the premises')
                                . ' on ' . $inspection->inspection_date->format('j F Y')
                                . ":\n\n" . $this->reason($inspection),
            'legal_basis'       => 'Administrative sanctions schedule, Urban Planning Code',
            'due_date'          => $inspection->inspection_date->copy()->addDays(30),
            'proposed_by'       => auth()->id() ?? $inspection->inspector_id,
            'proposed_at'       => now(),
            'case_reference'    => $inspection->case_reference,
        ];
    }

    /**
     * Every fault, with what the schedule sets against it.
     *
     * This is what the Secretary reads against the letter that issued, and
     * the letter is in Kinyarwanda, so the Kinyarwanda name comes first and
     * the English follows for the report. A fault with no translation yet
     * prints its English name alone.
     */
    private function reason(Inspection $inspection): string
    {
        return $inspection->faults->values()->map(function ($f, $i) {
            $named = $f->fault?->nameInKinyarwanda() ?? 'Fault';

            $line = ($i + 1) . '. ' . $named
                . ($f->fault && $named !== $f->fault->title ? ' (' . $f->fault->title . ')' : '');

            if ($f->scope) {
                $line .= ' (' . $f->scope . ')';
            }

            $line .= ' — ' . ((float) $f->amount > 0
                ? 'FRW ' . number_format((float) $f->amount, 0)
                : 'no fine; ' . strtolower(rtrim($f->action ?? 'action as scheduled', '.')));

            return $f->note ? $line . '. ' . $f->note : $line;
        })->implode("\n");
    }
}
