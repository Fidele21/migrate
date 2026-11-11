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
       The whole team reaches the report
       ============================================================== */

    /**
     * An officer chosen from the account list is kept.
     *
     * The form hides the name field and disables position and institution
     * once a colleague is picked from the list, and a disabled field is not
     * submitted at all - so the row arrives carrying only a user_id. Skipping
     * on an empty name dropped every such colleague and kept only people
     * typed in by hand, which is why reports came out naming one officer
     * where a team had attended.
     */
    public function test_a_team_member_chosen_from_the_account_list_is_saved(): void
    {
        $lead   = $this->inspector();
        $second = User::factory()->create([
            'name' => 'NDAYISENGA Jean Bosco', 'is_active' => true,
            'position' => 'Electrical and Mechanical Inspector',
        ]);
        $second->assignRole('Inspector');

        $inspection = $this->inspectionWithChecklist($lead);

        $controller = app(\App\Http\Controllers\InspectionController::class);
        $save = new \ReflectionMethod($controller, 'saveTeam');
        $save->setAccessible(true);

        $save->invoke($controller, $inspection, [
            /* As the form posts them now: an account, nothing typed. The
               officer filling the form in is among them, because choosing
               yourself is how you state you were on the visit - nobody is
               added by the act of recording. */
            ['user_id' => $lead->id],
            ['user_id' => $second->id],
            /* A name with no account behind it is not a team member: the
               platform cannot ask a signature of somebody it cannot
               identify, and a team member is somebody who signs. */
            ['user_id' => null, 'name' => 'MUKAMANA Claire'],
        ]);

        $team = DB::table('inspection_team')->where('inspection_id', $inspection->id)->get();

        /* The two officers chosen - not the typed name. */
        $this->assertCount(2, $team);

        $this->assertSame(
            ['NDAYISENGA Jean Bosco'],
            $team->pluck('name')->reject(fn ($n) => $n === $lead->name)->values()->all()
        );

        /* Every member carries an account, so every member can be asked to sign. */
        $this->assertCount(0, $team->whereNull('user_id'));

        /* The account supplies the name and position of record. */
        $linked = $team->firstWhere('user_id', $second->id);
        $this->assertSame('NDAYISENGA Jean Bosco', $linked->name);
        $this->assertSame('Electrical and Mechanical Inspector', $linked->position);
        $this->assertSame('City of Kigali', $linked->institution);
    }

    /** Every officer on the team appears in the report, not only the lead. */
    public function test_every_team_member_is_listed_in_both_documents(): void
    {
        $lead = $this->inspector();
        $inspection = $this->inspectionWithChecklist($lead);

        foreach ([['NDAYISENGA Jean Bosco', 'Senior Inspector'],
                  ['MUKAMANA Claire', 'Environmental Officer']] as [$name, $position]) {
            DB::table('inspection_team')->insert([
                'inspection_id' => $inspection->id,
                'name'          => $name,
                'position'      => $position,
                'institution'   => 'City of Kigali',
                'is_lead'       => false,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        DB::table('inspection_team')->insert([
            'inspection_id' => $inspection->id,
            'user_id'       => $lead->id,
            'name'          => $lead->name,
            'position'      => 'Inspector',
            'institution'   => 'City of Kigali',
            'is_lead'       => true,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $inspection = $inspection->fresh();

        $pdf  = app(ReportRenderer::class)->pdfHtml($inspection);
        $word = app(ReportRenderer::class)->html($inspection);

        foreach ([$lead->name, 'NDAYISENGA Jean Bosco', 'MUKAMANA Claire'] as $name) {
            $this->assertStringContainsString($name, $pdf, "The PDF omits {$name}.");
            $this->assertStringContainsString($name, $word, "The Word report omits {$name}.");
        }
    }

    /** Both documents use the same signature layout, so they read as one report. */
    public function test_both_documents_use_the_same_signature_headings(): void
    {
        $inspection = $this->inspectionWithChecklist($this->inspector());

        $pdf  = app(ReportRenderer::class)->pdfHtml($inspection);
        $word = app(ReportRenderer::class)->html($inspection);

        foreach (['Prepared by', 'Verified and approved by', 'Job position'] as $heading) {
            $this->assertStringContainsString($heading, $pdf);
            $this->assertStringContainsString($heading, $word);
        }
    }

    /* ==============================================================
       And it survives the bottom of a page
       ============================================================== */

    /**
     * The signature section is one block, and is written as one.
     *
     * A signature row carries an ink image and is the tallest thing in
     * the document, so it is the likeliest of all to meet the bottom of
     * a page - and it was cut there: the name and the job position on
     * one page, the signature box on the next, borders drawn around both
     * halves. The section now says it travels whole, and TCPDF moves all
     * of it rather than splitting it. See PdfHtml.
     */
    public function test_the_signature_section_travels_as_one_block(): void
    {
        $html = $this->render($this->inspectionWithChecklist($this->inspector()));

        $this->assertSame(2, preg_match_all('/<div nobr="true">/', $html),
            'one block for the team, one for the approval');
    }

    /**
     * And nothing inside those blocks marks itself as well.
     *
     * TCPDF holds a single rollback point: starting a transaction
     * commits whatever transaction is already open. A row that marks
     * itself inside a block that is already marked therefore commits the
     * block's own - the heading is stranded at the foot of the page and
     * only the table moves over, which is how this was found.
     */
    public function test_no_row_inside_a_block_marks_itself(): void
    {
        $html  = $this->render($this->inspectionWithChecklist($this->inspector()));
        $ready = \App\Services\PdfHtml::rowsStayWhole($html);

        $this->assertStringContainsString('<tr nobr="true"', $ready,
            'rows outside the blocks are still marked');

        foreach ($this->blocks($ready) as $block) {
            $this->assertStringNotContainsString('nobr', $block,
                'a row inside a whole block would commit that block away');
        }
    }

    /**
     * The checklist repeats its headers instead.
     *
     * It is far too long to travel as one block, so it breaks between
     * rows - and a page of answers with nothing saying what is being
     * answered is not a report. TCPDF repeats a <thead> at the top of
     * each page a table continues onto.
     */
    public function test_a_table_that_must_break_repeats_its_header(): void
    {
        $html = $this->render($this->inspectionWithChecklist($this->inspector()));

        $this->assertStringContainsString('<thead>', $html);
        $this->assertStringContainsString('Item inspected', $html);
    }

    /**
     * The content between <div nobr="true"> and its own closing tag.
     *
     * @return array<int, string>
     */
    private function blocks(string $html): array
    {
        $blocks = [];

        foreach (explode('<div nobr="true">', $html) as $i => $after) {
            if ($i === 0) {
                continue;
            }

            /* Cells hold divs of their own, so the block ends at the
               close that balances its own opening, not the first one. */
            $depth = 1;
            $at    = 0;

            while ($depth > 0 && preg_match('/<div\b[^>]*>|<\/div\s*>/i', $after, $m, PREG_OFFSET_CAPTURE, $at)) {
                $depth += str_starts_with(strtolower($m[0][0]), '</div') ? -1 : 1;
                $at     = $m[0][1] + strlen($m[0][0]);
            }

            $blocks[] = substr($after, 0, $at);
        }

        return $blocks;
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
