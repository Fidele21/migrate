<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\ReportRenderer;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Does the report actually contain the inspection?
 *
 * This file exists because of a failure it would have caught. The PDF
 * template was written from memory of the schema and read three columns that
 * do not exist - item text, answer value, answer remark, where the database
 * has label, status and comment. Every checklist row therefore rendered as an
 * em dash, and reports were signed and sealed with their findings section
 * blank. Nothing asserted that a known answer reached the page, so nothing
 * objected.
 *
 * The rule these tests encode: a report is not tested by checking that it
 * renders. It is tested by putting a known fact into an inspection and
 * finding that exact fact in the document.
 */
class ReportContentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
    }

    private function inspector(): User
    {
        $user = User::factory()->create(['name' => 'UWIKUNDA Idesbald', 'is_active' => true]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function entity(): Entity
    {
        return Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'HARRINGTON GOLF RESIDENCES',
            'upi'       => '1/02/13/02/762',
            'owner'     => 'MURERWA ANNET',
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
        ]);
    }

    /**
     * An inspection with a real checklist: one item complied with, one not,
     * one not applicable, one prohibited item, and a remark on the failure.
     */
    private function inspectionWithChecklist(User $inspector): Inspection
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code'    => 'construction',
            'name'         => 'Construction inspection',
            'version'      => 1,
            'published_at' => now(),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id'    => $templateId,
            'section_number' => 1,
            'title'          => 'Statutory Compliance',
            'sort_order'     => 1,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        $items = [];

        foreach ([
            ['Construction permit valid and not expired', 10, false],
            ['Approved drawings available on site',       10, false],
            ['Site is free of asbestos sheeting',         10, true],
            ['Laboratory test reports available',         10, false],
        ] as $i => [$label, $score, $prohibition]) {
            $items[] = DB::table('checklist_items')->insertGetId([
                'section_id'     => $sectionId,
                'item_code'      => '1.' . ($i + 1),
                'label'          => $label,
                'max_score'      => $score,
                'sort_order'     => $i + 1,
                'allows_na'      => true,
                'is_prohibition' => $prohibition,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }

        $inspection = Inspection::create([
            'entity_id'       => $this->entity()->id,
            'template_id'     => $templateId,
            'type_code'       => 'construction',
            'inspection_date' => '2026-09-20',
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'status'          => 'completed',
            'compliance'      => 67,
            'earned_score'    => 20,
            'possible_score'  => 30,
        ]);

        foreach ([
            [$items[0], 'yes', null],
            [$items[1], 'no',  'Drawings were left at the contractor office'],
            [$items[2], 'no',  null],
            [$items[3], 'na',  null],
        ] as [$itemId, $status, $comment]) {
            DB::table('inspection_answers')->insert([
                'inspection_id' => $inspection->id,
                'item_id'       => $itemId,
                'status'        => $status,
                'comment'       => $comment,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        return $inspection->fresh();
    }

    private function render(Inspection $inspection): string
    {
        return app(ReportRenderer::class)->pdfHtml($inspection);
    }

    /* ==============================================================
       The findings are in the document
       ============================================================== */

    public function test_every_checklist_item_appears_by_name(): void
    {
        $inspection = $this->inspectionWithChecklist($this->inspector());

        $html = $this->render($inspection);

        foreach ([
            'Construction permit valid and not expired',
            'Approved drawings available on site',
            'Site is free of asbestos sheeting',
            'Laboratory test reports available',
        ] as $label) {
            $this->assertStringContainsString($label, $html,
                "The report does not mention the checklist item [{$label}].");
        }
    }

    /** The result of each item, not merely its name. */
    public function test_each_result_is_stated(): void
    {
        $html = $this->render($this->inspectionWithChecklist($this->inspector()));

        $this->assertStringContainsString('Complied', $html);
        $this->assertStringContainsString('Did not comply', $html);
        $this->assertStringContainsString('Not applicable', $html);
    }

    /**
     * A prohibited item answered "no" has been complied with.
     *
     * Reading it the other way would accuse a compliant site of a breach,
     * which is the most damaging thing a report could get wrong.
     */
    public function test_a_prohibited_item_answered_no_reads_as_complied(): void
    {
        $inspection = $this->inspectionWithChecklist($this->inspector());

        $html = $this->render($inspection);

        $asbestos = strpos($html, 'Site is free of asbestos sheeting');
        $this->assertNotFalse($asbestos);

        /* The verdict for that row sits between its label and the next one. */
        $row = substr($html, $asbestos, 400);

        $this->assertStringContainsString('Complied', $row);
        $this->assertStringNotContainsString('Did not comply', $row);
    }

    /** The inspector's own words are the most valuable part of the record. */
    public function test_an_inspectors_remark_reaches_the_report(): void
    {
        $html = $this->render($this->inspectionWithChecklist($this->inspector()));

        $this->assertStringContainsString(
            'Drawings were left at the contractor office', $html
        );
    }

    public function test_the_premises_and_the_date_appear(): void
    {
        $html = $this->render($this->inspectionWithChecklist($this->inspector()));

        $this->assertStringContainsString('HARRINGTON GOLF RESIDENCES', $html);
        $this->assertStringContainsString('1/02/13/02/762', $html);
        $this->assertStringContainsString('MURERWA ANNET', $html);
        $this->assertStringContainsString('20 September 2026', $html);
    }

    /* ==============================================================
       Photographs are accounted for, always
       ============================================================== */

    private function withPhoto(Inspection $inspection, string $name, int $bytes, ?string $caption): void
    {
        $path = 'inspections/' . $name;

        /* A real JPEG, so the resizing path is exercised rather than mocked. */
        $image = imagecreatetruecolor(2400, 1800);
        imagefilledrectangle($image, 0, 0, 2400, 1800, imagecolorallocate($image, 120, 140, 160));
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();
        imagedestroy($image);

        Storage::disk('public')->put($path, $jpeg);

        DB::table('inspection_photos')->insert([
            'inspection_id' => $inspection->id,
            'path'          => $path,
            'original_name' => $name,
            'caption'       => $caption,
            'sort_order'    => 1,
            'size_bytes'    => strlen($jpeg),
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    public function test_a_photograph_is_numbered_and_captioned(): void
    {
        $inspection = $this->inspectionWithChecklist($this->inspector());
        $this->withPhoto($inspection, 'front.jpg', 0, 'North elevation, unfinished parapet');

        $html = $this->render($inspection->fresh());

        $this->assertStringContainsString('Photograph 1 of 1', $html);
        $this->assertStringContainsString('North elevation, unfinished parapet', $html);
        $this->assertStringContainsString('data:image', $html);
    }

    /**
     * A photograph that cannot be shown is still accounted for.
     *
     * Evidence vanishing with no gap in the numbering is indistinguishable
     * from evidence being removed, which would put the whole document in
     * doubt. The number is always printed, whatever happened to the file.
     */
    public function test_a_missing_photograph_leaves_a_numbered_note(): void
    {
        $inspection = $this->inspectionWithChecklist($this->inspector());
        $this->withPhoto($inspection, 'gone.jpg', 0, 'Rear boundary');

        Storage::disk('public')->delete('inspections/gone.jpg');

        $html = $this->render($inspection->fresh());

        $this->assertStringContainsString('Photograph 1 of 1', $html);
        $this->assertStringContainsString('could not be included', $html);
    }

    /** The count is stated, so a reader knows how many there should be. */
    public function test_the_report_states_how_many_photographs_were_taken(): void
    {
        $inspection = $this->inspectionWithChecklist($this->inspector());
        $this->withPhoto($inspection, 'a.jpg', 0, null);
        $this->withPhoto($inspection, 'b.jpg', 0, null);

        $html = $this->render($inspection->fresh());

        $this->assertStringContainsString('2 photographs were taken', $html);
        $this->assertStringContainsString('Photograph 1 of 2', $html);
        $this->assertStringContainsString('Photograph 2 of 2', $html);
    }

    /* ==============================================================
       Wastewater inspections carry their own substance
       ============================================================== */

    public function test_a_wastewater_inspection_prints_its_system_record(): void
    {
        $inspector  = $this->inspector();
        $inspection = Inspection::create([
            'entity_id'       => $this->entity()->id,
            'type_code'       => 'waste_water',
            'inspection_date' => '2026-09-21',
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'status'          => 'completed',
            'compliance'      => 0,
        ]);

        DB::table('wastewater_inspections')->insert([
            'inspection_id'         => $inspection->id,
            'system_type'           => 'stp',
            'design_capacity_m3'    => 375,
            'population_served'     => 7000,
            'laboratory_name'       => 'University of Rwanda laboratory',
            'final_discharge_point' => 'public_drainage',
            'operational_status'    => 'partially_functional',
            'key_findings'          => 'Aeration basin out of service since August.',
            'created_at'            => now(),
            'updated_at'            => now(),
        ]);

        $html = $this->render($inspection->fresh());

        $this->assertStringContainsString('Wastewater management system', $html);
        $this->assertStringContainsString('375', $html);
        $this->assertStringContainsString('7000', $html);
        $this->assertStringContainsString('University of Rwanda laboratory', $html);
        $this->assertStringContainsString('Aeration basin out of service since August.', $html);
    }

    /**
     * Most wastewater findings are kept on the inspection, not in a detail
     * record, and they must reach the report just the same.
     *
     * On the live platform this is 49 of 78 inspections. Reading only the
     * detail record told all of them that no record was found while their
     * findings sat in the database.
     */
    public function test_wastewater_findings_kept_on_the_inspection_are_printed(): void
    {
        $inspector  = $this->inspector();
        $inspection = Inspection::create([
            'entity_id'                    => $this->entity()->id,
            'type_code'                    => 'waste_water',
            'inspection_date'              => '2026-09-21',
            'inspector_id'                 => $inspector->id,
            'inspector_name'               => $inspector->name,
            'status'                       => 'completed',
            'compliance'                   => 0,
            /* The other arrangement: same facts, different column names. */
            'wastewater_system_type'       => 'stp',
            'design_capacity_m3'           => 375,
            'population_served'            => 7000,
            'laboratory_name'              => 'University of Rwanda laboratory',
            'operational_status'           => 'partially_functional',
            'stp_general_condition'        => 'Aeration basin out of service since August.',
            'wastewater_compliance_status' => 'non_compliant',
        ]);

        $this->assertNull($inspection->wastewaterInspection,
            'This inspection deliberately has no detail record.');

        $html = $this->render($inspection->fresh());

        $this->assertStringContainsString('Wastewater management system', $html);
        $this->assertStringContainsString('375', $html);
        $this->assertStringContainsString('University of Rwanda laboratory', $html);
        $this->assertStringContainsString('Aeration basin out of service since August.', $html);
        $this->assertStringContainsString('Non-Compliant', $html);
        $this->assertStringNotContainsString('No wastewater detail record', $html);
    }

    /** Where the detail record is absent, the report says so rather than omitting the section. */
    public function test_a_wastewater_inspection_without_details_says_so(): void
    {
        $inspector  = $this->inspector();
        $inspection = Inspection::create([
            'entity_id'       => $this->entity()->id,
            'type_code'       => 'waste_water',
            'inspection_date' => '2026-09-21',
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'status'          => 'completed',
            'compliance'      => 0,
        ]);

        $html = $this->render($inspection);

        $this->assertStringContainsString('No wastewater detail record', $html);
    }
}
