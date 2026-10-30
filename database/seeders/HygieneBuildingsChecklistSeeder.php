<?php

namespace Database\Seeders;

/**
 * Chapter VII: Hygiene in Various Buildings.
 *
 * Chapter VII of the hygiene instructions: residential and commercial
 * buildings as places people occupy.
 *
 * Distinct from the Occupied Building inspection under Fire Prevention,
 * which asks about fire safety and electrical installation. A building can
 * pass one and fail the other.
 *
 * See HygieneChecklistSeeder for how a chapter is published, and
 * config/hygiene.php for the kinds this chapter covers.
 */
class HygieneBuildingsChecklistSeeder extends HygieneChecklistSeeder
{
    protected function typeCode(): string
    {
        return 'hyg_buildings';
    }

    protected function checklists(): array
    {
        return [

            /* VII-1 Residential Houses — 18 items. */
            'residential_houses' => ['1', 'Hygiene in Residential Houses (Articles 102-103)', [
                'House designed for residential purpose',
                'Has occupation permit',
                'Has good ventilation system',
                'Has sufficient lighting system',
                'Has rain water harvesting facilities',
                'Has a clean compound with garden or pavers',
                'Has clean lavatories covered with a lid',
                'Has clean showers',
                'Has hand washing facility in front of lavatories',
                'Segregates biodegradable from non-biodegradable waste',
                'Has appropriate waste storage containers',
                'Has a contract with cooperative/company for waste transportation',
                'Has a septic tank for houses fitted with modern lavatories',
                'Has an ornamental garden planted in the compound',
                'Has ornamental grass/trees between house fence and street, well maintained',
                'Hygiene maintained in the surroundings of the house',
                'Pavers laid where there is no garden and along path to the road',
                'Flower vases/ornamental trees used where a natural garden is not possible',
            ]],

            /* VII-2 Commercial Buildings — 33 items. */
            'commercial_buildings' => ['2', 'Hygiene in Commercial Buildings (Articles 104-106)', [
                'Building designed for commercial purpose',
                'Has occupation permit',
                'Has good ventilation and adequate lighting',
                'Has clean, painted/ornamented walls and cement floor',
                'Has sufficient and clean lavatories and hand washing facilities',
                'Has rain water harvesting system',
                'Has waste water treatment system',
                'Has waste storage containers segregating biodegradable/non-biodegradable waste',
                'Has fire prevention and fighting system',
                'Has ornamental trees or flowers',
                'Surrounded by pavers constructed with appropriate materials',
                'Hygiene maintained in surrounding drainage channels',
                'No goods placed outside the building (entry or veranda)',
                '[Bank/Private Agency] Building not designed for residential use',
                '[Bank/Private Agency] Has occupation permit',
                '[Bank/Private Agency] Surrounded by pavers (no dust or mud)',
                '[Bank/Private Agency] Has rain water harvesting system',
                '[Bank/Private Agency] Hygiene maintained on floor, walls and ceiling',
                '[Bank/Private Agency] Has natural ventilation or air conditioning',
                '[Bank/Private Agency] Has sufficient, clean, separate lavatories for men/women',
                '[Bank/Private Agency] Lavatories not locked; available for visitor use',
                '[Bank/Private Agency] Lavatory floors/walls tiled up to 1.5 m',
                '[Bank/Private Agency] Has contract with a waste transportation company',
                '[Construction Site] Cleanliness maintained on the highway near the site',
                '[Construction Site] Cleanliness maintained at the site and neighbourhood',
                '[Construction Site] Appropriate protective clothing provided for workers/visitors',
                '[Construction Site] Has sufficient and clean lavatories',
                '[Construction Site] Has a contract with a private operator for timely waste transportation',
                '[Construction Site] Staff have health insurance coverage',
                '[Construction Site] No construction materials left on the road during non-work hours',
                '[Construction Site] Site/neighbourhood cleaned and damages repaired if dirtied',
                '[Construction Site] Works do not interfere with use of roads/waterways',
                '[Construction Site] Plot is fenced in accordance with security guidelines',
            ]],

        ];
    }
}
