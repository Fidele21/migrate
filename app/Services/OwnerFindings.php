<?php

namespace App\Services;

use App\Models\ChecklistItem;
use App\Models\Inspection;
use App\Models\InspectionFault;
use App\Models\OwnerInvitation;
use App\Models\OwnerResponse;
use Illuminate\Support\Collection;

/**
 * The form a premises owner answers, assembled once.
 *
 * Three screens read this and must agree exactly: the owner's portal, the
 * inspector's review of what came back, and the invitation form that tells
 * an officer how much they are asking the business to work through.
 * Assembling it in three places would be three chances for the review
 * screen to show a requirement the portal never offered - which reads, to
 * an owner, as being marked down for something they were never shown.
 *
 * THE WHOLE CHECKLIST, THE WAY A FOLLOW-UP VISIT ASKS IT
 *
 * Every requirement on the inspection's template, in its sections, with
 * the inspector's own answer from the visit carried in beside it. That is
 * what a follow-up form does - see inspection/form.blade.php, where
 * `$carried` marks an answer brought forward from the previous visit - and
 * the owner's form now mirrors it.
 *
 * This replaced a form that offered only the failed items. The reason is
 * arithmetic: a compliance mark is earned weight over possible weight
 * across the checklist, so a form showing only failures has no
 * denominator. A premises that failed three of seventy could score only
 * 0% or 100%. The Unit asked for the owner to see their mark, and the
 * mark requires the whole list.
 *
 * It also reads better. An owner answering seventy requirements is doing
 * their own walk-through, which is the thing the Unit actually wants them
 * to do before the next visit; an owner answering three is filling in a
 * complaints form.
 *
 * FAULTS SIT APART, AND ARE ANSWERED DIFFERENTLY
 *
 * A fault is not a checklist item. It carries no weight, scores nothing,
 * and is answered by agreeing with it or contesting it rather than by Yes
 * or No - so it keeps its own vocabulary, and is excluded from the mark.
 * See OwnerResponse::CLAIMS.
 *
 * EVERYTHING HERE IS READ-ONLY, AND SAYS SO IN ITS SHAPE
 *
 * The rows this returns are plain arrays, not models. An owner's portal
 * holding live InspectionAnswer and InspectionFault models is a portal one
 * careless `->update()` away from a business editing the City's record of
 * what was found at it. The template cannot save what it was never handed.
 * The identifiers travel - the portal has to say which requirement an
 * answer is about - but nothing else writable does.
 */
class OwnerFindings
{
    /**
     * The checklist, section by section, as the portal shows it.
     *
     * Grouped rather than flat: a seventy-item checklist read as one
     * column is unusable, and the sections are how the document itself is
     * organised.
     *
     * @return Collection<int, array{title: string, number: mixed, items: Collection<int, array>}>
     */
    public function checklist(Inspection $inspection): Collection
    {
        $template = $inspection->template;

        if (! $template) {
            /* Wastewater and anything recorded before a template was
               attached. There is no checklist to answer; the portal falls
               back to the faults and the covering statement. */
            return collect();
        }

        /* The inspector's own answers, by item, so each requirement can
           show what was found on the day. */
        $byItem = ($inspection->relationLoaded('answers')
            ? $inspection->answers
            : $inspection->answers()->get())->keyBy('item_id');

        return $template->sections()->with('items')->get()
            ->map(fn ($section) => [
                'title'  => $section->title,
                'number' => $section->section_number,
                'items'  => $section->items->map(function (ChecklistItem $item) use ($byItem, $inspection) {
                    $official = $byItem->get($item->id);

                    return [
                        'subject_type' => OwnerResponse::SUBJECT_ITEM,
                        'subject_id'   => $item->id,
                        'reference'    => $item->item_code,
                        'requirement'  => rtrim((string) $item->label, '. '),
                        'weight'       => (float) $item->max_score,
                        'prohibition'  => (bool) $item->is_prohibition,
                        'allows_na'    => (bool) $item->allows_na,

                        /* What the inspector recorded on the visit. Shown
                           so the owner is correcting a stated position
                           rather than answering into the dark, and so they
                           can see which requirements they are expected to
                           have done something about. */
                        'official_status'  => $official?->status,
                        'official_verdict' => $official?->verdict(),
                        'official_note'    => $official?->comment,
                        'was_failure'      => $official !== null
                                              && $official->status !== 'na'
                                              && ! $official->complied(),
                    ];
                })->values(),
            ])
            ->values();
    }

    /**
     * Every requirement, flat, for validating what was posted against it.
     *
     * The gate the portal's writes depend on: an answer survives only if
     * its key names a requirement on this inspection's own template.
     *
     * @return Collection<int, array>
     */
    public function requirements(Inspection $inspection): Collection
    {
        return $this->checklist($inspection)->flatMap(fn ($section) => $section['items']);
    }

    /**
     * The faults recorded at the visit.
     *
     * Heavier than a checklist item and shown as such: a fault carries the
     * action the schedule sets and, where one applies, a figure. The
     * figure is stated to the owner deliberately. A business answering a
     * finding that costs it money should know that it does, and the amount
     * is on the letter it has already been served anyway.
     *
     * @return Collection<int, array>
     */
    public function faults(Inspection $inspection): Collection
    {
        $faults = $inspection->relationLoaded('faults')
            ? $inspection->faults
            : $inspection->faults()->with('fault')->get();

        return $faults
            ->map(fn (InspectionFault $f) => [
                'subject_type' => OwnerResponse::SUBJECT_FAULT,
                'subject_id'   => $f->id,
                'reference'    => $f->fault?->code,
                'requirement'  => $f->fault?->title ?? 'Fault no longer on the schedule',
                'observation'  => $f->note,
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
     * Everything that can be answered, keyed, for checking a posted key.
     *
     * Requirements and faults together. A key that is not in here names
     * something this invitation was not issued about, and the write is
     * dropped - see OwnerPortalController::validatedAnswers().
     *
     * @return array<string, array{subject_type: string, subject_id: int}>
     */
    public function answerable(Inspection $inspection): array
    {
        return $this->requirements($inspection)
            ->concat($this->faults($inspection))
            ->mapWithKeys(fn ($row) => [
                $row['subject_type'] . ':' . $row['subject_id'] => [
                    'subject_type' => $row['subject_type'],
                    'subject_id'   => $row['subject_id'],
                ],
            ])
            ->all();
    }

    /**
     * The owner's answers, keyed the way the templates ask for them.
     *
     * @return Collection<string, OwnerResponse>
     */
    public function responsesByKey(OwnerInvitation $invitation): Collection
    {
        $responses = $invitation->relationLoaded('responses')
            ? $invitation->responses
            : $invitation->responses()->with('item')->get();

        return $responses->keyBy(
            fn (OwnerResponse $r) => $r->subject_type . ':' . $r->subject_id
        );
    }

    /** The covering statement's row, which has no subject behind it. */
    public function overall(OwnerInvitation $invitation): ?OwnerResponse
    {
        return $this->responsesByKey($invitation)
            ->get(OwnerResponse::SUBJECT_OVERALL . ':');
    }

    /**
     * How much is being asked of the business.
     *
     * Shown on the invitation form before anything is sent, so an officer
     * can see they are about to ask a premises to work through seventy
     * requirements - and reconsider the fortnight they were about to give
     * it.
     *
     * @return array{requirements: int, faults: int, failures: int}
     */
    public function workload(Inspection $inspection): array
    {
        $requirements = $this->requirements($inspection);

        return [
            'requirements' => $requirements->count(),
            'faults'       => $this->faults($inspection)->count(),
            'failures'     => $requirements->where('was_failure', true)->count(),
        ];
    }

    /**
     * How far through the owner is.
     *
     * Counted over requirements and faults alike, because the progress
     * line on the portal is about the form as a whole.
     *
     * @return array{answered: int, total: int}
     */
    public function progress(OwnerInvitation $invitation): array
    {
        $answerable = $this->answerable($invitation->inspection);
        $byKey      = $this->responsesByKey($invitation);

        $answered = 0;

        foreach ($answerable as $key => $subject) {
            $response = $byKey->get($key);

            if ($response && ($response->status !== null || $response->compliance !== null)) {
                $answered++;
            }
        }

        return ['answered' => $answered, 'total' => count($answerable)];
    }
}
