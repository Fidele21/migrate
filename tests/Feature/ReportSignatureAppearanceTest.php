<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\DocumentSignature;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Whether a signature that was made actually appears on the report.
 *
 * Two things have to hold at once, and they pull against each other:
 *
 *   an unsigned report must carry no signature image, because a picture of
 *   somebody's signature on a report they never signed is the one thing a
 *   report must never do
 *
 *   a signature that WAS made must appear, or the officer who signed has
 *   nothing to show for it and reasonably concludes the platform lost it
 *
 * The second was failing for anyone not on the inspection team. The grid of
 * signature cells is built from the team, so a Director approving the report,
 * or a Senior Inspector verifying it, signed in the platform and appeared
 * nowhere on the document they had signed.
 */
class ReportSignatureAppearanceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(string $name, string $role = 'Inspector', bool $withInk = true): User
    {
        $user = User::factory()->create([
            'name'      => $name,
            'is_active' => true,
            'position'  => $role,
        ]);
        $user->assignRole($role);

        if ($withInk) {
            $path = 'signatures/' . str_replace(' ', '-', $name) . '.png';
            Storage::disk('public')->put($path, $this->pngBytes());
            $user->forceFill(['signature_path' => $path, 'signature_registered_at' => now()])->save();
        }

        return $user->fresh();
    }

    /** A real 1x1 PNG: the view reads the file and inlines it. */
    private function pngBytes(): string
    {
        return base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8AAAwAB/wFbgYlkAAAAAElFTkSuQmCC'
        );
    }

    private function inspection(User $inspector, array $team = []): Inspection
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
            'status'          => 'completed',
        ]);

        foreach ($team ?: [$inspector->name] as $name) {
            DB::table('inspection_team')->insert([
                'inspection_id' => $inspection->id,
                'name'          => $name,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        return $inspection->fresh();
    }

    private function report(Inspection $inspection, User $author): Document
    {
        return Document::create([
            'type'          => 'report',
            'inspection_id' => $inspection->id,
            'title'         => 'Inspection report',
            'created_by'     => $author->id,
            'status'        => 'draft',
        ]);
    }

    private function sign(Document $report, User $user, string $stage = 'officer',
                          string $method = 'registered', ?string $inkPath = null): DocumentSignature
    {
        return DocumentSignature::create([
            'document_id'      => $report->id,
            'signer_id'        => $user->id,
            'signer_name'      => $user->name,
            'signer_role'      => $user->position,
            'stage'            => $stage,
            'content_hash'     => $report->computeHash(),
            'signature_method' => $method,
            'signature_path'   => $inkPath ?? $user->signature_path,
            'signed_at'        => now(),
        ]);
    }

    /** The Word report as the download produces it. */
    private function render(Inspection $inspection): string
    {
        $inspection->load(['answers', 'entity.inspections', 'faults.fault', 'team']);

        return view('inspection.report-word', [
            'inspection' => $inspection,
            'answers'    => $inspection->answers->keyBy('item_id'),
            'history'    => $inspection->entity->inspections,
            'director'   => null,
        ])->render();
    }

    private function signatureImagesIn(string $html): array
    {
        preg_match_all('/alt="Signature of ([^"]*)"/', $html, $found);

        return $found[1] ?? [];
    }

    /* ==============================================================
       Nothing appears on an unsigned report
       ============================================================== */

    public function test_an_unsigned_report_carries_no_signature_image(): void
    {
        $inspector  = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection($inspector);
        $this->report($inspection, $inspector);

        $this->assertSame([], $this->signatureImagesIn($this->render($inspection)));
    }

    /** Registering a signature is not signing. */
    public function test_a_registered_image_alone_is_not_placed_on_the_report(): void
    {
        $inspector  = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection($inspector);

        $this->assertNotNull($inspector->signature_path);
        $this->assertSame([], $this->signatureImagesIn($this->render($inspection)));
    }

    /* ==============================================================
       A signature that was made does appear
       ============================================================== */

    public function test_a_team_members_signature_appears(): void
    {
        $inspector  = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection($inspector);
        $report     = $this->report($inspection, $inspector);

        $this->sign($report, $inspector);

        $html = $this->render($inspection->fresh());

        $this->assertSame(['UWIKUNDA Idesbald'], $this->signatureImagesIn($html));
        $this->assertStringContainsString('src="data:image/png;base64,', $html);
    }

    /**
     * The Director signs and it must show.
     *
     * A Director is not on the team that carried out the inspection, so the
     * grid had no cell for them: they signed, and the report came out blank
     * with a rule for them to sign by hand.
     */
    public function test_a_director_who_is_not_on_the_team_appears(): void
    {
        $inspector  = $this->officer('UWIKUNDA Idesbald');
        $director   = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $inspection = $this->inspection($inspector);
        $report     = $this->report($inspection, $inspector);

        $this->sign($report, $inspector);
        $this->sign($report, $director, 'director');

        $images = $this->signatureImagesIn($this->render($inspection->fresh()));

        $this->assertContains('UWIKUNDA Idesbald', $images);
        $this->assertContains('IYAMUREMYE Jean', $images);
    }

    public function test_a_verifier_who_is_not_on_the_team_appears(): void
    {
        $inspector  = $this->officer('UWIKUNDA Idesbald');
        $senior     = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        $inspection = $this->inspection($inspector);
        $report     = $this->report($inspection, $inspector);

        $this->sign($report, $senior, 'verifier');

        $html = $this->render($inspection->fresh());

        $this->assertContains('RUKUNDO Augustin', $this->signatureImagesIn($html));
        $this->assertStringContainsString('Verified and approved', $html);
    }

    /**
     * The ink shown is the ink that was signed with.
     *
     * An officer who later replaces the signature image on their account has
     * not changed what they signed a year ago. The report therefore shows the
     * copy captured at signing, not whatever the account holds today.
     */
    public function test_the_ink_is_the_one_captured_at_signing(): void
    {
        $inspector  = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection($inspector);
        $report     = $this->report($inspection, $inspector);

        Storage::disk('public')->put('signatures/as-signed.png', $this->pngBytes());
        $this->sign($report, $inspector, 'officer', 'registered', 'signatures/as-signed.png');

        /* The account's image changes afterwards, and is then deleted - which
           is what would blank the report if it were the source. */
        Storage::disk('public')->delete($inspector->signature_path);
        $inspector->forceFill(['signature_path' => 'signatures/gone.png'])->save();

        $this->assertContains(
            'UWIKUNDA Idesbald',
            $this->signatureImagesIn($this->render($inspection->fresh()))
        );
    }

    /** A signature with no usable image still records that it happened. */
    public function test_a_signature_without_an_image_still_says_it_was_signed(): void
    {
        $inspector  = $this->officer('UWIKUNDA Idesbald', 'Inspector', false);
        $inspection = $this->inspection($inspector);
        $report     = $this->report($inspection, $inspector);

        $this->sign($report, $inspector, 'officer', 'certificate', null);

        $html = $this->render($inspection->fresh());

        $this->assertSame([], $this->signatureImagesIn($html));
        $this->assertStringContainsString('certificate', $html);
    }

    /** Where nobody has approved it, the handwritten rule stays. */
    public function test_an_unapproved_report_still_offers_a_rule_to_sign(): void
    {
        $inspector  = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection($inspector);
        $report     = $this->report($inspection, $inspector);

        $this->sign($report, $inspector);

        $this->assertStringContainsString('Verified and approved', $this->render($inspection->fresh()));
    }
}
