<?php

namespace Tests\Feature;

use App\Models\ChecklistTemplate;
use App\Models\District;
use App\Models\Fault;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\FaultScheduleSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Recording a contravention, on any inspection that can find one.
 *
 * A fault is not a checklist item. The checklist asks whether a
 * requirement is met and scores the answer; a fault is a named
 * contravention with a sanction from the administrative schedule in the
 * Urban Planning Code. A premises can score well and carry one - good
 * safety practice, built without a permit.
 *
 * The schedule is the law for every kind of premises, but only a
 * construction inspection could record against it: the panel was shown
 * for construction alone, and saveFaults() returned early for everything
 * else. An officer finding occupation without a permit while inspecting an
 * occupied building had nowhere to put it.
 */
class FaultRecordingTest extends TestCase
{
    use RefreshDatabase;

    /** The categories that draw on the schedule. */
    private const RECORDING = ['construction', 'building', 'petrol'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FaultScheduleSeeder::class);
        Storage::fake('public');
    }

    private function officer(): User
    {
        $user = User::factory()->create([
            'name'        => 'UWIKUNDA Idesbald',
            'is_active'   => true,
            'position'    => 'Inspector',
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        /* The work is theirs: a field officer may only start the
           categories dispatched to them. See TestCase. */
        $this->dispatchEveryActivityTo($user);

        return $user->fresh();
    }

    private function checklist(string $typeCode, ?string $stage = null): void
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code'    => $typeCode,
            'stage'        => $stage,
            'name'         => 'Checklist',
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

        DB::table('checklist_items')->insert([
            'section_id'     => $sectionId,
            'item_code'      => '1.1',
            'label'          => 'Requirement one',
            'max_score'      => 10,
            'sort_order'     => 1,
            'allows_na'      => true,
            'is_prohibition' => false,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    /** Whatever checklists this category needs in order to open its form. */
    private function checklistsFor(string $code): void
    {
        match ($code) {
            'construction' => array_map(
                fn ($s) => $this->checklist($code, $s), ['substructure', 'superstructure']
            ),
            'desk_review' => array_map(
                fn ($k) => $this->checklist($code, $k),
                array_keys(config('construction.desk_review_kinds'))
            ),
            'waste_water' => array_map(
                fn ($s) => $this->checklist($code, $s), ['stp', 'septic_tank']
            ),
            default => $this->checklist($code),
        };
    }

    private function open(string $code): \Illuminate\Testing\TestResponse
    {
        $this->checklistsFor($code);

        return $this->actingAs($this->officer())->get(route('inspection.create', $code));
    }

    /* ==============================================================
       Where the panel appears
       ============================================================== */

    /** @dataProvider recordingCategories */
    public function test_a_fault_can_be_recorded_on(string $code): void
    {
        $body = $this->open($code)->assertOk()->getContent();

        $this->assertSame(22, preg_match_all('/class="fx-item/', $body),
            'the whole schedule is offered; the officer selects what applies');
    }

    public static function recordingCategories(): array
    {
        return array_combine(
            self::RECORDING,
            array_map(fn ($c) => [$c], self::RECORDING)
        );
    }

    /**
     * Wastewater records none.
     *
     * Not an oversight: the schedule is the Urban Planning Code's, and
     * whether it reaches a wastewater inspection is the Inspection Unit's
     * to say. A type absent from config('construction.fault_schedules')
     * shows no panel.
     */
    public function test_wastewater_records_no_faults(): void
    {
        $body = $this->open('waste_water')->assertOk()->getContent();

        $this->assertStringNotContainsString('class="fx-item', $body);
        $this->assertStringNotContainsString('fx-reveal', $body);
    }

    public function test_the_model_and_the_config_agree_on_who_records(): void
    {
        foreach (self::RECORDING as $code) {
            $this->assertTrue(Fault::recordableFor($code), $code . ' should record faults');
            $this->assertSame('construction', Fault::scheduleFor($code));
        }

        $this->assertFalse(Fault::recordableFor('waste_water'));
        $this->assertFalse(Fault::recordableFor(null));
        $this->assertNull(Fault::scheduleFor('road_register'));

        /* A desk review is absent too, and for its own reason: a fault
           carries a sanction, a sanction is served by letter, and a
           review is answered by its report. See
           Inspection::LETTERLESS_TYPES. */
        $this->assertFalse(Fault::recordableFor('desk_review'));
        $this->assertNull(Fault::scheduleFor('desk_review'));
    }

    /** An installation with no schedule seeded shows no panel at all. */
    public function test_an_empty_schedule_shows_no_panel(): void
    {
        DB::table('fault_sanctions')->delete();
        DB::table('faults')->delete();

        $body = $this->open('petrol')->assertOk()->getContent();

        $this->assertStringNotContainsString('fx-reveal', $body);
        $this->assertStringNotContainsString('Faults found', $body);
    }

    /* ==============================================================
       The list is closed until it is asked for
       ============================================================== */

    /** @dataProvider recordingCategories */
    public function test_the_list_starts_closed_on(string $code): void
    {
        $body = $this->open($code)->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('/<details class="fx-reveal"/', $body));
        $this->assertSame(0, preg_match_all('/<details class="fx-reveal"\s+open/', $body),
            'twenty-two contraventions should not be scrolled past on every visit');
    }

    /** The running total is in the summary, so it reads while closed. */
    public function test_the_summary_carries_the_total(): void
    {
        $body = $this->open('petrol')->assertOk()->getContent();

        $summary = substr($body, strpos($body, '<summary class="fx-summary"'), 500);

        $this->assertStringContainsString('id="fx-amount"', $summary);
        $this->assertStringContainsString('id="fx-count"', $summary);
        $this->assertStringContainsString('contraventions in the schedule', $summary);
    }

    /** And it opens where faults are already on the record. */
    public function test_the_list_opens_when_a_fault_is_already_recorded(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspectionWithFault($officer, 'petrol');

        $body = $this->actingAs($officer)
            ->get(route('inspection.edit', $inspection))
            ->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('/<details class="fx-reveal"\s+open/', $body),
            'an edit must not hide a fault that was selected');
    }

    /* ==============================================================
       Nothing is required
       ============================================================== */

    /** @dataProvider recordingCategories */
    public function test_no_fault_input_is_required_on(string $code): void
    {
        $body = $this->open($code)->assertOk()->getContent();

        $list = substr($body, strpos($body, '<div class="fx-list"'));
        $list = substr($list, 0, strpos($list, '</details>'));

        /* The attribute on a field, not the word: two faults in the schedule
           are named "...without required insurance". */
        $this->assertSame(
            0,
            preg_match_all('/<(?:input|select|textarea)[^>]*\srequired[\s>\/]/', $list),
            'a fault is something observed, not something owed to the form'
        );
    }

    public function test_an_inspection_completes_with_no_fault_selected(): void
    {
        $this->checklist('petrol');

        $officer = $this->officer();

        $item = DB::table('checklist_items')->value('id');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'), array_merge($this->payload($officer), [
                /* array_merge, not +: the union operator keeps the left
                   operand's value, so 'action' would stay 'draft'. */
                'action'  => 'complete',
                /* Completing an inspection states what the team decided:
                   nothing was found wanting here. */
                'decision' => [Inspection::DECISION_COMPLIANT],
                'answers' => [$item => ['status' => 'yes']],
            ]))
            ->assertSessionHasNoErrors();

        $inspection = Inspection::where('type_code', 'petrol')->firstOrFail();

        $this->assertCount(0, $inspection->faults);
        $this->assertSame('completed', $inspection->status);
    }

    /* ==============================================================
       What a recorded fault does
       ============================================================== */

    public function test_a_fault_recorded_on_a_petrol_station_is_saved(): void
    {
        $officer = $this->officer();
        $fault   = Fault::forType('construction')->with('sanctions')->first();

        $this->checklist('petrol');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'), $this->payload($officer) + [
                'building_category' => 'Category 3',
                'faults'            => [$fault->id => ['selected' => '1', 'note' => 'No permit on file']],
            ])
            ->assertSessionHasNoErrors();

        $recorded = Inspection::where('type_code', 'petrol')->firstOrFail()->faults;

        $this->assertCount(1, $recorded);
        $this->assertSame($fault->id, $recorded->first()->fault_id);
        $this->assertSame('No permit on file', $recorded->first()->note);
    }

    /**
     * The amount comes from the schedule, and the schedule needs the
     * building category.
     *
     * Thirty-nine of the fifty-two sanctions are set by it. An occupied
     * building and a petrol station have no category field of their own,
     * so the panel asks for one - without it the fault would be recorded
     * carrying no amount and nothing would say why.
     */
    public function test_the_category_resolves_the_amount(): void
    {
        $officer = $this->officer();

        $fault = Fault::with('sanctions')->get()
            ->first(fn ($f) => $f->sanctions->where('scope_kind', 'building_category')
                                            ->where('amount', '>', 0)->isNotEmpty());

        $this->assertNotNull($fault, 'the schedule should hold a category-scoped sanction');

        $sanction = $fault->sanctions->firstWhere('scope_kind', 'building_category');

        $this->checklist('building');

        /* array_merge, not +: the union operator keeps the left operand's
           value, so the category the payload already carries would stand
           and this would be priced against the wrong sanction. */
        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'), array_merge($this->payload($officer), [
                'building_category' => $sanction->scope,
                'faults'            => [$fault->id => ['selected' => '1']],
            ]))
            ->assertSessionHasNoErrors();

        $recorded = Inspection::where('type_code', 'building')->firstOrFail()->faults->first();

        $this->assertNotNull($recorded->amount, 'the sanction amount must be recorded');
        $this->assertSame($sanction->id, $recorded->fault_sanction_id);
    }

    /**
     * And the fault it carries is priced here, as it is on a construction
     * site.
     *
     * The sanction is what makes recording a fault worth anything: a fault
     * carries one, and asking the officer to record the fault and then
     * separately type the fine would be doing twice what the schedule
     * decided once.
     *
     * What becomes of that figure is not this file's subject. It is raised
     * as a proposal by the Director's signature on the report, which
     * ProposedFineTest covers end to end - a completed inspection is one
     * officer's account of what they saw, and nothing stands against a
     * premises until the City has said it.
     */
    public function test_a_priced_fault_is_priced_from_the_schedule(): void
    {
        $officer = $this->officer();

        $fault = Fault::with('sanctions')->get()
            ->first(fn ($f) => $f->sanctions->contains(
                fn ($s) => $s->scope_kind === 'all' && (float) $s->amount > 0
            ));

        $this->assertNotNull($fault, 'the schedule should hold an unscoped priced sanction');

        $this->checklist('petrol');
        $item = DB::table('checklist_items')->value('id');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'), array_merge($this->payload($officer), [
                'action'  => 'complete',
                'decision' => [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_FINE],
                'answers' => [$item => ['status' => 'yes']],
                'faults'  => [$fault->id => ['selected' => '1']],
            ]))
            ->assertSessionHasNoErrors();

        $inspection = Inspection::where('type_code', 'petrol')->firstOrFail();

        $recorded = $inspection->faults->sole();

        $sanction = $fault->sanctions->firstWhere('scope_kind', 'all');

        $this->assertSame($sanction->id, $recorded->fault_sanction_id);
        $this->assertSame((float) $sanction->amount, (float) $recorded->amount,
            'the amount comes from the schedule, not from the officer');

        $this->assertCount(0, $inspection->fines,
            'and nothing is proposed yet: the Director has not signed the report');
    }

    /**
     * And it reaches the report.
     *
     * The three places a fault is displayed - the inspection page, the
     * sealed PDF and the Word export - all ask whether any fault was
     * recorded rather than what kind of inspection it was, so widening who
     * may record one was enough. Asserted rather than assumed: a fault
     * recorded and then absent from the document would be worse than a
     * fault that could not be recorded at all.
     */
    public function test_a_fault_recorded_on_a_petrol_station_reaches_the_report(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspectionWithFault($officer, 'petrol');

        $fault = Fault::find($inspection->faults->first()->fault_id);

        $html = app(\App\Services\ReportRenderer::class)->pdfHtml($inspection->fresh());

        $this->assertStringContainsString('Faults observed', $html);
        $this->assertStringContainsString(rtrim($fault->title, '. '), $html);
        $this->assertStringContainsString('Amount (RWF)', $html,
            'a site inspection states what the schedule sets');
    }

    /* ==============================================================
       The review's report is headed as a review
       ============================================================== */

    /**
     * Named by the config that declares the categories.
     *
     * Three places named them by hand and defaulted anything they had
     * not been told about to a building, so a desk review's report was
     * headed "Inspection Unit - Building Inspection" and the inspection
     * page called it an Occupied Building. See Inspection::typeName().
     */
    public function test_the_review_report_is_headed_as_a_desk_review(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspectionWithFault($officer, 'desk_review', 'ncp');

        $html = app(\App\Services\ReportRenderer::class)->pdfHtml($inspection->fresh());

        $this->assertStringContainsString('Desk Review Inspection', $html);
        $this->assertStringNotContainsString('Building Inspection', $html);
    }

    public function test_a_site_inspection_report_keeps_its_own_heading(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspectionWithFault($officer, 'petrol');

        $html = app(\App\Services\ReportRenderer::class)->pdfHtml($inspection->fresh());

        $this->assertStringContainsString('Petrol Station Inspection', $html);
    }

    /**
     * And it carries no reference line.
     *
     * A case reference is stamped when the Secretary registers the
     * letter; a review has no letter, so the line could only promise one
     * that will not come. What it also carried - the kind of application
     * - is stated in the particulars instead, under the name the unit
     * uses rather than the code in the stage column.
     */
    public function test_the_review_report_states_the_application_not_a_reference(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspectionWithFault($officer, 'desk_review', 'ncp');

        $inspection->forceFill(['application_number' => 'APP/2026/0114'])->save();

        $html = app(\App\Services\ReportRenderer::class)->pdfHtml($inspection->fresh());

        $this->assertStringNotContainsString('Reference to be assigned', $html);
        $this->assertStringContainsString('Kind of application', $html);
        $this->assertStringContainsString('New Construction Permit', $html);
        $this->assertStringContainsString('APP/2026/0114', $html);
    }

    /** A site inspection still carries one: its letter will bring it. */
    public function test_a_site_inspection_report_still_awaits_its_reference(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspectionWithFault($officer, 'petrol');

        $html = app(\App\Services\ReportRenderer::class)->pdfHtml($inspection->fresh());

        $this->assertStringContainsString('Reference to be assigned upon issue of the letter', $html);
    }

    /* ==============================================================
       One category field, not two
       ============================================================== */

    /**
     * Two fields with the same id would be worse than none: the panel's
     * script reads the first it finds, and the officer would be filling in
     * the other.
     *
     * @dataProvider recordingCategories
     */
    public function test_there_is_exactly_one_building_category_field_on(string $code): void
    {
        $body = $this->open($code)->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('/id="building_category"/', $body));
    }

    /**
     * The form asks for the category, and the panel never does.
     *
     * The panel used to ask on behalf of types whose own section did
     * not - but only where a fault schedule had been seeded, so every
     * type without one offered no way to give the category at all. The
     * form asks every type now, either in the type's own fields section
     * or in the shared one, so the panel asks for nothing. A second
     * select carrying this id would be read by the panel's script
     * instead of the real one.
     */
    public function test_the_panel_never_asks_for_the_category_now_the_form_always_does(): void
    {
        /* The element, not the word: the class name is in the stylesheet
           the panel pushes, which every page carrying the panel has. */
        $element = '/<div class="fx-category"/';

        foreach (['construction', 'petrol'] as $code) {
            $body = $this->open($code)->assertOk()->getContent();

            $this->assertSame(0, preg_match_all($element, $body),
                $code . ': the panel must not ask for the category.');

            $this->assertSame(1, preg_match_all('/id="building_category"/', $body),
                $code . ': the form asks for it exactly once.');
        }
    }

    /* A hygiene chapter is not held to a category, and is still offered
       one. Covered in BuildingCategoryRequiredTest, which seeds a
       chapter's kind-keyed checklist - checklistsFor() here publishes
       against a null stage, which a chapter with kinds has none of. */

    /* ==============================================================
       A desk review records no fault
       ============================================================== */

    /**
     * It reads a file, and a file is not a premises.
     *
     * A fault is a contravention and it carries a sanction, which is
     * served by letter and - where the sanction is a payment - confirmed
     * and collected on that letter's reference. A desk review is answered
     * by its report and by nothing else, so there is no instrument to
     * carry a contravention found in an application. What the review has
     * to say about it belongs in its findings and its recommendations,
     * which it cannot be completed without.
     */
    public function test_a_desk_review_records_no_faults(): void
    {
        $body = $this->open('desk_review')->assertOk()->getContent();

        $this->assertStringNotContainsString('class="fx-item', $body);
        $this->assertStringNotContainsString('fx-reveal', $body);
        $this->assertStringNotContainsString('Faults found', $body);
    }

    public function test_a_site_inspection_still_records_them(): void
    {
        $this->open('petrol')->assertOk()
            ->assertSee('Faults found')
            ->assertSee('Select only what was actually observed.');
    }

    /** A fault posted against one is dropped, not stored. */
    public function test_a_fault_posted_against_a_desk_review_is_not_stored(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspectionWithFault($officer, 'desk_review', 'ncp');

        $this->assertSame(0, $inspection->faults()->count(),
            'the panel does not offer them and the save does not keep them');
    }

    /**
     * A review recorded before this rule keeps its faults, without money.
     *
     * The rows are not deleted - a record is a record - but no amount is
     * shown against them anywhere, because no fine could ever follow one.
     * See Inspection::mayBeFined().
     */
    public function test_a_fault_already_on_a_desk_review_shows_with_no_amount(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspectionWithFault($officer, 'desk_review', 'ncp');

        $fault = Fault::forType('construction')->first();

        /* As a record made before the schedule stopped reaching a desk
           review would hold it: the fault, and a figure against it. */
        $inspection->faults()->create([
            'fault_id'    => $fault->id,
            'scope'       => 'Category 3',
            'amount'      => 1000000,
            'action'      => 'Works halted',
            'recorded_by' => $officer->id,
        ]);

        $html = app(\App\Services\ReportRenderer::class)->pdfHtml($inspection->fresh());

        $this->assertStringContainsString('Faults observed', $html);
        $this->assertStringContainsString(rtrim($fault->title, '. '), $html);
        $this->assertStringNotContainsString('Amount (RWF)', $html);
        $this->assertStringNotContainsString('1,000,000', $html);
        $this->assertStringContainsString('No fine arises from a review', $html);
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function payload(User $officer): array
    {
        return [
            'action'          => 'draft',
            'visit_type'      => 'routine',
            'name'            => 'ENGEN GAHANGA',
            'inspection_date' => '2026-09-20',
            'owner'           => 'MURERWA ANNET',
            'telephone'       => '0788123456',
            'zonings'          => ['R1'],
            'use_type'        => 'Commercial',
            'district'        => 'Gasabo',
            'sector'          => 'Remera',
            'cell'            => 'Rukiri I',
            'upis'            => ['1/02/13/02/762'],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'            => [['user_id' => $officer->id]],

            /* Required to complete every inspection but a hygiene one,
               and a petrol station is not one. Thirty-nine of the
               fifty-two sanctions are priced by category, so an
               inspection completed without it can carry a fault with no
               amount on it. See App\Support\BuildingCategory. */
            'building_category' => 'Category 3',
        ];
    }

    private function inspectionWithFault(
        User $officer, string $code, ?string $stage = null
    ): Inspection {
        $this->checklist($code, $stage);

        $fault = Fault::forType('construction')->first();

        $this->actingAs($officer)->post(route('inspection.store', $code),
            $this->payload($officer) + array_filter([
                'building_category' => 'Category 3',
                'stage'             => $stage,
                'faults'            => [$fault->id => ['selected' => '1']],
            ]));

        return Inspection::where('type_code', $code)->firstOrFail();
    }
}
