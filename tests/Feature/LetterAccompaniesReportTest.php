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
 * The letter travels with the report, not behind it.
 *
 * A letter used to be drafted only once the report had been sealed,
 * which put the Director's signature in front of it: the letter could
 * not be started until the Director had signed, so every enforcement
 * letter waited on that signature and the Director adopted findings
 * without seeing what would be required of the owner on the strength of
 * them.
 *
 * It is now the other way about. The officers who conducted the
 * inspection sign their report; that opens the letter; the two go up to
 * the Director together, and the report cannot be sealed until the
 * letter answering it has arrived. The one exception is a compliant
 * finding: nothing is required of the owner, so no letter is drafted at
 * all and the report seals on its own.
 *
 * See Inspection::letterMayBeDraftedBy(), Inspection::sealRefusal() and
 * LetterWorkflowController.
 */
class LetterAccompaniesReportTest extends TestCase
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
     * A completed inspection with its team.
     *
     * @param  array<int, User>  $team
     * @param  array<int, string>|null  $decision
     */
    private function inspection(array $team, ?array $decision = null, float $compliance = 64): Inspection
    {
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

    /**
     * The team's own signatures, written straight in.
     *
     * The act of signing - certificates, passwords, the order the stages
     * are owed in - is SignatureFlowTest's subject. What matters here is
     * only that the signatures exist.
     */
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
            'type'          => 'letter',
            'letter_type'   => 'enforcement',
            'inspection_id' => $inspection->id,
            'district_id'   => $inspection->district_id,
            'title'         => $inspection->entity->name,
            'subject'       => 'Corrective action required',
            'letter_body'   => 'The premises must correct the matters listed below.',
            'status'        => $status,
            'created_by'    => $drafter->id,
            'current_holder_id' => $drafter->id,
        ])->fresh();
    }

    /** Sealed, and sealed over the content it actually holds. */
    private function seal(Document $report, User $director): void
    {
        $report->forceFill([
            'signature_stage' => 'signed',
            'status'          => Document::APPROVED,
            'sealed_at'       => now(),
            'sealed_hash'     => $report->computeHash(),
            'approved_at'     => now(),
        ])->save();

        DocumentSignature::create([
            'document_id'  => $report->id,
            'signer_id'    => $director->id,
            'signer_name'  => $director->name,
            'signer_role'  => $director->position,
            'stage'        => Document::STAGE_DIRECTOR,
            'content_hash' => $report->computeHash(),
            'signed_at'    => now(),
        ]);
    }

    /* ==============================================================
       Drafting opens on the team's signatures
       ============================================================== */

    public function test_the_letter_opens_once_the_team_has_signed_and_before_the_seal(): void
    {
        $one = $this->officer();
        $two = $this->officer();

        $inspection = $this->inspection([$one, $two]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one, $two);

        $this->assertTrue($inspection->fresh()->letterMayBeDraftedBy($one));
        $this->assertNull($report->fresh()->sealed_at, 'Drafting no longer waits on the seal.');

        $this->actingAs($one)
            ->get(route('letter.create', $inspection))
            ->assertOk();
    }

    public function test_the_letter_does_not_open_while_an_officer_has_not_signed(): void
    {
        $one = $this->officer();
        $two = $this->officer();

        $inspection = $this->inspection([$one, $two]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $this->assertFalse($inspection->fresh()->letterMayBeDraftedBy($one));

        $this->actingAs($one)
            ->get(route('letter.create', $inspection))
            ->assertStatus(422);
    }

    /** Nobody has stood behind the findings at all yet. */
    public function test_the_letter_does_not_open_on_an_unsigned_report(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $this->report($inspection);

        $this->assertFalse($inspection->fresh()->letterMayBeDraftedBy($one));
    }

    public function test_no_letter_is_drafted_for_a_compliant_inspection(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one], [Inspection::DECISION_COMPLIANT], 99);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $this->assertFalse($inspection->fresh()->letterMayBeDraftedBy($one),
            'A compliant finding requires nothing of the owner.');

        $this->actingAs($one)
            ->get(route('letter.create', $inspection))
            ->assertStatus(422);
    }

    /**
     * Incompliant is a decision like any other for this purpose: it owes
     * a letter, and it may be stated alongside what follows from it.
     */
    public function test_an_incompliant_decision_owes_a_letter(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection(
            [$one], [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_FINE], 99
        );
        $report = $this->report($inspection);
        $this->signedBy($report, $one);

        $inspection = $inspection->fresh();

        $this->assertTrue($inspection->letterIsRequired());
        $this->assertTrue($inspection->letterMayBeDraftedBy($one));

        /* Stated in two parts, banded by the more severe of them. */
        $this->assertSame('Fine', $inspection->band()['label']);
    }

    /**
     * A Director inspecting alone is not deadlocked.
     *
     * Their single signature serves both roles and seals the report, so
     * it cannot be given before the letter and the letter cannot wait on
     * it having been given. The letter opens for them first; they write
     * it, submit it, and seal the report with it in front of them.
     */
    public function test_a_director_who_inspected_alone_may_draft_before_signing(): void
    {
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$director]);
        $report     = $this->report($inspection);

        $this->assertSame(Document::STAGE_BOTH, $report->signatureOwedBy($director),
            'one signature, serving both roles');

        $this->assertTrue($inspection->fresh()->letterMayBeDraftedBy($director));

        $letter = $this->letter($inspection, $director);

        $this->actingAs($director)
            ->post(route('letter.submit', $letter))
            ->assertRedirect();

        $this->assertSame(Document::PENDING_DIRECTOR, $letter->fresh()->status);
        $this->assertNull($inspection->fresh()->sealRefusal(),
            'and the way to seal is now clear');
    }

    /** One officer outstanding beside the Director still holds the letter. */
    public function test_a_director_on_a_team_waits_for_the_other_officers(): void
    {
        $director = $this->officer('Director of Inspection');
        $one      = $this->officer();

        $inspection = $this->inspection([$one, $director]);
        $this->report($inspection);

        $this->assertFalse($inspection->fresh()->letterMayBeDraftedBy($director));
    }

    /* ==============================================================
       No report is sealed without its letter
       ============================================================== */

    public function test_the_director_cannot_seal_a_report_with_no_letter(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $this->assertNotNull($inspection->fresh()->sealRefusal());

        $this->actingAs($director)
            ->post(route('report.sign', $report), ['password' => 'irrelevant'])
            ->assertStatus(422);

        $this->assertNull($report->fresh()->sealed_at);
    }

    public function test_the_director_cannot_seal_while_the_letter_is_still_a_draft(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);
        $this->letter($inspection, $one, Document::DRAFT);

        $this->assertNotNull($inspection->fresh()->sealRefusal());

        $this->actingAs($director)
            ->post(route('report.sign', $report), ['password' => 'irrelevant'])
            ->assertStatus(422);

        $this->assertNull($report->fresh()->sealed_at);
    }

    /** Returned to the inspector is not with the Director either. */
    public function test_a_returned_letter_does_not_accompany_the_report(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $this->letter($inspection, $one, Document::RETURNED);

        $this->assertNotNull($inspection->fresh()->sealRefusal());
    }

    public function test_a_letter_with_the_director_clears_the_way_to_seal(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        $this->assertNull($inspection->fresh()->sealRefusal());
    }

    public function test_a_compliant_report_seals_with_no_letter_at_all(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one], [Inspection::DECISION_COMPLIANT], 99);

        $this->assertFalse($inspection->letterIsRequired());
        $this->assertNull($inspection->sealRefusal());
    }

    /* ==============================================================
       The letter's own chain
       ============================================================== */

    public function test_the_letter_cannot_be_submitted_before_the_team_has_signed(): void
    {
        $one = $this->officer();
        $two = $this->officer();

        $inspection = $this->inspection([$one, $two]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $letter = $this->letter($inspection, $one);

        $this->actingAs($one)
            ->post(route('letter.submit', $letter))
            ->assertStatus(422);

        $this->assertSame(Document::DRAFT, $letter->fresh()->status,
            'A refused submission must not move the letter.');
    }

    public function test_the_letter_is_submitted_once_the_team_has_signed_though_the_report_is_unsealed(): void
    {
        $one = $this->officer();

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $letter = $this->letter($inspection, $one);

        $this->actingAs($one)
            ->post(route('letter.submit', $letter))
            ->assertRedirect();

        $this->assertSame(Document::PENDING_DIRECTOR, $letter->fresh()->status);
        $this->assertNull($report->fresh()->sealed_at);
    }

    public function test_the_letter_cannot_pass_the_director_while_the_report_is_unsealed(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $letter = $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        $this->actingAs($director)
            ->post(route('letter.advance', $letter))
            ->assertStatus(422);

        $this->assertSame(Document::PENDING_DIRECTOR, $letter->fresh()->status);
    }

    public function test_the_letter_passes_the_director_once_the_report_is_sealed(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one]);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $letter = $this->letter($inspection, $one, Document::PENDING_DIRECTOR);

        $this->seal($report, $director);

        $this->actingAs($director)
            ->post(route('letter.advance', $letter))
            ->assertRedirect();

        $this->assertSame(Document::PENDING_SENIOR, $letter->fresh()->status);
    }
}
