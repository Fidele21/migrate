<?php

namespace Tests\Feature;

use App\Mail\ReportSealedLetterNeeded;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\ReportSealedNotifier;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * A sealed report tells the inspection's own officers a letter is
 * still needed - but only where one actually is: a compliant finding
 * closes the matter by itself, and a letter already drafted means
 * somebody has already started. See ReportSealedNotifier.
 */
class ReportSealedNotifierTest extends TestCase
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
    private function inspection(User $recorder, float $compliance, array $team = []): Inspection
    {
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
        ]);

        foreach ($team as $i => $member) {
            $inspection->team()->create(['user_id' => $member->id, 'name' => $member->name, 'is_lead' => $i === 0]);
        }

        return $inspection->fresh();
    }

    private function sealedReport(Inspection $inspection): Document
    {
        return Document::create([
            'type' => 'report', 'inspection_id' => $inspection->id, 'status' => Document::APPROVED,
            'district_id' => $inspection->district_id, 'title' => $inspection->entity->name,
            'created_by' => $inspection->inspector_id, 'sealed_at' => now(),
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

    public function test_a_not_compliant_sealed_report_with_no_letter_yet_notifies_the_inspector(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 61.0);
        $report     = $this->sealedReport($inspection);

        $told = app(ReportSealedNotifier::class)->notify($report);

        $this->assertSame(1, $told);
        Mail::assertSent(ReportSealedLetterNeeded::class, fn ($mail) => $mail->hasTo($inspector->email)
            && $mail->premises === $inspection->entity->name);
    }

    public function test_a_compliant_sealed_report_sends_nothing(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 99.0);
        $report     = $this->sealedReport($inspection);

        $told = app(ReportSealedNotifier::class)->notify($report);

        $this->assertSame(0, $told);
        Mail::assertNothingSent();
    }

    public function test_a_report_whose_inspection_already_has_a_letter_sends_nothing(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 61.0);
        $this->letter($inspection, $inspector);
        $report = $this->sealedReport($inspection);

        $told = app(ReportSealedNotifier::class)->notify($report);

        $this->assertSame(0, $told);
        Mail::assertNothingSent();
    }

    /** A letter that was cancelled does not count as "already drafted". */
    public function test_a_cancelled_letter_does_not_block_the_notification(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection($inspector, 61.0);
        $this->letter($inspection, $inspector, Document::CANCELLED);
        $report = $this->sealedReport($inspection);

        $told = app(ReportSealedNotifier::class)->notify($report);

        $this->assertSame(1, $told);
    }

    public function test_every_officer_on_the_team_is_told(): void
    {
        $lead      = $this->inspector();
        $colleague = $this->inspector();
        $inspection = $this->inspection($lead, 61.0, [$lead, $colleague]);
        $report     = $this->sealedReport($inspection);

        $told = app(ReportSealedNotifier::class)->notify($report);

        $this->assertSame(2, $told);
        Mail::assertSent(ReportSealedLetterNeeded::class, 2);
    }
}
