<?php

namespace Database\Seeders;

/**
 * Chapter VI: Hygiene in Factories, Carpentry Workshop, Garages and Car Wash Sites.
 *
 * Chapter VI of the hygiene instructions: factories, carpentry workshops,
 * car wash sites and garages. Four kinds of workplace, each with its own
 * short list.
 *
 * See HygieneChecklistSeeder for how a chapter is published, and
 * config/hygiene.php for the kinds this chapter covers.
 */
class HygieneIndustrialChecklistSeeder extends HygieneChecklistSeeder
{
    protected function typeCode(): string
    {
        return 'hyg_industrial';
    }

    protected function checklists(): array
    {
        return [

            /* VI-1 Factories — 15 items. */
            'factories' => ['1', 'Hygiene in Factories (Articles 91-94)', [
                'Factory operator has authorization from competent authority',
                'Factory building has occupation permit',
                'Has sufficient water',
                'Has sufficient and clean lavatories for men/women',
                'Has sufficient showers for men/women',
                'Has rain water harvesting facilities',
                'Has waste water treatment facilities',
                'Has appropriate waste storage containers',
                'Has waste treatment facilities',
                'Has a clear health policy',
                'Has fire prevention and fighting system',
                'Staff always wear uniform at work',
                'Staff have accident and occupational disease insurance from employer',
                'Staff served one litre of cow milk per day',
                'Undergo medical check-up for communicable diseases before starting work and every four months at government-owned health facility',
            ]],

            /* VI-2 Carpentry Workshop — 8 items. */
            'carpentry_workshop' => ['2', 'Hygiene in a Carpentry Workshop (Articles 95-97)', [
                'Workshop has authorization from competent authority',
                /* "it must be at a certain distance away from residential
                   houses, at least at 100m" in the source. The distance
                   it then gives is the requirement. */
                'Workshop is at least 100 m away from residential houses',
                'Has a clean lavatory',
                'Has rain water harvesting facilities',
                'Has a waste storage container',
                'Has a carpentry waste disposal system',
                'Staff wear uniform',
                'Staff wear protective masks',
            ]],

            /* VI-3 Car Wash Sites — 17 items. */
            'car_wash' => ['3', 'Hygiene in Car Wash Sites (Articles 98-99)', [
                'Has authorization from competent authority',
                'Has a concrete compound for car wash',
                'Has authorization from an environment authority',
                'Has a water conservation system',
                'Has equipment storage facilities',
                'Has a staff changing room',
                'Has a waiting room for clients',
                'Has oil/water separators',
                'Has sufficient fenced parking (all activities carried out inside)',
                'Has sufficient fire fighting equipment',
                'Has sufficient and clean lavatories',
                'Has insurance coverage',
                'Has a water recycling system',
                'Site is fenced',
                'Wash water not directed into road drainage channels',
                'Not located in a marshland or environmentally damaging area',
                'Staff wear uniform (hand gloves, protective mask, boots)',
            ]],

            /* VI-4 Garages — 11 items. */
            'garages' => ['4', 'Hygiene in Garages (Articles 100-101)', [
                'Has an operation permit from competent authority',
                'Has sufficient fire fighting equipment (at least 10kg extinguishers)',
                'Has waste water treatment system discharging into septic tanks',
                'Has a proper lubrication system',
                'Has a well-constructed compound (no dust or mud)',
                'Has sufficient water, lavatories and showers',
                'Has sufficient rooms (equipment storage, staff changing room, office)',
                'Compound is fenced (activities carried out inside)',
                'Has sufficient and clean lavatories',
                'Not located in a marshland or environmentally damaging area',
                'Staff wear uniform (hand gloves, protective mask)',
            ]],

        ];
    }
}
