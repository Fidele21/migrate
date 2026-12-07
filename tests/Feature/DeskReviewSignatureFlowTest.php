<?php

namespace Tests\Feature;

use App\Mail\SignatureRequested;
use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\CertificateSigner;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A desk review's report takes a third signature above the ordinary two.
 *
 * Every other report seals on the Director of Inspection's own signature -
 * see SignatureFlowTest and DirectorDualSignatureTest, both of which cover
 * that chain and are left exactly as they were. A desk review's report
 * answers to one more: the Director's signature verifies it, and the
 * Senior Inspector's is what actually seals it and fixes the content -
 * that office and not the Chief Inspector, because it already verifies
 * at the CoK office and already decides a review sent back for one. See
 * Document::isDeskReviewReport(), ::sealingStages() and
 * ::deskReviewSignatureOwedBy().
 */
class DeskReviewSignatureFlowTest extends TestCase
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

    private function officer(string $name, string $role): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::where('code', 'GASABO')->value('id'),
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

    private function deskReview(User $inspector): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'KIMISAGARA PLAZA',
            'upi'       => '1/02/05/03/9001',
            'district'  => 'Gasabo',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'desk_review',
            'stage'           => 'ncp',
            'inspection_date' => '2026-09-20',
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => Inspection::COMPLETED,
            'decision'        => [Inspection::DECISION_COMPLIANT],
            'observations'    => 'The application and its drawings were read in full.',
            'recommendations' => 'None - the submission meets what is required.',
        ]);

        return $inspection->fresh();
    }

    private function report(Inspection $inspection): Document
    {
        return Document::create([
            'type'            => 'report',
            'inspection_id'   => $inspection->id,
            'district_id'     => $inspection->district_id,
            'title'           => 'Desk review report',
            'created_by'      => $inspection->inspector_id,
            'status'          => Document::PENDING_DIRECTOR,
            'signature_stage' => 'pending_signatures',
        ]);
    }

    /* ==============================================================
       The chain itself
       ============================================================== */

    public function test_the_report_does_not_seal_until_the_senior_inspector_signs(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $senior    = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        foreach ([$inspector, $director, $senior] as $u) {
            $this->enrol($u);
        }

        $report = $this->report($this->deskReview($inspector));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->assertNull($report->fresh()->sealed_at);

        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        /* The Director's signature is recorded, but it does not seal a
           desk review's report the way it would seal any other. */
        $this->assertNull($report->fresh()->sealed_at,
            "The Director's signature verifies a desk review's report; it must not seal it.");
        $this->assertSame(2, $report->fresh()->signatures()->count());

        $this->actingAs($senior)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNotNull($report->fresh()->sealed_at,
            "The Senior Inspector's signature is what seals a desk review's report.");
    }

    public function test_the_senior_inspector_cannot_seal_before_the_director_verifies(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $senior    = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        $this->enrol($inspector);
        $this->enrol($senior);

        $report = $this->report($this->deskReview($inspector));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($senior)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertStatus(422);

        $this->assertSame(1, $report->fresh()->signatures()->count());
        $this->assertNull($report->fresh()->sealed_at);
    }

    /** The Director of Inspection cannot seal a desk review's report alone. */
    public function test_the_director_alone_cannot_seal_a_desk_review_report(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);
        $this->enrol($director);

        $report = $this->report($this->deskReview($inspector));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNull($report->fresh()->sealed_at);

        /* And the Director is not asked for a second signature either -
           there is nothing further their own office gives here. */
        $this->actingAs($director)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertStatus(422);
    }

    /**
     * The Chief Inspector holds no signature in this chain.
     *
     * The office asked for the seal to be the Senior Inspector's, and
     * the Chief Inspector approves letters rather than reports - as
     * SignatureFlowTest already pins down for every other category.
     * Holding the most senior office is not the same as being in this
     * chain, and it has to stay that way or the stage meant for one
     * office answers to two.
     */
    public function test_a_chief_inspector_cannot_sign_a_desk_review_report(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $chief     = $this->officer('BAGAMBIKI Hubert', 'Chief Inspector');
        foreach ([$inspector, $director, $chief] as $u) {
            $this->enrol($u);
        }

        $report = $this->report($this->deskReview($inspector));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        /* Verified and waiting on its seal - and still not the Chief
           Inspector's to give. */
        $this->actingAs($chief)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertForbidden();

        $this->assertNull($report->fresh()->sealed_at);
    }

    /* ==============================================================
       Editable while not sealed
       ============================================================== */

    /**
     * Not sealed, not fixed - even past the point an ordinary report
     * would already be frozen.
     *
     * InspectionController::canEdit() only ever tests hasSealedReport(),
     * for every category - this is not a new rule for desk review, it is
     * the existing one, still true now that the seal sits one signature
     * later in the chain.
     */
    public function test_a_desk_review_stays_editable_through_every_stage_short_of_the_seal(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $senior    = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        foreach ([$inspector, $director, $senior] as $u) {
            $this->enrol($u);
        }

        $inspection = $this->deskReview($inspector);
        $report     = $this->report($inspection);

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($inspector)->get(route('inspection.edit', $inspection))
            ->assertOk();

        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->assertFalse($inspection->fresh()->hasSealedReport());
        $this->actingAs($inspector)->get(route('inspection.edit', $inspection))
            ->assertOk();

        $this->actingAs($senior)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->assertTrue($inspection->fresh()->hasSealedReport());
        $this->actingAs($inspector)->get(route('inspection.edit', $inspection))
            ->assertForbidden();
    }

    /* ==============================================================
       The signature block names both signers
       ============================================================== */

    public function test_the_signature_progress_names_the_director_and_the_senior_separately(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $senior    = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        foreach ([$inspector, $director, $senior] as $u) {
            $this->enrol($u);
        }

        $report = $this->report($this->deskReview($inspector));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $progress = $report->fresh()->signatureProgress();
        $this->assertNotNull($progress['director']);
        $this->assertNull($progress['senior']);

        $this->actingAs($senior)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $progress = $report->fresh()->signatureProgress();
        $this->assertNotNull($progress['director']);
        $this->assertNotNull($progress['senior']);
        $this->assertSame('RUKUNDO Augustin', $progress['senior']->signer_name);
    }

    /* ==============================================================
       Reports already part-signed when the rule arrived
       ============================================================== */

    /**
     * A combined signature sealed a desk review's report under the old
     * two-stage rule. It verifies one now, and the seal is still owed.
     *
     * Found on a real report: an officer who was the reviewer and held
     * the district's approval signed once at STAGE_BOTH, which closed
     * the report then and verifies it now. Barring anyone who had given
     * a verification from giving the seal left that report with nobody
     * able to close it - the office that could was the same person.
     *
     * The same answer signatureOwedBy() already gives one stage lower:
     * the signature that is owed is still owed, and is given as its own
     * act with its own timestamp. See deskReviewSignatureOwedBy().
     */
    public function test_a_report_combined_signed_under_the_old_rule_can_still_be_sealed(): void
    {
        /* One officer, both offices: the reviewer who also holds the
           seal, which is how the stuck report was signed. */
        $officer = $this->officer('ITANGISHAKA Fidele', 'Senior Inspector');
        $this->enrol($officer);

        $inspection = $this->deskReview($officer);
        $report     = $this->report($inspection);

        /* As the old rule left it: the team's signature, and a combined
           signature that was the approval then. */
        foreach ([Document::STAGE_INSPECTOR, Document::STAGE_BOTH] as $stage) {
            \App\Models\DocumentSignature::create([
                'document_id'  => $report->id,
                'signer_id'    => $officer->id,
                'signer_name'  => $officer->name,
                'signer_role'  => $officer->position,
                'stage'        => $stage,
                'content_hash' => $report->computeHash(),
                'signed_at'    => now(),
            ]);
        }

        $report = $report->fresh();

        $this->assertNull($report->sealed_at, 'the old combined signature no longer seals it');
        $this->assertSame(Document::STAGE_SENIOR, $report->signatureOwedBy($officer->fresh()),
            'the seal is still owed, and this officer holds it');

        $this->actingAs($officer)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNotNull($report->fresh()->sealed_at);

        /* Three rows, three acts, three times - nothing was rewritten to
           stand for something it was not. */
        $this->assertSame(3, $report->fresh()->signatures()->count());
        $this->assertSame(
            [Document::STAGE_INSPECTOR, Document::STAGE_BOTH, Document::STAGE_SENIOR],
            $report->fresh()->signatures()->orderBy('signed_at')->orderBy('id')->pluck('stage')->all()
        );
    }

    /** And a Director who does not hold the seal still cannot give it. */
    public function test_verifying_does_not_hand_the_seal_to_an_office_without_it(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director   = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($inspector);
        $this->enrol($director);

        $report = $this->report($this->deskReview($inspector));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        $this->assertNull($report->fresh()->signatureOwedBy($director->fresh()));
        $this->assertNull($report->fresh()->sealed_at);
    }

    /* ==============================================================
       How the Senior Inspector finds out
       ============================================================== */

    /**
     * The seal is not a signature anybody has to be told about twice.
     *
     * A report waiting on an office that does not know it is waiting is
     * the failure SignatureFlowTest was written for, and a third stage
     * is a third chance to make it. Four things carry it, and all four
     * read the same question - Document::signatureOwedBy(), through
     * awaitingSignatureFrom():
     *
     *   the My Box list, which is where the signature is given from
     *   the topbar's own My Box badge (see AppServiceProvider)
     *   the dashboard's Inbox button (see DashboardController::inboxFor)
     *   and an email, the moment the Director's verification lands
     *
     * What is asserted here is the two a test can see end to end: the
     * list, and the email. The badge and the Inbox button count the
     * same query the list filters on, which is the point of there
     * being one question rather than four.
     */
    public function test_my_box_shows_the_senior_inspector_the_report_once_the_director_verifies(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $senior    = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        foreach ([$inspector, $director, $senior] as $u) {
            $this->enrol($u);
        }

        $report = $this->report($this->deskReview($inspector));

        /* Before anybody has signed, it is the reviewer's own and not
           on the Senior Inspector's desk. */
        $this->actingAs($senior)->get(route('mybox'))
            ->assertOk()->assertDontSee('KIMISAGARA PLAZA');

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        /* Still not theirs: the Director has to verify it first, and an
           office shown work it cannot act on learns to stop looking. */
        $this->actingAs($senior)->get(route('mybox'))
            ->assertOk()->assertDontSee('KIMISAGARA PLAZA');

        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        /* Verified - so now it is on their desk, and the signing screen
           it links to is the one that seals. */
        $this->actingAs($senior)->get(route('mybox'))
            ->assertOk()
            ->assertSee('KIMISAGARA PLAZA')
            ->assertSee(route('inspection.show', $report->inspection_id), false);

        $this->assertTrue($report->fresh()->awaitingSignatureFrom($senior->fresh()));
    }

    /** And they are told, rather than having to go and look. */
    public function test_the_senior_inspector_is_emailed_when_the_director_verifies(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $senior    = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        foreach ([$inspector, $director, $senior] as $u) {
            $this->enrol($u);
        }

        $report = $this->report($this->deskReview($inspector));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        /* Nothing yet: the Senior Inspector cannot seal a report the
           Director has not verified. */
        Mail::assertNotSent(SignatureRequested::class, fn ($mail) => $mail->hasTo($senior->email));

        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        Mail::assertSent(SignatureRequested::class, fn ($mail) =>
            $mail->hasTo($senior->email) && $mail->isApprover === true);
    }

    /** Nor is the Director asked again once they have verified it. */
    public function test_the_director_is_not_emailed_again_after_verifying(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $senior    = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        foreach ([$inspector, $director, $senior] as $u) {
            $this->enrol($u);
        }

        $report = $this->report($this->deskReview($inspector));

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        Mail::assertNotSent(SignatureRequested::class, fn ($mail) =>
            $mail->hasTo($director->email) && $mail->signedByName === $director->name);

        /* And once it is sealed, it is off every desk. */
        $this->actingAs($senior)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($senior)->get(route('mybox'))
            ->assertOk()->assertDontSee('KIMISAGARA PLAZA');
    }

    /* ==============================================================
       What the sealed document says
       ============================================================== */

    /**
     * The two offices above the reviewer do not do the same thing, and
     * the document says which was which.
     *
     * A reader at the One Stop Center's counter holds the paper and
     * cannot ask the platform. Rendered the way the download produces
     * it - the same shape ReportSignatureAppearanceTest renders - and
     * report-pdf.blade.php prints the same two words from the same two
     * stages.
     */
    public function test_the_report_names_the_verification_and_the_approval_separately(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $senior    = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        foreach ([$inspector, $director, $senior] as $u) {
            $this->enrol($u);
        }

        $inspection = $this->deskReview($inspector);
        $report     = $this->report($inspection);

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);
        $this->actingAs($senior)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $inspection = $inspection->fresh();
        $inspection->load(['answers', 'entity.inspections', 'faults.fault', 'team']);

        $html = view('inspection.report-word', [
            'inspection' => $inspection,
            'answers'    => $inspection->answers->keyBy('item_id'),
            'history'    => $inspection->entity->inspections,
            'director'   => null,
        ])->render();

        $this->assertStringContainsString('Verified', $html);
        $this->assertStringContainsString('Approved and sealed', $html);
        $this->assertStringContainsString('IYAMUREMYE Jean', $html);
        $this->assertStringContainsString('RUKUNDO Augustin', $html);
    }

    public function test_the_sealing_check_is_dynamic_per_document(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $report    = $this->report($this->deskReview($inspector));

        $this->assertSame([Document::STAGE_SENIOR], $report->sealingStages());

        $this->assertSame(
            [Document::STAGE_DIRECTOR, Document::STAGE_BOTH],
            (new Document(['type' => 'report']))->sealingStages()
        );
    }
}
