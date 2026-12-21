<?php

namespace App\Services;

use App\Models\Inspection;
use App\Models\InspectionAnswer;
use App\Models\InspectionFault;
use App\Models\OwnerInvitation;
use App\Models\OwnerResponse;
use Illuminate\Support\Collection;

/**
 * The findings a premises owner is being asked to answer, assembled once.
 *
 * Three screens read this and must agree exactly: the owner's portal, the
 * inspector's review of what came back, and the invitation form that
 * tells an officer how much they are asking the business to work through.
 * Assembling it in three places would be three chances for the review
 * screen to show a finding the portal never offered - which reads, to an
 * owner, as being marked down for something they were never shown.
 *
 * WHAT IS OFFERED, AND WHAT IS NOT
 *
 * Only what did not comply. An inspection answers every item on a
 * checklist and most of them pass; sending a business a hundred and
 * twenty-two rows and asking it to respond to each is how you guarantee
 * nobody responds. So the self-inspection list is the items that failed,
 * plus every fault recorded at the visit, plus one covering statement.
 *
 * Items marked "not applicable" by the inspector are left out too. The
 * officer has already said the item does not bear on this premises, and
 * inviting the owner to disagree would be inviting an argument about
 * something that is not a finding against them.
 *
 * EVERYTHING HERE IS READ-ONLY, AND SAYS SO IN ITS SHAPE
 *
 * The rows this returns are plain arrays, not models. An owner's portal
 * holding live InspectionAnswer and InspectionFault models is a portal
 * one careless `->update()` away from a business editing the City's
 * record of what was found at it. The template cannot save what it was
 * never handed. The identifiers travel - the portal has to be able to
 * say which finding a response is about - but nothing else writable does.
 */
class OwnerFindings
{
    /**
     * Every finding on one inspection, in the order the portal shows them.
     *
     * @return Collection<int, array>
     */
    public function forInspection(Inspection $inspection): Collection
    {
        return $this->failedAnswers($inspection)->concat($this->faults($inspection))->values();
    }

    /**
     * The checklist items that did not comply.
     *
     * Read through InspectionAnswer::complied(), which already knows that
     * a prohibition item answers the other way round - "is there a kitchen
     * at this petrol station" complies when the answer is no. Getting that
     * wrong here would show an owner a passing item as a failure and ask
     * them to explain it.
     */
    private function failedAnswers(Inspection $inspection): Collection
    {
        $answers = $inspection->relationLoaded('answers')
            ? $inspection->answers
            : $inspection->answers()->with('item.section')->get();

        return $answers
            ->filter(fn (InspectionAnswer $a) => $a->status !== 'na' && ! $a->complied())
            ->sortBy([
                fn ($a) => $a->item?->section?->sort_order ?? 0,
                fn ($a) => $a->item?->sort_order ?? 0,
            ])
            ->map(fn (InspectionAnswer $a) => [
                'subject_type' => OwnerResponse::SUBJECT_ANSWER,
                'subject_id'   => $a->id,
                'group'        => $a->item?->section?->title ?? 'Checklist',
                'reference'    => $a->item?->item_code,
                'requirement'  => $a->item?->label ?? 'Checklist item no longer on the register',
                /* What the inspector wrote against it on the day. Shown to
                   the owner because an explanation they cannot see the
                   reason for is an explanation they cannot answer. */
                'observation'  => $a->comment,
                'verdict'      => $a->verdict(),
                'kind'         => 'requirement',
                'amount'       => null,
                'action'       => null,
            ])
            ->values();
    }

    /**
     * The faults recorded at the visit.
     *
     * Heavier than a checklist item and shown as such: a fault carries the
     * action the schedule sets and, where one applies, a figure. The
     * figure is stated to the owner deliberately. A business answering a
     * finding that costs it money should know that it does, and the
     * amount is on the letter it has already been served anyway.
     */
    private function faults(Inspection $inspection): Collection
    {
        $faults = $inspection->relationLoaded('faults')
            ? $inspection->faults
            : $inspection->faults()->with('fault')->get();

        return $faults
            ->map(fn (InspectionFault $f) => [
                'subject_type' => OwnerResponse::SUBJECT_FAULT,
                'subject_id'   => $f->id,
                'group'        => 'Faults recorded',
                'reference'    => $f->fault?->code,
                'requirement'  => $f->fault?->title ?? 'Fault no longer on the schedule',
                'observation'  => $f->note,
                'verdict'      => 'Recorded as a contravention',
                'kind'         => 'fault',
                /* The amount as the schedule set it on the day, from the
                   copy kept on the row - see InspectionFault. The schedule
                   may have been amended since; what the premises was told
                   it owed must not change with it. */
                'amount'       => $inspection->mayBeFined() ? $f->amountLabel() : null,
                'action'       => $f->action,
            ])
            ->values();
    }

    /**
     * The findings with the owner's answers already attached.
     *
     * Used by the portal, which renders a form, and by the review screen,
     * which renders what came back. Keyed so a template can ask for the
     * response to a finding without searching a collection per row.
     *
     * @return Collection<int, array>
     */
    public function withResponses(OwnerInvitation $invitation): Collection
    {
        $responses = $invitation->relationLoaded('responses')
            ? $invitation->responses
            : $invitation->responses()->with('evidence')->get();

        $byKey = $responses->keyBy(fn (OwnerResponse $r) => $r->subject_type . ':' . $r->subject_id);

        return $this->forInspection($invitation->inspection)
            ->map(function (array $finding) use ($byKey) {
                $finding['response'] = $byKey->get(
                    $finding['subject_type'] . ':' . $finding['subject_id']
                );

                return $finding;
            });
    }

    /**
     * The covering statement's row, which has no finding behind it.
     *
     * Created on demand rather than kept: an invitation nobody opened
     * should not have left a response row behind it, or the review queue
     * would count it as half-answered.
     */
    public function overall(OwnerInvitation $invitation): ?OwnerResponse
    {
        return $invitation->responses
            ->firstWhere('subject_type', OwnerResponse::SUBJECT_OVERALL);
    }

    /**
     * How many findings an invitation asks about.
     *
     * Shown on the invitation form before anything is sent, so an officer
     * can see they are about to ask a business to work through forty
     * items - and reconsider the fortnight they were about to give it.
     */
    public function count(Inspection $inspection): int
    {
        return $this->forInspection($inspection)->count();
    }

    /**
     * Which findings the owner has answered, as a fraction.
     *
     * @return array{answered: int, total: int}
     */
    public function progress(OwnerInvitation $invitation): array
    {
        $findings = $this->withResponses($invitation);

        return [
            'answered' => $findings->filter(
                fn ($f) => $f['response'] && $f['response']->compliance !== null
            )->count(),
            'total' => $findings->count(),
        ];
    }
}
