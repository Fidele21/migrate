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

    public function test_signing_without_a_password_is_refused(): void
    {
        $inspector = $this->inspector();
        $report    = $this->reportFor($inspector);

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['remark' => 'Looks right'])
            ->assertSessionHasErrors('password');

        $this->assertSame(0, $report->signatures()->count());
    }

    public function test_signing_with_a_wrong_password_is_refused(): void
    {
        $inspector = $this->inspector();
        $report    = $this->reportFor($inspector);

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['password' => 'not-my-password'])
            ->assertSessionHasErrors('password');

        $this->assertSame(0, $report->signatures()->count());
    }

    /** No certificate yet: the account password still authorises the act. */
    public function test_the_account_password_signs_when_there_is_no_certificate(): void
    {
        $inspector = $this->inspector();
        $report    = $this->reportFor($inspector);

        $this->actingAs($inspector)
            ->post(route('report.sign', $report), ['password' => self::PASSWORD])
            ->assertSessionHasNoErrors();

        $signature = $report->signatures()->firstOrFail();

        $this->assertSame('registered', $signature->signature_method);
        $this->assertNull($signature->certificate_id);
        $this->assertNull($signature->signature_value);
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

    public function test_approving_a_letter_without_a_password_is_refused(): void
    {
        $chief  = $this->chiefInspector();
        $letter = $this->letterAwaitingApproval($this->inspector());

        $this->actingAs($chief)
            ->post(route('letter.advance', $letter), ['comment' => 'Approved'])
            ->assertSessionHasErrors('password');

        $this->assertSame(Document::PENDING_CHIEF, $letter->fresh()->status);
        $this->assertSame(0, $letter->signatures()->count());
    }

    public function test_approving_a_letter_with_a_wrong_password_is_refused(): void
    {
        $chief  = $this->chiefInspector();
        $letter = $this->letterAwaitingApproval($this->inspector());

        $this->actingAs($chief)
            ->post(route('letter.advance', $letter), ['password' => 'wrong'])
            ->assertSessionHasErrors('password');

        $this->assertSame(Document::PENDING_CHIEF, $letter->fresh()->status);
    }

    public function test_a_chief_inspector_with_a_certificate_signs_the_letter_cryptographically(): void
    {
        $chief = $this->chiefInspector();
        [$bundle, $certPassword] = $this->certificateFor('KAYITESI Chief');

        $signer      = app(CertificateSigner::class);
        $certificate = $signer->register($chief, $bundle, $certPassword);

        $letter = $this->letterAwaitingApproval($this->inspector());

        $this->actingAs($chief)
            ->post(route('letter.advance', $letter), ['password' => $certPassword])
            ->assertSessionHasNoErrors();

        $letter    = $letter->fresh();
        $signature = $letter->signatures()->firstOrFail();

        $this->assertSame(Document::APPROVED, $letter->status);
        $this->assertSame('certificate', $signature->signature_method);
        $this->assertTrue($signer->verify(
            $certificate->fresh(), $signature->content_hash, $signature->signature_value
        ));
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
