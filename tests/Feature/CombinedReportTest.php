<?php

namespace Tests\Feature;

use App\Models\CombinedReport;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\CertificateSigner;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * One report over many premises.
 *
 * Two rules about authority are what make this different from a single
 * report, and they are what these tests are mostly about:
 *
 *   an officer may draw one up only where they inspected at least one of the
 *   premises in it
 *
 *   the Director may not seal it until every inspector whose work it covers
 *   has signed — the document speaks for all of them at once, so none should
 *   find their findings published under an approval they never gave
 */
class CombinedReportTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
        Storage::fake('local');
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(string $name, string $role = 'Inspector'): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => $role,
            'district_id' => \App\Models\District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole($role);

        /* A real PNG written by GD rather than a minimal hand-made blob: the
           PDF writer reads these images back through GD, and a cut-down file
           that PHP accepts can still make it fail. */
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

    private function inspection(User $inspector, string $premises, string $type = 'petrol'): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => $premises,
            'upi'       => '1/02/13/02/' . fake()->unique()->numerify('####'),
            'owner'     => 'Owner of ' . $premises,
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => $type,
            'inspection_date' => '2026-09-15',
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => 'completed',
            'compliance'      => 72,
            'recommendations' => 'Renew the fire certificate before the next visit.',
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

    /** Draw up a report over the given inspections, as the officer would. */
    private function draw(User $officer, array $inspections, string $type = 'petrol')
    {
        return $this->actingAs($officer)->post(route('combined.store'), [
            'title'       => 'Petrol stations, September 2026',
            'period_from' => '2026-09-01',
            'period_to'   => '2026-09-30',
            'type_code'   => $type,
            'inspections' => collect($inspections)->pluck('id')->all(),
        ]);
    }

    /* ==============================================================
       Who may draw one up
       ============================================================== */

    public function test_an_officer_can_report_on_premises_they_inspected(): void
    {
        $officer = $this->officer('UWIKUNDA Idesbald');

        $this->draw($officer, [
            $this->inspection($officer, 'Gasabo Filling Station'),
            $this->inspection($officer, 'Remera Service Station'),
        ])->assertRedirect();

        $report = CombinedReport::firstOrFail();

        $this->assertSame(2, $report->inspections()->count());
        $this->assertSame($officer->id, $report->created_by);
        $this->assertSame('petrol', $report->subject_type_code);
    }

    /**
     * A report about work you had no part in is somebody else's report.
     */
    public function test_an_officer_cannot_report_only_on_other_peoples_work(): void
    {
        $mine   = $this->officer('UWIKUNDA Idesbald');
        $theirs = $this->officer('MUGABO Serge');

        $this->draw($mine, [
            $this->inspection($theirs, 'Kicukiro Filling Station'),
            $this->inspection($theirs, 'Kanombe Service Station'),
        ])->assertSessionHasErrors('inspections');

        $this->assertSame(0, CombinedReport::count());
    }

    /** One of their own is enough: the report is about premises, not people. */
    public function test_one_of_their_own_inspections_is_enough(): void
    {
        $mine   = $this->officer('UWIKUNDA Idesbald');
        $theirs = $this->officer('MUGABO Serge');

        $this->draw($mine, [
            $this->inspection($mine, 'Gasabo Filling Station'),
            $this->inspection($theirs, 'Kicukiro Filling Station'),
        ])->assertSessionHasNoErrors();

        $this->assertSame(2, CombinedReport::firstOrFail()->inspections()->count());
    }

    /** Findings from different kinds of inspection are not comparable. */
    public function test_a_report_cannot_mix_inspection_types(): void
    {
        $officer = $this->officer('UWIKUNDA Idesbald');

        $this->actingAs($officer)->post(route('combined.store'), [
            'title'       => 'Mixed',
            'period_from' => '2026-09-01',
            'period_to'   => '2026-09-30',
            'type_code'   => 'petrol',
            'inspections' => [
                $this->inspection($officer, 'Gasabo Filling Station', 'petrol')->id,
                $this->inspection($officer, 'Kigali Heights', 'construction')->id,
            ],
        ])->assertSessionHasErrors('inspections');
    }

    /* ==============================================================
       Who it waits for
       ============================================================== */

    public function test_it_names_every_inspector_whose_work_it_covers(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $two = $this->officer('MUGABO Serge');

        $this->draw($one, [
            $this->inspection($one, 'Gasabo Filling Station'),
            $this->inspection($two, 'Kicukiro Filling Station'),
        ]);

        $names = CombinedReport::firstOrFail()->inspectors()->pluck('name');

        $this->assertContains('UWIKUNDA Idesbald', $names);
        $this->assertContains('MUGABO Serge', $names);
        $this->assertCount(2, $names);
    }

    public function test_it_is_not_ready_for_the_director_until_all_have_signed(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $two = $this->officer('MUGABO Serge');
        $this->enrol($one);

        $this->draw($one, [
            $this->inspection($one, 'Gasabo Filling Station'),
            $this->inspection($two, 'Kicukiro Filling Station'),
        ]);

        $report = CombinedReport::firstOrFail();

        $this->assertFalse($report->readyForDirector());
        $this->assertCount(2, $report->outstandingInspectors());

        $this->actingAs($one)->post(route('combined.open', $report));
        $this->actingAs($one)->post(route('combined.sign', $report), [
            'password' => 'Cert-Pass-1',
        ])->assertSessionHasNoErrors();

        $report = $report->fresh();

        $this->assertFalse($report->readyForDirector(), 'One inspector has still not signed.');
        $this->assertSame(['MUGABO Serge'], $report->outstandingInspectors()->pluck('name')->all());
    }

    /**
     * The rule that matters most: the Director cannot approve early.
     *
     * A combined report speaks for every inspector in it. Sealing before they
     * have signed would publish their findings under an approval they had no
     * part in giving.
     */
    public function test_the_director_is_refused_while_an_inspector_has_not_signed(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $two      = $this->officer('MUGABO Serge');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($director);

        $this->draw($one, [
            $this->inspection($one, 'Gasabo Filling Station'),
            $this->inspection($two, 'Kicukiro Filling Station'),
        ]);

        $report = CombinedReport::firstOrFail();
        $this->actingAs($one)->post(route('combined.open', $report));

        $this->actingAs($director)
            ->post(route('combined.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertStatus(422);

        $this->assertNull($report->fresh()->sealed_at);
        $this->assertSame(0, $report->fresh()->signatures()->count());
    }

    public function test_the_director_seals_it_once_everyone_has_signed(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $two      = $this->officer('MUGABO Serge');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        foreach ([$one, $two, $director] as $u) {
            $this->enrol($u);
        }

        $this->draw($one, [
            $this->inspection($one, 'Gasabo Filling Station'),
            $this->inspection($two, 'Kicukiro Filling Station'),
        ]);

        $report = CombinedReport::firstOrFail();
        $this->actingAs($one)->post(route('combined.open', $report));

        $this->actingAs($one)->post(route('combined.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();
        $this->actingAs($two)->post(route('combined.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        $this->assertTrue($report->fresh()->readyForDirector());

        /* Status asserted as well as session errors: an abort() produces a 422
           with no session errors at all, so assertSessionHasNoErrors alone
           would pass on a refusal. */
        $this->actingAs($director)
            ->post(route('combined.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $report = $report->fresh();

        $this->assertNotNull($report->sealed_at);
        $this->assertSame(Document::APPROVED, $report->status);
        $this->assertSame('pdf', $report->sealed_format);
        $this->assertTrue($report->isSealedToFile());
        Storage::disk('local')->assertExists($report->sealed_path);
    }

    /** Nobody signs twice, and nobody signs who has no part in it. */
    public function test_an_unconnected_officer_has_no_signature_to_give(): void
    {
        $one       = $this->officer('UWIKUNDA Idesbald');
        $outsider  = $this->officer('NSENGIMANA Private');
        $this->enrol($outsider);

        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $report = CombinedReport::firstOrFail();
        $this->actingAs($one)->post(route('combined.open', $report));

        $this->actingAs($outsider)
            ->post(route('combined.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertForbidden();
    }

    public function test_an_officer_cannot_sign_the_same_report_twice(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $this->enrol($one);

        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $report = CombinedReport::firstOrFail();
        $this->actingAs($one)->post(route('combined.open', $report));
        $this->actingAs($one)->post(route('combined.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($one)
            ->post(route('combined.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertStatus(422);

        $this->assertSame(1, $report->fresh()->signatures()->count());
    }

    /* ==============================================================
       The document
       ============================================================== */

    public function test_the_pdf_carries_the_premises_and_the_findings(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');

        $this->draw($one, [
            $this->inspection($one, 'Gasabo Filling Station'),
            $this->inspection($one, 'Remera Service Station'),
        ]);

        $report = CombinedReport::firstOrFail();

        $html = view('combined.report-pdf', [
            'report'      => $report->load(['inspections.entity', 'inspections.photos',
                                            'inspections.faults', 'signatures']),
            'verifyToken' => null,
            'sealedAt'    => null,
        ])->render();

        $this->assertStringContainsString('Gasabo Filling Station', $html);
        $this->assertStringContainsString('Remera Service Station', $html);
        $this->assertStringContainsString('Renew the fire certificate', $html);
        $this->assertStringContainsString('Prepared by', $html);
        $this->assertStringContainsString('Verified and approved by', $html);
        $this->assertStringContainsString('UWIKUNDA Idesbald', $html);
    }

    /** Landscape, because five columns on portrait A4 are unreadable. */
    public function test_the_pdf_is_landscape_and_opens(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $response = $this->actingAs($one)
            ->get(route('combined.download', CombinedReport::firstOrFail()));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/pdf');

        $pdf = $response->getContent();

        $this->assertStringStartsWith('%PDF', $pdf);

        /* A4 landscape is 841.89 x 595.28 points: wider than it is tall. */
        $this->assertMatchesRegularExpression('/MediaBox\s*\[[^\]]*841\.89[^\]]*\]/', $pdf);
    }

    /* ==============================================================
       The Word working copy
       ============================================================== */

    /**
     * Every photograph appears in the Word copy.
     *
     * The PDF table shows one per premises, which is what fits. The Word copy
     * is where the evidence is reviewed, and a photograph left out of it is a
     * photograph nobody looks at.
     */
    public function test_the_word_copy_carries_every_photograph(): void
    {
        $one        = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection($one, 'Gasabo Filling Station');

        foreach (['front', 'side', 'rear'] as $n => $name) {
            $canvas = imagecreatetruecolor(1200, 900);
            imagefilledrectangle($canvas, 0, 0, 1200, 900,
                imagecolorallocate($canvas, 80 + $n * 40, 120, 160));
            ob_start();
            imagejpeg($canvas, null, 85);
            $jpeg = (string) ob_get_clean();
            imagedestroy($canvas);

            Storage::disk('public')->put("inspections/{$name}.jpg", $jpeg);

            DB::table('inspection_photos')->insert([
                'inspection_id' => $inspection->id,
                'path'          => "inspections/{$name}.jpg",
                'original_name' => "{$name}.jpg",
                'caption'       => ucfirst($name) . ' elevation',
                'sort_order'    => $n,
                'size_bytes'    => strlen($jpeg),
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        $this->draw($one, [$inspection]);

        $response = $this->actingAs($one)
            ->get(route('combined.word', CombinedReport::firstOrFail()));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/msword; charset=UTF-8');

        $html = $response->getContent();

        /* Four: the three in the photographic record, plus the first one
           again as the table's thumbnail for that premises. */
        $this->assertSame(4, substr_count($html, 'data:image/jpeg;base64'),
            'Every photograph should be embedded, not just the first.');

        foreach (['Front elevation', 'Side elevation', 'Rear elevation'] as $caption) {
            $this->assertStringContainsString($caption, $html);
        }

        $this->assertStringContainsString('Photographic record', $html);
        $this->assertStringContainsString('1 of 3', $html);
        $this->assertStringContainsString('3 of 3', $html);
    }

    /** Landscape, with the City's mark and both signature blocks. */
    public function test_the_word_copy_is_a_complete_document(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $html = $this->actingAs($one)
            ->get(route('combined.word', CombinedReport::firstOrFail()))
            ->getContent();

        $this->assertStringContainsString('A4 landscape', $html);
        $this->assertStringContainsString('CITY OF KIGALI', $html);
        $this->assertStringContainsString('Inspection Unit', $html);
        $this->assertStringContainsString('Prepared by', $html);
        $this->assertStringContainsString('Verified and approved by', $html);
        $this->assertStringContainsString('Gasabo Filling Station', $html);
    }

    /** The Word copy is never the sealed file, whatever the report's state. */
    public function test_the_word_copy_says_it_is_a_working_copy(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $html = $this->actingAs($one)
            ->get(route('combined.word', CombinedReport::firstOrFail()))
            ->getContent();

        $this->assertStringContainsString('not signed', $html);
    }

    public function test_a_draft_says_it_is_not_signed(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $html = view('combined.report-pdf', [
            'report'      => CombinedReport::firstOrFail()->load(['inspections.entity',
                                'inspections.photos', 'inspections.faults', 'signatures']),
            'verifyToken' => null,
            'sealedAt'    => null,
        ])->render();

        $this->assertStringContainsString('Draft', $html);
        $this->assertStringContainsString('not signed', $html);
    }

    /* ==============================================================
       Editing stops at signature
       ============================================================== */

    public function test_it_cannot_be_opened_for_signature_twice(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $report = CombinedReport::firstOrFail();

        $this->actingAs($one)->post(route('combined.open', $report))->assertSessionHasNoErrors();
        $this->actingAs($one)->post(route('combined.open', $report))->assertStatus(422);
    }

    public function test_nobody_signs_a_report_that_is_not_open(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $this->enrol($one);
        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $this->actingAs($one)
            ->post(route('combined.sign', CombinedReport::firstOrFail()), [
                'password' => 'Cert-Pass-1',
            ])->assertStatus(422);
    }

    /* ==============================================================
       Listing
       ============================================================== */

    public function test_the_list_and_the_report_open(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $this->actingAs($one)->get(route('combined.index'))
            ->assertOk()
            ->assertSee('Petrol stations, September 2026');

        $this->actingAs($one)->get(route('combined.show', CombinedReport::firstOrFail()))
            ->assertOk()
            ->assertSee('Gasabo Filling Station');
    }

    /** A combined report must not appear among the single reports. */
    public function test_it_does_not_leak_into_ordinary_report_queries(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $this->assertSame(0, Document::where('type', 'report')->count());
        $this->assertSame(1, CombinedReport::count());
    }

    /* ==============================================================
       Sent back to be corrected

       Opening one for signature stops the editing, so without a way
       back an error in one of thirty premises cost the whole document:
       seal it wrong, or draw it up again. See
       CombinedReportController::returnForCorrection() and
       ReportReturnedForCorrectionTest, which covers the same way back
       on a single report in full.
       ============================================================== */

    public function test_the_director_can_send_a_combined_report_back_to_be_corrected(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($one);

        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $report = CombinedReport::firstOrFail();
        $this->actingAs($one)->post(route('combined.open', $report));
        $this->actingAs($one)->post(route('combined.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $report->fresh()->signatures()->count());

        $this->actingAs($director)
            ->post(route('combined.return', $report), [
                'reason' => 'The fourth premises is listed twice - remove the duplicate.',
            ])
            ->assertSessionHasNoErrors();

        $report = $report->fresh();

        $this->assertNull($report->signature_stage);
        $this->assertSame(Document::DRAFT, $report->status,
            'It is no longer with the Director, so it does not say it is.');
        $this->assertTrue($report->isReturnedForCorrection());
        $this->assertSame($director->id, $report->returned_by);
        $this->assertSame(0, $report->signatures()->count(),
            'A signature covering content about to change cannot stand.');
        $this->assertSame(1, $report->allSignatures()->count(),
            'And the record still shows that it was given.');

        /* The screen the inspectors come back to says who sent it back
           and what has to be corrected. */
        $this->actingAs($one)->get(route('combined.show', $report))
            ->assertOk()
            ->assertSee('Returned for correction')
            ->assertSee('The fourth premises is listed twice')
            ->assertSee($director->name);

        /* And it goes round again from the start. */
        $this->actingAs($one)->post(route('combined.open', $report))
            ->assertSessionHasNoErrors();

        $this->assertSame('pending_signatures', $report->fresh()->signature_stage);
        $this->assertTrue($report->fresh()->outstandingInspectors()->contains('id', $one->id),
            'The inspector is asked for the signature that was set aside.');
    }

    public function test_an_unconnected_officer_cannot_send_a_combined_report_back(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $stranger = $this->officer('HABIMANA Eric');

        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $report = CombinedReport::firstOrFail();
        $this->actingAs($one)->post(route('combined.open', $report));

        $this->actingAs($stranger)
            ->post(route('combined.return', $report), [
                'reason' => 'The fourth premises is listed twice - remove the duplicate.',
            ])
            ->assertForbidden();

        $this->assertSame('pending_signatures', $report->fresh()->signature_stage);
    }

    public function test_a_combined_report_is_not_sent_back_without_a_reason(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        $this->draw($one, [$this->inspection($one, 'Gasabo Filling Station')]);

        $report = CombinedReport::firstOrFail();
        $this->actingAs($one)->post(route('combined.open', $report));

        $this->actingAs($director)
            ->post(route('combined.return', $report), ['reason' => 'wrong'])
            ->assertSessionHasErrors('reason');

        $this->assertSame('pending_signatures', $report->fresh()->signature_stage);
        $this->assertNull($report->fresh()->returned_at);
    }
}
