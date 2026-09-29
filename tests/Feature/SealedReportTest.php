<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\CertificateSigner;
use App\Services\ReportSealer;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Sealing a report, and proving it to somebody who does not trust us.
 *
 * The claim being made is deliberately narrow and must hold without this
 * platform: the holder of a certificate signed exactly these bytes, and not
 * one byte has changed. Everything here exists to check that the claim is
 * true when it should be and false when it should be - because a verification
 * that cannot fail is not a verification.
 */
class SealedReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        Storage::fake('public');
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(string $name, string $role): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true, 'position' => $role]);
        $user->assignRole($role);

        $path = 'signatures/' . md5($name) . '.png';
        Storage::disk('public')->put($path, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8AAAwAB/wFbgYlkAAAAAElFTkSuQmCC'
        ));
        $user->forceFill(['signature_path' => $path, 'signature_registered_at' => now()])->save();

        return $user->fresh();
    }

    /** A certificate for this officer, so the seal is cryptographic. */
    private function giveCertificate(User $user, string $password = 'Cert-Pass-1'): void
    {
        $config = [];

        foreach ([getenv('OPENSSL_CONF'), 'C:/php/extras/ssl/openssl.cnf',
                  '/etc/ssl/openssl.cnf', '/usr/lib/ssl/openssl.cnf'] as $path) {
            if ($path && is_readable($path)) {
                $config = ['config' => $path];
                break;
            }
        }

        $key = openssl_pkey_new(
            ['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA] + $config
        );

        $csr = openssl_csr_new([
            'countryName'      => 'RW',
            'organizationName' => 'City of Kigali',
            'commonName'       => $user->name,
        ], $key, ['digest_alg' => 'sha256'] + $config);

        $cert = openssl_csr_sign($csr, null, $key, 365, ['digest_alg' => 'sha256'] + $config);

        $bundle = '';
        $this->assertTrue(openssl_pkcs12_export($cert, $bundle, $key, $password));

        app(CertificateSigner::class)->register($user, $bundle, $password);
    }

    private function inspection(User $inspector): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'Premises at Gahanga',
            'upi'       => '1/03/03/03/000700',
            'district'  => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'BUILDING',
            'inspection_date' => '2026-08-19',
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => 'completed',
        ]);

        DB::table('inspection_team')->insert([
            'inspection_id' => $inspection->id,
            'user_id'       => $inspector->id,
            'name'          => $inspector->name,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        return $inspection->fresh();
    }

    private function report(Inspection $inspection, User $author): Document
    {
        return Document::create([
            'type'          => 'report',
            'inspection_id' => $inspection->id,
            'district_id'   => $inspection->district_id,
            'title'         => 'Inspection report',
            'created_by'    => $author->id,
            'status'        => 'draft',
        ]);
    }

    /** Seal a report directly, as the Director's signature does. */
    private function seal(Document $report, User $officer, string $password = 'Cert-Pass-1'): Document
    {
        $report->forceFill(app(ReportSealer::class)->seal($report, $officer, $password))->save();

        return $report->fresh();
    }

    /* ==============================================================
       The artefact is frozen
       ============================================================== */

    public function test_sealing_stores_a_file_and_signs_its_bytes(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        $this->assertTrue($report->isSealedToFile());
        Storage::disk('local')->assertExists($report->sealed_path);
        $this->assertNotNull($report->sealed_signature);
        $this->assertSame('RSA-SHA256', $report->sealed_algorithm);
        $this->assertSame($inspector->id, $report->sealed_by);
    }

    /** The hash recorded must be the hash of what was actually written. */
    public function test_the_recorded_hash_matches_the_stored_file(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        $this->assertSame(
            hash('sha256', Storage::disk('local')->get($report->sealed_path)),
            $report->sealed_file_hash
        );
        $this->assertSame(
            strlen(Storage::disk('local')->get($report->sealed_path)),
            (int) $report->sealed_bytes
        );
    }

    /**
     * The verification address is inside the document.
     *
     * Printed before signing, or a holder of the paper has no way to check it
     * and the whole exercise depends on trusting whoever handed it over.
     */
    public function test_the_document_carries_its_own_verification_address(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        $bytes = Storage::disk('local')->get($report->sealed_path);

        $this->assertStringContainsString('/verify/' . $report->verify_token, $bytes);
    }

    /* ==============================================================
       Verification says yes when it should
       ============================================================== */

    public function test_a_sealed_report_verifies(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        $check = app(ReportSealer::class)->check($report);

        $this->assertTrue($check['stored']);
        $this->assertTrue($check['unchanged']);
        $this->assertTrue($check['signature']);
    }

    /**
     * The signature is checkable with openssl and nothing of ours.
     *
     * This is the claim the whole feature rests on, so it is verified the way
     * an outsider would: public key out of the certificate, signature checked
     * against the file, using only what the bundle contains.
     */
    public function test_the_signature_verifies_against_the_certificate_alone(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        $bytes     = Storage::disk('local')->get($report->sealed_path);
        $publicKey = openssl_pkey_get_public($report->sealedCertificate->certificate_pem);

        $this->assertSame(1, openssl_verify(
            $bytes,
            base64_decode($report->sealed_signature, true),
            $publicKey,
            OPENSSL_ALGO_SHA256
        ));
    }

    /* ==============================================================
       And no when it should
       ============================================================== */

    /** A verification that cannot fail is not a verification. */
    public function test_a_tampered_file_fails_verification(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        /* One character of the premises name, as somebody would alter it. */
        Storage::disk('local')->put(
            $report->sealed_path,
            str_replace('Gahanga', 'Gahange', Storage::disk('local')->get($report->sealed_path))
        );

        $check = app(ReportSealer::class)->check($report->fresh());

        $this->assertFalse($check['unchanged']);
        $this->assertFalse($check['signature']);
    }

    public function test_a_missing_file_is_reported_rather_than_assumed_good(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        Storage::disk('local')->delete($report->sealed_path);

        $check = app(ReportSealer::class)->check($report->fresh());

        $this->assertFalse($check['stored']);
        $this->assertNull($check['signature']);
    }

    /** No certificate: frozen and hashed, but the claim is weaker and says so. */
    public function test_sealing_without_a_certificate_is_honest_about_it(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $report    = $this->report($this->inspection($inspector), $inspector);

        /* No certificate registered, so the account password seals it. */
        $report->forceFill(app(ReportSealer::class)->seal($report, $inspector, 'password'))->save();
        $report = $report->fresh();

        $this->assertTrue($report->isSealedToFile());
        $this->assertNull($report->sealed_signature);

        $check = app(ReportSealer::class)->check($report);

        $this->assertTrue($check['unchanged']);
        $this->assertNull($check['signature'], 'No certificate means no cryptographic claim.');
    }

    /* ==============================================================
       What the holder of a report can do
       ============================================================== */

    public function test_the_verification_page_opens_without_signing_in(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        $this->get(route('report.verify', $report->verify_token))
            ->assertOk()
            ->assertSee('Signed and unaltered')
            ->assertSee($report->sealed_file_hash)
            ->assertSee('UWIKUNDA Idesbald');
    }

    public function test_the_page_says_so_when_the_document_was_altered(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        Storage::disk('local')->put($report->sealed_path, 'not the report at all');

        $this->get(route('report.verify', $report->verify_token))
            ->assertOk()
            ->assertSee('does not match');
    }

    /** An unguessable token is the only key, and a wrong one reveals nothing. */
    public function test_an_unknown_token_is_simply_not_found(): void
    {
        $this->get(route('report.verify', 'nosuchtokenatall000000'))->assertNotFound();
    }

    /** An unsealed report has no token, so there is nothing to look up. */
    public function test_an_unsealed_report_cannot_be_verified(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $report    = $this->report($this->inspection($inspector), $inspector);

        $this->assertNull($report->verify_token);
    }

    public function test_the_sealed_file_can_be_downloaded_by_its_holder(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        $response = $this->get(route('report.verify.download', $report->verify_token));

        $response->assertOk();
        $this->assertSame(
            Storage::disk('local')->get($report->sealed_path),
            $response->getContent()
        );
    }

    /* ==============================================================
       The bundle a stranger verifies with
       ============================================================== */

    public function test_the_bundle_holds_the_file_signature_certificate_and_instructions(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        $zipPath = app(ReportSealer::class)->bundle($report);

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }

        $this->assertContains('report-' . $report->id . '.doc', $names);
        $this->assertContains('report-' . $report->id . '.sig', $names);
        $this->assertContains('certificate.pem', $names);
        $this->assertContains('HOW-TO-VERIFY.txt', $names);

        /* The signature in the bundle must be the binary openssl expects,
           not the base64 the database keeps. */
        $this->assertSame(
            base64_decode($report->sealed_signature, true),
            $zip->getFromName('report-' . $report->id . '.sig')
        );

        $instructions = $zip->getFromName('HOW-TO-VERIFY.txt');
        $this->assertStringContainsString('openssl dgst -sha256 -verify', $instructions);
        $this->assertStringContainsString($report->sealed_file_hash, $instructions);

        $zip->close();
        @unlink($zipPath);
    }

    /** The bundle's own copy must verify, or it is worse than useless. */
    public function test_the_bundled_files_verify_against_each_other(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $report = $this->seal($this->report($this->inspection($inspector), $inspector), $inspector);

        $zipPath = app(ReportSealer::class)->bundle($report);
        $zip     = new \ZipArchive();
        $zip->open($zipPath);

        $document    = $zip->getFromName('report-' . $report->id . '.doc');
        $signature   = $zip->getFromName('report-' . $report->id . '.sig');
        $certificate = $zip->getFromName('certificate.pem');

        $zip->close();
        @unlink($zipPath);

        $this->assertSame(1, openssl_verify(
            $document, $signature, openssl_pkey_get_public($certificate), OPENSSL_ALGO_SHA256
        ));
    }

    /** Without a certificate the bundle must not imply one. */
    public function test_a_bundle_without_a_certificate_explains_the_weaker_claim(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $report    = $this->report($this->inspection($inspector), $inspector);
        $report->forceFill(app(ReportSealer::class)->seal($report, $inspector, 'password'))->save();

        $zipPath = app(ReportSealer::class)->bundle($report->fresh());
        $zip     = new \ZipArchive();
        $zip->open($zipPath);

        $instructions = $zip->getFromName('HOW-TO-VERIFY.txt');

        $zip->close();
        @unlink($zipPath);

        $this->assertStringContainsString('NO CRYPTOGRAPHIC SIGNATURE', $instructions);
        $this->assertStringContainsString('not that any particular person signed it', $instructions);
    }

    /* ==============================================================
       The download serves the sealed bytes, not a re-rendering
       ============================================================== */

    /**
     * The point of the whole exercise.
     *
     * If the download re-rendered the report, the file in somebody's hand
     * would resemble what was signed without being it, and the signature
     * travelling with it would fail against the very report it belongs to.
     */
    public function test_the_word_download_serves_the_sealed_file_itself(): void
    {
        $inspector  = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $this->giveCertificate($inspector);
        $inspection = $this->inspection($inspector);
        $report     = $this->seal($this->report($inspection, $inspector), $inspector);

        $response = $this->actingAs($inspector)
            ->get(route('inspection.word', $inspection));

        $response->assertOk();

        $served = $response->getContent();

        $this->assertSame(Storage::disk('local')->get($report->sealed_path), $served);
        $this->assertSame($report->sealed_file_hash, hash('sha256', $served));
    }
}
