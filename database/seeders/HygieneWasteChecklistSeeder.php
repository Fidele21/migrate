<?php

namespace Database\Seeders;

/**
 * Chapter II: Waste Treatment.
 *
 * Chapter II of the hygiene instructions: how waste is collected,
 * carried, disposed of and how wastewater is handled. The chapter gives
 * one list of questions rather than one per kind of premises, so there is
 * a single checklist and nothing for the officer to choose.
 *
 * It overlaps with the Wastewater Management Inspection, which is its own
 * inspection type with its own engineering checklist. The questions here
 * are the hygiene instructions' version — whether waste leaves the
 * premises properly and lawfully — not an assessment of a treatment
 * plant.
 *
 * See HygieneChecklistSeeder for how a chapter is published, and
 * config/hygiene.php for the kinds this chapter covers.
 */
class HygieneWasteChecklistSeeder extends HygieneChecklistSeeder
{
    protected function typeCode(): string
    {
        return 'hyg_waste';
    }

    protected function checklists(): array
    {
        return [

            /* Waste Collection&Transportation — 28 items. */
            '' => ['1', 'Waste Collection, Transportation, Disposal and Waste Water Management (Articles 5-20)', [
                'Waste transported by a cooperative/company holding a valid collection & transport license',
                'Waste transportation vehicles have an identification plate showing jurisdiction of operation',
                'No vehicle operates for waste collection outside its licensed service area',
                'Waste transported using covered, self-unloading vehicles',
                'Waste transportation license not lent out or transferred to another party',
                'No waste piled at the roadside while waiting for the collection vehicle',
                'Waste collection cooperative/company holds a license from the competent authority',
                'Cooperative/company has adequate equipment (covered self-unloading vehicle, masks, boots, gloves)',
                'Cooperative/company has sufficient skilled staff immunized against tetanus',
                'Cooperative/company collects segregated waste and disposes of it as such',
                'Household waste transported at least once a week',
                'Public place waste transported daily',
                'Cooperative/company has a disease-prevention strategy',
                'Staff wear uniform and personal protective equipments',
                'A waste transportation contract exists between the operator and the competent local authority',
                'Waste is disposed of only at a place indicated/authorized by the City of Kigali',
                'Every waste generator pays the fee determined by the competent authority',
                'Household/institution segregates waste before collection (biodegradable, non-biodegradable, hazardous)',
                'Waste containers provided by the cooperative/company for segregated storage',
                'Every household/institution has appropriate waste containers matching waste type and quantity',
                'Waste not piled in places that attract germs or harm environment, people or property',
                'Waste awaiting transport kept in a secluded place, in appropriate containers',
                'Waste transported to the appropriate place immediately upon collection from households',
                'No waste dumped in an inappropriate/unauthorized place',
                'No burning of any waste (prohibition observed)',
                'No waste brought into the City of Kigali from outside its territory without authorization',
                'Hazardous solid waste from factories/health facilities not sent to general landfill untreated',
                'Hazardous waste (other sources) transported only to an authorized appropriate place',
            ]],

        ];
    }
}
