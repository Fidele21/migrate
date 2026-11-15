<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\Document;
use App\Models\DocumentSignature;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\InspectorMarks;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A mark is earned once a report closes the team's own part of the loop:
 * assigned, done, and handed up to the Director of Inspection - every
 * officer who attended having signed it. Handed over by six in the
 * evening on the due date is worth 85, each day after that costs ten -
 * and work the team has not yet handed over is not scored either way,
 * favourable or not.
 *
 * Six in the evening is Kigali time, and the column it is compared
 * against is UTC, so the boundary these tests write is 16:00. See
 * Assignment::deadlineAt().
 */
class InspectorMarksTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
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

    private function assignment(array $members, array $overrides = []): Assignment
    {
        $assigner = $this->inspector('ASSIGNER', 'KICUKIRO');

        $assignment = Assignment::create(array_merge([
            'type_code'   => 'building',
            'quantity'    => 10,
            'sharing'     => Assignment::INDIVIDUAL,
            'starts_on'   => '2026-01-01',
            'due_on'      => '2026-01-31',
            'assigned_by' => $assigner->id,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
            'status'      => Assignment::ACTIVE,
        ], $overrides));

        $assignment->members()->attach(collect($members)->pluck('id'));

        return $assignment;
    }

    /**
     * A sealed report, resting on an inspection within the given window.
     *
     * $team is the officers the visit was conducted by, as the form
     * records them. Left out, nothing is named at all - which is both
     * the draft nobody has filled in yet and every record made before
     * the team became a list of accounts, and the one case where the
     * recorder stands in for the team. See Inspection::conductedBy().
     */
    private function sealedReport(
        User $inspector, string $typeCode, string $inspectionDate, ?string $sealedAt, array $team = []
    ): Inspection {
        $entity = Entity::create([
            'type_code' => strtoupper($typeCode),
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => $typeCode,
            'inspection_date' => $inspectionDate, 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 70,
        ]);

        foreach ($team as $member) {
            $inspection->team()->create([
                'user_id' => $member->id, 'name' => $member->name, 'is_lead' => $member->is($team[0]),
            ]);
        }

        if ($sealedAt !== null) {
            Document::create([
                'type' => 'report', 'inspection_id' => $inspection->id,
                'status' => 'approved', 'district_id' => $inspector->district_id,
                'title' => $entity->name, 'created_by' => $inspector->id,
                'sealed_at' => $sealedAt,
            ]);
        }

        return $inspection;
    }

    /**
     * A report every officer has signed, with no seal on it and no
     * letter yet - the team's half of the handover, on its own.
     *
     * $signedAt is when the last of them signed. Any earlier member
     * signs the day before, so the time being read is unmistakably the
     * last one.
     *
     * These inspections score 70, which is not compliant, so a letter is
     * required on all of them - see Inspection::letterIsRequired(). The
     * report has therefore not reached the Director on the signatures
     * alone; letterUp() is the other half.
     */
    private function teamSignedReport(
        User $inspector, string $typeCode, string $inspectionDate, string $signedAt, array $team = []
    ): Inspection {
        $team = $team ?: [$inspector];

        $inspection = $this->sealedReport($inspector, $typeCode, $inspectionDate, null, $team);

        $report = Document::create([
            'type' => 'report', 'inspection_id' => $inspection->id,
            'status' => 'draft', 'district_id' => $inspector->district_id,
            'title' => $inspection->entity->name, 'created_by' => $inspector->id,
            'signature_stage' => 'pending_signatures',
        ]);

        foreach ($team as $i => $member) {
            $this->signature($report, $member, $i === count($team) - 1
                ? $signedAt
                : Carbon::parse($signedAt)->subDay()->toDateTimeString());
        }

        return $inspection->fresh();
    }

    /**
     * The letter the report travels with, sent up to the Director.
     *
     * submitted_at is what the workflow writes the first time a letter
     * leaves the drafter, so that is what is written here - see
     * LetterWorkflowController::move() and Document::reachedDirectorAt().
     */
    private function letterUp(Inspection $inspection, string $reachedDirectorAt): Document
    {
        $letter = Document::create([
            'type' => 'letter', 'inspection_id' => $inspection->id,
            'status' => Document::PENDING_DIRECTOR,
            'district_id' => $inspection->district_id,
            'title' => 'Letter', 'created_by' => $inspection->inspector_id,
        ]);

        $letter->forceFill(['submitted_at' => $reachedDirectorAt])->save();

        return $letter;
    }

    /**
     * The whole handover: signed by the team and sent up with its
     * letter, both at the same moment, which is the ordinary case.
     */
    private function handedOverReport(
        User $inspector, string $typeCode, string $inspectionDate, string $handedOverAt, array $team = []
    ): Inspection {
        $inspection = $this->teamSignedReport(
            $inspector, $typeCode, $inspectionDate, $handedOverAt, $team
        );

        $this->letterUp($inspection, $handedOverAt);

        return $inspection->fresh();
    }

    /** One officer's signature on the report, as a member of the team. */
    private function signature(Document $report, User $officer, string $signedAt): DocumentSignature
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

    /** On time is 85, not a perfect 100 - there is no bonus for early. */
    public function test_a_report_sealed_by_the_due_date_scores_85(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]);

        $this->sealedReport($inspector, 'building', '2026-01-10', '2026-01-12 09:00:00');

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(85.0, $marks['byType']['building']['pct']);
        $this->assertSame(1, $marks['byType']['building']['handedOver']);
        $this->assertSame(1, $marks['byType']['building']['onTime']);
    }

    /** Ten off per day late, down to nothing - never negative. */
    public function test_a_report_sealed_three_days_late_loses_thirty(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector], ['due_on' => '2026-01-15']);

        $this->sealedReport($inspector, 'building', '2026-01-10', '2026-01-18 09:00:00');

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(55.0, $marks['byType']['building']['pct']);
        $this->assertSame(0, $marks['byType']['building']['onTime']);
    }

    public function test_a_report_sealed_very_late_floors_at_zero_rather_than_going_negative(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector], ['due_on' => '2026-01-15']);

        $this->sealedReport($inspector, 'building', '2026-01-10', '2026-02-01 09:00:00');

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(0.0, $marks['byType']['building']['pct']);
        $this->assertSame(1, $marks['byType']['building']['handedOver']);
        $this->assertSame(0, $marks['byType']['building']['onTime']);
    }

    public function test_an_inspection_with_no_report_is_not_scored_either_way(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]);

        $this->sealedReport($inspector, 'building', '2026-01-10', null);

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertNull($marks['byType']['building']['pct']);
        $this->assertSame(0, $marks['byType']['building']['handedOver']);
    }

    public function test_the_percentage_averages_every_sealed_report_s_own_mark(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due_on 2026-01-31

        $this->sealedReport($inspector, 'building', '2026-01-05', '2026-01-06 09:00:00'); // on time: 85
        $this->sealedReport($inspector, 'building', '2026-01-10', '2026-02-05 09:00:00'); // 5 days late: 35

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(60.0, $marks['byType']['building']['pct']);
        $this->assertSame(2, $marks['byType']['building']['handedOver']);
        $this->assertSame(1, $marks['byType']['building']['onTime']);
    }

    /** A team assignment credits the same outcome to every member. */
    public function test_a_team_assignment_credits_every_member_the_same_mark(): void
    {
        $first  = $this->inspector('First Officer');
        $second = $this->inspector('Second Officer');

        $this->assignment([$first, $second], ['sharing' => Assignment::TEAM]);

        $this->sealedReport($first, 'building', '2026-01-10', '2026-01-12 09:00:00');

        $marksFirst  = InspectorMarks::forInspector($first);
        $marksSecond = InspectorMarks::forInspector($second);

        $this->assertSame(85.0, $marksFirst['byType']['building']['pct']);
        $this->assertSame(85.0, $marksSecond['byType']['building']['pct']);
    }

    /* ==============================================================
       Handed to the Director, not sealed by them

       What the mark is timed from. The seal is the Director's own act,
       and an inspector who signed on the due date was losing ten marks
       for every day it then waited on a desk above them.
       ============================================================== */

    public function test_a_report_handed_to_the_director_is_marked_before_it_is_sealed(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        $inspection = $this->handedOverReport($inspector, 'building', '2026-01-10', '2026-01-12 09:00:00');

        $this->assertNull($inspection->report()->sealed_at, 'The report must still be unsealed.');

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(85.0, $marks['byType']['building']['pct']);
        $this->assertSame(1, $marks['byType']['building']['handedOver']);
        $this->assertSame(1, $marks['byType']['building']['onTime']);
    }

    /**
     * And it is timed from the handover rather than from the seal that
     * follows it: a report handed over on time and sealed a fortnight
     * later still scores full marks.
     */
    public function test_a_seal_long_after_the_handover_costs_the_team_nothing(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        $inspection = $this->handedOverReport($inspector, 'building', '2026-01-10', '2026-01-30 09:00:00');

        $inspection->report()->forceFill([
            'sealed_at' => '2026-02-14 09:00:00', 'status' => 'approved',
        ])->save();

        $this->assertSame(85.0, InspectorMarks::forInspector($inspector)['byType']['building']['pct']);
    }

    /** A report the team has not finished signing has not been handed over. */
    public function test_a_report_a_team_member_has_not_signed_is_not_scored_either_way(): void
    {
        $recorder = $this->inspector('First Officer');
        $teammate = $this->inspector('Second Officer');
        $this->assignment([$recorder]);

        $inspection = $this->sealedReport(
            $recorder, 'building', '2026-01-10', null, [$recorder, $teammate]
        );

        $report = Document::create([
            'type' => 'report', 'inspection_id' => $inspection->id,
            'status' => 'draft', 'district_id' => $recorder->district_id,
            'title' => $inspection->entity->name, 'created_by' => $recorder->id,
            'signature_stage' => 'pending_signatures',
        ]);

        $this->signature($report, $recorder, '2026-01-12 09:00:00');

        $marks = InspectorMarks::forInspector($recorder);

        $this->assertNull($marks['byType']['building']['pct']);
        $this->assertSame(0, $marks['byType']['building']['handedOver']);
    }

    /* ==============================================================
       The report arrives with its letter, or it has not arrived

       Where the findings require something of an owner, the report and
       the letter go up together - Inspection::sealRefusal(). So the
       team is not finished while either is still with them, and the
       handover is the later of the two.
       ============================================================== */

    /** Signed on time, letter still being written: nothing to time yet. */
    public function test_a_report_whose_letter_has_not_gone_up_is_not_scored_either_way(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        $this->teamSignedReport($inspector, 'building', '2026-01-10', '2026-01-12 09:00:00');

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertNull($marks['byType']['building']['pct']);
        $this->assertSame(0, $marks['byType']['building']['handedOver']);
    }

    /** The letter is the later of the two, so the letter sets the clock. */
    public function test_a_letter_sent_up_after_the_signatures_dates_the_handover(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        $inspection = $this->teamSignedReport($inspector, 'building', '2026-01-10', '2026-01-30 09:00:00');

        // Two days past the close of the due date: 85 - 20.
        $this->letterUp($inspection, '2026-02-02 09:00:00');

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(65.0, $marks['byType']['building']['pct']);
        $this->assertSame(0, $marks['byType']['building']['onTime']);
    }

    /** And where the signatures are the later of the two, they do. */
    public function test_signatures_given_after_the_letter_date_the_handover(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        $inspection = $this->teamSignedReport($inspector, 'building', '2026-01-10', '2026-02-02 09:00:00');

        $this->letterUp($inspection, '2026-01-20 09:00:00');

        $this->assertSame(65.0, InspectorMarks::forInspector($inspector)['byType']['building']['pct']);
    }

    /**
     * A letter returned for revision keeps the date it was first sent
     * up: a correction the reviewer asked for does not make the officer
     * late for a deadline they met.
     */
    public function test_a_letter_returned_for_revision_keeps_its_first_handover_date(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        $inspection = $this->teamSignedReport($inspector, 'building', '2026-01-10', '2026-01-20 09:00:00');

        $letter = $this->letterUp($inspection, '2026-01-21 09:00:00');
        $letter->forceFill(['status' => Document::RETURNED])->save();

        $this->assertSame(85.0, InspectorMarks::forInspector($inspector)['byType']['building']['pct']);
    }

    /** Nothing is owed on a compliant finding, so there is no letter to wait for. */
    public function test_a_compliant_finding_is_handed_over_on_the_signatures_alone(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        $inspection = $this->teamSignedReport($inspector, 'building', '2026-01-10', '2026-01-12 09:00:00');
        $inspection->forceFill(['compliance' => 100])->save();

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(85.0, $marks['byType']['building']['pct']);
        $this->assertSame(1, $marks['byType']['building']['handedOver']);
    }

    /* ==============================================================
       Six in the evening, Kigali - 16:00 in the stored column
       ============================================================== */

    public function test_a_handover_before_six_on_the_due_date_is_on_time(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        // 17:59 in Kigali, on the due date itself.
        $this->handedOverReport($inspector, 'building', '2026-01-10', '2026-01-31 15:59:00');

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(85.0, $marks['byType']['building']['pct']);
        $this->assertSame(1, $marks['byType']['building']['onTime']);
    }

    /** Past six is late, and late is a whole day rather than a fraction. */
    public function test_a_handover_after_six_on_the_due_date_costs_a_day(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        // 18:01 in Kigali, on the due date itself.
        $this->handedOverReport($inspector, 'building', '2026-01-10', '2026-01-31 16:01:00');

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(75.0, $marks['byType']['building']['pct']);
        $this->assertSame(0, $marks['byType']['building']['onTime']);
    }

    /** The morning after the due date is one day late, not two. */
    public function test_the_morning_after_the_due_date_is_one_day_late(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        // 08:00 in Kigali, the day after.
        $this->handedOverReport($inspector, 'building', '2026-01-10', '2026-02-01 06:00:00');

        $this->assertSame(75.0, InspectorMarks::forInspector($inspector)['byType']['building']['pct']);
    }

    /**
     * And the evening of the day after is still one day, because the
     * days are counted by the calendar rather than in rolling
     * twenty-four hour blocks from the deadline.
     */
    public function test_the_evening_after_the_due_date_is_also_one_day_late(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due 2026-01-31

        // 20:00 in Kigali, the day after.
        $this->handedOverReport($inspector, 'building', '2026-01-10', '2026-02-01 18:00:00');

        $this->assertSame(75.0, InspectorMarks::forInspector($inspector)['byType']['building']['pct']);
    }

    /* ==============================================================
       The whole team that signed, not the account that saved it
       ============================================================== */

    /**
     * The case this was reported on: two inspectors visit a site
     * together and sign one report between them, each holding their own
     * share of the work. Only one of them saves the record, and only
     * that one was being marked for it.
     */
    public function test_an_officer_on_the_team_is_marked_though_a_colleague_recorded_it(): void
    {
        $recorder = $this->inspector('First Officer');
        $teammate = $this->inspector('Second Officer');

        /* A share each, rather than one assignment held between them -
           which is how work passed down a second time arrives. */
        $this->assignment([$recorder]);
        $this->assignment([$teammate]);

        $this->sealedReport($recorder, 'building', '2026-01-10', '2026-01-12 09:00:00', [$recorder, $teammate]);

        $this->assertSame(85.0, InspectorMarks::forInspector($recorder)['byType']['building']['pct']);
        $this->assertSame(85.0, InspectorMarks::forInspector($teammate)['byType']['building']['pct']);
        $this->assertSame(1, InspectorMarks::forInspector($teammate)['byType']['building']['handedOver']);
    }

    /** And it is the detail page, not only the figure, that says so. */
    public function test_the_detail_page_lists_a_visit_a_colleague_recorded(): void
    {
        $director = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $director->assignRole('Director of Inspection');

        $recorder = $this->inspector('First Officer');
        $teammate = $this->inspector('Second Officer');
        $this->assignment([$teammate]);

        $inspection = $this->sealedReport(
            $recorder, 'building', '2026-01-10', '2026-01-12 09:00:00', [$recorder, $teammate]
        );

        $this->actingAs($director)
            ->get(route('staff.show', [$teammate, 'building']))
            ->assertOk()
            ->assertSee($inspection->entity->name);
    }

    /**
     * Recording an inspection is not the same as conducting one. An
     * officer who typed in a colleague's findings was not there, is not
     * named on the report, and is not marked for it - the same rule
     * Inspection::conductedBy() applies to editing and signing.
     */
    public function test_an_officer_who_only_recorded_a_colleagues_visit_is_not_marked(): void
    {
        $recorder = $this->inspector('First Officer');
        $teammate = $this->inspector('Second Officer');

        $this->assignment([$recorder]);
        $this->assignment([$teammate]);

        $this->sealedReport($recorder, 'building', '2026-01-10', '2026-01-12 09:00:00', [$teammate]);

        $this->assertSame(0, InspectorMarks::forInspector($recorder)['byType']['building']['handedOver']);
        $this->assertNull(InspectorMarks::forInspector($recorder)['byType']['building']['pct']);
        $this->assertSame(85.0, InspectorMarks::forInspector($teammate)['byType']['building']['pct']);
    }

    /**
     * A team member recorded by name alone, from before every officer
     * had an account, still earns their mark - the name is matched as
     * well as the account, exactly as conductedBy() matches it.
     */
    public function test_a_team_member_named_without_an_account_is_still_marked(): void
    {
        $recorder = $this->inspector('First Officer');
        $teammate = $this->inspector('Second Officer');

        $this->assignment([$teammate]);

        $inspection = $this->sealedReport($recorder, 'building', '2026-01-10', '2026-01-12 09:00:00');
        $inspection->team()->create(['name' => '  second officer ', 'is_lead' => true]);

        $this->assertSame(85.0, InspectorMarks::forInspector($teammate)['byType']['building']['pct']);
    }

    /**
     * Where nothing was recorded about who went - a draft, or a record
     * from before the team was a list of accounts - the account that
     * recorded it stands in for the team, or nobody would be marked for
     * it at all.
     */
    public function test_the_recorder_stands_where_no_team_was_named(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]);

        $this->sealedReport($inspector, 'building', '2026-01-10', '2026-01-12 09:00:00');

        $this->assertSame(85.0, InspectorMarks::forInspector($inspector)['byType']['building']['pct']);
    }

    /* ============================================================== */

    public function test_work_outside_the_assignment_window_is_not_counted(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector], ['starts_on' => '2026-01-01', 'due_on' => '2026-01-31']);

        $this->sealedReport($inspector, 'building', '2026-03-01', '2026-03-02 09:00:00');

        $marks = InspectorMarks::forInspector($inspector);

        /* The assignment still names the type - that is what makes a
           Director see "nothing handed over yet" rather than a blank
           column - but no work outside its window counts toward it. */
        $this->assertSame(0, $marks['byType']['building']['handedOver']);
        $this->assertNull($marks['byType']['building']['pct']);
    }

    public function test_overall_combines_every_type(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector], ['type_code' => 'building']);
        $this->assignment([$inspector], ['type_code' => 'petrol']);

        $this->sealedReport($inspector, 'building', '2026-01-10', '2026-01-12 09:00:00'); // on time: 85
        $this->sealedReport($inspector, 'petrol', '2026-01-10', '2026-02-01 09:00:00');    // 1 day late: 75

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(80.0, $marks['overall']['pct']);
        $this->assertSame(2, $marks['overall']['handedOver']);
    }

    /* ==============================================================
       Who may see this
       ============================================================== */

    public function test_an_inspector_may_not_view_staff_performance(): void
    {
        $this->actingAs($this->inspector())
            ->get(route('staff.index'))
            ->assertForbidden();
    }

    public function test_a_director_sees_only_inspectors_in_their_own_district(): void
    {
        $director = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $director->assignRole('Director of Inspection');

        $own    = $this->inspector('Own Officer', 'KICUKIRO');
        $other  = $this->inspector('Other Officer', 'GASABO');

        $html = $this->actingAs($director)->get(route('staff.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Own Officer', $html);
        $this->assertStringNotContainsString('Other Officer', $html);
    }

    public function test_a_chief_inspector_sees_every_district(): void
    {
        $chief = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $chief->assignRole('Chief Inspector');

        $this->inspector('Kicukiro Officer', 'KICUKIRO');
        $this->inspector('Gasabo Officer', 'GASABO');

        $html = $this->actingAs($chief)->get(route('staff.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Kicukiro Officer', $html);
        $this->assertStringContainsString('Gasabo Officer', $html);
    }

    /** An inspector with no assignment still appears on the roster. */
    public function test_an_inspector_with_no_assignment_still_appears_on_the_roster(): void
    {
        $director = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $director->assignRole('Director of Inspection');

        $this->inspector('Idle Officer', 'KICUKIRO');

        $html = $this->actingAs($director)->get(route('staff.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Idle Officer', $html);
    }

    /** Every live inspection type names its own column, with data or not. */
    public function test_every_live_type_is_a_column_whether_or_not_anyone_has_a_mark(): void
    {
        $director = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $director->assignRole('Director of Inspection');

        $this->inspector('Idle Officer', 'KICUKIRO');

        $html = $this->actingAs($director)->get(route('staff.index'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Occupied Building', $html);
        $this->assertStringContainsString('Petrol Station', $html);
    }

    /* ==============================================================
       The detail behind one row
       ============================================================== */

    public function test_the_detail_page_lists_every_sealed_report_with_its_mark(): void
    {
        $director = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $director->assignRole('Director of Inspection');

        $inspector = $this->inspector();
        $this->assignment([$inspector], ['due_on' => '2026-01-15']);

        $onTime = $this->sealedReport($inspector, 'building', '2026-01-05', '2026-01-06 09:00:00');
        $late   = $this->sealedReport($inspector, 'building', '2026-01-10', '2026-01-18 09:00:00');

        $html = $this->actingAs($director)
            ->get(route('staff.show', [$inspector, 'building']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($onTime->entity->name, $html);
        $this->assertStringContainsString($late->entity->name, $html);
        $this->assertStringContainsString('85', $html);
        $this->assertStringContainsString('55', $html);
    }

    /** A Director may not reach an inspector outside their own district. */
    public function test_a_director_may_not_view_detail_for_an_inspector_elsewhere(): void
    {
        $director = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $director->assignRole('Director of Inspection');

        $elsewhere = $this->inspector('Elsewhere Officer', 'GASABO');
        $this->assignment([$elsewhere]);
        $this->sealedReport($elsewhere, 'building', '2026-01-10', '2026-01-12 09:00:00');

        $this->actingAs($director)
            ->get(route('staff.show', [$elsewhere, 'building']))
            ->assertForbidden();
    }

    public function test_an_inspector_may_not_view_the_detail_page_either(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]);

        $this->actingAs($inspector)
            ->get(route('staff.show', [$inspector, 'building']))
            ->assertForbidden();
    }
}
