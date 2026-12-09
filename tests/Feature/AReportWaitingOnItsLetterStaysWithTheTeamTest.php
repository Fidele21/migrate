<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\DocumentSignature;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A report waiting on its letter is not the Director's work yet.
 *
 * It used to be listed as theirs. Sixty-four reports sat in one
 * Director's signature queue, every one of them marked "waiting on its
 * letter" - rows they could open, read and close again, because the
 * seal is refused until the letter answering the report arrives
 * (Inspection::sealRefusal()). A queue of work somebody cannot do is
 * not a queue, and the one real consequence was that the officers who
 * could do something about it - write the letter - saw nothing at all.
 *
 * So the report stays where the outstanding work is. It is no longer
 * offered to whoever would seal it, and it appears instead on the desk
 * of the officers who conducted the visit, under "waiting on their
 * letters", with the letter to draft or finish.
 *
 * The distinction this rests on is between two questions that used to
 * be one:
 *
 *   Document::signatureOwedBy() - whose signature this stage belongs
 *   to. Unchanged, and still what the signing screen reads, so a
 *   Director who opens the report is told the letter is outstanding
 *   rather than that they are not among those who must sign it
 *
 *   Document::awaitingSignatureFrom() - whether that signature can be
 *   given today. This is what every queue reads, and it is the one
 *   that now says no
 *
 * Only the sealing signature is withheld. A report waiting on its
 * letter is still awaiting every team signature outstanding on it -
 * those are precisely what the letter is waiting for.
 */
class AReportWaitingOnItsLetterStaysWithTheTeamTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(string $role = 'Inspector'): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /**
     * @param  array<int, User>  $team
     * @param  array<int, string>|null  $decision
     */
    private function inspection(
        array $team,
        ?array $decision = null,
        ?bool $letterRequired = null,
        float $compliance = 64,
    ): Inspection {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Gasabo', 'sector' => 'Remera',
        ]);

        $lead = $team[0];

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->subDay()->toDateString(),
            'inspector_id'    => $lead->id,
            'inspector_name'  => $lead->name,
            'district_id'     => $lead->district_id,
            'status'          => 'completed',
            'compliance'      => $compliance,
            'decision'        => $decision,
            'letter_required' => $letterRequired,
        ]);

        foreach ($team as $i => $member) {
            DB::table('inspection_team')->insert([
                'inspection_id' => $inspection->id,
                'user_id'       => $member->id,
                'name'          => $member->name,
                'is_lead'       => $i === 0,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        return $inspection->fresh();
    }

    private function report(Inspection $inspection): Document
    {
        return Document::create([
            'type'            => 'report',
            'inspection_id'   => $inspection->id,
            'district_id'     => $inspection->district_id,
            'title'           => 'Inspection report',
            'body_html'       => '<p>Findings</p>',
            'created_by'      => $inspection->inspector_id,
            'status'          => Document::DRAFT,
            'signature_stage' => 'pending_signatures',
        ])->fresh();
    }

    private function signedBy(Document $report, User ...$officers): void
    {
        foreach ($officers as $officer) {
            DocumentSignature::create([
                'document_id'  => $report->id,
                'signer_id'    => $officer->id,
                'signer_name'  => $officer->name,
                'signer_role'  => $officer->position,
                'stage'        => Document::STAGE_INSPECTOR,
                'content_hash' => $report->computeHash(),
                'signed_at'    => now(),
            ]);
        }
    }

    private function letter(Inspection $inspection, User $drafter, string $status = Document::DRAFT): Document
    {
        return Document::create([
            'type'              => 'letter',
            'letter_type'       => 'enforcement',
            'inspection_id'     => $inspection->id,
            'district_id'       => $inspection->district_id,
            'title'             => $inspection->entity->name,
            'subject'           => 'Corrective action required',
            'letter_body'       => 'The premises must correct the matters listed below.',
            'status'            => $status,
            'created_by'        => $drafter->id,
            'current_holder_id' => $drafter->id,
        ])->fresh();
    }

    /* ==============================================================
       The Director is not offered it
       ============================================================== */

    public function test_a_report_waiting_on_its_letter_is_not_awaiting_the_director(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $report = $report->fresh();

        $this->assertNotNull($inspection->fresh()->sealRefusal(),
            'the letter has not been written');

        /* Whose signature it is has not changed - the signing screen
           still needs that, so it can say what is outstanding. */
        $this->assertSame(Document::STAGE_DIRECTOR, $report->signatureOwedBy($director));

        /* But it is not work they can do, so no queue offers it. */
        $this->assertFalse($report->awaitingSignatureFrom($director));
    }

    /** And it leaves their My Box with it. */
    public function test_it_is_not_listed_in_the_directors_box(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringNotContainsString($inspection->entity->name, $body,
            'the Director has nothing to do on it until the letter arrives');
    }

    /** The letter arriving is what puts it on their desk. */
    public function test_the_letter_reaching_the_director_restores_it(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        $this->assertNull($inspection->fresh()->sealRefusal());
        $this->assertTrue($report->fresh()->awaitingSignatureFrom($director));

        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString($inspection->entity->name, $body);
    }

    /**
     * A draft letter is not an arrival.
     *
     * It is still in the inspector's hands, which is exactly the state
     * the report is being held for.
     */
    public function test_a_letter_still_in_draft_does_not_restore_it(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);
        $this->letter($inspection, $one, Document::DRAFT);

        $this->assertFalse($report->fresh()->awaitingSignatureFrom($director));
    }

    /* ==============================================================
       Only the seal is withheld
       ============================================================== */

    /**
     * The team's own signatures are still owed and still offered.
     *
     * Withholding those would be the wrong fix entirely: the letter is
     * waiting on them, so hiding them would stop the very thing that
     * unblocks the report.
     */
    public function test_the_team_is_still_asked_to_sign(): void
    {
        $one = $this->officer();
        $two = $this->officer();

        $inspection = $this->inspection([$one, $two]);
        $report     = $this->report($inspection);

        $this->assertNotNull($inspection->sealRefusal());

        $this->assertTrue($report->awaitingSignatureFrom($one));
        $this->assertTrue($report->awaitingSignatureFrom($two));
    }

    /** A compliant report owes no letter, so nothing is withheld from the Director. */
    public function test_a_compliant_report_still_reaches_the_director(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one], [Inspection::DECISION_COMPLIANT], null, 99);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $this->assertNull($inspection->sealRefusal());
        $this->assertTrue($report->fresh()->awaitingSignatureFrom($director));
    }

    /** And nor does one the team decided needs no letter. */
    public function test_a_waived_letter_sends_the_report_straight_to_the_director(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one], [Inspection::DECISION_INCOMPLIANT], false);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $this->assertTrue($report->fresh()->awaitingSignatureFrom($director));

        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString($inspection->entity->name, $body);
    }

    /* ==============================================================
       It sits with the team instead
       ============================================================== */

    public function test_the_team_sees_the_report_waiting_on_its_letter(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('waiting on its letter', $body);
        $this->assertStringContainsString('Not yet drafted', $body);
        $this->assertStringContainsString($inspection->entity->name, $body);
    }

    /** With a letter already started, the row leads to it rather than offering a second. */
    public function test_a_started_letter_is_offered_to_be_finished(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);
        $pending = $this->letter($inspection, $one, Document::DRAFT);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('Drafted, not submitted', $body);
        $this->assertStringContainsString(route('letter.show', $pending), $body);
    }

    /** A letter sent back says so, because that is a different thing to do. */
    public function test_a_returned_letter_says_so(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);
        $this->letter($inspection, $one, Document::RETURNED);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('Returned for revision', $body);
    }

    /**
     * Nothing is listed until the team has finished signing.
     *
     * The letter cannot be drafted before then
     * (Inspection::letterMayBeDraftedBy()), so listing it as outstanding
     * work would be listing something nobody can start - the same fault
     * being fixed at the Director's end.
     */
    public function test_nothing_is_listed_while_the_team_is_still_signing(): void
    {
        $one = $this->officer();
        $two = $this->officer();

        $inspection = $this->inspection([$one, $two]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringNotContainsString('waiting on its letter', $body);
    }

    /** And once the letter is submitted the team's row goes with it. */
    public function test_the_row_clears_when_the_letter_is_submitted(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);
        $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringNotContainsString('waiting on its letter', $body);
    }

    /** It is the team's list, not the district's - a Director is not given all of them. */
    public function test_the_director_is_not_given_the_whole_districts_letters(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringNotContainsString('waiting on its letter', $body);
    }

    /* ==============================================================
       The report and its letter are read together
       ============================================================== */

    /**
     * One row, both documents.
     *
     * A report that is not compliant is sealed with the letter
     * answering it in front of the Director - that is the rule the seal
     * rests on - and yet the report was listed under "awaiting your
     * signature" while its letter sat further down the page under
     * "awaiting your action", with nothing saying they belonged
     * together. A Director checking one against the other had to find
     * the second by hand.
     */
    public function test_the_report_names_the_letter_it_is_sealed_with(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $letter = $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('Attached', $body);

        /* And the row opens the screen that shows the two side by side
           rather than the report alone - see
           LetterWorkflowController::review(). */
        $this->assertStringContainsString(route('letter.review', $letter), $body);
        $this->assertStringContainsString('Review both', $body);
    }

    /** And it is listed once, not once as a report and again as a letter. */
    public function test_the_paired_letter_is_not_listed_twice(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);
        $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();

        /* The review table renders only if something is left in it.
           With the one letter paired away, there is not. */
        $this->assertStringNotContainsString('Awaiting your action', $body,
            'the letter moved into the pair, so the review queue is empty');
    }

    /**
     * A report owing no letter says so rather than saying nothing.
     *
     * Silence on that line would read as a letter the screen had failed
     * to find, which is the one thing a Director must not have to
     * wonder about before sealing.
     */
    public function test_a_waived_report_says_no_letter_is_owed(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one], [Inspection::DECISION_INCOMPLIANT], false);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('team decided none is needed', $body);
    }

    /* ==============================================================
       The page reads in the order the work is urgent
       ============================================================== */

    /**
     * Title, then filter, then the work.
     *
     * The three panels of outstanding work used to print above the
     * page's own title, so an officer landed halfway down their own
     * desk, and the filter that narrows every section sat underneath
     * the sections it narrows.
     */
    public function test_the_page_leads_with_its_title_and_filter(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $title  = strpos($body, 'page-head');
        $filter = strpos($body, 'id="fpanel"');
        $work   = strpos($body, 'id="letters-owed"');

        $this->assertNotFalse($title);
        $this->assertNotFalse($filter);
        $this->assertNotFalse($work);

        $this->assertLessThan($filter, $title, 'the title comes before the filter');
        $this->assertLessThan($work, $filter, 'the filter comes before what it narrows');
    }

    /**
     * And nothing that needs no action outranks something that does.
     *
     * A Director with a report to sign and an inspection of their own
     * part-filled meets the signature first: somebody else is waiting
     * on the one and nobody at all on the other.
     */
    public function test_work_that_blocks_others_comes_first(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);
        $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        /* Something of the Director's own, which blocks nobody. */
        $this->inspection([$director])->forceFill(['status' => 'draft'])->save();

        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();

        $signing = strpos($body, 'id="to-sign"');
        $drafts  = strpos($body, 'id="drafts"');

        $this->assertNotFalse($signing);
        $this->assertNotFalse($drafts);
        $this->assertLessThan($drafts, $signing,
            'a signature somebody is waiting on outranks your own unfinished draft');
    }

    /** The team's own page puts the letters they owe above their drafts. */
    public function test_a_letter_owed_outranks_the_officers_own_drafts(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $this->inspection([$one])->forceFill(['status' => 'draft'])->save();

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertLessThan(
            strpos($body, 'id="drafts"'),
            strpos($body, 'id="letters-owed"')
        );
    }

    /**
     * A box with only a letter to write is not an empty box.
     *
     * The emptiness test counted three of the page's sections and there
     * are now five, so this officer was told their box was empty
     * directly above the panel listing their work.
     */
    public function test_a_letter_owed_is_not_an_empty_box(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringNotContainsString('Your box is empty', $body);
    }

    /* ==============================================================
       Longest waiting first, by inspection type
       ============================================================== */

    /**
     * The oldest case leads, and the figure saying so is on the row.
     *
     * A queue in no particular order asks the reader to find the oldest
     * case themselves, which is the whole reason the queue exists. And
     * the elapsed figure has to be printed or the order looks
     * arbitrary: a reader who cannot see why one row sits above another
     * reads the list as unsorted.
     */
    public function test_the_longest_wait_leads_and_is_shown(): void
    {
        $one = $this->officer();

        $old = $this->inspection([$one]);
        $this->signedBy($this->report($old), $one);
        DocumentSignature::where('document_id', $old->report()->id)
            ->update(['signed_at' => now()->subDays(20)]);

        $recent = $this->inspection([$one]);
        $this->signedBy($this->report($recent), $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertLessThan(
            strpos($body, $recent->entity->name),
            strpos($body, $old->entity->name),
            'twenty days outstanding outranks one signed just now'
        );

        $this->assertStringContainsString('20 days', $body);
    }

    /**
     * A long wait is marked as one.
     *
     * The colour is what turns the figure into a judgement: a fortnight
     * on one desk is not the same fact as an afternoon, and the reader
     * should not have to do that arithmetic.
     */
    public function test_a_long_wait_is_flagged(): void
    {
        $one = $this->officer();

        $late = $this->inspection([$one]);
        $this->signedBy($this->report($late), $one);
        DocumentSignature::where('document_id', $late->report()->id)
            ->update(['signed_at' => now()->subDays(30)]);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/class="wait late"/', $body);
    }

    /** And a fresh one is not. */
    public function test_a_short_wait_is_not_flagged(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $this->signedBy($this->report($inspection), $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('class="wait fresh"', $body);
        $this->assertStringNotContainsString('class="wait late"', $body);
    }

    /**
     * Rows are banded by inspection type.
     *
     * The work is not interchangeable - a petrol station and a building
     * are read against different checklists - and an officer going down
     * a queue does it one kind at a time.
     */
    public function test_rows_are_grouped_by_inspection_type(): void
    {
        $one = $this->officer();

        $building = $this->inspection([$one]);
        $this->signedBy($this->report($building), $one);

        $petrol = $this->inspection([$one]);
        $petrol->forceFill(['type_code' => 'petrol'])->save();
        $this->signedBy($this->report($petrol), $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        /* A band per type, each naming the type and counting its rows. */
        $this->assertSame(2, substr_count($body, 'tr class="grp"'),
            'one band per inspection type in the queue');
    }

    /**
     * And the band holding the oldest row leads the table.
     *
     * Ordering groups by name or by size would bury a month-old case
     * behind a larger pile of fresh ones.
     */
    public function test_the_group_holding_the_oldest_row_leads(): void
    {
        $one = $this->officer();

        /* A building inspection signed just now... */
        $building = $this->inspection([$one]);
        $this->signedBy($this->report($building), $one);

        /* ...and a petrol one outstanding for a month. */
        $petrol = $this->inspection([$one]);
        $petrol->forceFill(['type_code' => 'petrol'])->save();
        $this->signedBy($this->report($petrol), $one);
        DocumentSignature::where('document_id', $petrol->report()->id)
            ->update(['signed_at' => now()->subDays(30)]);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertLessThan(
            strpos($body, $building->entity->name),
            strpos($body, $petrol->entity->name),
            'the band with the month-old row comes first'
        );
    }

    /** The heading counts rows, not the inspection types they fall under. */
    public function test_the_heading_counts_rows_not_groups(): void
    {
        $one = $this->officer();

        foreach (['building', 'petrol', 'building'] as $code) {
            $i = $this->inspection([$one]);
            $i->forceFill(['type_code' => $code])->save();
            $this->signedBy($this->report($i), $one);
        }

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        /* Stripped and collapsed, because the heading is laid out over
           several lines of template and its count and noun are wrapped
           so the picker can recount them live. The assertion is about
           the words a reader sees, not the markup carrying them. */
        $flat = preg_replace('/\s+/', ' ', strip_tags($body));

        $this->assertStringContainsString('3 reports waiting on their letters', $flat);
        $this->assertSame(2, substr_count($body, 'tr class="grp"'),
            'three rows, falling under two inspection types');
    }

    /* ==============================================================
       How a queue names and marks the work
       ============================================================== */

    /**
     * A construction visit bands by its stage, not by its code.
     *
     * "Ongoing Construction" covers two visits with almost nothing in
     * common: superstructure is the ongoing inspection proper, works
     * standing above ground and answerable by a letter; substructure is
     * the foundation inspection, buried and finished before
     * superstructure begins and never answered by a letter at all.
     * Banding them together put two kinds of work in one pile.
     */
    public function test_a_construction_visit_bands_by_its_stage(): void
    {
        $this->assertSame(
            'Foundation Inspection',
            Inspection::categoryLabelFor('construction', 'substructure')
        );

        $this->assertSame(
            'Ongoing Inspection',
            Inspection::categoryLabelFor('construction', 'superstructure')
        );

        /* Case and padding are the form's, not the rule's. */
        $this->assertSame(
            'Foundation Inspection',
            Inspection::categoryLabelFor('construction', ' Substructure ')
        );
    }

    /** Every other category keeps the name the unit gives it. */
    public function test_other_categories_keep_their_own_name(): void
    {
        $this->assertSame('Desk Review', Inspection::categoryLabelFor('desk_review'));
        $this->assertSame('Other', Inspection::categoryLabelFor(null));
    }

    /**
     * And the band in My Box uses it.
     *
     * Asked of the signature queue rather than the letters one, because
     * a foundation visit is never answered by a letter at all
     * (Inspection::letterNeverApplies()) and so can never appear there.
     * Both reports are open for signature and neither officer has
     * signed, which is what puts them in front of the team.
     */
    public function test_the_queue_bands_a_foundation_visit_by_name(): void
    {
        $one = $this->officer();

        $foundation = $this->inspection([$one]);
        $foundation->forceFill([
            'type_code' => 'construction', 'stage' => 'substructure',
        ])->save();
        $this->report($foundation);

        $ongoing = $this->inspection([$one]);
        $ongoing->forceFill([
            'type_code' => 'construction', 'stage' => 'superstructure',
        ])->save();
        $this->report($ongoing);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('Foundation Inspection', $body);
        $this->assertStringContainsString('Ongoing Inspection', $body);
        $this->assertSame(2, substr_count($body, 'tr class="grp"'),
            'the two stages are two bands, not one');
    }

    /**
     * No percentage on an inspection where a percentage is not a grade.
     *
     * A desk review reads an application against a checklist of what
     * the file must contain, and a construction visit checks works in
     * progress against the permit. Printing either as a mark invites a
     * comparison that does not hold.
     */
    public function test_a_percentage_is_not_shown_where_it_is_not_a_grade(): void
    {
        $this->assertFalse(Inspection::scoreIsMeaningfulFor('desk_review'));
        $this->assertFalse(Inspection::scoreIsMeaningfulFor('construction'));
        $this->assertTrue(Inspection::scoreIsMeaningfulFor('building'));
        $this->assertTrue(Inspection::scoreIsMeaningfulFor('petrol'));
    }

    /** The queue prints a dash rather than the figure. */
    public function test_the_queue_withholds_the_mark_on_a_construction_visit(): void
    {
        $one = $this->officer();

        $site = $this->inspection([$one], null, null, 62.5);
        $site->forceFill([
            'type_code' => 'construction', 'stage' => 'superstructure',
        ])->save();
        $this->signedBy($this->report($site), $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('class="nomark"', $body);
        $this->assertStringNotContainsString('62.5%', $body);
    }

    /** And still prints it where it is one. */
    public function test_the_queue_shows_the_mark_on_a_building_inspection(): void
    {
        $one = $this->officer();

        $site = $this->inspection([$one], null, null, 62.5);
        $this->signedBy($this->report($site), $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('62.5%', $body);
    }

    /* ==============================================================
       Picking a kind of work at the top of the page
       ============================================================== */

    /**
     * Every kind on one row, with its count, before the first queue.
     *
     * A Director with two dozen reports to sign meets a page several
     * screens deep, and the handful they came in to deal with is
     * somewhere in the middle of it. The picker is how they get to
     * their own pile without reading the rest.
     */
    public function test_the_picker_offers_every_kind_of_work(): void
    {
        $one = $this->officer();

        foreach (['building', 'building', 'petrol'] as $code) {
            $i = $this->inspection([$one]);
            $i->forceFill(['type_code' => $code])->save();
            $this->signedBy($this->report($i), $one);
        }

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('id="band-pick"', $body);
        $this->assertStringContainsString('data-band="Occupied Building"', $body);
        $this->assertStringContainsString('data-band="Petrol Station"', $body);

        /* And an "All" pill carrying the total across every queue. */
        $this->assertStringContainsString('data-band=""', $body);
    }

    /** It sits above the first queue, which is the point of it. */
    public function test_the_picker_comes_before_the_queues(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $this->signedBy($this->report($inspection), $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertLessThan(
            strpos($body, 'id="letters-owed"'),
            strpos($body, 'id="band-pick"'),
            'the picker is reached before the work it narrows'
        );
    }

    /**
     * Every queue it governs is marked for it, and every row carries
     * the band it belongs to.
     *
     * The narrowing happens in the browser - the rows are already on
     * the page - so what is asserted here is that the markup the
     * script needs is present on all three queues.
     */
    public function test_every_queue_is_marked_for_the_picker(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        /* One report waiting on its letter, for the team's queue. */
        $waiting = $this->inspection([$one]);
        $this->signedBy($this->report($waiting), $one);

        /* And one with its letter in, for the Director's two. */
        $ready = $this->inspection([$one]);
        $this->signedBy($this->report($ready), $one);
        $this->letter($ready, $one, Document::PENDING_DIRECTOR);

        $forTeam = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();
        $this->assertStringContainsString('id="letters-owed" data-queue', $forTeam);
        $this->assertStringContainsString('data-band="Occupied Building"', $forTeam);
        $this->assertStringContainsString('data-live-count', $forTeam);

        $forDirector = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();
        $this->assertStringContainsString('id="to-sign" data-queue', $forDirector);
        $this->assertStringContainsString('data-live-count', $forDirector);
    }

    /** With only one kind of work on the desk there is nothing to pick between. */
    public function test_the_picker_is_withheld_when_there_is_only_one_kind(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $this->signedBy($this->report($inspection), $one);

        $body = $this->actingAs($one)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringNotContainsString('id="band-pick"', $body);
    }

    /** Its counts span every queue, not just the one below it. */
    public function test_the_pickers_count_spans_every_queue(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        /* Two building cases in front of the Director: one report to
           sign with its letter attached, and one letter to verify on
           its own. Both band as Occupied Building. */
        $first = $this->inspection([$one]);
        $this->signedBy($this->report($first), $one);
        $this->letter($first, $one, Document::PENDING_DIRECTOR);

        $second = $this->inspection([$one]);
        $second->forceFill(['type_code' => 'petrol'])->save();
        $this->signedBy($this->report($second), $one);
        $this->letter($second, $one, Document::PENDING_DIRECTOR);

        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();

        $flat = preg_replace('/\s+/', ' ', strip_tags($body));

        $this->assertStringContainsString('Occupied Building 1', $flat);
        $this->assertStringContainsString('Petrol Station 1', $flat);
        $this->assertStringContainsString('All 2', $flat);
    }

    /* ==============================================================
       One desk, one number
       ============================================================== */

    /**
     * The badges and the page count the same desk.
     *
     * They did not. A Director saw "My Box 20" in the topbar, "Inbox
     * 42" on the dashboard and thirty-three rows when they opened My
     * Box - three numbers for one desk, none wrong on its own terms:
     * the topbar counted only signatures, the dashboard counted
     * documents so a report and its letter counted twice, and the page
     * counted rows, which is right. The rule that makes them one - a
     * report shown with its letter is one piece of work - lived in the
     * controller that drew the table and nowhere else.
     *
     * It is App\Services\Workload now, and all three read it.
     */
    public function test_the_badge_counts_what_the_page_lists(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        /* Three reports to sign, each carrying the letter it is sealed
           with - and each of those letters is also the Director's to
           verify. Six documents, three pieces of work: this is exactly
           the case the document-counting version reported as six.

           Every one of them needs its letter to be signable at all: a
           report whose letter is still being written cannot be sealed,
           so it would not be in this queue - see sealRefusal(). */
        foreach (range(1, 3) as $n) {
            $i = $this->inspection([$one]);
            $this->signedBy($this->report($i), $one);
            $this->letter($i, $one, Document::PENDING_DIRECTOR);
        }

        $desk = app(\App\Services\Workload::class)->desk($director->fresh());

        $this->assertCount(3, $desk['toSign'], 'three reports to sign');
        $this->assertCount(0, $desk['awaiting'],
            'and no loose letters: each paired into the report it seals');

        $summary = app(\App\Services\Workload::class)->summaryFor($director->fresh());

        $this->assertSame(3, $summary['reasons']['to review or sign'],
            'three pieces of work, not six documents');
        $this->assertSame(3, $summary['total']);

        /* And the page draws exactly that many rows. */
        $body = $this->actingAs($director)->get(route('mybox'))->assertOk()->getContent();
        $flat = preg_replace('/\s+/', ' ', strip_tags($body));

        $this->assertStringContainsString('3 reports awaiting your signature', $flat);
    }

    /**
     * A letter nobody signs the report for stays its own piece of work.
     *
     * The pairing removes a letter from the review queue only where
     * the same person signs the report it belongs to. One they verify
     * on its own still counts, or the fix would hide work rather than
     * stop counting it twice.
     */
    public function test_an_unpaired_letter_still_counts(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        /* A letter with the Director, on an inspection whose report is
           already sealed - so there is no signature to pair it to. */
        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);
        $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        $report->forceFill([
            'signature_stage' => 'signed',
            'sealed_at'       => now(),
            'status'          => Document::APPROVED,
        ])->save();

        $summary = app(\App\Services\Workload::class)->summaryFor($director->fresh());

        $this->assertSame(1, $summary['reasons']['to review or sign'] ?? 0,
            'the letter is verified on its own and is still one piece of work');
    }

    /** The team's own letters to write are counted as work too. */
    public function test_a_letter_to_write_counts_on_the_badge(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $this->signedBy($this->report($inspection), $one);

        $summary = app(\App\Services\Workload::class)->summaryFor($one->fresh());

        $this->assertSame(1, $summary['reasons']['a letter to write'] ?? 0);
        $this->assertSame(1, $summary['total']);
    }

    /** An empty desk reports nothing rather than a zero. */
    public function test_an_empty_desk_carries_no_badge(): void
    {
        $summary = app(\App\Services\Workload::class)->summaryFor($this->officer());

        $this->assertSame(0, $summary['total']);
        $this->assertSame([], $summary['reasons']);
    }

    /**
     * The badge reports the whole desk, not the filtered page.
     *
     * A reader who has narrowed My Box to one sector has not made the
     * rest of their work go away, and a badge that followed the filter
     * would say so.
     */
    public function test_the_badge_ignores_the_pages_own_filter(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $this->signedBy($this->report($inspection), $one);

        $narrowed = app(\App\Services\Workload::class)->desk(
            $one->fresh(),
            fn ($q) => $q->whereRaw('1 = 0'),
            fn ($q) => $q->whereRaw('1 = 0'),
        );

        $this->assertCount(0, $narrowed['lettersOwed'], 'the page can be narrowed');

        $this->assertSame(
            1,
            app(\App\Services\Workload::class)->summaryFor($one->fresh())['total'],
            'and the badge still reports the whole desk'
        );
    }

    /* ==============================================================
       The counts agree with the lists
       ============================================================== */

    /**
     * The topbar's figure counts the same thing the box lists.
     *
     * A badge saying sixty-four over a box showing none is worse than
     * either on its own, so the count reads the same rule - see
     * AppServiceProvider's signaturesDue and
     * DashboardController::inboxFor().
     */
    public function test_the_signature_count_does_not_include_it(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $due = fn () => Document::where('type', 'report')
            ->where('signature_stage', 'pending_signatures')
            ->whereNull('sealed_at')
            ->with('inspection.team', 'inspection.documents', 'signatures')
            ->get()
            ->filter(fn ($d) => $d->awaitingSignatureFrom($director->fresh()))
            ->count();

        $this->assertSame(0, $due(), 'nothing the Director can sign today');

        $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        $this->assertSame(1, $due(), 'and one once the letter is with them');
    }

    /**
     * Eager-loaded documents give the same answer as a fresh query.
     *
     * The queues load them to avoid a query per row - see
     * Inspection::accompanyingLetter(), which reads the loaded relation
     * where one is present. A shortcut that answered differently would
     * be a queue that disagreed with the signing screen.
     */
    public function test_the_eager_loaded_answer_matches_the_queried_one(): void
    {
        $one = $this->officer();

        foreach ([null, Document::DRAFT, Document::PENDING_DIRECTOR] as $status) {
            $inspection = $this->inspection([$one]);
            $this->report($inspection);

            if ($status) {
                $this->letter($inspection, $one, $status);
            }

            $queried = Inspection::findOrFail($inspection->id);
            $loaded  = Inspection::with('documents')->findOrFail($inspection->id);

            $this->assertSame(
                $queried->accompanyingLetter()?->id,
                $loaded->accompanyingLetter()?->id,
                'the loaded relation and the query must name the same letter'
            );

            $this->assertSame($queried->sealRefusal(), $loaded->sealRefusal());
        }
    }

    /** A cancelled letter is not an accompanying one, loaded or queried. */
    public function test_a_cancelled_letter_accompanies_nothing(): void
    {
        $one        = $this->officer();
        $inspection = $this->inspection([$one]);
        $this->report($inspection);
        $this->letter($inspection, $one, Document::CANCELLED);

        $this->assertNull(Inspection::findOrFail($inspection->id)->accompanyingLetter());
        $this->assertNull(
            Inspection::with('documents')->findOrFail($inspection->id)->accompanyingLetter()
        );
    }
}
