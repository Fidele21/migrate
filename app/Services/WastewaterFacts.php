<?php

namespace App\Services;

use App\Models\Inspection;
use App\Models\WastewaterInspection;

/**
 * The wastewater findings, wherever the platform happens to keep them.
 *
 * They live in two places. Some inspections have a row in
 * wastewater_inspections; others carry the same facts as columns on the
 * inspection itself, under different names - system_type there is
 * wastewater_system_type here, general_condition is stp_general_condition,
 * compliance_status is wastewater_compliance_status.
 *
 * The report only ever read the first, so on the live platform 49 of 78
 * wastewater inspections produced a report saying "No wastewater detail
 * record was found" while their findings sat in the database untouched. For
 * an inspection whose entire substance is the treatment system, that is a
 * report about nothing.
 *
 * This presents one shape to whoever is writing the document, so the report
 * does not have to know which arrangement it is looking at. It reads only -
 * nothing here decides where new inspections should store anything, and the
 * two homes are a question worth settling separately.
 */
class WastewaterFacts
{
    private function __construct(
        private ?WastewaterInspection $record,
        private ?Inspection $inspection,
    ) {
    }

    /**
     * The facts for an inspection, or null where there are none anywhere.
     *
     * The detail record wins when both exist: it is the fuller of the two,
     * holding component conditions and the representative's comments that
     * the inspection's own columns have nowhere to put.
     */
    public static function for(Inspection $inspection): ?self
    {
        $record = $inspection->wastewaterInspection;

        if ($record) {
            return new self($record, $inspection);
        }

        $facts = new self(null, $inspection);

        return $facts->anythingRecorded() ? $facts : null;
    }

    /** Where these facts came from, for the report to say so plainly. */
    public function source(): string
    {
        return $this->record ? 'detail' : 'inspection';
    }

    /**
     * Read a fact by the detail record's own vocabulary.
     *
     * The template speaks one language - the detail record's - and this
     * translates it for an inspection that keeps the same facts under other
     * names. A name absent from the map exists only on the detail record,
     * and reads as null for the other arrangement rather than throwing:
     * a missing fact is a blank in a table, never a failed report.
     */
    public function __get(string $name): mixed
    {
        if ($this->record) {
            return $this->record->{$name};
        }

        $column = self::COLUMNS[$name] ?? null;

        return $column ? $this->inspection->{$column} : null;
    }

    public function __isset(string $name): bool
    {
        return $this->__get($name) !== null;
    }

    /** The same questions the detail record answers. */
    public function isSepticTank(): bool
    {
        return $this->__get('system_type') === 'septic_tank';
    }

    public function isTreatmentPlant(): bool
    {
        return $this->__get('system_type') === 'stp';
    }

    public function complianceLabel(): string
    {
        return WastewaterInspection::COMPLIANCE_STATUSES[$this->__get('compliance_status')] ?? '—';
    }

    /** Names on the inspection for facts the detail record calls otherwise. */
    private const COLUMNS = [
        'system_type'              => 'wastewater_system_type',
        'system_type_other'        => 'wastewater_system_type_other',
        'design_capacity_m3'       => 'design_capacity_m3',
        'population_served'        => 'population_served',
        'water_consumption_m3'     => 'water_consumption_m3',
        'year_constructed'         => 'year_constructed',
        'last_maintenance_date'    => 'last_maintenance_date',
        'last_desludging_date'     => 'last_desludging_date',
        'desludging_frequency'     => 'desludging_frequency',
        'desludging_provider'      => 'desludging_provider',
        'operational_status'       => 'operational_status',
        'general_condition'        => 'stp_general_condition',
        'septic_tank_type'         => 'septic_tank_type',
        'septic_chamber_count'     => 'septic_chamber_count',
        'septic_tank_material'     => 'septic_tank_material',
        'septic_tank_location'     => 'septic_tank_location',
        'absorption_field_condition' => 'absorption_field_condition',
        'effluent_disposal_method' => 'effluent_disposal_method',
        'tank_adequacy'            => 'tank_adequacy',
        'septic_observations'      => 'septic_observations',
        'effluent_test_date'       => 'effluent_test_date',
        'laboratory_name'          => 'laboratory_name',
        'final_discharge_point'    => 'final_discharge_point',
        'key_findings'             => 'key_findings',
        'environmental_risks'      => 'environmental_risks',
        'non_compliances'          => 'non_compliances',
        'non_compliances_other'    => 'non_compliances_other',
        'compliance_status'        => 'wastewater_compliance_status',
        'compliance_deadline'      => 'wastewater_compliance_deadline',
        'followup_inspection_date' => 'wastewater_followup_date',
    ];

    /** Is there anything on the inspection worth printing a section for? */
    private function anythingRecorded(): bool
    {
        foreach (self::COLUMNS as $column) {
            $value = $this->inspection->{$column};

            if ($value !== null && $value !== '' && $value !== []) {
                return true;
            }
        }

        return false;
    }
}
