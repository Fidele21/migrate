<?php

namespace Tests\Feature;

use App\Mail\LetterNeededOnReport;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\LetterNeededNotifier;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A report the team has signed tells those officers its letter is
 * still needed - but only where one actually is: a compliant finding
 * closes the matter by itself, and a letter already drafted means
 * somebody has already started. See LetterNeededNotifier.
 *
 * The report these are built on is not sealed, and that is the point:
 * the notice is now owed the moment the officers finish signing, which
 * is when the letter becomes theirs to write, and the report cannot
 * seal until that letter reaches the Director.
 */
class LetterNeededNotifierTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Mail::fake();
    }

    private function inspector(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    /** @param array<int, User> $team */
    private function inspection(
        User $recorder,
        float $compliance,
        array $team = [],
        ?array $decision = null,
    ): Inspection {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Kicukiro', 'sector' => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $recorder->id,
            'inspector_name' => $recorder->name, 'district_id' => $recorder->district_id,
            'status' => 'completed', 'compliance' => $compliance,
            'decision' => $decision,
        ]);

        foreach ($team as $i => $member) {
            $inspection->team()->create(['user_id' => $member->id, 'name' => $member->name, 'is_lead' => $i === 0]);
        }

        return $inspection->fresh();
    }

    /** The report as it stands when the team has signed it: not sealed. */
    private function report(Inspection $inspection): Document
    {
        return Document::create([
            'type' => 'report', 'inspection_id' => $inspection->id, 'status' => Document::DRAFT,
            'district_id' => $inspection->district_id, 'title' => $inspection->entity->name,
            'created_by' => $inspection->inspector_id,
            'signature_stage' => 'pending_signatures',
        ])->fresh();
    }

    private function letter(Inspection $inspection, User $officer, string $status = Document::DRAFT): Document
    {
        return Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => $status, 'district_id' => $inspection->district_id,
            'title' => $inspection->entity->name, 'created_by' => $officer->id,
        ]);
    }

    public function test_a_not_compliant_report_with_no_letter_yet_notifies_the_inspector(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 61.0);
        $report     = $this->report($inspection);

        $told = app(LetterNeededNotifier::class)->notify($report);

        $this->assertSame(1, $told);
        Mail::assertSent(LetterNeededOnReport::class, fn ($mail) => $mail->hasTo($inspector->email)
            && $mail->premises === $inspection->entity->name);
    }

    public function test_a_compliant_report_sends_nothing(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 99.0);
        $report     = $this->report($inspection);

        $told = app(LetterNeededNotifier::class)->notify($report);

        $this->assertSame(0, $told);
        Mail::assertNothingSent();
    }

    /**
     * The decision decides, not the mark. A team may find a premises
     * compliant on a middling score, and nothing is then required of
     * the owner - so no letter is owed and nobody is chased for one.
     */
    public function test_a_recorded_compliant_decision_sends_nothing_whatever_the_score(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 61.0, [], [Inspection::DECISION_COMPLIANT]);
        $report     = $this->report($inspection);

        $told = app(LetterNeededNotifier::class)->notify($report);

        $this->assertSame(0, $told);
        Mail::assertNothingSent();
    }

    /** And the other way about: incompliant on a high score still owes a letter. */
    public function test_an_incompliant_decision_is_told_whatever_the_score(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 99.0, [], [Inspection::DECISION_INCOMPLIANT]);
        $report     = $this->report($inspection);

        $told = app(LetterNeededNotifier::class)->notify($report);

        $this->assertSame(1, $told);
        Mail::assertSent(LetterNeededOnReport::class, 1);
    }

    public function test_a_report_whose_inspection_already_has_a_letter_sends_nothing(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 61.0);
        $this->letter($inspection, $inspector);
        $report = $this->report($inspection);

        $told = app(LetterNeededNotifier::class)->notify($report);

        $this->assertSame(0, $told);
        Mail::assertNothingSent();
    }

    /** A letter that was cancelled does not count as "already drafted". */
    public function test_a_cancelled_letter_does_not_block_the_notification(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 61.0);
        $this->letter($inspection, $inspector, Document::CANCELLED);
        $report = $this->report($inspection);

        $told = app(LetterNeededNotifier::class)->notify($report);

        $this->assertSame(1, $told);
    }

    public function test_every_officer_on_the_team_is_told(): void
    {
        $lead      = $this->inspector();
        $colleague = $this->inspector();
        $inspection = $this->inspection($lead, 61.0, [$lead, $colleague]);
        $report     = $this->report($inspection);

        $told = app(LetterNeededNotifier::class)->notify($report);

        $this->assertSame(2, $told);
        Mail::assertSent(LetterNeededOnReport::class, 2);
    }
}
