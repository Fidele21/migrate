<?php

namespace Tests\Feature;

use App\Mail\ReportReturnedForCorrection;
use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\CertificateSigner;
use App\Services\Workload;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A report awaiting its seal can be sent back to be corrected.
 *
 * Opening a report for signature used to be a one-way door: editing
 * stopped there - it has to, or a signature would not fix the content -
 * and the only ways out were the seal itself or deleting the report,
 * which is refused the moment anybody has signed. So an officer who
 * found a wrong UPI in a report half-signed had the choice of sealing
 * findings known to be wrong or nothing at all.
 *
 * What this covers is the way back, and the two things that make it a
 * return rather than a reset: a reason the team can act on, and
 * signatures set aside rather than deleted. A signature covers a hash
 * of content about to change, so none of them can stand - and each was
 * given, so the record keeps it and says it was set aside.
 *
 * See ReportSignatureController::returnForCorrection(),
 * Document::returnableBy() and ::signatures(), which reads past the
 * voided ones - the one change that makes a returned report ask every
 * officer again.
 */
class ReportReturnedForCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
        Storage::fake('local');
        Mail::fake();
    }

    /* ==============================================================
       Scaffolding - the same shapes SignatureFlowTest builds
       ============================================================== */

    private function officer(string $name, string $role = 'Inspector',
                             string $district = 'GASABO'): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        $canvas = imagecreatetruecolor(240, 80);
        imagefilledrectangle($canvas, 0, 0, 240, 80, imagecolorallocate($canvas, 255, 255, 255));
        imageline($canvas, 10, 60, 230, 20, imagecolorallocate($canvas, 20, 30, 80));
        ob_start();
        imagepng($canvas);
        $png = (string) ob_get_clean();
        imagedestroy($canvas);

        $path = 'signatures/' . md5($name) . '.png';
        Storage::disk('public')->put($path, $png);
        $user->forceFill(['signature_path' => $path, 'signature_registered_at' => now()])->save();

        return $user->fresh();
    }

    private function enrol(User $user, string $password = 'Cert-Pass-1'): void
    {
        $config = [];

        foreach ([getenv('OPENSSL_CONF'), 'C:/php/extras/ssl/openssl.cnf',
                  '/etc/ssl/openssl.cnf', '/usr/lib/ssl/openssl.cnf'] as $path) {
            if ($path && is_readable($path)) { $config = ['config' => $path]; break; }
        }

        $key  = openssl_pkey_new(['private_key_bits' => 2048] + $config);
        $csr  = openssl_csr_new(['countryName' => 'RW', 'commonName' => $user->name], $key,
                                ['digest_alg' => 'sha256'] + $config);
        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'] + $config);

        $bundle = '';
        openssl_pkcs12_export($cert, $bundle, $key, $password);

        app(CertificateSigner::class)->register($user, $bundle, $password);
    }

    /**
     * A completed inspection with a team, found compliant.
     *
     * Compliant on purpose: a finding that owes the owner a letter
     * cannot be sealed until the letter reaches the Director - see
     * Inspection::sealRefusal(), covered in LetterAccompaniesReportTest
     * - and these tests are about the way back off the chain, not about
     * what the chain is waiting for.
     */
    private function inspection(array $team, string $typeCode = 'construction'): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'HARRINGTON GOLF RESIDENCES',
            'upi'       => '1/02/13/02/762',
            'district'  => 'Gasabo',
        ]);

        $lead = $team[0];

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => $typeCode,
            'stage'           => $typeCode === 'desk_review' ? 'ncp' : null,
            'inspection_date' => '2026-09-20',
            'inspector_id'    => $lead->id,
            'inspector_name'  => $lead->name,
            'district_id'     => $lead->district_id,
            'status'          => Inspection::COMPLETED,
            'compliance'      => 99,
            'decision'        => [Inspection::DECISION_COMPLIANT],
            'observations'    => 'The works were inspected in full.',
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
            'created_by'      => $inspection->inspector_id,
            'status'          => Document::DRAFT,
            'signature_stage' => 'pending_signatures',
        ]);
    }

    private const REASON = 'The UPI is the neighbouring plot - correct it and add the site photograph.';

    /* ==============================================================
       The way back
       ============================================================== */

    public function test_the_director_can_send_a_report_back_to_the_team(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);

        $report = $this->report($this->inspection([$inspector]));

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        $this->actingAs($director)
            ->post(route('report.return', $report), ['reason' => self::REASON])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $report->refresh();

        $this->assertNull($report->signature_stage,
            'A returned report has no signing chain open on it.');
        $this->assertNull($report->signatures_opened_at);
        $this->assertNotNull($report->returned_at);
        $this->assertSame($director->id, $report->returned_by);
        $this->assertSame(self::REASON, $report->returned_reason);
        $this->assertTrue($report->isReturnedForCorrection());

        /* And it can be worked on again, which is the whole point. */
        $this->assertTrue($report->isEditable(),
            'A report sent back for correction has to be editable, or there is nothing to correct.');
    }

    public function test_the_signatures_already_given_are_set_aside_but_not_deleted(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);

        $report = $this->report($this->inspection([$inspector]));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->assertSame(1, $report->fresh()->signatures()->count());

        $this->actingAs($director)->post(route('report.return', $report), ['reason' => self::REASON]);

        $report->refresh();

        $this->assertSame(0, $report->signatures()->count(),
            'A signature covering content about to change cannot stand.');
        $this->assertSame(1, $report->allSignatures()->count(),
            'It was given, and the record must still show that it was.');

        $voided = $report->allSignatures()->first();

        $this->assertNotNull($voided->voided_at);
        $this->assertSame($director->id, $voided->voided_by);
        $this->assertTrue($voided->isVoided());
        $this->assertSame($inspector->id, $voided->signer_id,
            'Whose signature it was is not rewritten by setting it aside.');
    }

    /** The officer whose signature was set aside is asked for it again. */
    public function test_every_signature_is_owed_again_once_the_report_comes_back(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $second    = $this->officer('MUKAMANA Alice');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        foreach ([$inspector, $second] as $u) {
            $this->enrol($u);
        }

        $report = $this->report($this->inspection([$inspector, $second]));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($second)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->assertSame(0, $report->fresh()->signatureProgress()['awaiting'],
            'Both officers have signed before the report is sent back.');

        $this->actingAs($director)->post(route('report.return', $report), ['reason' => self::REASON]);

        /* Opened again by the team - the only officers who may - and
           every team signature is outstanding afresh. */
        $this->actingAs($inspector)
            ->post(route('report.submit', $report))
            ->assertSessionHasNoErrors();

        $report->refresh();

        $this->assertSame('pending_signatures', $report->signature_stage);
        $this->assertFalse($report->isReturnedForCorrection(),
            'Resubmitted, it is awaiting signature again rather than sitting returned.');
        $this->assertSame(2, $report->signatureProgress()['awaiting']);
        $this->assertSame(Document::STAGE_INSPECTOR, $report->signatureOwedBy($inspector),
            'An officer whose signature was set aside is asked for it again.');
        $this->assertSame(Document::STAGE_INSPECTOR, $report->signatureOwedBy($second));
        $this->assertNull($report->signatureOwedBy($director),
            'And the Director still signs last.');
    }

    /** The corrected report runs the chain through to a seal. */
    public function test_a_returned_report_can_be_corrected_and_sealed(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);
        $this->enrol($director);

        $report = $this->report($this->inspection([$inspector]));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.return', $report), ['reason' => self::REASON]);

        $this->actingAs($inspector)->post(route('report.submit', $report));
        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();
        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        $report->refresh();

        $this->assertNotNull($report->sealed_at, 'The corrected report seals as any other does.');
        $this->assertSame(2, $report->signatures()->count(),
            'Two signatures stand on the sealed report: the officer and the Director.');
        $this->assertSame(3, $report->allSignatures()->count(),
            'And the record keeps the one that was set aside when it went back.');
        $this->assertNotNull($report->returned_at,
            'That it was once returned is not erased by sealing it.');
    }

    /* ==============================================================
       What is refused
       ============================================================== */

    public function test_a_reason_is_required(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);

        $report = $this->report($this->inspection([$inspector]));
        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($director)
            ->post(route('report.return', $report), ['reason' => ''])
            ->assertSessionHasErrors('reason');

        /* And not a word standing in for one: the team has to know what
           to correct. */
        $this->actingAs($director)
            ->post(route('report.return', $report), ['reason' => 'wrong'])
            ->assertSessionHasErrors('reason');

        $report->refresh();

        $this->assertSame('pending_signatures', $report->signature_stage,
            'Nothing is sent back without a reason.');
        $this->assertSame(1, $report->signatures()->count(),
            'And no signature is set aside by a refused return.');
    }

    public function test_a_sealed_report_cannot_be_sent_back(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);
        $this->enrol($director);

        $report = $this->report($this->inspection([$inspector]));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->assertNotNull($report->fresh()->sealed_at);

        $this->actingAs($director)
            ->post(route('report.return', $report), ['reason' => self::REASON])
            ->assertStatus(422);

        $report->refresh();

        $this->assertNotNull($report->sealed_at);
        $this->assertSame(2, $report->signatures()->count(),
            'The signatures on a sealed report are not touched by a refused return.');
        $this->assertNull($report->returned_at);
    }

    public function test_an_officer_with_no_part_in_the_report_cannot_send_it_back(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $stranger  = $this->officer('HABIMANA Eric');
        $this->enrol($inspector);

        $report = $this->report($this->inspection([$inspector]));
        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($stranger)
            ->post(route('report.return', $report), ['reason' => self::REASON])
            ->assertForbidden();

        $this->assertSame('pending_signatures', $report->fresh()->signature_stage);
        $this->assertSame(1, $report->fresh()->signatures()->count());
    }

    /** A Director of another district has no more authority here than a stranger. */
    public function test_a_director_of_another_district_cannot_send_it_back(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $elsewhere = $this->officer('NIYONZIMA Paul', 'Director of Inspection', 'KICUKIRO');
        $this->enrol($inspector);

        $report = $this->report($this->inspection([$inspector]));
        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($elsewhere)
            ->post(route('report.return', $report), ['reason' => self::REASON])
            ->assertForbidden();

        $this->assertSame('pending_signatures', $report->fresh()->signature_stage);
    }

    /**
     * An officer on the visit may pull their own report back.
     *
     * They are the ones who have to correct it, and waiting for the
     * Director to notice a UPI they can already see is wrong serves
     * nobody.
     */
    public function test_an_officer_on_the_visit_may_send_the_report_back(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $second    = $this->officer('MUKAMANA Alice');
        $this->enrol($inspector);

        $report = $this->report($this->inspection([$inspector, $second]));
        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($second)
            ->post(route('report.return', $report), ['reason' => self::REASON])
            ->assertSessionHasNoErrors();

        $this->assertTrue($report->fresh()->isReturnedForCorrection());
    }

    /**
     * Returned once, it still cannot be deleted.
     *
     * A returned report reads as unsigned everywhere that asks whose
     * signature is owed - and must not read as unsigned here. Somebody
     * put their name to these findings, and that is the point of no
     * return for the report and for the inspection under it.
     */
    public function test_a_report_that_was_signed_before_it_came_back_cannot_be_deleted(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);

        $inspection = $this->inspection([$inspector]);
        $report     = $this->report($inspection);

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.return', $report), ['reason' => self::REASON]);

        $this->actingAs($inspector)
            ->delete(route('report.destroy', $report), [
                'confirm' => 'DELETE',
                'reason'  => 'Drawn up twice by mistake.',
            ])
            ->assertStatus(422);

        $this->assertNotNull(Document::find($report->id),
            'A report that has ever been signed stays on the record.');

        $this->actingAs($inspector)
            ->delete(route('inspection.destroy', $inspection), [
                'confirm' => 'DELETE',
                'reason'  => 'Recorded against the wrong premises.',
            ])
            ->assertSessionHasErrors('reason');

        $this->assertNotNull(Inspection::find($inspection->id));
    }

    /* ==============================================================
       Who hears about it
       ============================================================== */

    public function test_the_team_is_told_the_report_came_back_and_why(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $second    = $this->officer('MUKAMANA Alice');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);

        $report = $this->report($this->inspection([$inspector, $second]));
        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($director)->post(route('report.return', $report), ['reason' => self::REASON]);

        foreach ([$inspector, $second] as $officer) {
            Mail::assertSent(ReportReturnedForCorrection::class,
                fn (ReportReturnedForCorrection $mail) =>
                    $mail->hasTo($officer->email) && $mail->reason === self::REASON);
        }

        Mail::assertNotSent(ReportReturnedForCorrection::class,
            fn (ReportReturnedForCorrection $mail) => $mail->hasTo($director->email));
    }

    /** The reason is on the record as well as on the report. */
    public function test_the_return_is_written_to_the_transition_log(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);

        $report = $this->report($this->inspection([$inspector]));
        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.return', $report), ['reason' => self::REASON]);

        $note = $report->fresh()->transitionLog->last();

        $this->assertSame($director->id, $note->actor_id);
        $this->assertStringContainsString(self::REASON, $note->comment);
        $this->assertStringContainsString($inspector->name, $note->comment,
            'Whose signature was set aside is part of what happened.');
    }

    /** And it lands on the desk of the officer who has to fix it. */
    public function test_my_box_lists_a_returned_report_as_returned(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);

        $report = $this->report($this->inspection([$inspector]));
        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->assertCount(0, app(Workload::class)->desk($inspector)['returned']);

        $this->actingAs($director)->post(route('report.return', $report), ['reason' => self::REASON]);

        $returned = app(Workload::class)->desk($inspector->fresh())['returned'];

        $this->assertCount(1, $returned);
        $this->assertSame($report->id, $returned->first()->id);
    }

    /* ==============================================================
       The screen
       ============================================================== */

    /**
     * The button is on the screen of whoever may use it, and the reason
     * is on the screen the team comes back to.
     *
     * A way back nobody can find is no way back: the whole of this
     * feature, from the officer's side, is one button and one sentence.
     */
    public function test_the_screen_offers_the_return_and_then_states_the_reason(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $stranger  = $this->officer('HABIMANA Eric');
        $this->enrol($inspector);

        $inspection = $this->inspection([$inspector]);
        $report     = $this->report($inspection);

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($director)->get(route('inspection.show', $inspection))
            ->assertOk()
            ->assertSee('Return for correction');

        $this->actingAs($stranger)->get(route('inspection.show', $inspection))
            ->assertOk()
            ->assertDontSee('Return for correction');

        $this->actingAs($director)->post(route('report.return', $report), ['reason' => self::REASON]);

        $this->actingAs($inspector)->get(route('inspection.show', $inspection))
            ->assertOk()
            ->assertSee('Report returned for correction')
            ->assertSee(self::REASON)
            ->assertSee($director->name)
            ->assertSee('Submit for signature');
    }

    /* ==============================================================
       A desk review's own chain
       ============================================================== */

    /**
     * The Senior Inspector, who seals a desk review's report, can send
     * it back instead - which is the office the question arises in most
     * often, since it reads the file rather than the premises.
     */
    public function test_the_senior_inspector_can_send_back_a_desk_review_report(): void
    {
        $reviewer = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $senior   = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        $this->enrol($reviewer);
        $this->enrol($director);

        $report = $this->report($this->inspection([$reviewer], 'desk_review'));

        $this->actingAs($reviewer)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->assertNull($report->fresh()->sealed_at,
            "The Senior Inspector's signature is what seals a desk review's report.");

        $this->actingAs($senior)
            ->post(route('report.return', $report), ['reason' => self::REASON])
            ->assertSessionHasNoErrors();

        $report->refresh();

        $this->assertTrue($report->isReturnedForCorrection());
        $this->assertSame(0, $report->signatures()->count(),
            "The reviewer's signature and the Director's verification both go.");
        $this->assertSame(2, $report->allSignatures()->count());
    }
}
