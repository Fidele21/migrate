<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Inspector dashboard as a working screen rather than a report.
 *
 * What is asserted here is what the officer's own work depends on:
 *
 *  - the map carries the area this account answers for, and the rows
 *    that are this officer's own work are marked as theirs;
 *  - the area is a lock and not a preference: neither a district nor a
 *    sector can be asked for in the query string by an account bound
 *    to another one;
 *  - the plan is summed on the page and listed only on the Work
 *    Plan behind it;
 *  - "follow-up required" is worked out from the record rather than
 *    from a flag, and the worklist it produces is ordered by how
 *    pressing each claim is.
 *
 * See DashboardController::inspector() and FollowUpsDue.
 */
class InspectorDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function inspector(string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function director(string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'name' => 'MUKAMANA Director', 'is_active' => true,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Director of Inspection');

        return $user->fresh();
    }

    private function premises(string $name, string $district, ?float $lat = -1.96, ?float $lng = 30.1): Entity
    {
        return Entity::create([
            'type_code' => 'PETROL', 'name' => $name, 'district' => $district,
            'sector' => 'Kicukiro', 'latitude' => $lat, 'longitude' => $lng,
        ]);
    }

    private function inspection(Entity $entity, User $officer, float $compliance): Inspection
    {
        return Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'petrol',
            'inspection_date' => now()->subDay()->toDateString(),
            'inspector_id' => $officer->id, 'inspector_name' => $officer->name,
            'district_id' => $officer->district_id,
            'status' => 'completed', 'compliance' => $compliance,
        ]);
    }

    /* ==============================================================
       The map
       ============================================================== */

    /**
     * The map is the district's, and the officer's own visits on it are
     * marked as theirs - the panel on it switches between the two, so
     * both counts have to come down with the page.
     */
    public function test_the_map_carries_the_district_and_marks_this_officers_own_work(): void
    {
        $inspector = $this->inspector();
        $colleague = $this->inspector();

        $this->inspection($this->premises('MINE STATION', 'Kicukiro'), $inspector, 88);
        $this->inspection($this->premises('THEIRS STATION', 'Kicukiro'), $colleague, 42);

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="cok-map"', false)
            ->assertSee('MINE STATION')
            ->assertSee('THEIRS STATION')
            ->assertSee('Only my inspections')
            ->assertSee('All in Kicukiro')
            ->getContent();

        /* One of the two rows is this officer's own and the other is
           not - the marker's ring and the panel's filter both read
           this flag, so a map that marked both or neither would be
           telling the officer something untrue about their own work. */
        $this->assertSame(1, substr_count($html, '"mine":1'));
        $this->assertSame(1, substr_count($html, '"mine":0'));
    }

    /**
     * A district-bound account reads its own district whatever the URL
     * says. The filter's own district selector is disabled for the same
     * reason, but the lock is on the query rather than on the control.
     */
    public function test_another_districts_premises_cannot_be_asked_for_in_the_query_string(): void
    {
        $inspector = $this->inspector('KICUKIRO');

        $this->inspection($this->premises('KICUKIRO STATION', 'Kicukiro'), $inspector, 80);

        $gasabo = $this->inspector('GASABO');
        $this->inspection($this->premises('GASABO STATION', 'Gasabo'), $gasabo, 80);

        $this->actingAs($inspector)
            ->get(route('dashboard', ['district' => 'Gasabo']))
            ->assertOk()
            ->assertSee('KICUKIRO STATION')
            ->assertDontSee('GASABO STATION');
    }

    /**
     * A Hygiene and Sanitation Officer answers for one sector inside
     * their district, and the map and lists honour that - on the query,
     * not only on the disabled selector. A sector typed into the URL by
     * such an account buys nothing.
     */
    public function test_a_sector_bound_officer_reads_only_their_own_sector(): void
    {
        $officer = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
            'sector'      => 'Niboye',
        ]);
        $officer->assignRole('Hygiene and Sanitation Officer');
        $officer = $officer->fresh();

        $inspector = $this->inspector();

        $niboye = Entity::create([
            'type_code' => 'PETROL', 'name' => 'NIBOYE STATION', 'district' => 'Kicukiro',
            'sector' => 'Niboye', 'latitude' => -1.97, 'longitude' => 30.11,
        ]);
        $this->inspection($niboye, $inspector, 64);

        $gatenga = Entity::create([
            'type_code' => 'PETROL', 'name' => 'GATENGA STATION', 'district' => 'Kicukiro',
            'sector' => 'Gatenga', 'latitude' => -1.98, 'longitude' => 30.12,
        ]);
        $this->inspection($gatenga, $inspector, 64);

        $this->actingAs($officer)
            ->get(route('dashboard', ['sector' => 'Gatenga']))
            ->assertOk()
            ->assertSee('NIBOYE STATION')
            ->assertDontSee('GATENGA STATION')
            /* The map's own panel names the area as narrowly as the
               account actually is, rather than calling it a district. */
            ->assertSee('All in Niboye, Kicukiro')
            /* The selector is disabled as well as the query locked -
               belt and braces, and the attribute is asserted on its own
               rather than beside the id, which the filter's own markup
               is free to reorder. */
            ->assertSee('id="sector"', false)
            ->assertSee('disabled', false)
            /* A lock is not a filter the reader chose, so it does not
               light the Reset chip up on a page nobody has touched. */
            ->assertDontSee('of-reset live', false);
    }

    /* ==============================================================
       Follow-up required
       ============================================================== */

    /**
     * Premises of this officer's own still short of the compliant line,
     * as a worklist rather than a statistic. A colleague's low-scoring
     * premises is not this officer's return visit to make.
     */
    public function test_the_follow_up_list_holds_only_this_officers_own_short_scores(): void
    {
        $inspector = $this->inspector();
        $colleague = $this->inspector();
        $item      = $this->checklistItem();

        /* Each visit carries a scored answer, because a percentage
           without one is not a score - see
           test_a_visit_nothing_was_scored_on_is_not_called_a_low_score. */
        $this->answer($this->inspection($this->premises('MY POOR STATION', 'Kicukiro'), $inspector, 31), $item, 'no');
        $this->answer($this->inspection($this->premises('MY GOOD STATION', 'Kicukiro'), $inspector, 92), $item, 'yes');
        $this->answer($this->inspection($this->premises('THEIR POOR STATION', 'Kicukiro'), $colleague, 22), $item, 'no');

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Follow-up required')
            ->assertSee('Scored short')
            ->assertSee('1 scored short')
            ->getContent();

        /* All three premises are on the map, so presence anywhere in
           the page proves nothing - the assertions are made against
           the worklist alone. */
        $list = $this->followUpSection($html);

        $this->assertStringContainsString('MY POOR STATION', $list);
        $this->assertStringContainsString('with no return visit since', $list);

        /* At or above the line asks for nothing, and neither does
           somebody else's premises. */
        $this->assertStringNotContainsString('MY GOOD STATION', $list);
        $this->assertStringNotContainsString('THEIR POOR STATION', $list);
    }

    /**
     * The Follow-up required section on its own.
     *
     * Every premises in scope appears in the map's own payload further
     * up the page, so an assertion made against the whole document
     * cannot tell "this is on the worklist" from "this exists".
     */
    private function followUpSection(string $html): string
    {
        $from = strpos($html, 'id="followup-list"');

        $this->assertNotFalse($from, 'The dashboard carries no follow-up list.');

        /* Bounded by the full-view frame, which is the next thing on
           the page after it. The bound matters: the map's own payload
           further up names every premises in the district, so a slice
           that ran past the list would report "this is on the
           worklist" for everything that merely exists. */
        $to = strpos($html, 'id="chart-modal"', $from);

        $this->assertNotFalse($to, 'The follow-up list is not followed by the full-view frame.');

        return substr($html, $from, $to - $from);
    }

    /**
     * A letter issued with a deadline on it is the hardest claim there
     * is - the City said in writing when it would be back - so a
     * premises carrying one is owed a visit whatever it scored.
     */
    public function test_a_passed_letter_deadline_puts_a_premises_past_its_deadline(): void
    {
        $inspector = $this->inspector();

        /* Comfortably above the line: on score alone this would ask for
           nothing at all, which is the point. */
        $inspection = $this->inspection($this->premises('DEADLINE STATION', 'Kicukiro'), $inspector, 88);

        Document::create([
            'type' => 'letter', 'status' => Document::ISSUED,
            'created_by' => $inspector->id, 'inspection_id' => $inspection->id,
            'district_id' => $inspector->district_id, 'title' => 'Notice 010',
            'deadline_date' => now()->subDays(9)->toDateString(),
        ]);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Past its deadline')
            ->assertSee('1 past deadline')
            ->assertSee('9 days past the deadline given')
            /* The row ends in the button that does the work. */
            ->assertSee(route('inspection.followup', ['petrol', $inspection->entity_id]), false);
    }

    /** A deadline still far ahead is coming, not owed. */
    public function test_a_deadline_far_ahead_is_not_yet_a_follow_up(): void
    {
        $inspector = $this->inspector();

        $inspection = $this->inspection($this->premises('LATER STATION', 'Kicukiro'), $inspector, 88);

        Document::create([
            'type' => 'letter', 'status' => Document::ISSUED,
            'created_by' => $inspector->id, 'inspection_id' => $inspection->id,
            'district_id' => $inspector->district_id, 'title' => 'Notice 011',
            'deadline_date' => now()->addDays(60)->toDateString(),
        ]);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Nothing owes a return visit')
            ->assertDontSee('Past its deadline');
    }

    /**
     * Somebody has been back. Whoever it was, the trip has been made -
     * a list that still demanded it would send an officer to do work
     * already done.
     */
    public function test_a_revisit_by_anybody_discharges_the_follow_up(): void
    {
        $inspector = $this->inspector();
        $colleague = $this->inspector();

        $premises = $this->premises('REVISITED STATION', 'Kicukiro');

        /* Scored, and scored badly: without the return visit below
           this would be on the worklist, which is what makes the
           assertion afterwards mean something. */
        $this->answer(
            $this->inspection($premises, $inspector, 28),
            $this->checklistItem(),
            'no',
        );

        /* inspection() dates its visits yesterday, so the colleague's
           return is dated today to sit after it. */
        Inspection::create([
            'entity_id' => $premises->id, 'type_code' => 'petrol',
            'inspection_date' => now()->toDateString(),
            'inspector_id' => $colleague->id, 'inspector_name' => $colleague->name,
            'district_id' => $colleague->district_id,
            'status' => 'completed', 'compliance' => 74,
        ]);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Nothing owes a return visit')
            ->assertDontSee('Scored short');
    }

    /**
     * One checklist item, and a way to answer it.
     *
     * Built with the query builder rather than through the models, the
     * same way the executive dashboard's own tests build theirs - the
     * shape of a template is not what is under test here.
     */
    private function checklistItem(): int
    {
        $templateId = \DB::table('checklist_templates')->insertGetId([
            'type_code' => 'petrol', 'stage' => null, 'name' => 'Petrol checklist',
            'version' => 1, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $sectionId = \DB::table('checklist_sections')->insertGetId([
            'template_id' => $templateId, 'section_number' => 1, 'title' => 'General',
            'sort_order' => 1, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return \DB::table('checklist_items')->insertGetId([
            'section_id' => $sectionId, 'item_code' => '1.1',
            'label' => 'Is the site fenced?', 'max_score' => 10,
            'sort_order' => 1, 'allows_na' => true, 'is_prohibition' => false,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    private function answer(Inspection $inspection, int $itemId, string $status): void
    {
        \DB::table('inspection_answers')->insert([
            'inspection_id' => $inspection->id, 'item_id' => $itemId, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * A checklist answered "not applicable" throughout scored nothing;
     * it did not score zero.
     *
     * Every such record on this platform sits at exactly 0% because
     * the score had nothing to divide by. Read as a finding, those
     * records crowd to the top of the worklist - worst of the lot -
     * and push the premises that genuinely failed underneath them. So
     * the score-based claim is only made where a score exists: at
     * least one answer of yes or no.
     */
    public function test_a_visit_nothing_was_scored_on_is_not_called_a_low_score(): void
    {
        $inspector = $this->inspector();
        $item      = $this->checklistItem();

        /* Not applicable throughout, and 0% stored as a consequence -
           exactly the shape the real records take. */
        $blank = $this->inspection($this->premises('ALL NA STATION', 'Kicukiro'), $inspector, 0);
        $this->answer($blank, $item, 'na');

        /* And one that really did fail, to prove the claim is still
           made where there is something to make it on. */
        $real = $this->inspection($this->premises('REALLY FAILED STATION', 'Kicukiro'), $inspector, 22);
        $this->answer($real, $item, 'no');

        $html = $this->actingAs($inspector)->get(route('dashboard'))->assertOk()->getContent();
        $list = $this->followUpSection($html);

        $this->assertStringContainsString('REALLY FAILED STATION', $list);
        $this->assertStringNotContainsString('ALL NA STATION', $list);

        /* One owed, not two - the tally has to agree with the list. */
        $this->assertStringContainsString('1 scored short', $html);
    }

    /**
     * A deadline is a fact about the letter, not about the score, so it
     * still puts an unscored visit on the worklist - and the row says
     * "Not scored" rather than printing a 0% the record does not hold.
     */
    public function test_an_unscored_visit_still_follows_a_deadline_and_shows_no_percentage(): void
    {
        $inspector = $this->inspector();
        $item      = $this->checklistItem();

        $inspection = $this->inspection($this->premises('NA WITH LETTER', 'Kicukiro'), $inspector, 0);
        $this->answer($inspection, $item, 'na');

        Document::create([
            'type' => 'letter', 'status' => Document::ISSUED,
            'created_by' => $inspector->id, 'inspection_id' => $inspection->id,
            'district_id' => $inspector->district_id, 'title' => 'Notice 012',
            'deadline_date' => now()->subDays(3)->toDateString(),
        ]);

        $list = $this->followUpSection(
            $this->actingAs($inspector)->get(route('dashboard'))->assertOk()->getContent()
        );

        $this->assertStringContainsString('NA WITH LETTER', $list);
        $this->assertStringContainsString('Past its deadline', $list);
        $this->assertStringContainsString('Not scored', $list);
        $this->assertStringNotContainsString('0%', $list);
    }

    /**
     * All three claims at once, in the order an officer should work
     * through them: past the deadline first and longest-overdue at the
     * top of that, then what falls due soonest, then the lowest score.
     *
     * Asserted as one ordering rather than three, because the ordering
     * is the whole value of the panel - a worklist that puts a 69%
     * with no deadline above a letter three weeks past its date is a
     * worklist an officer learns to ignore.
     */
    public function test_the_worklist_is_ordered_by_how_pressing_each_claim_is(): void
    {
        $inspector = $this->inspector();
        $item      = $this->checklistItem();

        $letter = function (Inspection $i, string $deadline) use ($inspector) {
            Document::create([
                'type' => 'letter', 'status' => Document::ISSUED,
                'created_by' => $inspector->id, 'inspection_id' => $i->id,
                'district_id' => $inspector->district_id,
                'title' => 'Notice ' . fake()->unique()->numerify('###'),
                'deadline_date' => $deadline,
            ]);
        };

        /* Two past their deadline, twenty days and two days over. */
        $letter($this->inspection($this->premises('LONG OVERDUE', 'Kicukiro'), $inspector, 90),
                now()->subDays(20)->toDateString());
        $letter($this->inspection($this->premises('JUST OVERDUE', 'Kicukiro'), $inspector, 90),
                now()->subDays(2)->toDateString());

        /* One falling due inside the fortnight. */
        $letter($this->inspection($this->premises('DUE SOON', 'Kicukiro'), $inspector, 90),
                now()->addDays(4)->toDateString());

        /* And two with nothing scheduled, scored short. */
        $this->answer($this->inspection($this->premises('VERY LOW', 'Kicukiro'), $inspector, 20), $item, 'no');
        $this->answer($this->inspection($this->premises('FAIRLY LOW', 'Kicukiro'), $inspector, 65), $item, 'no');

        $list = $this->followUpSection(
            $this->actingAs($inspector)->get(route('dashboard'))->assertOk()->getContent()
        );

        $order = [];

        foreach (['LONG OVERDUE', 'JUST OVERDUE', 'DUE SOON', 'VERY LOW', 'FAIRLY LOW'] as $name) {
            $at = strpos($list, $name);
            $this->assertNotFalse($at, $name . ' is missing from the worklist.');
            $order[$name] = $at;
        }

        /* By where each name actually appears in the markup. */
        asort($order);

        $this->assertSame(
            ['LONG OVERDUE', 'JUST OVERDUE', 'DUE SOON', 'VERY LOW', 'FAIRLY LOW'],
            array_keys($order),
            'The worklist is not ordered by how pressing each claim is.',
        );

        /* And the card's own tally agrees with the list behind it,
           claim by claim. The chips are on the card rather than in the
           list, so they are asserted against the page. */
        $page = $this->actingAs($inspector)->get(route('dashboard'))->getContent();

        $this->assertStringContainsString('2 past deadline', $page);
        $this->assertStringContainsString('1 due now', $page);
        $this->assertStringContainsString('2 scored short', $page);
    }

    /* ==============================================================
       What I have done
       ============================================================== */

    /**
     * The board the page leads with counts finished work strictly: a
     * letter when it has been issued, a report when it has been
     * SEALED. A report sitting at approved is at its last review
     * stage, not finished - nothing is settled until the Director has
     * signed.
     */
    public function test_the_board_counts_letters_issued_and_reports_sealed(): void
    {
        $inspector = $this->inspector();
        $director  = $this->director();

        $doc = function (Inspection $i, string $type, string $status, array $extra = []) use ($inspector) {
            return Document::create(array_merge([
                'type' => $type, 'status' => $status, 'created_by' => $inspector->id,
                'inspection_id' => $i->id, 'district_id' => $inspector->district_id,
                'title' => ucfirst($type) . ' ' . fake()->unique()->numerify('###'),
            ], $extra));
        };

        /* Two letters finished, one still in review. */
        $doc($this->inspection($this->premises('L1', 'Kicukiro'), $inspector, 80), 'letter', Document::ISSUED);
        $doc($this->inspection($this->premises('L2', 'Kicukiro'), $inspector, 80), 'letter', Document::APPROVED);
        $doc($this->inspection($this->premises('L3', 'Kicukiro'), $inspector, 80), 'letter', Document::PENDING_DIRECTOR);

        /* One report sealed, one approved but NOT sealed - the second
           must not be counted as finished. */
        $doc($this->inspection($this->premises('R1', 'Kicukiro'), $inspector, 80), 'report', Document::APPROVED, [
            'sealed_at' => now(), 'sealed_by' => $director->id,
        ]);
        $doc($this->inspection($this->premises('R2', 'Kicukiro'), $inspector, 80), 'report', Document::APPROVED);

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Letters issued')
            ->assertSee('Reports sealed')
            ->getContent();

        $this->assertMatchesRegularExpression('/<span>Letters issued<\/span>\s*<b>2<\/b>/s', $html);
        $this->assertMatchesRegularExpression('/<span>Reports sealed<\/span>\s*<b>1<\/b>/s', $html);
    }

    /** Visits completed and premises covered are the board's own figures. */
    public function test_the_board_counts_completed_visits_and_premises_covered(): void
    {
        $inspector = $this->inspector();

        $twice = $this->premises('TWICE STATION', 'Kicukiro');
        $this->inspection($twice, $inspector, 60);

        Inspection::create([
            'entity_id' => $twice->id, 'type_code' => 'petrol',
            'inspection_date' => now()->toDateString(),
            'inspector_id' => $inspector->id, 'inspector_name' => $inspector->name,
            'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 75,
        ]);

        $this->inspection($this->premises('ONCE STATION', 'Kicukiro'), $inspector, 90);

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        /* Three visits, two premises - a premises seen twice is one
           premises covered, not two. */
        $this->assertMatchesRegularExpression('/<span>Inspections completed<\/span>\s*<b>3<\/b>/s', $html);
        $this->assertMatchesRegularExpression('/<span>Premises covered<\/span>\s*<b>2<\/b>/s', $html);
    }

    /* ==============================================================
       The plan
       ============================================================== */

    /**
     * The dashboard sums the plan; it no longer lists it.
     *
     * Every task held used to have a row of its own here. Listing them
     * cost a column's height on a screen that has to fit one window,
     * and the Work Plan already answers "what do I hold" far better
     * than a 300px column could. What the dashboard keeps is the part
     * an officer reads at a glance - how far along they are against
     * everything they hold - and a door to the rest.
     */
    public function test_the_dashboard_sums_the_plan_and_links_to_it_rather_than_listing_it(): void
    {
        $inspector = $this->inspector();
        $director  = $this->director();

        $later = Assignment::create([
            'type_code' => 'petrol', 'quantity' => 4, 'sharing' => Assignment::TEAM,
            'starts_on' => now()->addDays(5)->toDateString(),
            'due_on'    => now()->addDays(9)->toDateString(),
            'assigned_by' => $director->id, 'assigned_at' => now(),
            'district_id' => $director->district_id, 'status' => Assignment::ACTIVE,
        ]);
        $later->members()->attach($inspector->id);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            /* Nothing covers today, so no strip is drawn above the map. */
            ->assertDontSee("Today's task")
            /* But the plan is summed: four owed, none sealed. */
            ->assertSee('Where I stand')
            ->assertSee('0 of 4 sealed')
            /* And it is one click away. */
            ->assertSee(route('workplan'), false)
            /* A task that does not cover today appears nowhere else
               on this page - no row of its own, and no notice either.
               The summary above and the Work Plan behind it are the
               whole of what the dashboard says about it. */
            ->assertDontSee(route('assignment.show', $later), false)
            ->assertDontSee('Not started');
    }

    /**
     * Work held individually is one officer's own share, and only their
     * own sealed work counts toward it.
     *
     * Thirty stations split three ways is ten each. A bar that put the
     * whole team's sealed count against one holder's share would read
     * "25 of 10" - which is why Assignment::sealedFor() splits the way
     * progressFor() does, and why this asserts the share and not the
     * quantity.
     */
    public function test_an_individually_held_task_is_counted_against_this_officers_own_share(): void
    {
        $director = $this->director();

        $one   = $this->inspector();
        $two   = $this->inspector();
        $three = $this->inspector();

        $assignment = Assignment::create([
            'type_code' => 'petrol', 'quantity' => 30, 'sharing' => Assignment::INDIVIDUAL,
            'starts_on' => now()->subDays(2)->toDateString(),
            'due_on'    => now()->addDays(4)->toDateString(),
            'assigned_by' => $director->id, 'assigned_at' => now(),
            'district_id' => $director->district_id, 'status' => Assignment::ACTIVE,
        ]);
        $assignment->members()->attach([$one->id, $two->id, $three->id]);

        /* Two sealed reports, both the second officer's. The first
           officer has nothing, and must be told so. */
        foreach (['A', 'B'] as $n) {
            $inspection = $this->inspection($this->premises('SEALED ' . $n, 'Kicukiro'), $two, 90);

            Document::create([
                'type' => 'report', 'status' => Document::APPROVED,
                'created_by' => $two->id, 'inspection_id' => $inspection->id,
                'district_id' => $two->district_id, 'title' => 'Report ' . $n,
                'sealed_at' => now(), 'sealed_by' => $director->id,
            ]);
        }

        /* 30 across three holders is 10 each. */
        $this->actingAs($two)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('2 of 10')
            ->assertSee('2 of 10 sealed');

        $this->actingAs($one)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('0 of 10')
            ->assertDontSee('2 of 10');
    }

    /** With nothing assigned, the plan card says so rather than showing a nil figure. */
    public function test_an_officer_holding_no_tasks_is_told_so_plainly(): void
    {
        $this->actingAs($this->inspector())->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Where I stand')
            ->assertSee('No work plan has reached you yet')
            /* No plan means no plan panel at all, rather than an empty
               one taking a column's height from the panels below it. */
            ->assertDontSee('My work plan');
    }
}
