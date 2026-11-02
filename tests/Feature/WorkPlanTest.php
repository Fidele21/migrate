<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Support\PlanPeriod;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The Work Plan: the same assignments read by period rather than by
 * owner.
 *
 * Three things are guarded here. How far each role reads - the four
 * City of Kigali offices see every district, a Director sees their own,
 * an Inspector sees only what they are down to take part in, and a
 * Secretary has no plan at all. What the window actually covers -
 * daily, weekly, monthly and quarterly, walked back and forth. And the
 * one figure that could easily be wrong: a share passed down is the
 * same work as the task it came out of, and must be counted once.
 */
class WorkPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        /* The plan is read relative to today, so the fixtures below are
           dated from a fixed "today" rather than from whenever the suite
           happens to run. */
        Carbon::setTestNow('2026-11-02 09:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /* ==============================================================
       People
       ============================================================== */

    /**
     * Names are given rather than faked. Half of what is checked below
     * is one officer's name appearing on a page and another's not, and
     * two faked names that happen to collide turn that into a failure
     * that has nothing to do with the plan.
     */
    private int $seq = 0;

    private function cityOffice(string $role): User
    {
        return $this->person($role, null);
    }

    private function inDistrict(string $role, string $district = 'KICUKIRO'): User
    {
        return $this->person($role, District::where('code', $district)->value('id'));
    }

    private function person(string $role, ?int $districtId): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => $districtId,
            'name'        => $role . ' Mugisha ' . str_pad((string) ++$this->seq, 2, '0', STR_PAD_LEFT),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /* ==============================================================
       Work
       ============================================================== */

    private function task(
        User $assigner,
        array $members,
        string $startsOn = '2026-11-02',
        string $dueOn = '2026-11-02',
        int $quantity = 1,
        ?Assignment $parent = null,
        string $type = 'building',
    ): Assignment {
        $assignment = Assignment::create([
            'parent_id'   => $parent?->id,
            'type_code'   => $type,
            'quantity'    => $quantity,
            'sharing'     => Assignment::TEAM,
            'starts_on'   => $startsOn,
            'due_on'      => $dueOn,
            'assigned_by' => $assigner->id,
            'assigned_at' => now(),
            'district_id' => $assigner->district_id ?? collect($members)->first()->district_id,
            'status'      => Assignment::ACTIVE,
        ]);

        $assignment->members()->attach(collect($members)->pluck('id'));

        return $assignment->fresh();
    }

    private function sealedVisitFor(User $inspector, string $on = '2026-11-02'): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => $on,
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => 'completed',
            'compliance'      => 80,
        ]);

        $inspection->documents()->create([
            'type' => 'report', 'status' => 'approved', 'district_id' => $inspector->district_id,
            'title' => 'Report', 'created_by' => $inspector->id, 'sealed_at' => now(),
        ]);

        return $inspection;
    }

    /**
     * One of the summary cards, read by what it counts rather than by
     * the markup around it - the cards carry data-metric/data-value for
     * exactly this, so a card can be redesigned without rewriting the
     * checks on its figure.
     */
    private function assertMetric(string $metric, int $value, string $html): void
    {
        $this->assertStringContainsString(
            'data-metric="' . $metric . '" data-value="' . $value . '"', $html,
            'the ' . $metric . ' card does not read ' . $value
        );
    }

    /* ==============================================================
       Who reads how much of it
       ============================================================== */

    /** @return array<string, array{string}> */
    public static function cityOffices(): array
    {
        return [
            'Lord Mayor'       => ['Lord Mayor'],
            'Vice Mayor'       => ['Vice Mayor'],
            'Chief Inspector'  => ['Chief Inspector'],
            'Senior Inspector' => ['Senior Inspector'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('cityOffices')]
    public function test_a_city_office_reads_the_plan_of_every_district(string $role): void
    {
        $kicukiro = $this->inDistrict('Director of Inspection', 'KICUKIRO');
        $gasabo   = $this->inDistrict('Director of Inspection', 'GASABO');

        $here  = $this->inDistrict('Inspector', 'KICUKIRO');
        $there = $this->inDistrict('Inspector', 'GASABO');

        $this->task($kicukiro, [$here]);
        $this->task($gasabo, [$there]);

        $html = $this->actingAs($this->cityOffice($role))
            ->get(route('workplan', ['scale' => 'week']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($here->name, $html);
        $this->assertStringContainsString($there->name, $html,
            'a city office must see the other districts, not only one');
    }

    public function test_a_director_reads_their_own_district_and_no_other(): void
    {
        $kicukiro = $this->inDistrict('Director of Inspection', 'KICUKIRO');
        $gasabo   = $this->inDistrict('Director of Inspection', 'GASABO');

        $here  = $this->inDistrict('Inspector', 'KICUKIRO');
        $there = $this->inDistrict('Inspector', 'GASABO');

        $this->task($kicukiro, [$here]);
        $this->task($gasabo, [$there]);

        $html = $this->actingAs($kicukiro)
            ->get(route('workplan', ['scale' => 'week']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($here->name, $html);
        $this->assertStringNotContainsString($there->name, $html);
    }

    public function test_an_inspector_reads_only_the_work_they_take_part_in(): void
    {
        $director = $this->inDistrict('Director of Inspection');
        $mine     = $this->inDistrict('Inspector');
        $theirs   = $this->inDistrict('Inspector');

        $this->task($director, [$mine], '2026-11-02', '2026-11-02', 1, null, 'building');
        $this->task($director, [$theirs], '2026-11-03', '2026-11-03', 1, null, 'petrol');

        $html = $this->actingAs($mine)
            ->get(route('workplan', ['scale' => 'week']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($mine->name, $html);
        $this->assertStringNotContainsString($theirs->name, $html,
            "an inspector's plan is their own work, not the district's");
    }

    public function test_a_role_outside_field_work_has_no_plan_to_read(): void
    {
        $this->actingAs($this->cityOffice('Secretary'))
            ->get(route('workplan'))
            ->assertForbidden();
    }

    /* ==============================================================
       The window
       ============================================================== */

    public function test_the_day_scale_shows_only_that_day_and_the_week_scale_the_rest(): void
    {
        $director = $this->inDistrict('Director of Inspection');
        $monday   = $this->inDistrict('Inspector');
        $thursday = $this->inDistrict('Inspector');

        $this->task($director, [$monday], '2026-11-02', '2026-11-02', 1, null, 'building');
        $this->task($director, [$thursday], '2026-11-05', '2026-11-05', 1, null, 'petrol');

        $day = $this->actingAs($director)
            ->get(route('workplan', ['scale' => 'day', 'on' => '2026-11-02']))
            ->assertOk()->getContent();

        $this->assertStringContainsString($monday->name, $day);
        $this->assertStringNotContainsString($thursday->name, $day);

        $week = $this->actingAs($director)
            ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()->getContent();

        $this->assertStringContainsString($monday->name, $week);
        $this->assertStringContainsString($thursday->name, $week);
    }

    public function test_every_scale_opens_and_says_which_period_it_is_showing(): void
    {
        $director = $this->inDistrict('Director of Inspection');

        foreach (array_keys(PlanPeriod::SCALES) as $scale) {
            $this->actingAs($director)
                ->get(route('workplan', ['scale' => $scale, 'on' => '2026-11-02']))
                ->assertOk()
                ->assertSee(PlanPeriod::resolve($scale, '2026-11-02')->label);
        }
    }

    public function test_the_quarter_is_the_financial_one_not_the_calendar_one(): void
    {
        $period = PlanPeriod::resolve('quarter', '2026-11-02');

        $this->assertSame('2026-10-01', $period->from->toDateString());
        $this->assertSame('2026-12-31', $period->to->toDateString());
        $this->assertSame('Q2 2026/2027', $period->label);
    }

    public function test_the_period_can_be_walked_backwards_and_forwards(): void
    {
        $week = PlanPeriod::resolve('week', '2026-11-02');

        $this->assertSame('2026-11-02', $week->from->toDateString());
        $this->assertSame('2026-11-08', $week->to->toDateString());

        $this->assertSame('2026-10-26', PlanPeriod::resolve('week', $week->previous())->from->toDateString());
        $this->assertSame('2026-11-09', PlanPeriod::resolve('week', $week->next())->from->toDateString());
    }

    public function test_a_task_running_over_several_days_belongs_to_every_week_it_touches(): void
    {
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $this->task($director, [$inspector], '2026-10-28', '2026-11-04', 4);

        foreach (['2026-10-26', '2026-11-02'] as $anchor) {
            $this->actingAs($director)
                ->get(route('workplan', ['scale' => 'week', 'on' => $anchor]))
                ->assertOk()
                ->assertSee($inspector->name);
        }
    }

    /* ==============================================================
       Counting the plan once
       ============================================================== */

    /**
     * A Director's ten and the ten their inspectors were given are one
     * plan, not twenty visits. Both rows are shown - a reader needs to
     * see where a task came from - but the period's field total counts
     * each level only for what it did not pass on.
     */
    public function test_a_share_passed_down_is_not_counted_twice_in_the_period_total(): void
    {
        $chief    = $this->cityOffice('Chief Inspector');
        $director = $this->inDistrict('Director of Inspection');
        $first    = $this->inDistrict('Inspector');
        $second   = $this->inDistrict('Inspector');

        $parent = $this->task($chief, [$director], '2026-11-02', '2026-11-06', 10);
        $this->task($director, [$first], '2026-11-02', '2026-11-06', 6, $parent);
        $this->task($director, [$second], '2026-11-03', '2026-11-06', 4, $parent);

        $html = $this->actingAs($chief)
            ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()
            ->getContent();

        /* Three rows: the task given out and the two shares carved from
           it - but ten visits planned, not twenty. */
        $this->assertMetric('tasks', 3, $html);
        $this->assertMetric('planned', 10, $html);
    }

    /**
     * A Director who gave their whole share to inspectors records no
     * visit personally. Read on its own visits alone their task sat at
     * "pending, nothing sealed" however much of it those inspectors had
     * finished - so the plan rolls what was passed down into the row it
     * came out of, the way done() and doneFor() always have.
     */
    public function test_a_task_passed_all_the_way_down_shows_what_its_inspectors_sealed(): void
    {
        $chief     = $this->cityOffice('Chief Inspector');
        $director   = $this->inDistrict('Director of Inspection');
        $inspector  = $this->inDistrict('Inspector');

        $parent = $this->task($chief, [$director], '2026-11-02', '2026-11-06', 1);
        $this->task($director, [$inspector], '2026-11-02', '2026-11-06', 1, $parent);

        $this->sealedVisitFor($inspector, '2026-11-03');

        $standing = $parent->fresh()->planStanding();

        $this->assertSame(Assignment::WORK_SEALED, $standing['status']);
        $this->assertSame(1, $standing['sealed']);
        $this->assertTrue($parent->fresh()->isMet());

        /* And the same visit is still one visit on the page, not two -
           the share it was done under is a row of its own. */
        $html = $this->actingAs($chief)
            ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()
            ->getContent();

        $this->assertMetric('sealed', 1, $html);
        $this->assertMetric('planned', 1, $html);
    }

    public function test_the_summary_counts_what_has_actually_been_sealed(): void
    {
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $this->task($director, [$inspector], '2026-11-02', '2026-11-06', 2);

        $this->sealedVisitFor($inspector, '2026-11-03');

        $html = $this->actingAs($director)
            ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()
            ->getContent();

        $this->assertMetric('sealed', 1, $html);
    }

    /* ==============================================================
       Arranging it
       ============================================================== */

    public function test_the_plan_can_be_ordered_by_officer_district_and_activity(): void
    {
        $chief     = $this->cityOffice('Chief Inspector');
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $this->task($director, [$inspector], '2026-11-02', '2026-11-02', 1);

        foreach (array_keys(\App\Http\Controllers\WorkPlanController::SORTS) as $sort) {
            $this->actingAs($chief)
                ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02', 'sort' => $sort]))
                ->assertOk()
                ->assertSee($inspector->name);
        }
    }

    /**
     * The date lives in the When column and nowhere else. A band over
     * each day's rows repeated it, and cost a third of the page to do
     * so, so the table is plain and ordered instead.
     */
    public function test_the_table_carries_no_date_heading_over_its_rows(): void
    {
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $this->task($director, [$inspector], '2026-11-04', '2026-11-04', 1);

        $html = $this->actingAs($director)
            ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Wednesday, 4 November 2026', $html,
            'the long date heading is back over the rows');
        $this->assertStringContainsString('4 Nov 2026', $html,
            'the When column should still carry the date');
    }

    public function test_a_cancelled_task_is_no_longer_part_of_the_plan(): void
    {
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $task = $this->task($director, [$inspector]);
        $task->update(['status' => Assignment::CANCELLED]);

        $this->actingAs($director)
            ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()
            ->assertDontSee($inspector->name);
    }

    /**
     * The table is text and figures. The instructions were a second row
     * under every task, and a drawn meter beside a figure told a reader
     * nothing the figure had not - both cost the columns the width their
     * text needs. The instructions are still carried in full by the
     * spreadsheet, which is where that much detail belongs.
     */
    public function test_the_table_carries_no_instructions_row_and_no_bars(): void
    {
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $task = $this->task($director, [$inspector], '2026-11-04', '2026-11-04', 1);
        $task->update(['instructions' => 'Explore all fire outbreak risk at each frontage.']);

        $html = $this->actingAs($director)
            ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Explore all fire outbreak risk', $html,
            'the instructions row is back in the table');
        $this->assertStringNotContainsString('What to do', $html);
        $this->assertStringNotContainsString('wp-prog', $html,
            'a progress bar is back in a cell');

        $csv = $this->actingAs($director)
            ->get(route('workplan.export', [
                'format' => 'csv', 'scale' => 'week', 'on' => '2026-11-02',
            ]))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('Explore all fire outbreak risk', $csv,
            'the spreadsheet should still carry the instructions');
    }

    /**
     * The page says what it is and then shows it. The scope sentence
     * under the heading, the totals row at the foot and the note
     * explaining Target and Sealed were all read once and then in the
     * way; the figures they carried are on the cards above the table.
     */
    public function test_the_plan_carries_no_scope_line_totals_row_or_footnote(): void
    {
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $this->task($director, [$inspector], '2026-11-04', '2026-11-04', 1);

        $html = $this->actingAs($director)
            ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('as planned by the Directors of Inspection', $html);
        $this->assertStringNotContainsString('every task planned for the district', $html);
        $this->assertStringNotContainsString('<tfoot>', $html);
        $this->assertStringNotContainsString('Target</b> is the whole task', $html);
    }

    /** The system is IDMS, and says so on anything it prints. */
    public function test_the_pdf_is_stamped_idms_and_centres_the_crest(): void
    {
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $this->task($director, [$inspector], '2026-11-04', '2026-11-04', 1);

        $html = view('work-plan-pdf', [
            'period'    => PlanPeriod::resolve('week', '2026-11-02'),
            'scope'     => 'district',
            'filters'   => ['district' => null, 'type' => null, 'officer' => ''],
            'sort'      => 'date',
            'rows'      => collect(),
            'summary'   => [
                'tasks' => 0, 'planned' => 0, 'sealed' => 0, 'recorded' => 0,
                'overdue' => 0, 'officers' => 0, 'districts' => 0, 'pending' => 0,
            ],
            'officer'   => $director,
            'printedAt' => now(),
        ])->render();

        $this->assertStringContainsString('IDMS (Inspection Data Management System)', $html);
        $this->assertStringNotContainsString('Digital Inspection Platform', $html);
        $this->assertStringContainsString('class="crest"', $html);
        $this->assertStringContainsString('.crest{ text-align: center; }', $html);
    }

    /* ==============================================================
       Taking it away
       ============================================================== */

    /**
     * The spreadsheet is the plan that was on screen - same scope, same
     * period, same filters - with a byte order mark so Excel reads the
     * Kinyarwanda names as UTF-8 rather than Latin-1.
     */
    public function test_the_plan_exports_as_a_spreadsheet_excel_can_open(): void
    {
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $this->task($director, [$inspector], '2026-11-03', '2026-11-05', 4);

        $response = $this->actingAs($director)
            ->get(route('workplan.export', ['format' => 'csv', 'scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk();

        $csv = $response->streamedContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv,
            'without the byte order mark Excel reads the file as Latin-1');
        $this->assertStringContainsString('Assigned to', $csv);
        $this->assertStringContainsString($inspector->name, $csv);
        $this->assertStringContainsString('2026-11-03', $csv);
        $this->assertStringContainsString('Occupied Building', $csv);
    }

    /** The spreadsheet carries the filter the screen was showing, not the whole plan. */
    public function test_the_spreadsheet_keeps_the_filter_the_screen_had(): void
    {
        $director = $this->inDistrict('Director of Inspection');
        $kept     = $this->inDistrict('Inspector');
        $dropped  = $this->inDistrict('Inspector');

        $this->task($director, [$kept], '2026-11-03', '2026-11-03', 1, null, 'building');
        $this->task($director, [$dropped], '2026-11-04', '2026-11-04', 1, null, 'petrol');

        $csv = $this->actingAs($director)
            ->get(route('workplan.export', [
                'format' => 'csv', 'scale' => 'week', 'on' => '2026-11-02', 'type' => 'building',
            ]))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString($kept->name, $csv);
        $this->assertStringNotContainsString($dropped->name, $csv);
    }

    public function test_the_plan_exports_as_a_pdf(): void
    {
        $director  = $this->inDistrict('Director of Inspection');
        $inspector = $this->inDistrict('Inspector');

        $this->task($director, [$inspector], '2026-11-03', '2026-11-05', 4);

        $pdf = $this->actingAs($director)
            ->get(route('workplan.export', ['format' => 'pdf', 'scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/pdf')
            ->getContent();

        $this->assertStringStartsWith('%PDF', $pdf);
        $this->assertGreaterThan(2000, strlen($pdf));
    }

    public function test_a_role_with_no_plan_cannot_export_one_either(): void
    {
        $this->actingAs($this->cityOffice('Secretary'))
            ->get(route('workplan.export', ['format' => 'csv']))
            ->assertForbidden();
    }

    public function test_the_screen_offers_both_exports(): void
    {
        $html = $this->actingAs($this->inDistrict('Director of Inspection'))
            ->get(route('workplan', ['scale' => 'week', 'on' => '2026-11-02']))
            ->assertOk()
            ->getContent();

        /* e() escaped, as Blade writes an href - the query separator is
           &amp; in the markup, not &. */
        foreach (['csv', 'pdf'] as $format) {
            $this->assertStringContainsString(
                e(route('workplan.export', [
                    'format' => $format, 'scale' => 'week', 'on' => '2026-11-02',
                ])),
                $html,
                'the screen does not link to the ' . $format . ' export'
            );
        }
    }

    /* ==============================================================
       Getting to it
       ============================================================== */

    public function test_the_assign_screen_offers_the_work_plan(): void
    {
        $director = $this->inDistrict('Director of Inspection');

        $this->actingAs($director)
            ->get(route('assignment.index'))
            ->assertOk()
            ->assertSee(route('workplan'), false)
            ->assertSee('Work plan');
    }

    public function test_the_mayor_is_offered_the_work_plan_without_being_offered_assigning(): void
    {
        $html = $this->actingAs($this->cityOffice('Lord Mayor'))
            ->get(route('workplan'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(route('workplan'), $html);
        $this->assertStringNotContainsString(route('assignment.create'), $html,
            'oversight reads the plan; it does not give work out');
    }

    /**
     * Nothing to press: the shared filter-bar script submits the form on
     * every change, so the only submit button on the bar is the one
     * inside <noscript>, for a browser that cannot run it.
     */
    public function test_the_filter_bar_applies_itself_with_no_button_to_press(): void
    {
        $html = $this->actingAs($this->cityOffice('Chief Inspector'))
            ->get(route('workplan'))
            ->assertOk()
            ->getContent();

        $bar = substr($html, strpos($html, 'id="fpanel"'));
        $bar = substr($bar, 0, strpos($bar, '</form>'));

        $this->assertSame(1, substr_count($bar, 'type="submit"'),
            'the filter bar should carry exactly one submit button');
        $this->assertStringContainsString('<noscript><button type="submit"', $bar,
            'the one submit button on the bar must be the no-JavaScript fallback');
    }

    public function test_an_unreadable_anchor_lands_on_this_week_rather_than_an_error(): void
    {
        $this->actingAs($this->inDistrict('Inspector'))
            ->get(route('workplan', ['scale' => 'nonsense', 'on' => 'not-a-date']))
            ->assertOk()
            ->assertSee(PlanPeriod::resolve('week', '2026-11-02')->label);
    }
}
