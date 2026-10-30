<?php

namespace Database\Seeders;

/**
 * Chapter IX: Hygiene in Protected Areas and Unconstructed Plots.
 *
 * Chapter IX of the hygiene instructions: land that is not built on, or
 * not finished, or protected. Unconstructed plots and unfinished houses,
 * quarries, and marshlands.
 *
 * Section IX-2 (Public Protected Areas) is named in the source workbook's
 * summary but ships no list of questions, so it is not published. Add the
 * sheet and a fourth kind can be.
 *
 * See HygieneChecklistSeeder for how a chapter is published, and
 * config/hygiene.php for the kinds this chapter covers.
 */
class HygieneProtectedAreasChecklistSeeder extends HygieneChecklistSeeder
{
    protected function typeCode(): string
    {
        return 'hyg_protected_areas';
    }

    protected function checklists(): array
    {
        return [

            /* IX-1 Unconstructed Plots — 8 items. */
            'unconstructed_plots' => ['1', 'Hygiene in Unconstructed Plots and Unfinished Houses (Article 111)', [
                'Plot and its surroundings kept clean (no bush growth or waste storage)',
                'No crops grown in plots designated for residential use',
                'Garden planted in unconstructed plots located in urban Sectors before construction',
                'Grass planted to prevent land/soil slide into drainage channels and roads',
                'Runoff water from the plot does not cause erosion/damage to neighbours',
                'Plot fenced to prevent waste storage/dumping in the plot',
                'Where owner fails to maintain cleanliness, local authority does so at owner\'s expense',
                'Unfinished houses are kept clean at all times',
            ]],

            /* IX-3 Quarries — 7 items. */
            'quarries' => ['3', 'Hygiene in Quarries (Article 113)', [
                'Operator has quarry exploitation permit issued by competent authority',
                'Regulatory requirements complied with before obtaining exploitation permit',
                'Has lavatories, showers and appropriate uniform to comply with hygiene standards',
                'Quarry pits reinstated after exploitation, respecting environmental protection',
                'Fence constructed around quarry exploitation area per security guidelines',
                'Has sustainable strategies for environmental protection',
                'Workers wear PPEs',
            ]],

            /* IX-4 Marshlands — 5 items. */
            'marshlands' => ['4', 'Hygiene in Marshlands (Article 114)', [
                'No discharge of soil, construction materials or any other waste in the marshland',
                'No construction, livestock or other activities carried out in marshland without authorisation',
                'No quarry exploitation carried out in the marshland',
                'Environmental impact assessment and exploitation study conducted before draining any marshland',
                'No agricultural activities carried out in a non-drained marshland',
            ]],

        ];
    }
}
