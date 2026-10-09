<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\CertificateSigner;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Signing a report is an act that has to be authorised.
 *
 * Before this, a signature needed only a click: anyone who found a screen
 * unlocked could sign as the officer logged into it, and the register would
 * show a genuine signature. A password closes that, and where the officer
 * has registered a certificate the signature becomes provable as well.
 */
class ReportSigningPasswordTest extends TestCase
{
    use RefreshDatabase;

    private const PASSWORD = 'officer-password';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function inspector(string $name = 'ITANGISHAKA Fidele'): User
    {
        $user = User::factory()->create([
            'name'           => $name,
            'password'       => bcrypt(self::PASSWORD),
            'district_id'    => District::where('code', 'GASABO')->value('id'),
            'is_active'      => true,
            'signature_path' => 'signatures/test.png',
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    /** A report open for signature, with this officer on the visit. */
    private function reportFor(User $inspector): Document
    {
        $entity = Entity::create(['type_code' => 'BUILDING', 'name' => 'Nyarugenge Plaza']);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'BUILDING',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
        ]);

        return Document::create([
            'type'            => 'report',
            'status'          => Document::DRAFT,
            'signature_stage' => 'pending_signatures',
            'district_id'     => $inspector->district_id,
            'title'           => 'Inspection report',
            'body_html'       => '<p>Findings</p>',
            'created_by'      => $inspector->id,
            'inspection_id'   => $inspection->id,
        ]);
    }

    /** Certificates are minted rather than committed. */
    private function certificateFor(string $commonName): array
    {
        $config = [];
        foreach ([getenv('OPENSSL_CONF'), 'C:/php/extras/ssl/openssl.cnf',
                  '/etc/ssl/openssl.cnf', '/usr/lib/ssl/openssl.cnf'] as $path) {
            if ($path && is_readable($path)) { $config = ['config' => $path]; break; }
        }

        $key  = openssl_pkey_new(['private_key_bits' => 2048] + $config);
        $csr  = openssl_csr_new(['countryName' => 'RW', 'commonName' => $commonName], $key,
                                ['digest_alg' => 'sha256'] + $config);
        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'] + $config);

        $bundle = '';
        openssl_pkcs12_export($cert, $bundle, $key, 'Cert-Pass-1');

        return [$bundle, 'Cert-Pass-1'];
    }

    /** Enrol an officer so the password is the only thing being tested. */
    private function enrol(User $user): string
    {
        [$bundle, $password] = $this->certificateFor($user->name);

        app(CertificateSigner::class)->register($user, $bundle, $password);

        return $password;
    }

    public function test_signing_without_a_password_is_refused(): void
    {
        $inspector = $this->inspector();
        $this->enrol($inspector);
        $report = $this->reportFor($inspector);

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['remark' => 'Looks right'])
            ->assertSessionHasErrors('password');

        $this->assertSame(0, $report->signatures()->count());
    }

    public function test_signing_with_a_wrong_password_is_refused(): void
    {
        $inspector = $this->inspector();
        $this->enrol($inspector);
        $report = $this->reportFor($inspector);

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['password' => 'not-my-password'])
            ->assertSessionHasErrors();

        $this->assertSame(0, $report->signatures()->count());
    }

    /** No certificate yet: the account password still authorises the act. */
    /**
     * An account password is not a signature, and no longer stands in for one.
     *
     * It proves that whoever was at the keyboard knew a secret this database
     * can check, and it produces nothing a recipient could ever verify -
     * nothing that survives somebody with write access to the database. For
     * documents served on businesses and capable of being produced in court,
     * that is not good enough, so signing without a certificate is refused
     * outright rather than recorded as a weaker kind of signature.
     */
    public function test_signing_without_a_certificate_is_refused(): void
    {
        $inspector = $this->inspector();
        $report    = $this->reportFor($inspector);

        $this->assertFalse($inspector->canSignWithCertificate());

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['password' => self::PASSWORD])
            ->assertStatus(422);

        $this->assertSame(0, $report->signatures()->count());
    }

    /** And the refusal says what to do about it. */
    public function test_the_refusal_names_the_remedy(): void
    {
        $inspector = $this->inspector();
        $report    = $this->reportFor($inspector);

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['password' => self::PASSWORD])
            ->assertSee('My Account', false);
    }

    /** With a certificate, the signature becomes provable. */
    public function test_a_certificate_holder_produces_a_verifiable_signature(): void
    {
        $inspector = $this->inspector();
        [$bundle, $certPassword] = $this->certificateFor('ITANGISHAKA Fidele');

        $signer      = app(CertificateSigner::class);
        $certificate = $signer->register($inspector, $bundle, $certPassword);

        $report = $this->reportFor($inspector);

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['password' => $certPassword])
            ->assertSessionHasNoErrors();

        $signature = $report->signatures()->firstOrFail();

        $this->assertSame('certificate', $signature->signature_method);
        $this->assertSame($certificate->id, $signature->certificate_id);
        $this->assertSame('RSA-SHA256', $signature->signature_algorithm);
        $this->assertNotNull($signature->signature_value);

        // The recorded signature checks out against the stored certificate.
        $this->assertTrue($signer->verify(
            $certificate->fresh(), $signature->content_hash, $signature->signature_value
        ));
    }

    /** A certificate holder's account password must not pass instead. */
    public function test_the_account_password_will_not_do_once_a_certificate_is_registered(): void
    {
        $inspector = $this->inspector();
        [$bundle, $certPassword] = $this->certificateFor('ITANGISHAKA Fidele');
        app(CertificateSigner::class)->register($inspector, $bundle, $certPassword);

        $report = $this->reportFor($inspector);

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['password' => self::PASSWORD])
            ->assertSessionHasErrors();

        $this->assertSame(0, $report->signatures()->count());
    }

    /* ==============================================================
       The letter the premises actually receives
       ============================================================== */

    private function chiefInspector(): User
    {
        $user = User::factory()->create([
            'name'           => 'KAYITESI Chief',
            'password'       => bcrypt(self::PASSWORD),
            'district_id'    => null,
            'is_active'      => true,
            'signature_path' => 'signatures/chief.png',
        ]);
        $user->assignRole('Chief Inspector');

        return $user->fresh();
    }

    private function letterAwaitingApproval(User $author): Document
    {
        return Document::create([
            'type'        => 'letter',
            'letter_type' => 'enforcement',
            'status'      => Document::PENDING_CHIEF,
            'district_id' => District::where('code', 'GASABO')->value('id'),
            'title'       => 'Enforcement notice',
            'body_html'   => '<p>Requirements</p>',
            'created_by'  => $author->id,
        ]);
    }

    /**
     * Approving a letter asks nothing of the kind a report's closing
     * signature does - no password, no certificate. It is signed by
     * hand once printed, not here.
     */
    public function test_approving_a_letter_needs_no_password(): void
    {
        $chief  = $this->chiefInspector();
        $letter = $this->letterAwaitingApproval($this->inspector());

        $this->actingAs($chief)
            ->post(route('letter.advance', $letter), ['comment' => 'Approved'])
            ->assertSessionHasNoErrors();

        $this->assertSame(Document::APPROVED, $letter->fresh()->status);
    }

    /**
     * A certificate registered for reports makes no difference here
     * either - approving a letter never asks for one.
     */
    public function test_a_registered_certificate_is_not_asked_of_a_letter(): void
    {
        $chief = $this->chiefInspector();
        [$bundle, $certPassword] = $this->certificateFor('KAYITESI Chief');
        app(CertificateSigner::class)->register($chief, $bundle, $certPassword);

        $letter = $this->letterAwaitingApproval($this->inspector());

        $this->actingAs($chief)
            ->post(route('letter.advance', $letter))
            ->assertSessionHasNoErrors();

        $this->assertSame(Document::APPROVED, $letter->fresh()->status);
    }

    /**
     * Nothing is signed - who approved it is recorded in the transition
     * log every move already writes to, the same place a verification
     * step records its own actor.
     */
    public function test_approving_a_letter_creates_no_signature(): void
    {
        $chief  = $this->chiefInspector();
        $letter = $this->letterAwaitingApproval($this->inspector());

        $this->actingAs($chief)->post(route('letter.advance', $letter));

        $letter = $letter->fresh();

        $this->assertSame(0, $letter->signatures()->count());
        $this->assertSame(
            $chief->id,
            $letter->transitionLog()->where('to_status', Document::APPROVED)->value('actor_id')
        );
    }

    /** Altering the report afterwards must break the cryptographic proof. */
    public function test_editing_the_report_after_signing_invalidates_the_signature(): void
    {
        $inspector = $this->inspector();
        [$bundle, $certPassword] = $this->certificateFor('ITANGISHAKA Fidele');
        $signer      = app(CertificateSigner::class);
        $certificate = $signer->register($inspector, $bundle, $certPassword);

        $report = $this->reportFor($inspector);

        $this->actingAs($inspector)->post(route('report.sign', $report), ['password' => $certPassword]);

        $signature = $report->signatures()->firstOrFail();

        /* Straight to the database, as a tamperer would. */
        \DB::table('documents')->where('id', $report->id)
            ->update(['body_html' => '<p>Findings quietly altered</p>']);

        $this->assertFalse($signer->verify(
            $certificate->fresh(),
            $report->fresh()->computeHash(),
            $signature->signature_value
        ));
    }
}
