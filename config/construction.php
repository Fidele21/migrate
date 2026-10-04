<?php

return [

    /*
     * Building categories, as used by the administrative sanctions
     * schedule. The wording must match the schedule exactly: the sanction
     * is found by matching this value against the scope recorded against
     * each fault, so "Category II" would find nothing where the schedule
     * says "Category 2".
     */
    'categories' => [
        'Category 1',
        'Category 2',
        'Category 3',
        'Category 4',
        'Category 5',
    ],

    /*
     * Which schedule of faults each inspection type draws on.
     *
     * A fault is not a checklist item. The checklist asks whether a
     * requirement is met and scores the answer; a fault is a named
     * contravention with a sanction attached, drawn from the administrative
     * sanctions schedule in the Urban Planning Code.
     *
     * All of these draw on the same schedule, because the schedule is the
     * law for all of them. "Occupation without permit" is a contravention
     * whether it was noticed on a construction visit, while inspecting an
     * occupied building, at a petrol station, or from the file during a
     * desk review. Which of the twenty-two apply to which premises is a
     * judgement for the officer in front of it, and the panel says so:
     * select only what was actually observed, and nothing has to be
     * selected at all.
     *
     * Narrowing the list per category would mean deciding which parts of a
     * statutory schedule apply where, which is the Inspection Unit's to
     * say and not this file's. A type absent from this list records no
     * faults, and the panel does not appear for it.
     */
    'fault_schedules' => [
        'construction' => 'construction',
        'building'     => 'construction',
        'petrol'       => 'construction',
        'desk_review'  => 'construction',
    ],

    /*
     * Inspection types whose own form already asks for the building
     * category.
     *
     * Thirty-nine of the fifty-two sanctions in the schedule are set by
     * it, so the faults panel asks for it where the form does not -
     * otherwise a fault could be recorded carrying no amount at all, and
     * nothing would say why.
     *
     * Listed rather than inferred because two fields with the same id
     * would be worse than none: the panel's script reads the first it
     * finds. InspectionFormTest asserts there is exactly one per form.
     */
    'category_asked_by' => ['construction', 'desk_review'],

    /*
     * The kinds of application a desk review examines.
     *
     * Each has its own published checklist, keyed by this code in the
     * stage column: a review of a fence permit asks eight questions and a
     * new construction permit thirty-one. The code is what decides which
     * checklist a review is scored against, so this list is the one
     * declaration of it - the drafting form, the validation rules and the
     * controller all read it here.
     */
    'desk_review_kinds' => [
        'ncp'   => 'New Construction Permit',
        'op'    => 'Occupation Permit',
        'renew' => 'Permit Renewal',
        'mod'   => 'Modification Permit',
        'rwo'   => 'Refurbishment — with structural alteration',
        'rwi'   => 'Refurbishment — without structural alteration',
        'fence' => 'Fence Permit',
    ],

    /*
     * Main corridors.
     *
     * THIS LIST IS A PLACEHOLDER. It follows Kigali's road naming — KN
     * for Nyarugenge, KG for Gasabo, KK for Kicukiro — but the corridors
     * the unit actually treats as main must come from the City, not from
     * a developer's guess. Replace it before this is used in enforcement.
     */
    'corridors' => [
        'KN 1 Rd',
        'KN 3 Rd',
        'KN 5 Rd',
        'KG 9 Ave',
        'KG 11 Ave',
        'KK 15 Rd',
        'KK 19 Ave',
        'RN1 — Kigali to Rusizi',
        'RN3 — Kigali to Rusumo',
        'RN4 — Kigali to Gatuna',
    ],

];
