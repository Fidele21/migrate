<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\User;
use App\Services\CertificateSigner;
use App\Services\LegacyPkcs12;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Registering a certificate encrypted the way authorities actually issue them.
 *
 * GovCA hands out PKCS#12 files using SHA1-3DES for the key and RC2-40 for
 * the certificates. OpenSSL 3 keeps those ciphers in a legacy provider that
 * is not loaded by default, so PHP cannot open such a file at all - the
 * password is never even reached, and the failure looks exactly like a wrong
 * password. Rather than asking every officer to run openssl by hand, the
 * file is converted on upload.
 *
 * The fixture here is genuinely legacy-encrypted, produced by the same
 * command line an authority would use, because a test that re-encrypted it
 * in PHP would produce a modern file and prove nothing.
 */
class LegacyCertificateConversionTest extends TestCase
{
    use RefreshDatabase;

    private CertificateSigner $signer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->signer = new CertificateSigner();

        $this->locateOpenssl();

        if (! LegacyPkcs12::available()) {
            $this->markTestSkipped('No openssl command able to read legacy PKCS#12 on this machine.');
        }
    }

    /**
     * Point the conversion at an openssl this machine actually has.
     *
     * On the server it is on PATH and nothing here applies. On a Windows
     * development machine it usually is not - the one that comes with Git is
     * on PATH inside Git Bash and nowhere else - so a few known locations are
     * tried rather than skipping the whole file and testing nothing.
     */
    private function locateOpenssl(): void
    {
        LegacyPkcs12::forgetProbe();

        if (LegacyPkcs12::available()) {
            return;
        }

        foreach ([getenv('OPENSSL_BINARY'),
                  'C:/Program Files/Git/mingw64/bin/openssl.exe',
                  'C:/Program Files/Git/usr/bin/openssl.exe',
                  'C:/xampp/apache/bin/openssl.exe',
                  '/usr/bin/openssl'] as $candidate) {
            if (! $candidate || ! is_file($candidate)) {
                continue;
            }

            config(['certificates.openssl' => $candidate]);
            LegacyPkcs12::forgetProbe();

            if (LegacyPkcs12::available()) {
                return;
            }
        }
    }

    /* ==============================================================
       Fixtures
       ============================================================== */

    /** A modern PKCS#12, which PHP can read unaided. */
    private function modernCertificate(string $commonName, string $password): string
    {
        $config = $this->opensslConfig();

        $key = openssl_pkey_new(
            ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $config
        );

        $csr = openssl_csr_new([
            'countryName'      => 'RW',
            'localityName'     => 'Kigali',
            'organizationName' => 'City of Kigali',
            'commonName'       => $commonName,
        ], $key, ['digest_alg' => 'sha256'] + $config);

        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'] + $config);

        $bundle = '';
        $this->assertTrue(openssl_pkcs12_export($cert, $bundle, $key, $password));

        return $bundle;
    }

    /**
     * The same certificate, re-encrypted the old way by the openssl command.
     *
     * -legacy is what an authority's tooling effectively does: 3DES for the
     * key, RC2-40 for the certificates, SHA-1 throughout.
     */
    private function legacyCertificate(string $commonName, string $password): string
    {
        $modern = $this->modernCertificate($commonName, $password);

        $in  = tempnam(sys_get_temp_dir(), 'mod');
        $pem = tempnam(sys_get_temp_dir(), 'pem');
        $out = tempnam(sys_get_temp_dir(), 'leg');

        file_put_contents($in, $modern);

        $this->openssl(['pkcs12', '-in', $in, '-nodes', '-out', $pem, '-passin', 'stdin'], $password);
        $this->openssl([
            'pkcs12', '-export', '-in', $pem, '-out', $out, '-legacy',
            '-passout', 'stdin', '-name', $commonName,
        ], $password);

        $legacy = (string) file_get_contents($out);

        foreach ([$in, $pem, $out] as $path) {
            @unlink($path);
        }

        $this->assertNotSame('', $legacy, 'The legacy fixture was not produced.');
        $this->assertTrue($this->usesLegacyEncryption($legacy), 'The fixture is not legacy-encrypted.');

        return $legacy;
    }

    /** Whether PHP on this machine can open a bundle without help. */
    private function phpReads(string $bundle, string $password): bool
    {
        $parsed = [];

        while (openssl_error_string() !== false) {
            // drain, so nothing here leaks into a later assertion
        }

        return openssl_pkcs12_read($bundle, $parsed, $password);
    }

    /**
     * Does this bundle use the old ciphers?
     *
     * Read from the file itself rather than assumed from how it was made, so
     * both the fixture and the conversion's output are judged the same way.
     */
    private function usesLegacyEncryption(string $bundle): bool
    {
        $described = $this->describe($bundle);

        return str_contains($described, 'rc2') || str_contains($described, 'RC2')
            || str_contains($described, 'des-ede3') || str_contains($described, 'DES-EDE3');
    }

    /** The algorithm names openssl reports for a bundle's encryption. */
    private function describe(string $bundle): string
    {
        $path = tempnam(sys_get_temp_dir(), 'inf');
        file_put_contents($path, $bundle);

        $pipes   = [];
        $process = proc_open(
            [config('certificates.openssl', 'openssl'), 'pkcs12', '-in', $path, '-info',
             '-nokeys', '-noout', '-passin', 'stdin', '-legacy'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        fwrite($pipes[0], "Gov-Cert-Pass\n");
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);

        @unlink($path);

        return $out;
    }

    private function openssl(array $arguments, string $stdin): void
    {
        $pipes   = [];
        $process = proc_open(
            array_merge([config('certificates.openssl', 'openssl')], $arguments),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        $this->assertIsResource($process, 'openssl could not be run.');

        fwrite($pipes[0], $stdin . "\n");
        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        $this->assertSame(0, proc_close($process), 'openssl failed: ' . $err);
    }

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

    /* ==============================================================
       The conversion itself
       ============================================================== */

    public function test_a_legacy_file_becomes_one_php_can_read(): void
    {
        $password = 'Gov-Cert-Pass';
        $legacy   = $this->legacyCertificate('ITANGISHAKA Fidele', $password);

        $converted = (new LegacyPkcs12())->convert($legacy, $password);

        $parsed = [];
        $this->assertTrue(openssl_pkcs12_read($converted, $parsed, $password));
        $this->assertNotEmpty($parsed['cert']);
        $this->assertNotEmpty($parsed['pkey']);
    }

    /**
     * The output must actually be re-encrypted, not merely readable.
     *
     * A machine with the legacy provider loaded reads either file, so
     * "it opened" proves nothing there. The ciphers in the file do.
     */
    public function test_the_old_ciphers_are_gone_from_the_result(): void
    {
        $password = 'Gov-Cert-Pass';
        $legacy   = $this->legacyCertificate('ITANGISHAKA Fidele', $password);

        $converted = (new LegacyPkcs12())->convert($legacy, $password);

        $this->assertTrue($this->usesLegacyEncryption($legacy), 'The input should be the old kind.');
        $this->assertFalse($this->usesLegacyEncryption($converted), 'The output still uses old ciphers.');
        $this->assertStringContainsStringIgnoringCase('aes', $this->describe($converted));
    }

    /** The holder's password is theirs. Converting must not change it. */
    public function test_the_password_is_unchanged(): void
    {
        $password  = 'Gov-Cert-Pass';
        $converted = (new LegacyPkcs12())->convert(
            $this->legacyCertificate('ITANGISHAKA Fidele', $password), $password
        );

        $parsed = [];
        $this->assertFalse(openssl_pkcs12_read($converted, $parsed, 'something-else'));
        $this->assertTrue(openssl_pkcs12_read($converted, $parsed, $password));
    }

    /** Same certificate, or the signatures would not be the holder's. */
    public function test_the_certificate_is_the_same_one(): void
    {
        $password = 'Gov-Cert-Pass';
        $legacy   = $this->legacyCertificate('ITANGISHAKA Fidele', $password);

        $converted = (new LegacyPkcs12())->convert($legacy, $password);

        $parsed = [];
        openssl_pkcs12_read($converted, $parsed, $password);

        $this->assertSame(
            'ITANGISHAKA Fidele',
            openssl_x509_parse($parsed['cert'])['subject']['CN'] ?? null
        );
    }

    /** A wrong password cannot be converted into a right one. */
    public function test_a_wrong_password_still_fails(): void
    {
        $legacy = $this->legacyCertificate('ITANGISHAKA Fidele', 'Gov-Cert-Pass');

        $this->expectException(\RuntimeException::class);

        (new LegacyPkcs12())->convert($legacy, 'not-the-password');
    }

    /* ==============================================================
       Through registration, which is where the officer meets it
       ============================================================== */

    public function test_an_officer_registers_the_file_as_issued(): void
    {
        $officer  = $this->officer();
        $password = 'Gov-Cert-Pass';
        $legacy   = $this->legacyCertificate('ITANGISHAKA Fidele', $password);

        $certificate = $this->signer->register($officer, $legacy, $password);

        $this->assertSame('ITANGISHAKA Fidele', $certificate->subject_name);
        $this->assertNull($certificate->revoked_at);
    }

    /**
     * What is stored has to be what this server can open, not what arrived.
     *
     * Only meaningful on a server that cannot read the old kind - which is
     * the server this was written for. Where PHP reads it directly the file
     * is deliberately stored untouched, so there is nothing to assert.
     */
    public function test_the_stored_copy_is_the_converted_one(): void
    {
        $officer  = $this->officer();
        $password = 'Gov-Cert-Pass';
        $legacy   = $this->legacyCertificate('ITANGISHAKA Fidele', $password);

        if ($this->phpReads($legacy, $password)) {
            $this->markTestSkipped('This machine has the legacy provider loaded, so an old file '
                                 . 'is stored as uploaded and nothing is converted.');
        }

        $stored = base64_decode($this->signer->register($officer, $legacy, $password)->bundle, true);

        $this->assertNotSame($legacy, $stored);
        $this->assertFalse($this->usesLegacyEncryption($stored));

        $parsed = [];
        $this->assertTrue(openssl_pkcs12_read($stored, $parsed, $password));
    }

    /** Registration is not the point; signing is. */
    public function test_the_converted_certificate_signs_and_verifies(): void
    {
        $officer  = $this->officer();
        $password = 'Gov-Cert-Pass';

        $certificate = $this->signer->register(
            $officer, $this->legacyCertificate('ITANGISHAKA Fidele', $password), $password
        );

        $signature = $this->signer->sign($certificate, $password, 'the report as sealed');

        $this->assertTrue($this->signer->verify($certificate, 'the report as sealed', $signature));
        $this->assertFalse($this->signer->verify($certificate, 'the report as edited', $signature));
    }

    /** A converted file must not let somebody register a name not their own. */
    public function test_a_certificate_in_another_name_is_still_refused(): void
    {
        $officer  = $this->officer('MUKAMANA Claire');
        $password = 'Gov-Cert-Pass';
        $legacy   = $this->legacyCertificate('ITANGISHAKA Fidele', $password);

        $this->expectException(ValidationException::class);

        $this->signer->register($officer, $legacy, $password);
    }

    /** The wrong password must read as the wrong password, not as an old file. */
    public function test_a_wrong_password_is_reported_as_such(): void
    {
        $officer = $this->officer();
        $legacy  = $this->legacyCertificate('ITANGISHAKA Fidele', 'Gov-Cert-Pass');

        try {
            $this->signer->register($officer, $legacy, 'not-the-password');
            $this->fail('A wrong password was accepted.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString(
                'password', mb_strtolower(implode(' ', $e->validator->errors()->all()))
            );
        }
    }

    /* ==============================================================
       Nothing changes for a file that was already fine
       ============================================================== */

    public function test_a_modern_file_is_stored_exactly_as_uploaded(): void
    {
        $officer  = $this->officer();
        $password = 'Gov-Cert-Pass';
        $modern   = $this->modernCertificate('ITANGISHAKA Fidele', $password);

        $stored = base64_decode($this->signer->register($officer, $modern, $password)->bundle, true);

        $this->assertSame($modern, $stored, 'A readable file should not be touched.');
    }

    public function test_the_profile_page_no_longer_warns_when_conversion_works(): void
    {
        $this->actingAs($this->officer())
            ->get(route('profile.edit'))
            ->assertOk()
            ->assertDontSee('Older certificate files cannot be read on this server');
    }
}
