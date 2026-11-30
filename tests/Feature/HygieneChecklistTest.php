<?php

namespace Tests\Feature;

use App\Models\ChecklistTemplate;
use App\Models\District;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\HygieneBuildingsChecklistSeeder;
use Database\Seeders\HygieneFoodPlantChecklistSeeder;
use Database\Seeders\HygieneIndustrialChecklistSeeder;
use Database\Seeders\HygienePublicPlacesChecklistSeeder;
use Database\Seeders\HygieneProtectedAreasChecklistSeeder;
use Database\Seeders\HygieneWasteChecklistSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Hygiene inspection — the chapters of the City of Kigali hygiene
 * instructions (No 01/09 of 15/09/2016), loaded from the unit's own
 * workbook.
 *
 * One chapter is one inspection type, and the kinds of premises a chapter
 * covers each carry their own checklist in the stage column: Chapter III
 * asks forty-two things of a restaurant and eight of a bus station, so
 * one checklist for the chapter would ask a bus station about its
 * kitchen.
 *
 * What this covers:
 *
 *  - Every kind named in config has a published checklist, and the item
 *    counts match the workbook. A chapter wired up but never seeded
 *    leaves an officer with a form that cannot be completed.
 *  - The kind of premises is asked on the form, and every one of the
 *    chapter's checklists is on the page, so choosing one shows it rather
 *    than reloading and discarding what has been typed.
 *  - A chapter that covers one kind of premises asks nothing and serves
 *    its single checklist.
 *  - The group is Hygiene Inspection, not Environment Protection.
 */
class HygieneChecklistTest extends TestCase
{
    use RefreshDatabase;

    /** Items per kind, straight from the workbook's own sheets. */
    private const EXPECTED = [
        'hyg_waste' => ['' => 28],

        'hyg_public_places' => [
            'restaurants' => 42, 'lodges' => 25, 'bars' => 28,
            'marketplace' => 27, 'health_facilities' => 22, 'hair_salons' => 18,
            'schools' => 41, 'bus_stations' => 8, 'prisons' => 23,
            'public_lavatories' => 12, 'sauna' => 18, 'swimming_pools' => 24,
            'petrol_stations' => 8, 'places_of_worship' => 13,
        ],

        'hyg_food_plant' => [
            'bakery' => 21, 'butcher_fish_market' => 33, 'slaughterhouses' => 29,
            'dairy_plant' => 17, 'milk_sales' => 20, 'grinding_mill' => 16,
        ],

        'hyg_industrial' => [
            'factories' => 15, 'carpentry_workshop' => 8,
            'car_wash' => 17, 'garages' => 11,
        ],

        'hyg_buildings' => [
            'residential_houses' => 18, 'commercial_buildings' => 33,
        ],

        'hyg_protected_areas' => [
            'unconstructed_plots' => 8, 'quarries' => 7, 'marshlands' => 5,
        ],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
    }

    private function seedHygiene(): void
    {
        $this->seed(HygieneWasteChecklistSeeder::class);
        $this->seed(HygienePublicPlacesChecklistSeeder::class);
        $this->seed(HygieneFoodPlantChecklistSeeder::class);
        $this->seed(HygieneIndustrialChecklistSeeder::class);
        $this->seed(HygieneBuildingsChecklistSeeder::class);
        $this->seed(HygieneProtectedAreasChecklistSeeder::class);
    }

    private function officer(): User
    {
        $user = User::factory()->create([
            'name'        => 'MUKAMANA Esperance',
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

    private function open(string $code): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->officer())->get(route('inspection.create', $code));
    }

    /* ==============================================================
       The group, and the chapters in it
       ============================================================== */

    public function test_the_group_is_hygiene_inspection(): void
    {
        $this->assertSame(
            'Hygiene Inspection',
            config('inspection_types.groups.environment.label')
        );
    }

    /**
     * Every chapter in config/hygiene.php is an inspection type, and
     * resolvable. A chapter with a checklist but no entry in
     * inspection_types is a checklist nothing can reach.
     */
    public function test_every_chapter_is_a_live_inspection_type(): void
    {
        $types = config('inspection_types.groups.environment.types');

        foreach (array_keys(config('hygiene.chapters')) as $code) {
            $this->assertArrayHasKey($code, $types, "chapter [$code] is not an inspection type");
            $this->assertTrue($types[$code]['live'], "chapter [$code] is not live");
        }
    }

    /**
     * Each chapter's dashboard opens before it has been used.
     *
     * A category goes live with no inspections against it, and the
     * dashboard has to survive that: empty averages, no districts to
     * rank, nothing to put on the map.
     */
    public function test_every_chapter_dashboard_opens_with_no_inspections_yet(): void
    {
        $officer = $this->officer();

        foreach (array_keys(config('hygiene.chapters')) as $code) {
            $this->actingAs($officer)->get(route('type.show', $code))->assertOk();
        }
    }

    /**
     * And so does the page that starts one.
     *
     * A hygiene chapter declares no stage here: the kind of premises is
     * chosen on the form itself, where every one of the chapter's
     * checklists is already loaded, rather than before it.
     */
    public function test_every_chapter_can_be_started(): void
    {
        $officer = $this->officer();

        foreach (array_keys(config('hygiene.chapters')) as $code) {
            $this->actingAs($officer)->get(route('entity.add', $code))->assertOk();
        }
    }

    /* ==============================================================
       The checklists themselves
       ============================================================== */

    /**
     * Every kind the config names has a published checklist carrying the
     * number of items the workbook gives it.
     */
    public function test_every_kind_has_a_checklist_matching_the_workbook(): void
    {
        $this->seedHygiene();

        $total = 0;

        foreach (self::EXPECTED as $code => $kinds) {
            foreach ($kinds as $stage => $items) {
                $template = ChecklistTemplate::current($code, $stage ?: null);

                $this->assertNotNull($template, "no published checklist for [$code/$stage]");

                $counted = $template->sections->sum(fn ($s) => $s->items->count());
                $this->assertSame($items, $counted, "[$code/$stage] has $counted items, expected $items");

                $total += $counted;
            }
        }

        $this->assertSame(595, $total, 'the workbook ships 595 questions across its chapters');
    }

    /** Config and the seeders agree on which kinds exist. */
    public function test_config_names_exactly_the_kinds_that_are_seeded(): void
    {
        foreach (config('hygiene.chapters') as $code => $chapter) {
            $expected = array_filter(array_keys(self::EXPECTED[$code] ?? []));

            $this->assertSame(
                $expected,
                array_keys($chapter['kinds']),
                "config kinds for [$code] do not match the workbook"
            );
        }
    }

    /**
     * Every question carries one mark, because the instructions set no
     * weights. A score is then the proportion of the chapter's questions
     * answered compliantly, and a weight invented here would be a
     * judgement nobody made.
     */
    public function test_every_question_carries_one_mark(): void
    {
        $this->seed(HygieneProtectedAreasChecklistSeeder::class);

        $items = ChecklistTemplate::current('hyg_protected_areas', 'quarries')
            ->sections->flatMap->items;

        $this->assertCount(7, $items);
        $items->each(fn ($i) => $this->assertEquals(1.0, (float) $i->max_score));
    }

    /** None of them is a prohibition: each is written so Yes complies. */
    public function test_no_question_is_a_prohibition(): void
    {
        $this->seed(HygieneProtectedAreasChecklistSeeder::class);

        ChecklistTemplate::where('type_code', 'hyg_protected_areas')->get()
            ->each(fn ($t) => $t->sections->flatMap->items
                ->each(fn ($i) => $this->assertFalse((bool) $i->is_prohibition)));
    }

    /* ==============================================================
       The form
       ============================================================== */

    /**
     * Every one of a chapter's checklists is on the page, so choosing a
     * kind shows one rather than fetching it. Fetching is a plain GET,
     * which discards the premises, the dates, the team and the findings
     * already entered — the failure a desk review used to have.
     */
    public function test_a_chapter_carries_every_one_of_its_checklists(): void
    {
        $this->seed(HygienePublicPlacesChecklistSeeder::class);

        $response = $this->open('hyg_public_places')->assertOk();

        foreach (array_keys(config('hygiene.chapters.hyg_public_places.kinds')) as $kind) {
            $response->assertSee('data-stage="' . $kind . '"', false);
        }
    }

    public function test_the_kind_of_premises_drives_the_checklist(): void
    {
        $this->seed(HygieneFoodPlantChecklistSeeder::class);

        $this->open('hyg_food_plant')->assertOk()
            ->assertSee('name="stage" id="hyg_kind" data-stage-select', false);
    }

    /** One field named stage, or the posted value depends on field order. */
    public function test_the_form_has_exactly_one_stage_field(): void
    {
        $this->seed(HygieneFoodPlantChecklistSeeder::class);

        $body = $this->open('hyg_food_plant')->assertOk()->getContent();

        $this->assertSame(1, preg_match_all('/name="stage"/', $body));
    }

    /** It is asked before the premises details, because it decides them. */
    public function test_the_kind_is_asked_before_anything_else(): void
    {
        $this->seed(HygieneIndustrialChecklistSeeder::class);

        $body = $this->open('hyg_industrial')->assertOk()->getContent();

        $this->assertLessThan(
            strpos($body, 'Premises Information'),
            strpos($body, 'Kind of premises'),
            'the kind decides which checklist applies, so it comes first'
        );
    }

    /**
     * A kind whose checklist was never published is not offered. Offering
     * it would let an officer choose it, see nothing, fill the visit in
     * and be refused at the save.
     */
    public function test_a_kind_with_no_checklist_is_not_offered(): void
    {
        /* Chapter VII seeded, so residential and commercial exist; the
           rest of the chapters are not. */
        $this->seed(HygieneBuildingsChecklistSeeder::class);

        $response = $this->open('hyg_buildings')->assertOk();

        $response->assertSee('data-stage="residential_houses"', false);
        $response->assertSee('data-stage="commercial_buildings"', false);

        $this->open('hyg_protected_areas')
            ->assertOk()
            ->assertDontSee('data-stage="quarries"', false);
    }

    /**
     * A chapter covering one kind of premises has nothing to choose, so
     * it asks nothing and shows its single checklist straight away.
     */
    public function test_a_single_checklist_chapter_asks_nothing(): void
    {
        $this->seed(HygieneWasteChecklistSeeder::class);

        $this->open('hyg_waste')->assertOk()
            ->assertDontSee('Kind of premises')
            ->assertSee('Waste Treatment');
    }

    /* ==============================================================
       Saving
       ============================================================== */

    /** The premises details a visit is recorded against. */
    private function payload(User $officer): array
    {
        return [
            'action'          => 'draft',
            'visit_type'      => 'routine',
            'name'            => 'RESTAURANT YA REMERA',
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
        ];
    }

    /** Every question on a template answered yes. */
    private function answersFor(ChecklistTemplate $template): array
    {
        return $template->sections->flatMap->items
            ->mapWithKeys(fn ($i) => [$i->id => ['status' => 'yes']])
            ->all();
    }

    /**
     * A visit saves against the checklist for the kind chosen, and the
     * kind is kept on the record. Without it a report cannot say which of
     * a chapter's fourteen checklists the score came from.
     */
    public function test_a_visit_saves_against_the_chosen_kind(): void
    {
        $this->seed(HygienePublicPlacesChecklistSeeder::class);

        $officer  = $this->officer();
        $template = ChecklistTemplate::current('hyg_public_places', 'restaurants');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'hyg_public_places'),
                $this->payload($officer) + [
                    'stage'   => 'restaurants',
                    'answers' => $this->answersFor($template),
                ])
            ->assertSessionHasNoErrors();

        $inspection = \App\Models\Inspection::where('type_code', 'hyg_public_places')->firstOrFail();

        $this->assertSame('restaurants', $inspection->stage);
        $this->assertSame($template->id, $inspection->template_id);
        $this->assertCount(42, $inspection->answers);
    }

    /**
     * A kind that is not one of the chapter's is refused rather than
     * silently saved against whatever checklist comes first.
     */
    public function test_a_kind_from_another_chapter_is_refused(): void
    {
        $this->seed(HygienePublicPlacesChecklistSeeder::class);
        $this->seed(HygieneProtectedAreasChecklistSeeder::class);

        $officer = $this->officer();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'hyg_public_places'),
                $this->payload($officer) + ['stage' => 'quarries'])
            ->assertStatus(422);
    }

    /**
     * Reopening a recorded visit shows its checklist and fixes the kind.
     *
     * The answers belong to the checklist already attached and cannot be
     * moved to another, so the select is disabled — and a disabled select
     * posts nothing, which is what keeps update() from re-reading it.
     */
    public function test_reopening_a_visit_fixes_the_kind(): void
    {
        $this->seed(HygienePublicPlacesChecklistSeeder::class);

        $officer  = $this->officer();
        $template = ChecklistTemplate::current('hyg_public_places', 'bars');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'hyg_public_places'),
                $this->payload($officer) + [
                    'stage'   => 'bars',
                    'answers' => $this->answersFor($template),
                ])
            ->assertSessionHasNoErrors();

        $inspection = \App\Models\Inspection::where('type_code', 'hyg_public_places')->firstOrFail();

        $body = $this->actingAs($officer)->get(route('inspection.edit', $inspection))
            ->assertOk()
            ->assertSee($template->name)
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/id="hyg_kind"\s+data-stage-select\s+disabled/',
            $body,
            'the kind must be fixed once the answers are attached to its checklist'
        );

        /* And the kind it was recorded under is the one shown. */
        $this->assertMatchesRegularExpression('/value="bars" selected/', $body);
    }

    /** And a chapter with one checklist needs no kind to save. */
    public function test_a_single_checklist_chapter_saves_without_a_kind(): void
    {
        $this->seed(HygieneWasteChecklistSeeder::class);

        $officer  = $this->officer();
        $template = ChecklistTemplate::current('hyg_waste', null);

        $this->actingAs($officer)
            ->post(route('inspection.store', 'hyg_waste'),
                $this->payload($officer) + ['answers' => $this->answersFor($template)])
            ->assertSessionHasNoErrors();

        $inspection = \App\Models\Inspection::where('type_code', 'hyg_waste')->firstOrFail();

        $this->assertNull($inspection->stage);
        $this->assertSame($template->id, $inspection->template_id);
    }
}
