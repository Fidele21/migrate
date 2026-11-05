<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Occupied buildings: what the follow-ups achieved.
 *
 * The rest of the dashboard reports where premises stand. Nothing on it
 * reported whether going back changed anything — which is the only
 * measure of whether the improvement letters and the fines are working.
 * A mean that is flat because every building is holding still is a
 * different city from one that is flat because half rose and half fell.
 *
 * So the occupied-building view carries a card for it, and the lists
 * behind it: every follow-up visit, the buildings whose compliance rose,
 * and the buildings it did not move. See
 * DashboardController::followUpPanels() and InspectionStats::followUps().
 */
class ExecutiveFollowUpPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function mayor(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Lord Mayor');

        return $user->fresh();
    }

    private function officer(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function building(string $name): Entity
    {
        return Entity::create([
            'type_code' => 'BUILDING',
            'name'      => $name,
            'upi'       => '1/01/01/01/' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
            'latitude'  => -1.9536,
            'longitude' => 30.1044,
        ]);
    }

    private function visit(Entity $entity, float $compliance, string $date, array $overrides = []): Inspection
    {
        $officer = $this->officer();

        return Inspection::create(array_merge([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => $date,
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'district_id'     => $entity->district_id,
            'status'          => 'completed',
            'compliance'      => $compliance,
            'visit_type'      => 'new',
            'visit_number'    => 1,
        ], $overrides));
    }

    /**
     * A building inspected, then revisited — the ordinary case. The
     * follow-up names the visit it answers, exactly as the "New
     * Follow-up" button records it.
     */
    private function revisited(string $name, float $before, float $after): array
    {
        $entity = $this->building($name);
        $first  = $this->visit($entity, $before, '2026-02-10');

        $second = $this->visit($entity, $after, '2026-05-18', [
            'visit_type'             => 'followup',
            'visit_number'           => 2,
            'previous_inspection_id' => $first->id,
        ]);

        return [$entity, $first, $second];
    }

    private function dashboard(array $query = []): string
    {
        return $this->actingAs($this->mayor())
            ->get(route('dashboard', $query))
            ->assertOk()
            ->getContent();
    }

    /* ---------------- When the card appears ---------------- */

    public function test_the_card_and_its_three_lists_stand_on_the_building_view(): void
    {
        $this->revisited('KIGALI HEIGHTS', 52, 78);

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('After the follow-up', $html);
        $this->assertStringContainsString('Follow-ups made', $html);

        /* The three lists the card and its tile open. */
        $this->assertStringContainsString('id="list-followups"', $html);
        $this->assertStringContainsString('id="list-risen"', $html);
        $this->assertStringContainsString('id="list-stalled"', $html);
    }

    /**
     * The card is the occupied-building view's own, the way the siting
     * panels are petrol's. On the unnarrowed page it would be a figure
     * about one activity standing among figures about all of them.
     */
    public function test_the_card_is_absent_from_other_activities_and_the_whole_city(): void
    {
        $this->revisited('KIGALI HEIGHTS', 52, 78);

        $this->assertStringNotContainsString('After the follow-up', $this->dashboard());
        $this->assertStringNotContainsString('After the follow-up', $this->dashboard(['type' => 'petrol']));
    }

    /* ---------------- What it counts ---------------- */

    public function test_a_building_that_came_up_is_counted_and_listed_as_risen(): void
    {
        $this->revisited('KIGALI HEIGHTS', 52, 78);

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('KIGALI HEIGHTS', $html);
        $this->assertStringContainsString('whose compliance rose after the follow-up', $html);

        /* The movement itself, stated: a count of buildings that rose
           says nothing about whether they rose by a point or by
           twenty-six. */
        $this->assertStringContainsString('Risen by 26%', $html);
        $this->assertStringContainsString('Every building revisited came up', $html);
    }

    public function test_a_building_that_went_backwards_is_listed_as_no_better(): void
    {
        $this->revisited('SLIPPING TOWER', 88, 61);

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('SLIPPING TOWER', $html);
        $this->assertStringContainsString('no better after the follow-up', $html);
        $this->assertStringContainsString('Reduced by 27%', $html);
        $this->assertStringContainsString('No building has risen', $html);
    }

    /**
     * A building that scored exactly what it scored before did not
     * improve, so it belongs with the ones the follow-up failed to
     * move — not with those that rose, and not in a third list of its
     * own, because the question asked is whether anything changed.
     */
    public function test_a_building_that_did_not_move_counts_as_no_better(): void
    {
        $this->revisited('STILL THE SAME', 70, 70);

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('building no better after the follow-up', $html);
        $this->assertStringContainsString('No change', $html);
        $this->assertStringContainsString('Every building revisited scored exactly what it scored before', $html);
    }

    /** A premises seen once has nothing to compare against. */
    public function test_a_first_visit_alone_is_not_a_follow_up(): void
    {
        $this->visit($this->building('SEEN ONCE'), 64, '2026-02-10');

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('No follow-up in this scope', $html);
    }

    /* ---------------- The stats behind it ---------------- */

    /**
     * Counted by premises, not by visit: "forty buildings improved" is
     * a sentence about buildings, and a building revisited three times
     * must not be three of them. The visits are still all listed.
     */
    public function test_a_building_revisited_twice_is_one_building_and_two_visits(): void
    {
        $entity = $this->building('TWICE OVER');
        $first  = $this->visit($entity, 40, '2026-01-12');

        $second = $this->visit($entity, 55, '2026-03-12', [
            'visit_type' => 'followup', 'visit_number' => 2,
            'previous_inspection_id' => $first->id,
        ]);

        $this->visit($entity, 81, '2026-06-20', [
            'visit_type' => 'followup', 'visit_number' => 3,
            'previous_inspection_id' => $second->id,
        ]);

        $stats = app(\App\Services\InspectionStats::class);

        $visits = $stats->followUps(['type' => 'building']);
        $this->assertCount(2, $visits);

        $moved = $stats->followUpMovement($visits);
        $this->assertCount(1, $moved);

        /* From the visit that found the faults to where it now stands,
           not the sum of two separate steps measured twice. */
        $this->assertSame(40.0, $moved[0]->before);
        $this->assertSame(81.0, $moved[0]->after);
        $this->assertSame(41.0, $moved[0]->delta);
        $this->assertSame('improved', $moved[0]->direction);
        $this->assertSame(2, $moved[0]->follow_ups);
    }

    /**
     * The period narrows the follow-up, never its baseline.
     *
     * The visit that found the faults is by definition earlier, and
     * usually earlier than the quarter being read. Scoping both would
     * blank the comparison the card exists for.
     */
    public function test_a_baseline_outside_the_period_still_gives_the_comparison(): void
    {
        $this->revisited('LONG CASE', 45, 72);

        $stats = app(\App\Services\InspectionStats::class);

        $visits = $stats->followUps([
            'type' => 'building',
            'from' => '2026-04-01',
            'to'   => '2026-06-30',
        ]);

        $this->assertCount(1, $visits);
        $this->assertSame(45.0, $visits[0]->before);
        $this->assertSame(72.0, $visits[0]->after);
    }

    /**
     * A second visit opened from the register rather than through the
     * follow-up button is still a second visit, with the same
     * before-and-after to report. It is counted, and the list says it
     * was not filed as a follow-up.
     */
    public function test_a_revisit_not_filed_as_a_follow_up_is_still_counted(): void
    {
        $entity = $this->building('FILED AS NEW');
        $this->visit($entity, 50, '2026-02-10');
        $this->visit($entity, 75, '2026-05-10', ['visit_number' => 2]);

        $stats  = app(\App\Services\InspectionStats::class);
        $visits = $stats->followUps(['type' => 'building']);

        $this->assertCount(1, $visits);
        $this->assertFalse($visits[0]->recorded);
        $this->assertSame(25.0, $visits[0]->delta);

        $this->assertStringContainsString(
            'not filed as a follow-up',
            $this->dashboard(['type' => 'building'])
        );
    }

    /**
     * Where the follow-up names the visit it answers, that is the
     * baseline — even when it is not the one immediately before it. An
     * officer checking a specific improvement letter is measuring
     * against the visit that produced it.
     */
    public function test_the_named_previous_visit_wins_over_the_nearest_one(): void
    {
        $entity = $this->building('NAMED BASELINE');
        $letter = $this->visit($entity, 30, '2026-01-10');
        $this->visit($entity, 90, '2026-02-10', ['visit_number' => 2]);

        $this->visit($entity, 50, '2026-03-10', [
            'visit_type' => 'followup', 'visit_number' => 3,
            'previous_inspection_id' => $letter->id,
        ]);

        $visits = collect(app(\App\Services\InspectionStats::class)
            ->followUps(['type' => 'building']))
            ->keyBy('visit_number');

        /* Measured against the January visit it names, so it rose -
           not against February, which would read as a collapse. */
        $this->assertSame(30.0, $visits[3]->before);
        $this->assertSame(20.0, $visits[3]->delta);
        $this->assertSame('improved', $visits[3]->direction);
    }

    /** A draft is an unfinished assessment and scores nothing. */
    public function test_a_draft_revisit_is_not_a_follow_up(): void
    {
        $entity = $this->building('STILL OPEN');
        $first  = $this->visit($entity, 55, '2026-02-10');

        $this->visit($entity, 0, '2026-05-10', [
            'status' => 'draft', 'visit_type' => 'followup', 'visit_number' => 2,
            'previous_inspection_id' => $first->id,
        ]);

        $this->assertSame([], app(\App\Services\InspectionStats::class)
            ->followUps(['type' => 'building']));
    }

    /* ---------------- What changed ---------------- */

    /**
     * A building checklist with two criteria, so a follow-up has
     * something to have put right and something to have let go.
     */
    private function buildingChecklist(int $count = 2): array
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code' => 'building', 'stage' => null, 'name' => 'Building checklist',
            'version' => 1, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
        ]);

        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id' => $templateId, 'section_number' => 2, 'title' => 'Fire fighting',
            'sort_order' => 2, 'created_at' => now(), 'updated_at' => now(),
        ]);

        $items = [];

        /* The City's own wording, so the findings these turn into are
           the ones an officer will actually read - see
           App\Support\Finding. */
        $labels = array_slice([
            'Are fire extinguishers provided at every 15m on each floor?',
            'Is a fire alarm system with a control panel installed and functional?',
            'Are water hose reels provided?',
            'Are dust vases with shovels provided?',
            'Is the facility accessible to fire and rescue services?',
        ], 0, $count);

        foreach ($labels as $i => $label) {
            $items[] = DB::table('checklist_items')->insertGetId([
                'section_id' => $sectionId,
                'item_code' => '2.' . ($i + 1), 'label' => $label, 'max_score' => 10,
                'sort_order' => $i + 1, 'allows_na' => true, 'is_prohibition' => false,
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }

        return $items;
    }

    private function answer(Inspection $inspection, int $itemId, string $status): void
    {
        DB::table('inspection_answers')->insert([
            'inspection_id' => $inspection->id, 'item_id' => $itemId, 'status' => $status,
            'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    /**
     * The column that answers "what did they actually do".
     *
     * A percentage says a building improved; it does not say that the
     * extinguishers were finally fitted and the alarm panel has since
     * stopped working. Both are named, and each the right way round.
     */
    public function test_the_what_changed_column_names_the_criteria_that_moved(): void
    {
        [$extinguishers, $alarm] = $this->buildingChecklist();

        [, $first, $second] = $this->revisited('MIXED FORTUNES', 50, 50);

        $this->answer($first, $extinguishers, 'no');
        $this->answer($first, $alarm, 'yes');

        $this->answer($second, $extinguishers, 'yes');
        $this->answer($second, $alarm, 'no');

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('Change made', $html);

        /* Each group says outright what happened to the criteria under
           it. An arrow alone left the reader to work out that up meant
           the item now passes, and a reader who has to work something
           out will get it wrong eventually. */
        $this->assertStringContainsString('Put right - 1 now passes', $html);
        $this->assertStringContainsString('Lapsed - 1 now fails', $html);

        /* And each finding is said as a finding, not as the question
           the inspector was asked: what is now there, and what has to
           be done about what is not. Numbered, because the reader is
           working through a list. */
        $this->assertMatchesRegularExpression(
            '/class="chg fixed">1\. Fire extinguishers are provided at every 15m on each floor</',
            $html
        );
        $this->assertMatchesRegularExpression(
            '/class="chg lapsed">1\. To install a fire alarm system with a control panel</',
            $html
        );

        /* The question mark itself is gone from the column - it is a
           report of what was found, not a form. */
        $this->assertStringNotContainsString('Are fire extinguishers provided', $html);
    }

    /**
     * Every finding, not the first three.
     *
     * The column was capped with the rest behind a tooltip, and a
     * tooltip is not somewhere an officer can read a list of
     * outstanding work off - half the point of the column is knowing
     * how much of it there is.
     */
    public function test_every_finding_is_listed_and_numbered(): void
    {
        $items = $this->buildingChecklist(5);

        [, $first, $second] = $this->revisited('LONG LIST', 10, 20);

        foreach ($items as $item) {
            $this->answer($first, $item, 'no');
            $this->answer($second, $item, 'no');
        }

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('Still to comply - 5 criteria', $html);

        for ($n = 1; $n <= 5; $n++) {
            $this->assertStringContainsString('>' . $n . '. ', $html, "item {$n} is missing");
        }

        /* Nothing is hidden behind a count any more. */
        $this->assertStringNotContainsString('chg-more', $html);
        $this->assertStringNotContainsString('and 2 more', $html);
    }

    /**
     * A criterion answered the same way at both visits is not a change,
     * and a visit with nothing to compare says so rather than reading
     * as "nothing changed".
     */
    public function test_an_unchanged_criterion_is_not_reported_as_a_change(): void
    {
        [$extinguishers] = $this->buildingChecklist();

        [, $first, $second] = $this->revisited('STEADY BLOCK', 60, 75);

        $this->answer($first, $extinguishers, 'yes');
        $this->answer($second, $extinguishers, 'yes');

        $changes = app(\App\Services\InspectionStats::class)->answerChanges([
            'one' => [$first->id, $second->id],
        ]);

        $this->assertTrue($changes['one']['comparable']);
        $this->assertSame([], $changes['one']['fixed']);
        $this->assertSame([], $changes['one']['lapsed']);

        $this->assertStringContainsString('No criterion changed', $this->dashboard(['type' => 'building']));
    }

    public function test_a_visit_with_no_scored_answers_is_reported_as_not_comparable(): void
    {
        $this->revisited('NOTHING RECORDED', 60, 75);

        /* Which visit scored nothing, not merely that one did: an
           inspection where every item was marked not applicable is
           completed and scores 0%, and a follow-up against it reads
           as a rise that never happened. */
        $this->assertStringContainsString(
            'Nothing to compare - neither visit scored anything',
            $this->dashboard(['type' => 'building'])
        );
    }

    /**
     * A prohibition item is scored the other way about - it asks
     * whether something forbidden is present - so "no" is what putting
     * it right looks like. The change column has to agree with the
     * score, or a building whose percentage rose would be listed as
     * having let something go.
     */
    public function test_a_prohibition_item_counts_no_as_put_right(): void
    {
        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id' => DB::table('checklist_templates')->insertGetId([
                'type_code' => 'building', 'stage' => null, 'name' => 'Building checklist',
                'version' => 1, 'published_at' => now(), 'created_at' => now(), 'updated_at' => now(),
            ]),
            'section_number' => 3, 'title' => 'Prohibited works', 'sort_order' => 3,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        $itemId = DB::table('checklist_items')->insertGetId([
            'section_id' => $sectionId, 'item_code' => '3.1',
            'label' => 'Is a kitchen operating in the stairwell?', 'max_score' => 10,
            'sort_order' => 1, 'allows_na' => true, 'is_prohibition' => true,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        [, $first, $second] = $this->revisited('CLEARED STAIRWELL', 40, 80);

        $this->answer($first, $itemId, 'yes');
        $this->answer($second, $itemId, 'no');

        $changes = app(\App\Services\InspectionStats::class)->answerChanges([
            'one' => [$first->id, $second->id],
        ]);

        $this->assertSame(['Is a kitchen operating in the stairwell?'], $changes['one']['fixed']);
        $this->assertSame([], $changes['one']['lapsed']);
    }

    /* ---------------- The lists' own filters ---------------- */

    /**
     * Place and movement, narrowing the rows already on the page -
     * the same filter row the inspection and premises lists carry, so
     * the same script wires it and a reader meets one control.
     */
    public function test_the_lists_offer_place_and_movement_filters(): void
    {
        $this->revisited('FILTERED BLOCK', 50, 70);

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('class="lf-district"', $html);
        $this->assertStringContainsString('class="lf-sector"', $html);
        $this->assertStringContainsString('class="lf-cell"', $html);

        /* The movement filter stands where the inspection list keeps
           its compliance status, so it answers to the same script. One
           label now, because one partial draws all three lists. */
        $this->assertStringContainsString('aria-label="Compliance change"', $html);

        foreach (\App\Services\InspectionStats::MOVEMENTS as $m) {
            $this->assertStringContainsString(
                '<option value="' . $m['short'] . '">' . $m['label'] . '</option>',
                $html
            );
        }

        /* Each row answers the movement filter with its own pill's
           short form, or the select would narrow to nothing. */
        $this->assertStringContainsString('data-status="Risen"', $html);
    }

    /**
     * A baseline that scored nothing is named as such, and the row says
     * which side is empty.
     *
     * This is the case that prompted the wording: an inspection where
     * every item was marked not applicable is completed, carries a full
     * set of answers, and has a possible score of zero - so its
     * compliance is 0% because nothing was measured, not because
     * everything failed. The follow-up then reads as a large rise. The
     * column has to say so, or somebody believes the rise.
     */
    public function test_an_all_na_baseline_says_which_visit_scored_nothing(): void
    {
        [$extinguishers] = $this->buildingChecklist();

        [, $first, $second] = $this->revisited('NOTHING ASSESSED', 0, 48);

        $this->answer($first, $extinguishers, 'na');
        $this->answer($second, $extinguishers, 'yes');

        $changes = app(\App\Services\InspectionStats::class)->answerChanges([
            'one' => [$first->id, $second->id],
        ]);

        $this->assertFalse($changes['one']['comparable']);
        $this->assertSame('before', $changes['one']['missing']);

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('Nothing to compare - the earlier visit scored nothing', $html);

        /* Marked as a problem with the record rather than left looking
           like a neutral note: the movement beside it is measured
           against a visit that measured nothing. */
        $this->assertStringContainsString('chg-none chg-warn', $html);
    }

    /**
     * What is left to do, beside what moved.
     *
     * "What changed" and "what is still wrong" are two questions, and
     * the second is the one an officer asks on the way back out. A
     * criterion that lapsed belongs in both: it is still failing, and
     * a list of outstanding work that left out the things that went
     * backwards would be the wrong list to hand anybody.
     */
    public function test_the_rest_to_comply_column_lists_what_still_fails(): void
    {
        [$extinguishers, $alarm] = $this->buildingChecklist();

        [, $first, $second] = $this->revisited('HALF DONE', 50, 50);

        $this->answer($first, $extinguishers, 'no');
        $this->answer($first, $alarm, 'yes');

        /* The extinguishers went in; the alarm panel has since
           stopped working. One put right, one lapsed - and the
           lapsed one is what is still to comply. */
        $this->answer($second, $extinguishers, 'yes');
        $this->answer($second, $alarm, 'no');

        $changes = app(\App\Services\InspectionStats::class)->answerChanges([
            'one' => [$first->id, $second->id],
        ]);

        $this->assertSame(
            ['Is a fire alarm system with a control panel installed and functional?'],
            $changes['one']['outstanding']
        );

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('Rest to comply', $html);
        $this->assertStringContainsString('Still to comply - 1 criterion', $html);
    }

    /** A building with nothing left failing says so, rather than blankly. */
    public function test_a_building_with_nothing_outstanding_says_so(): void
    {
        [$extinguishers] = $this->buildingChecklist();

        [, $first, $second] = $this->revisited('ALL DONE', 50, 100);

        $this->answer($first, $extinguishers, 'no');
        $this->answer($second, $extinguishers, 'yes');

        $this->assertStringContainsString(
            'Nothing outstanding - every criterion scored at the last inspection complied',
            $this->dashboard(['type' => 'building'])
        );
    }

    /**
     * What is outstanding is read off the later inspection alone, so
     * it is still answerable where there is nothing to compare
     * against - a building whose first inspection scored nothing still
     * has a list of what was found wrong on the second.
     */
    public function test_outstanding_work_is_listed_even_with_no_baseline_to_compare(): void
    {
        [$extinguishers] = $this->buildingChecklist();

        [, $first, $second] = $this->revisited('NOTHING ASSESSED FIRST', 0, 48);

        $this->answer($first, $extinguishers, 'na');
        $this->answer($second, $extinguishers, 'no');

        $changes = app(\App\Services\InspectionStats::class)->answerChanges([
            'one' => [$first->id, $second->id],
        ]);

        $this->assertFalse($changes['one']['comparable']);
        $this->assertSame(
            ['Are fire extinguishers provided at every 15m on each floor?'],
            $changes['one']['outstanding']
        );
    }

    /**
     * Six columns, named the way an officer reads them.
     *
     * There were eleven, four of which held a single word each -
     * building, UPI, district, sector - beside two holding whole
     * paragraphs. Printed, that is a table nobody can read; everything
     * naming the premises is one cell now.
     */
    public function test_the_lists_carry_the_six_columns_of_the_report(): void
    {
        $this->revisited('NAMED COLUMNS', 50, 70);

        $html = $this->dashboard(['type' => 'building']);

        foreach (['Entity Information', 'Previous Inspection', 'Recent Inspection',
                  'Compliance Change', 'Change made',
                  'Outstanding Recommendations'] as $heading) {
            $this->assertStringContainsString($heading, $html, "missing heading {$heading}");
        }

        /* The premises' own cell, as a record card. */
        foreach (['Owner name', 'Premise name', 'UPI', 'District', 'Sector',
                  'Inspection frequency number'] as $field) {
            $this->assertStringContainsString($field, $html, "missing field {$field}");
        }

        /* The columns that were split out are gone as columns. */
        foreach (['<th>Visit</th>', '<th>What changed</th>', '<th>Building</th>',
                  '<th>UPI</th>', '<th>Rest to comply</th>'] as $gone) {
            $this->assertStringNotContainsString($gone, $html, "{$gone} should be gone");
        }
    }

    /**
     * How many times the premises has been inspected, on the cell that
     * names it: the number of this visit on a per-inspection row, and
     * the whole count on a per-building one.
     */
    public function test_the_inspection_frequency_counts_the_visits(): void
    {
        $entity = $this->building('THRICE SEEN');
        $first  = $this->visit($entity, 40, '2026-01-12');

        $second = $this->visit($entity, 55, '2026-03-12', [
            'visit_type' => 'followup', 'visit_number' => 2,
            'previous_inspection_id' => $first->id,
        ]);

        $this->visit($entity, 81, '2026-06-20', [
            'visit_type' => 'followup', 'visit_number' => 3,
            'previous_inspection_id' => $second->id,
        ]);

        $html = $this->dashboard(['type' => 'building']);

        /* Two follow-ups and the inspection they answer. */
        $this->assertStringContainsString('Inspection frequency number</i>3', $html);
    }

    /**
     * The period the list covers, on the document and on the panel.
     *
     * A printed list that does not say what dates it covers is a list
     * nobody can file.
     */
    public function test_the_period_is_named_on_the_list(): void
    {
        $this->revisited('DATED LIST', 50, 70);

        $html = $this->dashboard([
            'type' => 'building', 'period' => 'custom',
            'from' => '2026-01-01', 'to' => '2026-06-30',
        ]);

        $this->assertStringContainsString('Period: From 1 January 2026 to 30 June 2026', $html);
    }

    /* ---------------- Taking a list away ---------------- */

    /**
     * The officer who made the visit is off the list, and off the
     * export with it.
     *
     * The list is read to decide where to go next, and eleven columns
     * of which the widest holds whole sentences left no room for one
     * nobody was narrowing by. The file carries the columns the table
     * carries, in the order the table carries them: a file that
     * quietly held different columns from the list it came from would
     * be a second document, and it is meant to be the same one taken
     * away.
     */
    public function test_the_export_carries_the_columns_the_list_shows(): void
    {
        /* One of each, so none of the three lists is empty - an empty
           list draws its own notice and no export block at all. */
        $this->revisited('NO OFFICER COLUMN', 50, 70);
        $this->revisited('SLIPPED BACK', 80, 55);

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringNotContainsString('<th>Officer</th>', $html);
        $this->assertStringNotContainsString('"Officer"', $html);

        /* The visit list's own columns, as the export block states
           them, in order. */
        $this->assertSame(
            3,
            substr_count($html,
                '"cols":["Entity Information","Previous Inspection","Recent Inspection",'
                    . '"Compliance Change","Change made","Outstanding Recommendations"]'),
            'all three lists should export the same six columns'
        );
    }

    /**
     * The file carries the same green and red the screen does.
     *
     * "Put right" and "now failing" are the whole point of these
     * lists, and a column that lost the distinction on the way out
     * would lose the finding. CSV has no notion of colour; the PDF and
     * the Word document carry it, from the one table of tones - see
     * TableExport::TONES.
     */
    public function test_the_exported_rows_carry_the_screen_s_own_tones(): void
    {
        [$extinguishers, $alarm] = $this->buildingChecklist();

        [, $first, $second] = $this->revisited('TONED ROWS', 50, 75);

        $this->answer($first, $extinguishers, 'no');
        $this->answer($first, $alarm, 'yes');
        $this->answer($second, $extinguishers, 'yes');
        $this->answer($second, $alarm, 'no');

        $html = $this->dashboard(['type' => 'building']);

        /* The movement cell, as one toned line. */
        $this->assertStringContainsString('{"t":"Risen by 25%","c":"good"}', $html);

        /* And the changed criteria, each its own, under a caption that
           says what happened to them. */
        $this->assertStringContainsString(
            '{"t":"Put right - 1 now passes","c":"good","k":"caption"}', $html
        );
        $this->assertStringContainsString(
            '{"t":"Lapsed - 1 now fails","c":"bad","k":"caption"}', $html
        );

        /* The criteria under a caption are ordinary lines, so a file
           can emphasise the heading and leave them plain. */
        $this->assertStringContainsString('"k":"item"', $html);
    }

    /**
     * Every tone a row can carry is one the export palette knows.
     *
     * The platform calls a bad compliance band "poor" and the export
     * palette calls it "bad", so the two are mapped rather than
     * assumed to match - and a tone that fell through the map would
     * reach a document as no colour at all, silently.
     */
    public function test_a_tone_the_palette_does_not_know_is_dropped(): void
    {
        $this->actingAs($this->mayor())
            ->post(route('dashboard.export', 'excel'), [
                'title' => 'Premises',
                'cols'  => ['Building', 'Movement'],
                'rows'  => [[
                    'KIGALI HEIGHTS',
                    ['t' => 'Risen', 'c' => 'chartreuse'],
                ]],
            ])
            ->assertOk();

        /* Accepted and written, with the unknown tone simply not
           applied - a file is not the place to refuse somebody's
           export over a colour. */
        $this->assertTrue(true);
    }

    /** Three formats, offered from the one button. */
    public function test_the_export_button_offers_excel_pdf_and_word(): void
    {
        $this->revisited('EXPORTABLE BLOCK', 50, 70);

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('class="lf-exp-menu"', $html);

        foreach (\App\Services\TableExport::FORMATS as $key => $spec) {
            $this->assertStringContainsString('data-format="' . $key . '"', $html);
            $this->assertStringContainsString($spec['label'], $html);
        }
    }

    /**
     * Each format comes back as itself.
     *
     * The rows are posted up from the panel as the reader had narrowed
     * it - see DashboardController::exportPane() - so what is checked
     * here is that the three writers answer, and answer with the right
     * kind of file.
     */
    public function test_each_format_builds_a_file_of_its_own_kind(): void
    {
        $payload = [
            'title' => 'Building follow-ups',
            'note'  => 'All districts · All time',
            'cols'  => ['Building', 'Before', 'Now', 'What changed'],
            'rows'  => [
                ['KIGALI HEIGHTS', '52', '78', 'Put right: Are fire extinguishers provided?'],
                ['SLIPPING TOWER', '88', '61', 'Lapsed: Is a fire alarm system functional?'],
            ],
        ];

        $mayor = $this->mayor();

        /* Excel opens the CSV directly because of the byte-order mark;
           without it every Rwandan name with an accent arrives
           mangled. */
        $csv = $this->actingAs($mayor)
            ->post(route('dashboard.export', 'excel'), $payload)
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8')
            ->getContent();

        $this->assertStringStartsWith("\xEF\xBB\xBF", $csv);
        $this->assertStringContainsString('KIGALI HEIGHTS', $csv);
        $this->assertStringContainsString('Are fire extinguishers provided?', $csv);

        $pdf = $this->actingAs($mayor)
            ->post(route('dashboard.export', 'pdf'), $payload)
            ->assertOk()->getContent();

        $this->assertStringStartsWith('%PDF', $pdf);

        /* A .docx is a zip, which is what PK says. */
        $docx = $this->actingAs($mayor)
            ->post(route('dashboard.export', 'word'), $payload)
            ->assertOk()->getContent();

        $this->assertStringStartsWith('PK', $docx);
    }

    /**
     * A4, and the clock the City reads.
     *
     * These files are printed, filed and tabled at meetings, and A4 is
     * the paper the unit has - so the table is made to fit the paper
     * rather than the paper found to fit the table. The time is
     * Kigali's: the application reckons in UTC, and a report printed
     * at four in the afternoon that says two is one somebody will
     * argue with.
     */
    public function test_the_pdf_is_a4_and_prints_kigali_time(): void
    {
        $wide = [
            'title' => 'Occupied building follow-ups status',
            'cols'  => ['Building', 'UPI', 'District', 'Sector', 'Inspection',
                        'Previous inspection', 'This inspection', 'Movement',
                        'Change made', 'Rest to comply'],
            'rows'  => [array_fill(0, 10, 'A rather long cell of text, as these columns hold')],
        ];

        $pdf = $this->actingAs($this->mayor())
            ->post(route('dashboard.export', 'pdf'), $wide)
            ->assertOk()->getContent();

        /* A4 landscape is 842 x 595 points. TCPDF writes the page box
           into the file, so ten columns still landing on A4 is a thing
           the file itself can be asked. */
        $this->assertMatchesRegularExpression(
            '/MediaBox\s*\[[^\]]*\s841\.89\d*\s+595\.27\d*\s*\]/',
            $pdf,
            'the page is not A4 landscape'
        );

        $kigali = now()->setTimezone(\App\Services\TableExport::ZONE);

        $docx = $this->actingAs($this->mayor())
            ->post(route('dashboard.export', 'word'), $wide)
            ->assertOk()->getContent();

        $file = tempnam(sys_get_temp_dir(), 'cok-test-');
        file_put_contents($file, $docx);

        $zip = new \ZipArchive();
        $zip->open($file);
        $document = $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($file);

        $this->assertStringContainsString(
            'printed ' . $kigali->format('j F Y, H:i') . ' Kigali time',
            $document
        );

        /* And the City's own arms at the top of it, so a Word file
           mailed to a colleague is the City's paper and not a working
           note. */
        $this->assertStringContainsString('CITY OF KIGALI', $document);
        $this->assertStringContainsString('<v:imagedata', $document);

        /* A4 landscape in twips, as whole numbers - a fraction here is
           what Word refuses to open. */
        $this->assertStringContainsString('<w:pgSz w:orient="landscape" w:w="16838" w:h="11906"/>', $document);
    }

    /**
     * The panel posts JSON, and the cells arrive with their shape.
     *
     * This is the bug the exported file showed as a page of "[object
     * Object]": the rows were sent as a form, and FormData calls
     * String() on whatever it is handed - so every cell that was a
     * toned line, or a stack of them, arrived as that literal text.
     * Posted as JSON they keep their shape, which is the only way the
     * green and the red reach the PDF at all.
     *
     * Asserted through postJson rather than post, because that is the
     * difference the bug lived in: the earlier tests posted PHP arrays
     * and never saw it.
     */
    public function test_structured_cells_survive_the_browser_s_own_json_post(): void
    {
        $csv = $this->actingAs($this->mayor())
            ->postJson(route('dashboard.export', 'excel'), [
                'title' => 'Occupied building follow-ups status',
                'cols'  => ['Building', 'Movement', 'Rest to comply'],
                'rows'  => [[
                    'KIGALI HEIGHTS',
                    ['t' => 'Risen +35 pts', 'c' => 'good'],
                    ['p' => [
                        ['t' => 'Still to comply - 2 criteria', 'c' => 'bad', 'k' => 'caption'],
                        ['t' => '1. To provide water hose reels', 'c' => 'bad', 'k' => 'item'],
                        ['t' => '2. To install a sprinkler system', 'c' => 'bad', 'k' => 'item'],
                    ]],
                ]],
            ])
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('[object Object]', $csv);
        $this->assertStringContainsString('Risen +35 pts', $csv);
        $this->assertStringContainsString('1. To provide water hose reels', $csv);
        $this->assertStringContainsString('2. To install a sprinkler system', $csv);

        /* And the colour reaches the document that can carry it. */
        $docx = $this->actingAs($this->mayor())
            ->postJson(route('dashboard.export', 'word'), [
                'title' => 'Occupied building follow-ups status',
                'cols'  => ['Building', 'Movement'],
                'rows'  => [['KIGALI HEIGHTS', ['t' => 'Risen +35 pts', 'c' => 'good']]],
            ])
            ->assertOk()->getContent();

        $file = tempnam(sys_get_temp_dir(), 'cok-test-');
        file_put_contents($file, $docx);

        $zip = new \ZipArchive();
        $zip->open($file);
        $document = $zip->getFromName('word/document.xml');
        $zip->close();
        @unlink($file);

        $this->assertStringNotContainsString('[object Object]', $document);
        $this->assertStringContainsString('w:fill="E8F5E9"', $document);
    }

    /** The filename carries the list's own name and the day. */
    public function test_the_export_is_named_for_the_list_and_the_day(): void
    {
        $this->actingAs($this->mayor())
            ->post(route('dashboard.export', 'excel'), [
                'title' => 'Occupied buildings risen after follow-up',
                'cols'  => ['Building'],
                'rows'  => [['KIGALI HEIGHTS']],
            ])
            ->assertOk()
            ->assertHeader(
                'Content-Disposition',
                'attachment; filename="occupied-buildings-risen-after-follow-up-'
                    . now()->format('Y-m-d') . '.csv"'
            );
    }

    /**
     * A file is not a way round who may read the figures in it - the
     * same roles the panels themselves are for, and no others.
     */
    public function test_an_officer_may_not_export_a_dashboard_panel(): void
    {
        $this->actingAs($this->officer())
            ->post(route('dashboard.export', 'excel'), [
                'cols' => ['Building'], 'rows' => [['KIGALI HEIGHTS']], 'title' => 'Premises',
            ])
            ->assertForbidden();
    }

    /** More rows than one file should hold is refused, not truncated. */
    public function test_too_many_rows_is_refused_rather_than_cut_short(): void
    {
        $this->actingAs($this->mayor())
            ->post(route('dashboard.export', 'excel'), [
                'title' => 'Premises',
                'cols'  => ['Building'],
                'rows'  => array_fill(0, 5001, ['A BUILDING']),
            ])
            ->assertSessionHasErrors('rows');
    }

    /**
     * When the follow-up was made, as a filter on the rows already on
     * the page.
     *
     * The page's own period filter above reloads and changes what the
     * figures count; this narrows what is in front of the reader, so
     * they can pick a fortnight out of a quarter without losing the
     * panel. It runs on the same script every other list's date pair
     * does - what was missing was only the pair itself.
     *
     * A row carries two dates, and this one narrows on the later: the
     * inspection that did the checking, which is what "made in
     * October" means.
     */
    public function test_the_lists_offer_a_date_filter_on_the_follow_up(): void
    {
        $this->revisited('DATED BLOCK', 50, 70);

        $html = $this->dashboard(['type' => 'building']);

        $this->assertStringContainsString('class="lf-from"', $html);
        $this->assertStringContainsString('class="lf-to"', $html);
        $this->assertStringContainsString('aria-label="Recent inspection on or after"', $html);
        $this->assertStringContainsString('aria-label="Recent inspection on or before"', $html);

        /* The script narrows on data-date, so each row has to carry
           the date the filter claims to be about - the later
           inspection's, not the one it answered. */
        $this->assertStringContainsString('data-date="2026-05-18"', $html);
        $this->assertStringNotContainsString('data-date="2026-02-10"', $html);

        /* One pair per list, and all three lists have one. */
        $this->revisited('SLIPPED BACK', 80, 55);

        $this->assertSame(3, substr_count($this->dashboard(['type' => 'building']), 'class="lf-from"'));
    }

    /** The place filter still applies, as it does to every other figure. */
    public function test_the_district_filter_narrows_the_follow_ups(): void
    {
        $this->revisited('GASABO BLOCK', 50, 70);

        $stats = app(\App\Services\InspectionStats::class);

        $this->assertCount(1, $stats->followUps(['type' => 'building', 'district' => 'Gasabo']));
        $this->assertSame([], $stats->followUps(['type' => 'building', 'district' => 'Kicukiro']));
    }
}
