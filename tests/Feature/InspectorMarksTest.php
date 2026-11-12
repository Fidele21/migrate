<?php

namespace Tests\Feature;

use App\Models\Assignment;
use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\InspectorMarks;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A mark is earned only once a report closes the loop: assigned, done,
 * and sealed. Sealed on or before the assignment's due date is worth
 * 100, after it is worth 0 - and work not yet sealed is not scored
 * either way, favourable or not.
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

    /** On time is 85, not a perfect 100 - there is no bonus for early. */
    public function test_a_report_sealed_by_the_due_date_scores_85(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]);

        $this->sealedReport($inspector, 'building', '2026-01-10', '2026-01-12 09:00:00');

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(85.0, $marks['byType']['building']['pct']);
        $this->assertSame(1, $marks['byType']['building']['sealed']);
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
        $this->assertSame(1, $marks['byType']['building']['sealed']);
        $this->assertSame(0, $marks['byType']['building']['onTime']);
    }

    public function test_an_unsealed_report_is_not_scored_either_way(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]);

        $this->sealedReport($inspector, 'building', '2026-01-10', null);

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertNull($marks['byType']['building']['pct']);
        $this->assertSame(0, $marks['byType']['building']['sealed']);
    }

    public function test_the_percentage_averages_every_sealed_report_s_own_mark(): void
    {
        $inspector = $this->inspector();
        $this->assignment([$inspector]); // due_on 2026-01-31

        $this->sealedReport($inspector, 'building', '2026-01-05', '2026-01-06 09:00:00'); // on time: 85
        $this->sealedReport($inspector, 'building', '2026-01-10', '2026-02-05 09:00:00'); // 5 days late: 35

        $marks = InspectorMarks::forInspector($inspector);

        $this->assertSame(60.0, $marks['byType']['building']['pct']);
        $this->assertSame(2, $marks['byType']['building']['sealed']);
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
        $this->assertSame(1, InspectorMarks::forInspector($teammate)['byType']['building']['sealed']);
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

        $this->assertSame(0, InspectorMarks::forInspector($recorder)['byType']['building']['sealed']);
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
           Director see "no sealed reports" rather than a blank column -
           but nothing sealed outside its window counts toward it. */
        $this->assertSame(0, $marks['byType']['building']['sealed']);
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
        $this->assertSame(2, $marks['overall']['sealed']);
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
