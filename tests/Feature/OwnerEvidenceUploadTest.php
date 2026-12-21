<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Inspection;
use App\Models\OwnerEvidence;
use App\Models\OwnerInvitation;
use App\Models\OwnerInvitationEvent;
use App\Models\OwnerResponse;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\Support\InvitesPremisesOwners;
use Tests\TestCase;

/**
 * Files arriving from outside the building.
 *
 * This is the only place on the platform where an upload comes from
 * somebody with no account, over a link that may have been forwarded to
 * anyone. Every other upload here is from a signed-in officer. So these
 * tests are mostly about refusal: what is not accepted, what is not left
 * on disk when it is refused, and what is not reachable without being
 * asked who is looking.
 */
class OwnerEvidenceUploadTest extends TestCase
{
    use RefreshDatabase;
    use InvitesPremisesOwners;

    private Inspection $inspection;
    private OwnerInvitation $invitation;
    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Mail::fake();

        /* The private disk, which is where evidence lives. The public one
           is faked as well, and not out of tidiness: the assertion that
           nothing was written where a web server would serve it is only
           worth anything if that disk starts empty. */
        Storage::fake('local');
        Storage::fake('public');

        $this->inspection = $this->premisesWithFindings($this->inspector());

        [$this->invitation, $this->token] =
            $this->issueInvitation($this->inspection, $this->officer());

        $this->verifiedSession($this->invitation, $this->token);
    }

    private function officer(string $role = 'Senior Inspector', string $district = 'GASABO'): User
    {
        $user = User::factory()->create([
            'name'        => 'KAYITESI Alphonsine',
            'is_active'   => true,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function inspector(string $district = 'GASABO'): User
    {
        $user = User::factory()->create([
            'name'        => 'NSHIMIYIMANA Eric',
            'is_active'   => true,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');
        $this->dispatchEveryActivityTo($user);

        return $user->fresh();
    }

    private function upload(UploadedFile $file, array $extra = [])
    {
        return $this->post(
            route('owner.portal.evidence', ['token' => $this->token]),
            ['file' => $file] + $extra
        );
    }

    /* ==============================================================
       What is accepted
       ============================================================== */

    public function test_a_photograph_is_accepted_and_kept_privately(): void
    {
        $this->upload(UploadedFile::fake()->image('forecourt.jpg', 1200, 900))
            ->assertRedirect();

        $evidence = OwnerEvidence::sole();

        $this->assertSame('image/jpeg', $evidence->mime);
        $this->assertSame('forecourt.jpg', $evidence->original_name);
        $this->assertSame($this->invitation->id, $evidence->owner_invitation_id);
        $this->assertSame(64, strlen($evidence->sha256));

        /* On the private disk, under the invitation's own directory, and
           never at a name the owner chose. */
        $this->assertSame('local', $evidence->disk);
        $this->assertStringStartsWith('owner-evidence/' . $this->invitation->id . '/',
            $evidence->path);
        $this->assertStringNotContainsString('forecourt', $evidence->path);
        Storage::disk('local')->assertExists($evidence->path);

        /* And nothing was written where a web server would serve it. */
        $this->assertSame([], Storage::disk('public')->allFiles());

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $this->invitation->id,
            'event'               => OwnerInvitationEvent::EVIDENCE_UPLOADED,
        ]);
    }

    /**
     * An image is re-encoded, not stored as it arrived.
     *
     * The strongest defence here: a file that is a picture to a viewer and
     * something else to a parser does not survive being decoded to pixels
     * and written out again.
     */
    public function test_a_photograph_is_re_encoded_rather_than_stored_as_sent(): void
    {
        $this->upload(UploadedFile::fake()->image('evidence.png', 800, 600))
            ->assertRedirect();

        $evidence = OwnerEvidence::sole();

        /* A PNG goes in; a JPEG is kept. */
        $this->assertSame('image/jpeg', $evidence->mime);
        $this->assertStringEndsWith('.jpg', $evidence->path);
        $this->assertStringContainsString('re-encoded', (string) $evidence->scan_verdict);

        $bytes = Storage::disk('local')->get($evidence->path);
        $this->assertStringStartsWith("\xFF\xD8\xFF", $bytes, 'The stored file is not a JPEG.');
    }

    public function test_a_pdf_is_accepted(): void
    {
        $this->upload($this->pdf('service-contract.pdf'))->assertRedirect();

        $evidence = OwnerEvidence::sole();

        $this->assertSame('application/pdf', $evidence->mime);
        $this->assertSame('service-contract.pdf', $evidence->original_name);
        $this->assertStringEndsWith('.pdf', $evidence->path);
    }

    public function test_a_file_can_be_attached_to_one_finding(): void
    {
        $key = 'answer:' . $this->inspection->answers()->where('status', 'no')->value('id');

        $this->upload(UploadedFile::fake()->image('wall.jpg'), ['response_key' => $key])
            ->assertRedirect();

        $evidence = OwnerEvidence::sole();

        $this->assertNotNull($evidence->owner_response_id);
        $this->assertSame(OwnerResponse::SUBJECT_ANSWER, $evidence->response->subject_type);
    }

    /* ==============================================================
       What is refused
       ============================================================== */

    /** Nothing that can execute, however it is dressed. */
    public function test_an_executable_is_refused(): void
    {
        foreach ([
            ['payload.php',  '<?php system($_GET["c"]); ?>',      'text/x-php'],
            ['payload.exe',  "MZ\x90\x00\x03",                     'application/octet-stream'],
            ['payload.sh',   "#!/bin/sh\nrm -rf /",                'application/x-sh'],
            ['payload.svg',  '<svg onload="alert(1)"></svg>',      'image/svg+xml'],
            ['payload.html', '<script>alert(1)</script>',           'text/html'],
        ] as [$name, $contents, $mime]) {
            $this->upload(UploadedFile::fake()->createWithContent($name, $contents))
                ->assertSessionHasErrors('file');
        }

        $this->assertSame(0, OwnerEvidence::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    /**
     * The extension is not what makes a file what it is.
     *
     * A .jpg whose bytes are PHP is the oldest upload attack there is, and
     * the one an extension allowlist alone does not catch.
     */
    public function test_a_file_pretending_to_be_a_photograph_is_refused(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent(
            'innocent.jpg', '<?php echo shell_exec($_GET["c"]); ?>'
        ))->assertSessionHasErrors('file');

        $this->assertSame(0, OwnerEvidence::count());
        $this->assertSame([], Storage::disk('local')->allFiles(),
            'A refused upload must leave nothing on disk.');
    }

    public function test_a_file_pretending_to_be_a_pdf_is_refused(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent(
            'contract.pdf', "\x89PNG\x0d\x0a not a pdf at all"
        ))->assertSessionHasErrors('file');

        $this->assertSame(0, OwnerEvidence::count());
    }

    public function test_a_file_larger_than_the_limit_is_refused(): void
    {
        $max = (int) config('owner_portal.uploads.max_file_kb');

        $this->upload(UploadedFile::fake()->create('huge.pdf', $max + 512, 'application/pdf'))
            ->assertSessionHasErrors('file');

        $this->assertSame(0, OwnerEvidence::count());
    }

    public function test_no_more_files_are_taken_than_the_form_accepts(): void
    {
        $max = (int) config('owner_portal.uploads.max_files');

        for ($i = 0; $i < $max; $i++) {
            $this->upload(UploadedFile::fake()->image("photo-$i.jpg"))->assertRedirect();
        }

        $this->assertSame($max, OwnerEvidence::count());

        $this->upload(UploadedFile::fake()->image('one-too-many.jpg'))
            ->assertSessionHasErrors('file');

        $this->assertSame($max, OwnerEvidence::count());
    }

    /** A refusal is kept: a run of them on one invitation is worth seeing. */
    public function test_a_refused_upload_is_recorded(): void
    {
        $this->upload(UploadedFile::fake()->createWithContent('x.php', '<?php exit; ?>'));

        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $this->invitation->id,
            'event'               => OwnerInvitationEvent::ACCESS_REFUSED,
        ]);
    }

    /** The filename is the owner's and is reduced to something safe. */
    public function test_a_hostile_filename_is_reduced_before_it_is_kept(): void
    {
        $this->upload(UploadedFile::fake()->image('../../../etc/pass<script>wd.jpg'))
            ->assertRedirect();

        $evidence = OwnerEvidence::sole();

        $this->assertStringNotContainsString('..', (string) $evidence->original_name);
        $this->assertStringNotContainsString('<', (string) $evidence->original_name);
        $this->assertStringNotContainsString('/', (string) $evidence->original_name);

        /* And it contributed nothing to where the bytes went. */
        $this->assertStringStartsWith('owner-evidence/' . $this->invitation->id . '/',
            $evidence->path);
        $this->assertStringNotContainsString('..', $evidence->path);
    }

    /* ==============================================================
       Reading it back
       ============================================================== */

    public function test_the_owner_may_open_their_own_file(): void
    {
        $this->upload(UploadedFile::fake()->image('forecourt.jpg'))->assertRedirect();

        $evidence = OwnerEvidence::sole();

        $response = $this->get(route('owner.portal.evidence.show', [
            'token' => $this->token, 'evidence' => $evidence->id,
        ]))->assertOk();

        /* Never inline, and never sniffable. A PDF is a scriptable
           document and these arrive from outside the building, so the
           rule is one line with no exception to get wrong. */
        $this->assertStringContainsString('attachment',
            $response->headers->get('content-disposition'));
        $this->assertSame('nosniff', $response->headers->get('x-content-type-options'));
    }

    /**
     * An invitation reaches its own files and no others.
     *
     * The whole of IDOR in one assertion: a legitimate holder, a
     * legitimate session, somebody else's file id.
     */
    public function test_an_owner_cannot_open_another_invitations_file(): void
    {
        $otherInspection = $this->premisesWithFindings($this->inspector());

        [$other, $otherToken] = $this->issueInvitation($otherInspection, $this->officer());

        $theirFile = OwnerEvidence::create([
            'owner_invitation_id' => $other->id,
            'disk'   => 'local',
            'path'   => 'owner-evidence/' . $other->id . '/secret.jpg',
            'mime'   => 'image/jpeg',
            'size_bytes' => 10,
            'sha256' => str_repeat('a', 64),
            'original_name' => 'their-evidence.jpg',
        ]);

        Storage::disk('local')->put($theirFile->path, 'not yours');

        $this->get(route('owner.portal.evidence.show', [
            'token' => $this->token, 'evidence' => $theirFile->id,
        ]))->assertNotFound();

        $this->delete(route('owner.portal.evidence.remove', [
            'token' => $this->token, 'evidence' => $theirFile->id,
        ]))->assertNotFound();

        Storage::disk('local')->assertExists($theirFile->path);
    }

    public function test_an_officer_in_scope_may_open_the_file_and_it_is_recorded(): void
    {
        $this->upload(UploadedFile::fake()->image('forecourt.jpg'))->assertRedirect();

        $evidence = OwnerEvidence::sole();
        $officer  = $this->officer();

        $this->actingAs($officer)
            ->get(route('owner.evidence.show', [
                'invitation' => $this->invitation->id, 'evidence' => $evidence->id,
            ]))
            ->assertOk();

        /* Recorded, unusually for a read on this platform: "who in the
           Unit opened our photographs" is a question a business is
           entitled to an answer to. */
        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $this->invitation->id,
            'event'               => OwnerInvitationEvent::EVIDENCE_READ,
            'actor_id'            => $officer->id,
        ]);
    }

    public function test_an_officer_outside_the_district_may_not_open_the_file(): void
    {
        $this->upload(UploadedFile::fake()->image('forecourt.jpg'))->assertRedirect();

        $evidence = OwnerEvidence::sole();

        $elsewhere = $this->officer('Director of Inspection', 'KICUKIRO');

        $this->actingAs($elsewhere)
            ->get(route('owner.evidence.show', [
                'invitation' => $this->invitation->id, 'evidence' => $evidence->id,
            ]))
            ->assertForbidden();
    }

    public function test_a_signed_out_visitor_may_not_open_the_officers_endpoint(): void
    {
        $this->upload(UploadedFile::fake()->image('forecourt.jpg'))->assertRedirect();

        $evidence = OwnerEvidence::sole();

        $this->get(route('owner.evidence.show', [
            'invitation' => $this->invitation->id, 'evidence' => $evidence->id,
        ]))->assertRedirect(route('login'));
    }

    /* ==============================================================
       Removing
       ============================================================== */

    public function test_the_owner_may_remove_a_file_before_submitting(): void
    {
        $this->upload(UploadedFile::fake()->image('wrong-one.jpg'))->assertRedirect();

        $evidence = OwnerEvidence::sole();
        $path     = $evidence->path;

        $this->delete(route('owner.portal.evidence.remove', [
            'token' => $this->token, 'evidence' => $evidence->id,
        ]))->assertRedirect();

        $this->assertSame(0, OwnerEvidence::count());
        Storage::disk('local')->assertMissing($path);

        /* The audit line is written before the row goes, so what was
           removed is still identifiable afterwards. */
        $this->assertDatabaseHas('owner_invitation_events', [
            'owner_invitation_id' => $this->invitation->id,
            'event'               => OwnerInvitationEvent::EVIDENCE_REMOVED,
        ]);
    }

    public function test_evidence_cannot_be_withdrawn_after_submitting(): void
    {
        $this->upload(UploadedFile::fake()->image('receipt.jpg'))->assertRedirect();

        $evidence = OwnerEvidence::sole();

        $this->post(route('owner.portal.submit', ['token' => $this->token]), [
            'overall_explanation' => 'Dealt with.',
        ])->assertRedirect();

        $this->verifiedSession($this->invitation->fresh(), $this->token);

        $this->delete(route('owner.portal.evidence.remove', [
            'token' => $this->token, 'evidence' => $evidence->id,
        ]))->assertForbidden();

        /* What was sent to the City is what the City read. */
        $this->assertSame(1, OwnerEvidence::count());
        Storage::disk('local')->assertExists($evidence->path);
    }

    public function test_nothing_can_be_uploaded_after_the_deadline(): void
    {
        $this->travel(15)->days();
        $this->verifiedSession($this->invitation->fresh(), $this->token);

        $this->upload(UploadedFile::fake()->image('late.jpg'))->assertForbidden();

        $this->assertSame(0, OwnerEvidence::count());
    }

    /** A minimal but genuine PDF: the header is what the store checks. */
    private function pdf(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            "%PDF-1.4\n1 0 obj<</Type/Catalog>>endobj\ntrailer<</Root 1 0 R>>\n%%EOF\n"
        );
    }
}
