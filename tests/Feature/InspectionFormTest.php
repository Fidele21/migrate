<?php

namespace Tests\Feature;

use App\Models\ChecklistTemplate;
use App\Models\District;
use App\Models\Entity;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The form an officer actually fills in.
 *
 * Two failures this covers.
 *
 * Choosing the kind of application on a desk review reloaded the page to
 * fetch its checklist - a plain GET, so the browser discarded everything
 * already typed: the project, the dates, the parcels, the team, the
 * findings, and any photographs chosen. The reason recorded for it was
 * that seven checklists was too many to hold on one page; it is 122 items
 * against the 70 that construction already carries and toggles in place.
 *
 * And an email address was required of every premises. Nothing is ever
 * sent to it - the column is displayed and no more - so the requirement
 * only taught officers to invent one, which is worse than a blank.
 */
class InspectionFormTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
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

    /** A published checklist with one section and the given items. */
    private function checklist(string $typeCode, ?string $stage, int $items = 2): ChecklistTemplate
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code'    => $typeCode,
            'stage'        => $stage,
            'name'         => trim(ucfirst($typeCode) . ' ' . $stage) . ' checklist',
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

        for ($i = 1; $i <= $items; $i++) {
            DB::table('checklist_items')->insert([
                'section_id'     => $sectionId,
                'item_code'      => '1.' . $i,
                'label'          => 'Requirement ' . $i,
                'max_score'      => 10,
                'sort_order'     => $i,
                'allows_na'      => true,
                'is_prohibition' => false,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }

        return ChecklistTemplate::find($templateId);
    }

    private function allDeskReviewChecklists(): void
    {
        foreach (array_keys(config('construction.desk_review_kinds')) as $kind) {
            $this->checklist('desk_review', $kind);
        }
    }

    private function open(string $code): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->officer())->get(route('inspection.create', $code));
    }

    /* ==============================================================
       The kind of application is asked first, and asked once
       ============================================================== */

    /**
     * Every checklist is on the page, so choosing one shows it rather than
     * fetching it.
     */
    public function test_a_desk_review_carries_every_checklist(): void
    {
        $this->allDeskReviewChecklists();

        $response = $this->open('desk_review')->assertOk();

        foreach (array_keys(config('construction.desk_review_kinds')) as $kind) {
            $response->assertSee('data-stage="' . $kind . '"', false);
        }
    }

    /** And nothing reloads to fetch one. */
    public function test_choosing_the_kind_does_not_reload_the_page(): void
    {
        $this->allDeskReviewChecklists();

        $body = $this->open('desk_review')->assertOk()->getContent();

        $this->assertStringNotContainsString('window.location =', $body,
            'reloading discards everything the officer has typed');
        $this->assertStringNotContainsString("searchParams.set('stage'", $body);
    }

    /**
     * The select carries the stage itself.
     *
     * A hidden field used to carry it, written from the query string on the
     * last reload. With the reload gone it would have posted whatever the
     * page opened with - empty, on a new review - while the officer had
     * chosen something else. Two fields of the same name is how that went
     * unnoticed: PHP keeps the last one.
     */
    public function test_the_form_has_exactly_one_stage_field(): void
    {
        $this->allDeskReviewChecklists();

        $body = $this->open('desk_review')->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('/name="stage"/', $body),
            'two fields named stage means the posted value depends on their order');
    }

    public function test_the_kind_of_application_drives_the_checklist(): void
    {
        $this->allDeskReviewChecklists();

        $this->open('desk_review')->assertOk()
            ->assertSee('name="stage" id="desk_type" data-stage-select', false);
    }

    /** It is the first thing on the form, before the project details. */
    public function test_the_kind_is_asked_before_anything_else(): void
    {
        $this->allDeskReviewChecklists();

        $body = $this->open('desk_review')->assertOk()->getContent();

        $this->assertLessThan(
            strpos($body, 'Project Information'),
            strpos($body, 'Kind of application'),
            'the kind decides which checklist applies, so it comes first'
        );
    }

    /* ==============================================================
       A kind with no published checklist is not offered
       ============================================================== */

    /**
     * array_filter() drops a kind whose checklist was never published, so
     * offering it anyway would let an officer choose it, see nothing, fill
     * the review in and be refused at the save.
     */
    public function test_a_kind_with_no_checklist_is_not_offered(): void
    {
        /* Only two of the seven published. */
        $this->checklist('desk_review', 'ncp');
        $this->checklist('desk_review', 'fence');

        $response = $this->open('desk_review')->assertOk();

        $response->assertSee('data-stage="ncp"', false);
        $response->assertSee('data-stage="fence"', false);
        $response->assertDontSee('data-stage="op"', false);

        $response->assertSee('Not available');
        $response->assertSee('Occupation Permit');
    }

    public function test_nothing_is_called_unavailable_when_all_are_published(): void
    {
        $this->allDeskReviewChecklists();

        $this->open('desk_review')->assertOk()->assertDontSee('Not available');
    }

    /* ==============================================================
       The other categories are untouched
       ============================================================== */

    public function test_construction_still_carries_both_stages(): void
    {
        $this->checklist('construction', 'substructure');
        $this->checklist('construction', 'superstructure');

        $this->open('construction')->assertOk()
            ->assertSee('data-stage="Substructure"', false)
            ->assertSee('data-stage="Superstructure"', false)
            ->assertSee('id="building_status" data-stage-select', false);
    }

    public function test_wastewater_still_carries_both_systems(): void
    {
        $this->checklist('waste_water', 'stp');
        $this->checklist('waste_water', 'septic_tank');

        $this->open('waste_water')->assertOk()
            ->assertSee('data-stage="stp"', false)
            ->assertSee('data-stage="septic_tank"', false)
            ->assertSee('id="wastewater_system_type" data-stage-select', false);
    }

    /** A category with one checklist has no stage to choose. */
    public function test_a_single_checklist_category_has_no_stage_select(): void
    {
        $this->checklist('building', null);

        $body = $this->open('building')->assertOk()->getContent();

        $this->assertStringContainsString('data-stage=""', $body);

        /* An element carrying the attribute, not the word: the shared
           toggle's own comment and selector mention it on every page. */
        $this->assertSame(0, preg_match_all('/<select[^>]*data-stage-select/', $body),
            'with one checklist there is nothing to choose between');
    }

    /** One toggle, not three. */
    public function test_the_stage_toggle_is_declared_once(): void
    {
        $this->checklist('construction', 'substructure');
        $this->checklist('construction', 'superstructure');

        $body = $this->open('construction')->assertOk()->getContent();

        $this->assertSame(
            1,
            preg_match_all("/document\.querySelector\('\[data-stage-select\]'\)/", $body),
            'three copies of this logic drifted apart; there should be one'
        );
    }

    /* ==============================================================
       A project is not a premises
       ============================================================== */

    /** @dataProvider projectCategories */
    public function test_a_project_is_asked_for_a_project_name(string $code, ?string $stage): void
    {
        $this->checklist($code, $stage);

        if ($code === 'construction') {
            $this->checklist($code, 'superstructure');
        }

        $this->open($code)->assertOk()
            ->assertSee('Project Name')
            ->assertSee('Project Information')
            ->assertDontSee('Premises name')
            ->assertDontSee('Premises Information');
    }

    public static function projectCategories(): array
    {
        return [
            'desk review'  => ['desk_review', 'ncp'],
            'construction' => ['construction', 'substructure'],
        ];
    }

    /** @dataProvider premisesCategories */
    public function test_a_premises_is_still_asked_for_a_premises_name(string $code): void
    {
        $this->checklist($code, null);

        $this->open($code)->assertOk()
            ->assertSee('Premises name')
            ->assertSee('Premises Information')
            ->assertDontSee('Project Name');
    }

    public static function premisesCategories(): array
    {
        return [
            'occupied building' => ['building'],
            'petrol station'    => ['petrol'],
        ];
    }

    /* ==============================================================
       Email is no longer demanded
       ============================================================== */

    public function test_the_email_field_is_not_required(): void
    {
        $this->checklist('building', null);

        $body = $this->open('building')->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/type="email" name="email"\s*\n?\s*value=/',
            $body,
            'the email input must not carry required'
        );
    }

    public function test_the_hint_no_longer_claims_letters_are_sent_to_it(): void
    {
        $this->checklist('building', null);

        $this->open('building')->assertOk()
            ->assertDontSee('Enforcement letters are dispatched to this address');
    }

    public function test_an_inspection_saves_with_no_email(): void
    {
        $this->checklist('building', null);

        $officer = $this->officer();

        $response = $this->actingAs($officer)->post(route('inspection.store', 'building'), [
            'action'          => 'draft',
            'visit_type'      => 'routine',
            'name'            => 'HARRINGTON GOLF RESIDENCES',
            'inspection_date' => '2026-09-20',
            'owner'           => 'MURERWA ANNET',
            'telephone'       => '0788123456',
            'email'           => '',
            'zonings'          => ['R1'],
            'use_type'        => 'Residential',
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
        ]);

        $response->assertSessionHasNoErrors();

        $this->assertDatabaseHas('entities', [
            'name'  => 'HARRINGTON GOLF RESIDENCES',
            'email' => null,
        ]);
    }

    public function test_a_malformed_email_is_still_refused(): void
    {
        $this->checklist('building', null);

        $officer = $this->officer();

        $this->actingAs($officer)->post(route('inspection.store', 'building'), [
            'action'          => 'draft',
            'visit_type'      => 'routine',
            'name'            => 'HARRINGTON GOLF RESIDENCES',
            'inspection_date' => '2026-09-20',
            'owner'           => 'MURERWA ANNET',
            'telephone'       => '0788123456',
            'email'           => 'not-an-address',
            'zonings'          => ['R1'],
            'use_type'        => 'Residential',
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
        ])->assertSessionHasErrors('email');
    }

    /* ==============================================================
       Saving a desk review
       ============================================================== */

    private function deskReviewPayload(User $officer, ?string $stage): array
    {
        return array_filter([
            'action'             => 'draft',
            'visit_type'         => 'routine',
            'name'               => 'KIGALI HEIGHTS PHASE II',
            'inspection_date'    => '2026-09-20',
            'owner'              => 'MURERWA ANNET',
            'telephone'          => '0788123456',
            'zonings'             => ['R1'],
            'use_type'           => 'Commercial',
            'district'           => 'Gasabo',
            'sector'             => 'Remera',
            'cell'               => 'Rukiri I',
            'upis'               => ['1/02/13/02/762'],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'               => [['user_id' => $officer->id]],
            'stage'              => $stage,
            'application_number' => 'APP/2026/0114',
        ], fn ($v) => $v !== null);
    }

    public function test_a_desk_review_saves_with_the_kind_chosen(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'),
                   $this->deskReviewPayload($officer, 'fence'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('inspections', [
            'type_code' => 'desk_review',
            'stage'     => 'fence',
        ]);
    }

    public function test_a_desk_review_is_refused_with_no_kind_chosen(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'),
                   $this->deskReviewPayload($officer, null))
            ->assertStatus(422);
    }

    /* ==============================================================
       The kinds are declared once
       ============================================================== */

    /**
     * The seven kinds were written out in the drafting form, in store() and
     * in the validation rules. Three chances to drift, on a value that
     * decides which questions a review is scored against.
     */
    public function test_the_validation_rule_follows_the_configured_kinds(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();

        foreach (array_keys(config('construction.desk_review_kinds')) as $kind) {
            $this->actingAs($officer)
                ->post(route('inspection.store', 'desk_review'),
                       $this->deskReviewPayload($officer, $kind))
                ->assertSessionHasNoErrors();
        }
    }

    public function test_a_kind_that_is_not_configured_is_refused(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'),
                   $this->deskReviewPayload($officer, 'invented'))
            ->assertSessionHasErrors('stage');
    }

    /* ==============================================================
       Permit dates are recorded as found, not demanded
       ============================================================== */

    /**
     * Ongoing Construction: the permit may not have been issued yet,
     * or an officer on site may simply not have it to hand. Neither
     * date is ever required to save the visit.
     */
    public function test_an_ongoing_construction_inspection_saves_with_no_permit_dates(): void
    {
        $this->checklist('construction', 'substructure');

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'construction'), [
                'action'           => 'draft',
                'visit_type'       => 'routine',
                'name'             => 'KIGALI HEIGHTS PHASE II',
                'inspection_date'  => '2026-09-20',
                'owner'            => 'MURERWA ANNET',
                'telephone'        => '0788123456',
                'zonings'           => ['R1'],
                'use_type'         => 'Commercial',
                'district'         => 'Gasabo',
                'sector'           => 'Remera',
                'cell'             => 'Rukiri I',
                'upis'             => ['1/02/13/02/762'],
                /* Where the premises stands. Required to complete an
                   inspection: on a parcel carrying several buildings it
                   is the one fact that says which building was seen. A
                   draft still saves without it. */
                'latitude'        => '-1.9441',
                'longitude'       => '30.0619',
                'team'             => [['user_id' => $officer->id]],
                'building_status'  => 'Substructure',
                /* permit_issued_on and permit_expiry deliberately absent */
            ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('inspections', [
            'type_code'         => 'construction',
            'permit_issued_on'  => null,
            'permit_expiry'     => null,
        ]);
    }

    /** A desk review examines an application that may have no permit yet either. */
    public function test_a_desk_review_saves_with_no_permit_issued_date(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'),
                   $this->deskReviewPayload($officer, 'ncp'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('inspections', [
            'type_code'        => 'desk_review',
            'permit_issued_on' => null,
        ]);
    }

    /* ==============================================================
       A desk review complies, or it does not
       ============================================================== */

    /**
     * The sanctions are not offered on a desk review's form.
     *
     * Nothing has been built or opened: there is no premises to fine,
     * close or clear, so a decision naming one of those could not be
     * carried out. The reviewer chooses between the two answers the
     * review actually has.
     */
    public function test_the_desk_review_form_offers_only_the_two_outcomes(): void
    {
        $this->allDeskReviewChecklists();

        $body = $this->open('desk_review')->assertOk()->getContent();

        $this->assertSame(2, preg_match_all('/name="decision\[\]"/', $body));
        $this->assertStringContainsString('value="compliant"', $body);
        $this->assertStringContainsString('value="incompliant"', $body);

        foreach (['fine', 'removal', 'temporary_closure', 'permanent_closure', 'improvement'] as $code) {
            $this->assertStringNotContainsString('value="' . $code . '"', $body,
                'a desk review cannot order ' . $code);
        }
    }

    /** Construction, which stands on a site, keeps the whole ladder. */
    public function test_a_site_inspection_keeps_every_decision(): void
    {
        $this->checklist('construction', 'substructure');

        $body = $this->open('construction')->assertOk()->getContent();

        $this->assertSame(
            count(\App\Models\Inspection::DECISIONS),
            preg_match_all('/name="decision\[\]"/', $body),
        );
    }

    /** And a sanction posted against a desk review is refused, not stored. */
    public function test_a_desk_review_cannot_record_a_fine(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'),
                   $this->deskReviewPayload($officer, 'ncp') + [
                       'decision' => [\App\Models\Inspection::DECISION_FINE],
                   ])
            ->assertSessionHasErrors('decision.0');
    }

    /**
     * A substructure visit has nothing standing for a fine to act on
     * either - see Inspection::SUBSTRUCTURE_DECISIONS - so one posted
     * against it is refused the same way.
     */
    public function test_a_substructure_visit_cannot_record_a_fine(): void
    {
        $template = $this->checklist('construction', 'substructure');

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'construction'), [
                'action'            => 'complete',
                'visit_type'        => 'routine',
                'name'              => 'KIGALI HEIGHTS PHASE III',
                'inspection_date'   => '2026-09-20',
                'owner'             => 'MURERWA ANNET',
                'telephone'         => '0788123456',
                'zonings'           => ['R1'],
                'use_type'          => 'Commercial',
                'district'          => 'Gasabo',
                'sector'            => 'Remera',
                'cell'              => 'Rukiri I',
                'upis'              => ['1/02/13/02/762'],
                'latitude'          => '-1.9441',
                'longitude'         => '30.0619',
                'team'              => [['user_id' => $officer->id]],
                'stage'             => 'substructure',
                'building_status'   => 'Substructure',
                'decision'          => [\App\Models\Inspection::DECISION_FINE],
                'answers'           => $this->everyItemAnswered($template->id),
                'building_category' => 'Category 3',
            ])
            ->assertSessionHasErrors('decision.0');
    }

    /**
     * One building category field, on the form's own partial.
     *
     * FaultRecordingTest asserts this for the categories that record
     * faults, where the panel asks for it if the form does not. A desk
     * review records none, so its own field is the only one there is -
     * and config('construction.category_asked_by') has to keep saying so,
     * or the panel would ask a second time if it ever drew for a review
     * again. Two fields of one id is worse than none: the panel's script
     * reads the first it finds.
     */
    public function test_the_desk_review_asks_for_the_building_category_once(): void
    {
        $this->allDeskReviewChecklists();

        $body = $this->open('desk_review')->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('/id="building_category"/', $body));
    }

    /* ==============================================================
       And it says what the applicant must do
       ============================================================== */

    /**
     * Recommendations are required to complete a review.
     *
     * No letter follows a desk review - it is answered by its report, see
     * Inspection::LETTERLESS_TYPES - so what the applicant has to do is
     * written in the report or it is written nowhere. A draft is still a
     * draft: an officer part-way through the form has not decided yet.
     */
    public function test_a_desk_review_is_not_completed_without_recommendations(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();
        $payload = $this->completeDeskReviewPayload($officer, 'ncp');

        unset($payload['recommendations']);

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'), $payload)
            ->assertSessionHasErrors('recommendations');
    }

    public function test_a_desk_review_completes_with_recommendations(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'),
                   $this->completeDeskReviewPayload($officer, 'ncp'))
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('inspections', [
            'type_code'       => 'desk_review',
            'status'          => 'completed',
            'recommendations' => 'Submit the structural drawings stamped by the engineer.',
        ]);
    }

    /** A draft is saved without them, the same as every other category. */
    public function test_a_desk_review_draft_needs_no_recommendations(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'),
                   $this->deskReviewPayload($officer, 'ncp'))
            ->assertSessionHasNoErrors();
    }

    /** And a site inspection still completes without them. */
    public function test_a_site_inspection_completes_without_recommendations(): void
    {
        $template = $this->checklist('construction', 'substructure');

        $officer = $this->officer();

        $payload = [
            'action'           => 'complete',
            'visit_type'       => 'routine',
            'name'             => 'KIGALI HEIGHTS PHASE II',
            'inspection_date'  => '2026-09-20',
            'owner'            => 'MURERWA ANNET',
            'telephone'        => '0788123456',
            'zonings'           => ['R1'],
            'use_type'         => 'Commercial',
            'district'         => 'Gasabo',
            'sector'           => 'Remera',
            'cell'             => 'Rukiri I',
            'upis'             => ['1/02/13/02/762'],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'             => [['user_id' => $officer->id]],
            'stage'            => 'substructure',
            'building_status'  => 'Substructure',
            'decision'         => [\App\Models\Inspection::DECISION_COMPLIANT],
            'answers'          => $this->everyItemAnswered($template->id),

            /* Required to complete every inspection but a hygiene one.
               See App\Support\BuildingCategory. */
            'building_category' => 'Category 3',
        ];

        $this->actingAs($officer)
            ->post(route('inspection.store', 'construction'), $payload)
            ->assertSessionHasNoErrors();
    }

    /**
     * A desk review ready to complete: every item answered, an outcome,
     * and the recommendations the report has to carry.
     *
     * @return array<string, mixed>
     */
    private function completeDeskReviewPayload(User $officer, string $stage): array
    {
        $template = ChecklistTemplate::where('type_code', 'desk_review')
            ->where('stage', $stage)
            ->sole();

        return array_merge($this->deskReviewPayload($officer, $stage), [
            'action'          => 'complete',
            'decision'        => [\App\Models\Inspection::DECISION_INCOMPLIANT],
            'recommendations' => 'Submit the structural drawings stamped by the engineer.',
            'answers'         => $this->everyItemAnswered($template->id),

            /* Required to complete every inspection but a hygiene one.
               See App\Support\BuildingCategory. */
            'building_category' => 'Category 3',
        ]);
    }

    /** @return array<int, array<string, string>> */
    private function everyItemAnswered(int $templateId): array
    {
        return DB::table('checklist_items')
            ->join('checklist_sections', 'checklist_sections.id', '=', 'checklist_items.section_id')
            ->where('checklist_sections.template_id', $templateId)
            ->pluck('checklist_items.id')
            ->mapWithKeys(fn ($id) => [$id => ['status' => 'yes']])
            ->all();
    }

    /** Not compliant is the answer it may record. */
    public function test_a_desk_review_records_that_it_does_not_comply(): void
    {
        $this->allDeskReviewChecklists();

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'),
                   $this->deskReviewPayload($officer, 'ncp') + [
                       'decision' => [\App\Models\Inspection::DECISION_INCOMPLIANT],
                   ])
            ->assertSessionHasNoErrors();

        $this->assertDatabaseHas('inspections', ['type_code' => 'desk_review']);
    }

    /* ==============================================================
       How the premises section is arranged
       ============================================================== */

    /**
     * The parcel is asked for first, because entering it fills in the
     * rest.
     *
     * Entering a UPI fetches the premises name, the owner, the
     * telephone, the email, the use, the zoning and the location from
     * whatever is already recorded on that parcel. Asking for the
     * premises name first - as this form did - had the officer type what
     * the parcel was about to tell them, and gave them no chance to see
     * that the building was already on the register.
     */
    public function test_the_parcel_is_asked_for_before_the_premises_particulars(): void
    {
        $this->checklist('building', null);

        $body = $this->actingAs($this->officer())
            ->get(route('inspection.create', 'building'))
            ->assertOk()->getContent();

        $positions = [
            'parcel'   => strpos($body, 'name="upis[]"'),
            'panel'    => strpos($body, 'id="parcel-panel"'),
            'name'     => strpos($body, 'id="name"'),
            'owner'    => strpos($body, 'id="owner"'),
            'district' => strpos($body, 'id="district"'),
            'date'     => strpos($body, 'id="inspection_date"'),
        ];

        foreach ($positions as $what => $at) {
            $this->assertNotFalse($at, $what . ' is missing from the form');
        }

        $this->assertLessThan($positions['panel'], $positions['parcel'],
            'The parcel is typed before what stands on it can be offered.');

        $this->assertLessThan($positions['name'], $positions['panel'],
            'What stands on the parcel is offered before the name is typed.');

        $this->assertLessThan($positions['owner'], $positions['name']);
        $this->assertLessThan($positions['district'], $positions['owner']);

        /* The date of inspection and the building category are the two
           things the parcel cannot tell us, so they come last. */
        $this->assertLessThan($positions['date'], $positions['district']);
    }

    /**
     * The sections count 1 to 5 down the page.
     *
     * Findings was numbered 5 and the team 4 while the team sits below
     * findings, so the form counted 1, 2, 3, 5, 4 as it was read.
     */
    public function test_the_sections_are_numbered_in_the_order_they_are_read(): void
    {
        $this->checklist('building', null);

        $body = $this->actingAs($this->officer())
            ->get(route('inspection.create', 'building'))
            ->assertOk()->getContent();

        preg_match_all('/class="step-no">(\d)</', $body, $matches);

        $this->assertSame(['1', '2', '3', '4', '5'], $matches[1]);
    }

    /** One section, one "Location". It carried the word twice. */
    public function test_the_premises_section_names_location_once(): void
    {
        $this->checklist('building', null);

        $body = $this->actingAs($this->officer())
            ->get(route('inspection.create', 'building'))
            ->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('/>\s*Location\s*</', $body));
    }
}
