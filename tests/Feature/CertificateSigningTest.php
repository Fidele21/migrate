<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\User;
use App\Models\UserCertificate;
use App\Services\CertificateSigner;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Signing with a certificate, and the things that must not be possible.
 *
 * Certificates are minted here rather than committed as fixtures: a real
 * signing key has no business living in a repository, and a generated one
 * exercises the same code paths.
 */
class CertificateSigningTest extends TestCase
{
    use RefreshDatabase;

    private CertificateSigner $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->signer = new CertificateSigner();
    }

    /**
     * A throwaway PKCS#12 for a given name.
     *
     * @return array{0: string, 1: string} the bundle and its password
     */
    private function certificateFor(string $commonName, int $daysValid = 365): array
    {
        $config = $this->opensslConfig();

        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $config);

        $csr = openssl_csr_new([
            'countryName'         => 'RW',
            'stateOrProvinceName' => 'Kigali',
            'localityName'        => 'Kigali',
            'organizationName'    => 'City of Kigali',
            'commonName'          => $commonName,
        ], $key, ['digest_alg' => 'sha256'] + $config);

        $this->assertNotFalse($csr, 'Could not build a test certificate request.');

        $cert = openssl_csr_sign($csr, null, $key, $daysValid, ['digest_alg' => 'sha256'] + $config);
        $this->assertNotFalse($cert, 'Could not sign the test certificate.');

        $password = 'Test-P12-Pass';
        $bundle   = '';
        $this->assertTrue(openssl_pkcs12_export($cert, $bundle, $key, $password));

        return [$bundle, $password];
    }

    /**
     * Generating a certificate needs an openssl.cnf; using one does not.
     * The path differs by platform, so it is found rather than assumed.
     */
    private function opensslConfig(): array
    {
        foreach ([getenv('OPENSSL_CONF'), 'C:/php/extras/ssl/openssl.cnf',
                  '/etc/ssl/openssl.cnf', '/usr/lib/ssl/openssl.cnf'] as $path) {
            if ($path && is_readable($path)) {
                return ['config' => $path];
            }
        }

        return [];
    }

    private function officer(string $name = 'ITANGISHAKA Fidele'): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'district_id' => District::where('code', 'GASABO')->value('id'),
            'is_active'   => true,
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    public function test_an_officer_can_register_their_certificate(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele');

        $cert = $this->signer->register($user, $bundle, $password);

        $this->assertSame($user->id, $cert->user_id);
        $this->assertSame('ITANGISHAKA Fidele', $cert->subject_name);
        $this->assertSame(64, strlen($cert->fingerprint));
        $this->assertTrue($cert->isUsable());
        $this->assertTrue($user->fresh()->canSignWithCertificate());
    }

    /** The password is the whole protection. It must never be persisted. */
    public function test_the_password_is_never_stored(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele');

        $cert = $this->signer->register($user, $bundle, $password);

        $row = (array) \DB::table('user_certificates')->find($cert->id);

        foreach ($row as $column => $value) {
            if (is_string($value)) {
                $this->assertStringNotContainsString(
                    $password, $value,
                    "The certificate password must not appear in {$column}."
                );
            }
        }
    }

    /** At rest the bundle must be unreadable without the application key. */
    public function test_the_bundle_is_encrypted_in_the_database(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele');

        $cert  = $this->signer->register($user, $bundle, $password);
        $store = \DB::table('user_certificates')->where('id', $cert->id)->value('bundle');

        $this->assertNotSame(base64_encode($bundle), $store);
        $this->assertStringNotContainsString('PRIVATE KEY', $store);
        // ...but the application can still read it back.
        $this->assertSame(base64_encode($bundle), $cert->fresh()->bundle);
    }

    public function test_a_wrong_password_is_refused_at_registration(): void
    {
        $user = $this->officer();
        [$bundle] = $this->certificateFor('ITANGISHAKA Fidele');

        $this->expectException(ValidationException::class);
        $this->signer->register($user, $bundle, 'not-the-password');
    }

    /** A certificate must belong to the person signing with it. */
    public function test_a_certificate_naming_somebody_else_is_refused(): void
    {
        $user = $this->officer('ITANGISHAKA Fidele');
        [$bundle, $password] = $this->certificateFor('MUKAMANA Claire');

        $this->expectException(ValidationException::class);
        $this->signer->register($user, $bundle, $password);
    }

    /** Case and word order vary between a certificate and an account. */
    public function test_the_name_check_tolerates_case_and_order(): void
    {
        $user = $this->officer('Fidele ITANGISHAKA');
        [$bundle, $password] = $this->certificateFor('itangishaka fidele');

        $cert = $this->signer->register($user, $bundle, $password);

        $this->assertSame('itangishaka fidele', $cert->subject_name);
    }

    /**
     * GovCA appends a digit when it reissues to the same person, so the
     * holder of "ITANGISHAKA Fidele" gets "ITANGISHAKA Fidele2".
     */
    public function test_a_reissued_certificate_with_a_digit_suffix_is_accepted(): void
    {
        $user = $this->officer('ITANGISHAKA Fidele');
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele2');

        $cert = $this->signer->register($user, $bundle, $password);

        // Recorded exactly as the certificate states it, suffix and all.
        $this->assertSame('ITANGISHAKA Fidele2', $cert->subject_name);
    }

    /** Tolerating a suffix must not tolerate a different person. */
    public function test_the_digit_suffix_rule_still_refuses_another_name(): void
    {
        $user = $this->officer('ITANGISHAKA Fidele');
        [$bundle, $password] = $this->certificateFor('MUKAMANA Claire2');

        $this->expectException(ValidationException::class);
        $this->signer->register($user, $bundle, $password);
    }

    /** Nor a name that merely shares one word. */
    public function test_a_shared_first_name_is_not_enough(): void
    {
        $user = $this->officer('ITANGISHAKA Fidele');
        [$bundle, $password] = $this->certificateFor('NSHIMIYIMANA Fidele');

        $this->expectException(ValidationException::class);
        $this->signer->register($user, $bundle, $password);
    }

    public function test_the_same_certificate_cannot_be_claimed_by_two_accounts(): void
    {
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele');

        $this->signer->register($this->officer('ITANGISHAKA Fidele'), $bundle, $password);

        $this->expectException(ValidationException::class);
        $this->signer->register($this->officer('ITANGISHAKA Fidele'), $bundle, $password);
    }

    public function test_signing_then_verifying_succeeds(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele');
        $cert = $this->signer->register($user, $bundle, $password);

        $payload   = hash('sha256', 'Inspection report|<p>Findings</p>');
        $signature = $this->signer->sign($cert, $password, $payload);

        $this->assertTrue($this->signer->verify($cert, $payload, $signature));
    }

    /** The point of the exercise: altered content breaks the signature. */
    public function test_a_changed_document_fails_verification(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele');
        $cert = $this->signer->register($user, $bundle, $password);

        $signature = $this->signer->sign($cert, $password, hash('sha256', 'Report|<p>Findings</p>'));

        $this->assertFalse($this->signer->verify(
            $cert, hash('sha256', 'Report|<p>Findings altered</p>'), $signature
        ));
    }

    /** Verification must need no secret, or an auditor cannot use it. */
    public function test_verification_needs_only_the_public_certificate(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele');
        $cert = $this->signer->register($user, $bundle, $password);

        $payload   = hash('sha256', 'Report|<p>Findings</p>');
        $signature = $this->signer->sign($cert, $password, $payload);

        /* Only the public certificate survives; the bundle is discarded. */
        $publicOnly = new UserCertificate(['certificate_pem' => $cert->certificate_pem]);

        $this->assertTrue($this->signer->verify($publicOnly, $payload, $signature));
    }

    public function test_signing_with_a_wrong_password_is_refused(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele');
        $cert = $this->signer->register($user, $bundle, $password);

        $this->expectException(ValidationException::class);
        $this->signer->sign($cert, 'wrong', hash('sha256', 'Report'));
    }

    public function test_a_withdrawn_certificate_cannot_sign(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele');
        $cert = $this->signer->register($user, $bundle, $password);

        $cert->update(['revoked_at' => now(), 'revoked_reason' => 'Key suspected compromised.']);

        $this->assertFalse($cert->fresh()->isUsable());
        $this->expectException(ValidationException::class);
        $this->signer->sign($cert->fresh(), $password, hash('sha256', 'Report'));
    }

    /** A renewal supersedes the old one without destroying its history. */
    public function test_registering_a_renewal_withdraws_the_previous_certificate(): void
    {
        $user = $this->officer();

        [$first, $firstPass] = $this->certificateFor('ITANGISHAKA Fidele');
        $old = $this->signer->register($user, $first, $firstPass);

        [$second, $secondPass] = $this->certificateFor('ITANGISHAKA Fidele');
        $new = $this->signer->register($user, $second, $secondPass);

        $this->assertNotSame($old->fingerprint, $new->fingerprint);
        $this->assertTrue($old->fresh()->isRevoked());
        $this->assertFalse($new->fresh()->isRevoked());
        $this->assertSame($new->id, $user->fresh()->activeCertificate()->id);
        // The old one is kept, so its signatures remain checkable.
        $this->assertDatabaseHas('user_certificates', ['id' => $old->id]);
    }

    /**
     * openssl will not backdate an expiry, so the clock is moved past it
     * instead - which is also closer to what actually happens.
     */
    public function test_an_expired_certificate_is_refused_at_registration(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele', 1);

        $this->travelTo(now()->addDays(3));

        $this->expectException(ValidationException::class);
        $this->signer->register($user, $bundle, $password);
    }

    /** A certificate that lapses after registration stops signing. */
    public function test_a_certificate_that_expires_can_no_longer_sign(): void
    {
        $user = $this->officer();
        [$bundle, $password] = $this->certificateFor('ITANGISHAKA Fidele', 1);
        $cert = $this->signer->register($user, $bundle, $password);

        $this->assertTrue($cert->isUsable());

        $this->travelTo(now()->addDays(3));

        $cert = $cert->fresh();
        $this->assertFalse($cert->isUsable());
        $this->assertStringContainsString('expired', $cert->unusableReason());

        $this->expectException(ValidationException::class);
        $this->signer->sign($cert, $password, hash('sha256', 'Report'));
    }

    public function test_a_file_that_is_not_a_certificate_is_refused(): void
    {
        $this->expectException(ValidationException::class);
        $this->signer->register($this->officer(), 'this is not a p12 file', 'anything');
    }
}
