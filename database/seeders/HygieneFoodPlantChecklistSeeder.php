<?php

namespace Database\Seeders;

/**
 * Chapter V: Hygiene in a Food Processing Plant.
 *
 * Chapter V of the hygiene instructions: premises where food is made or
 * sold. The source gives a dairy plant and a milk sales centre separate
 * lists under one section number, and they stay separate here — a plant
 * that processes milk and a kiosk that sells it are not judged alike.
 *
 * See HygieneChecklistSeeder for how a chapter is published, and
 * config/hygiene.php for the kinds this chapter covers.
 */
class HygieneFoodPlantChecklistSeeder extends HygieneChecklistSeeder
{
    protected function typeCode(): string
    {
        return 'hyg_food_plant';
    }

    protected function checklists(): array
    {
        return [

            /* V-1 Bakery — 21 items. */
            'bakery' => ['1', 'Hygiene in a Bakery (Articles 69-72)', [
                'Bakery has authorization from competent authority',
                'Building has occupation permit',
                'Has good ventilation and adequate lighting',
                'Floors, walls and ceiling always kept clean',
                'Located away from residential houses',
                'Warm water is available',
                'Has fire prevention and fighting system',
                'Has water conservation and rain water harvesting system',
                'Has a kneading room',
                'Has an oven room with good ventilation',
                'Has a packaging room',
                'Has a cooling room for finished products',
                'Has a staff changing room',
                'Has separate showers for men/women',
                'Has a pedal dustbin',
                'Has clean and separate lavatories for men/women',
                'Has a humidity-free storage room for flour/other consumables',
                'Has a contract with a waste transportation company',
                'Staff undergo medical check-up before work and every 4 months',
                'Staff maintain clothes and body hygiene',
                'Staff wear uniform at all times during work',
            ]],

            /* V-2 Butcher & Fish Market — 33 items. */
            'butcher_fish_market' => ['2', 'Hygiene in a Butcher Shop and Fish Market (Articles 73-77)', [
                'Operator has authorization from competent authority',
                'Building has occupation permit',
                'Has hand washing facilities',
                'Surroundings free of dust or mud',
                'Located at least 200 m from waste storage container',
                'Located near the road to ease unloading of meat',
                'Has a meat cutting room',
                'Has a meat sales room',
                'Has a staff changing room',
                'Clean from floor to ceiling',
                'Has good ventilation',
                'All windows fitted with insect screens',
                'Has sufficient warm and cold water',
                'Has a waste water treatment system',
                'Has a rain water harvesting system',
                'Has a metal storage cabinet',
                'Has insect repellents',
                'Has waste storage containers',
                'Has sufficient water containers',
                'Has a table for cutting meat',
                'Has water heaters',
                'Has a glass meat/fish display freezer',
                'Has a meat freezer',
                'Has a dedicated fish freezer',
                'Has a fish weighing scale',
                'Has appropriate refrigerated vehicles for meat/fish transport',
                'Meat/fish have a certificate of origin',
                'Meat/fish carry an inspection stamp',
                'Meat sold originates from City of Kigali slaughterhouses only',
                'Meat/fish not packaged in paper or non-cleanable materials',
                'Staff undergo medical check-up every 4 months',
                'Staff wear uniform (white apron, hat, boots)',
                'Staff maintain personal hygiene continuously',
            ]],

            /* V-3 Slaughterhouses — 29 items. */
            'slaughterhouses' => ['3', 'Hygiene in Slaughterhouses (Articles 78-81)', [
                'Operator has authorization from competent authority',
                'Building has occupation permit',
                'Has a lairage (animal holding area)',
                'Has a stunning room',
                'Slaughter floor is clean, roofed, ceiling supported by pillars only',
                'Slaughter space has tiled walls and tables',
                'Has sufficient warm and cold water',
                'Has sufficient lighting',
                'Has waste drainage and disposal system',
                'Has a space for washing/cleaning intestines',
                'Has an appropriate hide-hanging area',
                'Has sufficient separate lavatories for men/women',
                'Has hand washing equipment',
                'Has a spacious meat-hanging area for inspection',
                'Has a room for suspect meat segregated from healthy meat',
                'Has a disposal pit for condemned/unfit meat',
                'Has a sufficiently sized cold chamber',
                'Surroundings free of dust or mud',
                'Has a metal storage cabinet',
                'Has insect repellents',
                'Has appropriate waste storage containers',
                'Has sufficient water containers',
                'Has a sterilizer',
                'Has a meat dispatching table',
                'Has water heaters',
                'Staff undergo medical check-up every 6 months',
                'Staff always wear uniform at workplace',
                'Staff maintain personal hygiene at all times',
                'Only authorized staff allowed to enter slaughter area',
            ]],

            /* V-4 Dairy Plant — 17 items. */
            'dairy_plant' => ['4', 'Hygiene in a Dairy Plant (Articles 82-89)', [
                'Operator has authorization from competent authority',
                'Building has occupation permit',
                'Has hand washing equipment',
                'Surroundings free of dust or mud',
                'Net cleanliness maintained from floor to ceiling',
                'Has sufficient ventilation',
                'Has tiled floor',
                'All windows fitted with insect screens',
                'Has sufficient warm and cold water',
                'Has waste water treatment system',
                'Has rain water harvesting facilities',
                'Has a milk cooling tank',
                'Has milk filter equipment',
                'Has milk processing equipment',
                'Staff undergo medical check-up every 3 months',
                'Staff always wear uniform (white apron and hat)',
                'Staff always maintain body hygiene',
            ]],

            /* V-4 Milk Sale — 20 items. */
            'milk_sales' => ['4', 'Hygiene in a Milk Sales Center (Articles 82-89)', [
                'Operator has authorization from competent authority',
                'Building has occupation permit',
                'Has hand washing equipment',
                'Surroundings free of dust or mud',
                'Sufficient hygiene maintained from floor to ceiling',
                'Has good ventilation',
                'Has a clean room where milk is served',
                'Has sufficient water',
                'Has sufficient lavatories',
                'Has a waste water treatment system',
                'Not combined with other business operations',
                'Has a clean waste container with a lid',
                'Has a display cabinet for equipment storage',
                'Has a fly and insect trap',
                'Has a milk cooling tank',
                'Has a sink with warm and cold water',
                'Milk transported in appropriate aluminium containers/vehicles',
                'Staff undergo medical check-up every 3 months',
                'Staff always wear uniform (white apron and hat)',
                'Staff always maintain personal hygiene',
            ]],

            /* V-5 Grinding Mill — 16 items. */
            'grinding_mill' => ['5', 'Hygiene in a Grinding Mill Site (Article 90)', [
                'Building designed for grinding mill purpose',
                'Has occupation permit',
                'Has staff uniform',
                'Has a shower for men/women',
                'Has rain water harvesting facilities',
                'Has waste water treatment facilities',
                'Has a clean waste container with a lid',
                'Has separate clean lavatories for men/women',
                'Has a contract with company/cooperative for waste transportation',
                'Has a storage room for grain/flour placed on pallets (not on ground)',
                'Has fire prevention and fighting equipment',
                'Staff wear uniform (white apron, white hat and mask)',
                'Staff have accident insurance coverage from employer',
                'Uniform provided for visitors touring the operations',
                'Staff served one litre of cow milk per day',
                /* The source wraps this one across three lines and loses
                   its subject, which the two items above it make plain.
                   Tidied; the requirement is not touched. */
                'Staff undergo medical check-up for communicable diseases before '
                    . 'starting work and every four months at a government-owned health facility',
            ]],

        ];
    }
}
