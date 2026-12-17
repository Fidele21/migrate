<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\DocumentSignature;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\DirectorMarks;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The Director's half of the handover.
 *
 * The moment a report leaves the inspection team - every officer who
 * attended having signed it, and the letter it travels with having gone
 * up too - the team's clock stops and the Director's starts. The review
 * is owed by one in the afternoon on the following day: in by then
 * scores 85, and every twenty-four hours after that costs 10.
 *
 * One o'clock is Kigali time and the columns it is compared against are
 * UTC, so the boundary these tests write is 11:00. Six in the evening,
 * where a handover is written at the hour the unit closes, is 16:00 for
 * the same reason. See DirectorMarks::deadlineFor().
 */
class DirectorMarksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /* ==============================================================
       The arithmetic, on its own
       ============================================================== */

    public function test_a_review_given_before_one_oclock_the_next_day_scores_eighty_five(): void
    {
        /* Handed up at six in the evening on the 12th (16:00 UTC);
           reviewed at half past nine the next morning. */
        $this->assertSame(0, DirectorMarks::periodsLate(
            Carbon::parse('2026-01-12 16:00:00'),
            Carbon::parse('2026-01-13 07:30:00'),
        ));

        $this->assertSame(85, DirectorMarks::mark(0));
    }

    public function test_the_hour_itself_is_still_on_time(): void
    {
        $this->assertSame(0, DirectorMarks::periodsLate(
            Carbon::parse('2026-01-12 16:00:00'),
            Carbon::parse('2026-01-13 11:00:00'),
        ));
    }

    public function test_half_an_hour_past_the_hour_is_a_whole_period_late(): void
    {
        /* Not a fraction of one. Ten is lost the moment one o'clock
           passes, exactly as the team loses ten the moment six in the
           evening does. */
        $this->assertSame(1, DirectorMarks::periodsLate(
            Carbon::parse('2026-01-12 16:00:00'),
            Carbon::parse('2026-01-13 11:30:00'),
        ));

        $this->assertSame(75, DirectorMarks::mark(1));
    }

    public function test_the_second_period_does_not_begin_until_the_following_one_oclock(): void
    {
        /* 10:59 the next morning is still inside the first twenty-four
           hours; 11:01 is into the second. */
        $this->assertSame(1, DirectorMarks::periodsLate(
            Carbon::parse('2026-01-12 16:00:00'),
            Carbon::parse('2026-01-14 10:59:00'),
        ));

        $this->assertSame(2, DirectorMarks::periodsLate(
            Carbon::parse('2026-01-12 16:00:00'),
            Carbon::parse('2026-01-14 11:01:00'),
        ));

        $this->assertSame(65, DirectorMarks::mark(2));
    }

    public function test_the_mark_never_falls_below_nothing(): void
    {
        $this->assertSame(5, DirectorMarks::mark(8));
        $this->assertSame(0, DirectorMarks::mark(9));
        $this->assertSame(0, DirectorMarks::mark(40));
    }

    public function test_the_hour_is_read_on_kigalis_clock_and_not_in_a_utc_column(): void
    {
        /* Handed up at half past nine on a Monday night in Kigali -
           19:30 UTC, which is already Tuesday nowhere but in a column.
           The review is owed by Tuesday lunchtime, not Wednesday's. */
        $due = DirectorMarks::deadlineFor(Carbon::parse('2026-01-12 19:30:00'));

        $this->assertSame('2026-01-13 11:00:00', $due->format('Y-m-d H:i:s'));
    }

    /* ==============================================================
       Read off real reports
       ============================================================== */

    public function test_a_report_sealed_the_next_morning_is_marked_eighty_five(): void
    {
        $director = $this->director();

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00',
            sealedAt:   '2026-01-13 07:30:00',
        );

        $mark = DirectorMarks::forDirector($director);

        $this->assertSame(1, $mark['reviewed']);
        $this->assertSame(1, $mark['onTime']);
        $this->assertSame(0, $mark['late']);
        $this->assertSame(85.0, $mark['pct']);
    }

    public function test_a_report_sealed_three_days_late_loses_ten_for_each_of_them(): void
    {
        $director = $this->director();

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00',
            /* Owed by the 13th at 11:00 UTC; given on the 16th at 09:00,
               which is two full twenty-four hour periods and part of a
               third. */
            sealedAt:   '2026-01-16 09:00:00',
        );

        $this->assertSame(55.0, DirectorMarks::forDirector($director)['pct']);
    }

    public function test_the_figure_is_the_mean_of_every_review_closed(): void
    {
        $director = $this->director();

        /* On time, and one period late. */
        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-13 07:30:00');
        $this->reviewedReport($director,
            handedUpAt: '2026-01-19 16:00:00', sealedAt: '2026-01-20 11:30:00');

        $mark = DirectorMarks::forDirector($director);

        $this->assertSame(2, $mark['reviewed']);
        $this->assertSame(1, $mark['onTime']);
        $this->assertSame(1, $mark['late']);
        $this->assertSame(80.0, $mark['pct']);
    }

    public function test_a_review_closed_by_an_officer_covering_the_desk_counts_for_the_desk(): void
    {
        /* The marking is the desk's, not one login's. An office is
           covered when its holder is away rather than suspended, and
           this is the case that was getting a Director no mean mark at
           all over a full queue: every seal on the district had been
           given by the officer covering for them. */
        $director = $this->director();
        $covering = $this->inspector('MUKAMANA Alphonsine');

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-13 07:30:00',
            signedBy: $covering);

        $mark = DirectorMarks::forDirector($director);

        $this->assertSame(1, $mark['reviewed']);
        $this->assertSame(85.0, $mark['pct']);
        $this->assertSame($covering->name, $mark['reviews']->first()['reviewer'],
            'Who gave the review is named on the row rather than deciding the whole figure.');
    }

    public function test_another_districts_desk_is_not_this_one(): void
    {
        $director = $this->director();

        $this->reviewedReport($this->director('Director Gasabo', 'GASABO'),
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-20 09:00:00');

        $mark = DirectorMarks::forDirector($director);

        $this->assertSame(0, $mark['reviewed']);
        $this->assertNull($mark['pct'],
            'A desk with no review of its own has no average, not a nought.');
    }

    /* ==============================================================
       What is not scored
       ============================================================== */

    public function test_a_report_not_yet_reviewed_is_counted_as_waiting_and_not_as_late(): void
    {
        $director = $this->director();

        /* Handed up a week ago and still unanswered. */
        Carbon::setTestNow('2026-01-20 09:00:00');

        $this->handedUpReport($director, '2026-01-12 16:00:00');

        $mark = DirectorMarks::forDirector($director);

        $this->assertSame(0, $mark['reviewed'],
            'An unreviewed report is not scored either way, favourable or not.');
        $this->assertNull($mark['pct']);
        $this->assertSame(1, $mark['waiting']);
        $this->assertSame(1, $mark['overdue']);

        Carbon::setTestNow();
    }

    public function test_a_report_still_inside_its_hour_is_waiting_but_not_overdue(): void
    {
        $director = $this->director();

        /* Handed up at six last night; it is now eight this morning and
           one o'clock has not come round. */
        Carbon::setTestNow('2026-01-13 06:00:00');

        $this->handedUpReport($director, '2026-01-12 16:00:00');

        $mark = DirectorMarks::forDirector($director);

        $this->assertSame(1, $mark['waiting']);
        $this->assertSame(0, $mark['overdue']);
        $this->assertSame('2026-01-13 11:00:00', $mark['dueNext']->format('Y-m-d H:i:s'));

        Carbon::setTestNow();
    }

    public function test_a_report_the_team_has_not_finished_has_not_arrived_at_all(): void
    {
        $director = $this->director();

        /* Signed by the team, but the letter it has to travel with is
           still being written - so it has not reached this desk, and
           there is nothing yet to time. */
        $inspection = $this->inspection($director);
        $report     = $this->report($inspection, 'pending_signatures');
        $this->teamSignature($report, $inspection->inspector, '2026-01-12 16:00:00');

        $mark = DirectorMarks::forDirector($director);

        $this->assertSame(0, $mark['waiting']);
        $this->assertSame(0, $mark['reviewed']);
    }

    public function test_a_report_in_another_district_is_not_on_this_desk(): void
    {
        $director = $this->director();

        $this->handedUpReport($this->director('Director Gasabo', 'GASABO'), '2026-01-12 16:00:00');

        $this->assertSame(0, DirectorMarks::forDirector($director)['waiting']);
    }

    /* ==============================================================
       The card, on the desk it belongs to
       ============================================================== */

    public function test_the_marking_card_is_on_the_directors_own_box(): void
    {
        $director = $this->director();

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-13 07:30:00');

        $this->actingAs($director)->get(route('mybox'))
            ->assertOk()
            ->assertSee('My review marking')
            ->assertSee('85%')
            ->assertSee('1 reviewed on time')
            ->assertSee(route('marking.mine'));
    }

    public function test_an_inspector_is_shown_no_marking_card(): void
    {
        /* The card is of the reviews an office closes on reports sent up
           to it. An Inspector closes none, and is marked on the Monitor
           screen for handing them up instead. */
        $this->actingAs($this->inspector())->get(route('mybox'))
            ->assertOk()
            ->assertDontSee('My review marking');
    }

    public function test_the_card_opens_every_review_behind_it(): void
    {
        $director = $this->director();

        $inspection = $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-16 09:00:00');

        $this->actingAs($director)->get(route('marking.mine'))
            ->assertOk()
            ->assertSee($inspection->entity->name)
            ->assertSee('55%')
            /* And who gave the review, which the desk reading makes
               worth naming on every row. */
            ->assertSee($director->name);
    }

    public function test_an_inspector_may_not_open_the_marking_screen(): void
    {
        $this->actingAs($this->inspector())->get(route('marking.mine'))->assertForbidden();
    }

    /* ==============================================================
       Monitored from above
       ============================================================== */

    public function test_the_monitor_screen_shows_a_senior_inspector_each_directors_marking(): void
    {
        $director = $this->director();

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-16 09:00:00');

        $this->actingAs($this->officer('Senior Inspector'))->get(route('staff.index'))
            ->assertOk()
            ->assertSee('Directors of Inspection')
            ->assertSee($director->name)
            ->assertSee('55%')
            ->assertSee(route('marking.show', $director));
    }

    public function test_a_chief_inspector_sees_the_same_panel(): void
    {
        $director = $this->director();

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-13 07:30:00');

        $this->actingAs($this->officer('Chief Inspector'))->get(route('staff.index'))
            ->assertOk()
            ->assertSee('Directors of Inspection')
            ->assertSee('85%');
    }

    public function test_a_director_reads_no_other_directors_marking_on_the_monitor_screen(): void
    {
        /* They are the ones marked. Their own is on their own desk, and
           another district's Director is a peer rather than a
           supervisor. The screen itself stays open to them, because the
           inspectors they supervise are on it. */
        $this->director('MUKAMANA Alphonsine');

        $this->actingAs($this->director())->get(route('staff.index'))
            ->assertOk()
            ->assertDontSee('Directors of Inspection');
    }

    public function test_a_senior_inspector_opens_one_directors_reviews_in_full(): void
    {
        $director = $this->director();

        $inspection = $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-16 09:00:00');

        $this->actingAs($this->officer('Senior Inspector'))
            ->get(route('marking.show', $director))
            ->assertOk()
            ->assertSee($director->name)
            ->assertSee($inspection->entity->name)
            ->assertSee('55%')
            /* Somebody else's marking, so the page is not in the first
               person and does not offer the signature. */
            ->assertDontSee('My review marking');
    }

    public function test_a_director_may_not_open_another_directors_marking(): void
    {
        $other = $this->director('MUKAMANA Alphonsine');

        $this->actingAs($this->director())->get(route('marking.show', $other))
            ->assertForbidden();
    }

    public function test_an_inspector_may_not_open_a_directors_marking(): void
    {
        $this->actingAs($this->inspector())
            ->get(route('marking.show', $this->director()))
            ->assertForbidden();
    }

    /* ==============================================================
       Every figure opens what it counted
       ============================================================== */

    public function test_the_monitor_panel_links_each_figure_to_its_own_set(): void
    {
        $director = $this->director();

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-13 07:30:00');
        $this->reviewedReport($director,
            handedUpAt: '2026-01-19 16:00:00', sealedAt: '2026-01-23 09:00:00');

        $page = $this->actingAs($this->officer('Senior Inspector'))->get(route('staff.index'))
            ->assertOk();

        foreach (['ontime', 'late'] as $set) {
            $page->assertSee(route('marking.show', [$director, 'set' => $set]), false);
        }
    }

    public function test_a_figure_standing_at_nothing_offers_no_link(): void
    {
        /* One review, given on time. Nothing is late, nothing is
           waiting - and a link to an empty table is worse than a figure
           that does not offer one. */
        $director = $this->director();

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-13 07:30:00');

        $this->actingAs($this->officer('Senior Inspector'))->get(route('staff.index'))
            ->assertOk()
            ->assertSee(route('marking.show', [$director, 'set' => 'ontime']), false)
            ->assertDontSee(route('marking.show', [$director, 'set' => 'late']), false)
            ->assertDontSee(route('marking.show', [$director, 'set' => 'waiting']), false);
    }

    public function test_the_late_set_shows_the_late_reviews_and_not_the_rest(): void
    {
        $director = $this->director();

        $onTime = $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-13 07:30:00');
        $late   = $this->reviewedReport($director,
            handedUpAt: '2026-01-19 16:00:00', sealedAt: '2026-01-23 09:00:00');

        $this->actingAs($this->officer('Senior Inspector'))
            ->get(route('marking.show', [$director, 'set' => 'late']))
            ->assertOk()
            ->assertSee('Reviewed late')
            ->assertSee($late->entity->name)
            ->assertDontSee($onTime->entity->name)
            ->assertSee('1 review closed late')
            /* The figures stay whole on a narrowed screen: the mean is
               still the mean of both reviews - 85 and 55 - and not of
               the one the table is showing. */
            ->assertSee('70%');
    }

    public function test_the_waiting_set_shows_what_is_owed_and_no_closed_reviews(): void
    {
        $director = $this->director();

        $closed  = $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-13 07:30:00');
        $waiting = $this->handedUpReport($director, '2026-01-19 16:00:00');

        $this->actingAs($this->officer('Senior Inspector'))
            ->get(route('marking.show', [$director, 'set' => 'waiting']))
            ->assertOk()
            ->assertSee($waiting->entity->name)
            ->assertDontSee($closed->entity->name);
    }

    public function test_an_unknown_set_is_read_as_the_whole_marking(): void
    {
        /* A stale bookmark should show the marking, not a page saying
           it could not. */
        $director = $this->director();

        $inspection = $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-13 07:30:00');

        $this->actingAs($this->officer('Senior Inspector'))
            ->get(route('marking.show', [$director, 'set' => 'nonsense']))
            ->assertOk()
            ->assertSee($inspection->entity->name)
            ->assertDontSee('Showing');
    }

    public function test_a_director_reaches_each_set_from_their_own_card_and_tiles(): void
    {
        $director = $this->director();

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-23 09:00:00');

        /* The card on their own desk, counting the same way a Senior
           Inspector's row counts, and opening the same sets. */
        $this->actingAs($director)->get(route('mybox'))
            ->assertOk()
            ->assertSee(route('marking.mine', ['set' => 'late']), false);

        /* And the tiles on the marking screen itself. */
        $this->actingAs($director)->get(route('marking.mine'))
            ->assertOk()
            ->assertSee(route('marking.mine', ['set' => 'ontime']), false)
            ->assertSee(route('marking.mine', ['set' => 'overdue']), false);
    }

    public function test_a_narrowed_screen_says_which_figure_it_is_showing(): void
    {
        $director = $this->director();

        $this->reviewedReport($director,
            handedUpAt: '2026-01-12 16:00:00', sealedAt: '2026-01-23 09:00:00');

        $this->actingAs($director)->get(route('marking.mine', ['set' => 'late']))
            ->assertOk()
            ->assertSee('Showing')
            ->assertSee('Show the whole marking');
    }

    /* ==============================================================
       Fixtures
       ============================================================== */

    private function director(string $name = 'Director Kicukiro', string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'name' => $name, 'is_active' => true,
            'position' => 'Director of Inspection Unit',
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Director of Inspection');

        return $user->fresh();
    }

    /**
     * An officer of one of the city-wide oversight ranks.
     *
     * City-wide, which is what those offices are: district_id null, so
     * they read every district's Director rather than one.
     */
    private function officer(string $role): User
    {
        $user = User::factory()->create([
            'name' => $role . ' ' . fake()->unique()->numberBetween(10, 9999),
            'is_active' => true, 'district_id' => null,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function inspector(string $name = 'UWIKUNDA Idesbald', string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'name' => $name, 'is_active' => true,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    /**
     * A completed inspection in the Director's district, scoring 70.
     *
     * Seventy is not compliant, so a letter is required on it - see
     * Inspection::letterIsRequired() - which is the ordinary case and
     * the one where the handover is the later of the signatures and the
     * letter.
     */
    private function inspection(User $director): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Kicukiro',
        ]);

        $inspector = $this->inspector('RECORDER ' . fake()->unique()->numberBetween(10, 9999));

        return Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => '2026-01-10', 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $director->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);
    }

    private function report(Inspection $inspection, string $signatureStage): Document
    {
        $report = Document::create([
            'type' => 'report', 'inspection_id' => $inspection->id,
            'status' => Document::DRAFT, 'district_id' => $inspection->district_id,
            'title' => $inspection->entity->name, 'created_by' => $inspection->inspector_id,
        ]);

        $report->forceFill(['signature_stage' => $signatureStage])->save();

        return $report;
    }

    /** One officer's signature as a member of the inspection team. */
    private function teamSignature(Document $report, User $officer, string $signedAt): DocumentSignature
    {
        return DocumentSignature::create([
            'document_id'  => $report->id,
            'signer_id'    => $officer->id,
            'signer_role'  => 'Inspector',
            'signer_name'  => $officer->name,
            'stage'        => Document::STAGE_INSPECTOR,
            'content_hash' => $report->computeHash(),
            'signed_at'    => $signedAt,
        ]);
    }

    /**
     * A report handed up to the Director and not yet answered: signed by
     * the team, and the letter it travels with sent up with it.
     */
    private function handedUpReport(User $director, string $handedUpAt): Inspection
    {
        $inspection = $this->inspection($director);
        $report     = $this->report($inspection, 'pending_signatures');

        /* Signed by the officer who recorded it. No team is linked, so
           the recorder stands in for the team and is the one signature
           outstanding - see Document::outstandingSignerIds(). */
        $this->teamSignature($report, $inspection->inspector, $handedUpAt);

        /* The letter, sent up at the same moment - the ordinary case.
           submitted_at is what the workflow writes the first time a
           letter leaves its drafter; see Document::reachedDirectorAt(). */
        $letter = Document::create([
            'type' => 'letter', 'inspection_id' => $inspection->id,
            'status' => Document::PENDING_DIRECTOR,
            'district_id' => $inspection->district_id,
            'title' => 'Letter', 'created_by' => $inspection->inspector_id,
        ]);
        $letter->forceFill(['submitted_at' => $handedUpAt])->save();

        return $inspection->fresh();
    }

    /**
     * The whole of one review: handed up, and closed by this Director's
     * own approval signature, which on an ordinary report is the seal.
     */
    private function reviewedReport(
        User $director, string $handedUpAt, string $sealedAt, ?User $signedBy = null
    ): Inspection {
        $inspection = $this->handedUpReport($director, $handedUpAt);
        $report     = $inspection->documents()->where('type', 'report')->first();

        /* Whoever actually held the pen. The desk is the district's
           either way; the signature says who was covering it. */
        $signer = $signedBy ?: $director;

        DocumentSignature::create([
            'document_id'  => $report->id,
            'signer_id'    => $signer->id,
            'signer_role'  => 'Director of Inspection',
            'signer_name'  => $signer->name,
            'stage'        => Document::STAGE_DIRECTOR,
            'content_hash' => $report->computeHash(),
            'signed_at'    => $sealedAt,
        ]);

        $report->forceFill([
            'status'          => Document::APPROVED,
            'signature_stage' => 'signed',
            'sealed_at'       => $sealedAt,
            'approved_at'     => $sealedAt,
        ])->save();

        return $inspection->fresh();
    }
}
