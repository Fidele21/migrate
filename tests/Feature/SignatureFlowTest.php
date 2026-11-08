<?php

namespace Tests\Feature;

use App\Mail\SignatureRequested;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\CertificateSigner;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Signing a report in turn, and telling the next person it is their turn.
 *
 * Two failures this covers, both found on the live platform:
 *
 *   a team member was recorded as a typed name with no account behind it, so
 *   the platform could not tell who was entitled to sign. An officer was shown
 *   "No account — cannot sign" beside their own name, and worse, the rule that
 *   the Director signs last counted nobody as outstanding - which let a report
 *   be sealed before a single inspector had signed it
 *
 *   nothing told the next signer their turn had come, so a report waited on
 *   somebody who did not know it was waiting
 */
class SignatureFlowTest extends TestCase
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
     * An inspection with a team.
     *
     * $linked says whether the team rows carry the account link, so the tests
     * can show what the unlinked state actually cost.
     *
     * $needsLetter says whether the finding owes an enforcement letter. A
     * report that owes one cannot be sealed until the letter has reached the
     * Director - see Inspection::sealRefusal(), covered in
     * LetterAccompaniesReportTest. The tests here are about the order of
     * signatures, so those that run to the seal record a compliant decision
     * and keep the letter out of it.
     */
    private function inspection(array $team, bool $linked = true, bool $needsLetter = true): Inspection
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
            'type_code'       => 'construction',
            'inspection_date' => '2026-09-20',
            'inspector_id'    => $lead->id,
            'inspector_name'  => $lead->name,
            'district_id'     => $lead->district_id,
            'status'          => 'completed',
            'compliance'      => $needsLetter ? 67 : 99,
            'decision'        => $needsLetter ? null : [Inspection::DECISION_COMPLIANT],
        ]);

        foreach ($team as $i => $member) {
            DB::table('inspection_team')->insert([
                'inspection_id' => $inspection->id,
                'user_id'       => $linked ? $member->id : null,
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
            'status'          => Document::PENDING_DIRECTOR,
            'signature_stage' => 'pending_signatures',
        ]);
    }

    /* ==============================================================
       Who the platform can see
       ============================================================== */

    /**
     * An officer named on a team may sign, link or no link.
     *
     * This is what the screen was getting wrong: it showed "No account —
     * cannot sign" beside a name that matched an account perfectly well.
     */
    public function test_an_officer_named_on_the_team_may_sign_without_a_link(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection([$one], linked: false);

        $this->assertTrue($inspection->conductedBy($one),
            'The rule that governs signing matches on name as well as account.');
    }

    public function test_the_team_list_says_who_may_sign(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection([$one], linked: false);

        $this->actingAs($one)
            ->get(route('inspection.show', $inspection))
            ->assertOk()
            ->assertSee('May sign')
            ->assertDontSee('cannot sign');
    }

    /** Somebody who is genuinely not an officer here is still shown as such. */
    public function test_a_team_member_with_no_account_is_shown_as_unable_to_sign(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection([$one]);

        DB::table('inspection_team')->insert([
            'inspection_id' => $inspection->id,
            'user_id'       => null,
            'name'          => 'NSABIMANA Contractor',
            'is_lead'       => false,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);

        $this->actingAs($one)
            ->get(route('inspection.show', $inspection->fresh()))
            ->assertOk()
            ->assertSee('cannot sign');
    }

    /* ==============================================================
       The Director signs last, and the rule now bites
       ============================================================== */

    /**
     * The failure the missing link caused.
     *
     * With no account on the team rows, the count of officers still to sign
     * was zero however many had not signed, so the Director could seal a
     * report nobody had signed. The rule existed and did nothing.
     */
    public function test_the_director_cannot_seal_before_the_inspectors_sign(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $two      = $this->officer('MUGABO Serge');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($director);

        $report = $this->report($this->inspection([$one, $two]));

        $this->actingAs($director)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertStatus(422);

        $this->assertSame(0, $report->fresh()->signatures()->count());
        $this->assertNull($report->fresh()->sealed_at);
    }

    public function test_the_director_signs_once_every_officer_has(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $two      = $this->officer('MUGABO Serge');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        foreach ([$one, $two, $director] as $u) {
            $this->enrol($u);
        }

        $inspection = $this->inspection([$one, $two]);
        $report     = $this->report($inspection);

        /* The finding is not compliant, so the letter answering it has to
           be on the Director's desk before the report can seal. */
        Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement',
            'inspection_id' => $inspection->id, 'status' => Document::PENDING_DIRECTOR,
            'district_id' => $inspection->district_id, 'title' => 'Enforcement letter',
            'created_by' => $one->id,
        ]);

        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()->assertRedirect();
        $this->actingAs($two)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->actingAs($director)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNotNull($report->fresh()->sealed_at);
    }

    /* ==============================================================
       The team, and their equal rights over the report
       ============================================================== */

    /**
     * The officer recording the inspection is on its team.
     *
     * They were there and they wrote down what was found. Leaving them off
     * produced a report naming a team without the person who wrote it, and
     * left that officer unable to sign their own work.
     */
    /**
     * Recording an inspection is not conducting one.
     *
     * The recorder used to be prepended to the team whether or not they had
     * been chosen, so an officer entering a colleague's findings became a
     * member of the team: named on the report as having inspected the
     * premises, and asked to sign for work they had not seen. The team is now
     * exactly who was named on the form.
     */
    public function test_an_officer_who_only_recorded_the_inspection_is_not_on_the_team(): void
    {
        $recorder = $this->officer('UWIKUNDA Idesbald');
        $other    = $this->officer('MUGABO Serge');

        $inspection = $this->inspection([$recorder]);
        DB::table('inspection_team')->where('inspection_id', $inspection->id)->delete();

        $this->saveTeam($inspection, [['user_id' => $other->id]]);

        $team = DB::table('inspection_team')->where('inspection_id', $inspection->id)->get();

        $this->assertCount(1, $team, 'only the officer who was chosen belongs to the team');
        $this->assertSame($other->id, $team->first()->user_id);
        $this->assertFalse($team->pluck('user_id')->contains($recorder->id),
            'the recorder must not be added by the act of recording');
    }

    /** Choosing yourself is how an officer states they were there. */
    public function test_an_officer_who_chose_themselves_is_on_the_team_and_leads_it(): void
    {
        $recorder = $this->officer('UWIKUNDA Idesbald');
        $other    = $this->officer('MUGABO Serge');

        $inspection = $this->inspection([$recorder]);
        DB::table('inspection_team')->where('inspection_id', $inspection->id)->delete();

        $this->saveTeam($inspection, [
            ['user_id' => $recorder->id],
            ['user_id' => $other->id],
        ]);

        $team = DB::table('inspection_team')->where('inspection_id', $inspection->id)->get();

        $this->assertCount(2, $team);
        $this->assertSame($recorder->id, $team->firstWhere('is_lead', 1)->user_id);
        $this->assertTrue($team->pluck('user_id')->contains($other->id));
    }

    /** And the recorder who was not on the visit cannot sign or edit it. */
    public function test_an_officer_who_only_recorded_it_did_not_conduct_it(): void
    {
        $recorder = $this->officer('UWIKUNDA Idesbald');
        $other    = $this->officer('MUGABO Serge');

        $inspection = $this->inspection([$recorder]);
        DB::table('inspection_team')->where('inspection_id', $inspection->id)->delete();

        $this->saveTeam($inspection, [['user_id' => $other->id]]);

        $inspection = $inspection->fresh();

        $this->assertFalse($inspection->conductedBy($recorder));
        $this->assertTrue($inspection->conductedBy($other));
    }

    /**
     * An inspection with no team at all still answers to its recorder.
     *
     * Drafts saved before anybody was named, and the records made before the
     * team became a list of accounts, would otherwise have nobody able to
     * edit or sign them.
     */
    public function test_an_inspection_with_no_team_still_answers_to_its_recorder(): void
    {
        $recorder   = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection([$recorder]);

        DB::table('inspection_team')->where('inspection_id', $inspection->id)->delete();

        $this->assertTrue($inspection->fresh()->conductedBy($recorder));
    }

    /** Nobody is added twice when they pick themselves as well. */
    public function test_the_recorder_appears_once_even_if_also_chosen(): void
    {
        $recorder = $this->officer('UWIKUNDA Idesbald');

        $inspection = $this->inspection([$recorder]);
        DB::table('inspection_team')->where('inspection_id', $inspection->id)->delete();

        $controller = app(\App\Http\Controllers\InspectionController::class);
        $save = new \ReflectionMethod($controller, 'saveTeam');
        $save->setAccessible(true);

        $save->invoke($controller, $inspection, [['user_id' => $recorder->id]]);

        $this->assertSame(1,
            DB::table('inspection_team')->where('inspection_id', $inspection->id)->count());
    }

    /** A typed name is no longer a team member: a member is an account. */
    /* ==============================================================
       A completed inspection names whoever conducted it
       ============================================================== */

    private function requireATeam(array $team, string $action): void
    {
        $controller = app(\App\Http\Controllers\InspectionController::class);
        $check = new \ReflectionMethod($controller, 'requireATeam');
        $check->setAccessible(true);

        $check->invoke($controller, \Illuminate\Http\Request::create('/', 'POST', [
            'action' => $action,
            'team'   => $team,
        ]));
    }

    /**
     * Nobody is added by the act of recording, so somebody has to be named.
     *
     * While the recorder was prepended on save, an empty list still produced
     * a team of one and there was nothing to check. Now an empty list would
     * be an inspection nobody carried out: a report with no inspector named
     * on it and nobody able to sign it.
     */
    public function test_an_inspection_cannot_be_completed_with_nobody_named(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->requireATeam([['user_id' => null]], 'complete');
    }

    public function test_an_inspection_may_be_completed_with_one_officer_named(): void
    {
        $this->requireATeam([['user_id' => $this->officer('UWIKUNDA Idesbald')->id]], 'complete');

        $this->assertTrue(true, 'naming one officer is enough: they inspected alone');
    }

    /** A draft is saved as it stands - the team is often filled in last. */
    public function test_a_draft_may_be_saved_with_nobody_named_yet(): void
    {
        $this->requireATeam([['user_id' => null]], 'draft');

        $this->assertTrue(true);
    }
    /* ==============================================================
       Editing the report is the whole team's, not the recorder's
       ============================================================== */

    /**
     * The Edit button appeared for one officer only.
     *
     * canEdit() asked for inspector_id - the account that recorded the
     * inspection - so a colleague who had been on the visit, is named on the
     * report, and must sign it before the Director can approve it, could not
     * correct a finding they had witnessed. The team has equal rights over
     * the work, and that has to mean the editor as well as the signature.
     */
    public function test_any_team_member_may_edit_the_inspection(): void
    {
        $recorder = $this->officer('UWIKUNDA Idesbald');
        $other    = $this->officer('MUGABO Serge');

        $inspection = $this->inspection([$recorder, $other]);

        foreach ([$recorder, $other] as $member) {
            $this->actingAs($member)
                ->get(route('inspection.edit', $inspection))
                ->assertOk();
        }
    }

    public function test_the_edit_button_is_shown_to_every_team_member(): void
    {
        $recorder = $this->officer('UWIKUNDA Idesbald');
        $other    = $this->officer('MUGABO Serge');

        $inspection = $this->inspection([$recorder, $other]);

        foreach ([$recorder, $other] as $member) {
            $this->actingAs($member)
                ->get(route('inspection.show', $inspection))
                ->assertOk()
                ->assertSee(route('inspection.edit', $inspection), false);
        }
    }

    /** And to nobody who was not on it, whatever their district. */
    public function test_an_inspector_who_was_not_on_the_visit_may_not_edit_it(): void
    {
        $recorder = $this->officer('UWIKUNDA Idesbald');
        $stranger = $this->officer('HABIMANA Eric');

        $inspection = $this->inspection([$recorder]);

        $this->actingAs($stranger)
            ->get(route('inspection.edit', $inspection))
            ->assertForbidden();
    }
    /** saveTeam is private: it is the rule under test, not an endpoint. */
    private function saveTeam(\App\Models\Inspection $inspection, array $team): void
    {
        $controller = app(\App\Http\Controllers\InspectionController::class);
        $save = new \ReflectionMethod($controller, 'saveTeam');
        $save->setAccessible(true);
        $save->invoke($controller, $inspection, $team);
    }

    public function test_a_typed_name_without_an_account_is_not_added(): void
    {
        $recorder   = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->inspection([$recorder]);
        DB::table('inspection_team')->where('inspection_id', $inspection->id)->delete();

        $this->saveTeam($inspection, [
            ['user_id' => null, 'name' => 'Insp. KAMANZI, Rwanda National Police'],
        ]);

        $team = DB::table('inspection_team')->where('inspection_id', $inspection->id)->get();

        $this->assertCount(0, $team,
            'a typed name is a person the platform cannot ask a signature of');
    }

    /**
     * Every officer on the team may edit the report.
     *
     * It used to belong to whoever opened it first, so a colleague whose name
     * would be signed on it could not change a word. That is an accident of
     * who clicked first, not a rule about authority.
     */
    public function test_any_team_member_may_edit_the_report(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $two = $this->officer('MUGABO Serge');

        $inspection = $this->inspection([$one, $two]);

        $report = Document::create([
            'type'          => 'report',
            'inspection_id' => $inspection->id,
            'district_id'   => $inspection->district_id,
            'title'         => 'Inspection report',
            'created_by'    => $one->id,
            'status'        => Document::DRAFT,
        ]);

        $this->assertTrue($two->can('update', $report),
            'A colleague on the team should be able to edit the report.');
        $this->assertTrue($one->can('update', $report));
    }

    /** Somebody who was not there still may not. */
    public function test_an_officer_outside_the_team_may_not_edit_the_report(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $outsider = $this->officer('NSENGIMANA Private');

        $inspection = $this->inspection([$one]);

        $report = Document::create([
            'type'          => 'report',
            'inspection_id' => $inspection->id,
            'district_id'   => $inspection->district_id,
            'title'         => 'Inspection report',
            'created_by'    => $one->id,
            'status'        => Document::DRAFT,
        ]);

        $this->assertFalse($outsider->can('update', $report));
    }

    /* ==============================================================
       Only the Director approves
       ============================================================== */

    /**
     * A Senior Inspector is not asked to sign work they had no part in.
     *
     * The approval stage used to key off document.verify.district, which six
     * roles hold - Chief Inspector, Senior Inspector, DEA and both Mayors as
     * well as the Director. So once the officers had signed, the report
     * appeared in the inbox of all six, and any of them could have approved
     * and sealed it. Closing an inspection report is narrower than reviewing
     * documents in a district, and now has its own permission.
     */
    public function test_a_senior_inspector_is_not_asked_to_sign_an_unrelated_report(): void
    {
        $one    = $this->officer('UWIKUNDA Idesbald');
        $senior = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        $this->enrol($one);

        $report = $this->report($this->inspection([$one]));

        /* Even with every officer signed, so the report is ready to approve. */
        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        $this->assertFalse($report->fresh()->awaitingSignatureFrom($senior),
            'A Senior Inspector should not be asked to sign a report they had no part in.');

        $this->actingAs($senior)->get(route('mybox'))
            ->assertOk()
            ->assertDontSee('HARRINGTON GOLF RESIDENCES');
    }

    /** Nor may they approve it if they try. */
    public function test_a_senior_inspector_cannot_approve_a_report(): void
    {
        $one    = $this->officer('UWIKUNDA Idesbald');
        $senior = $this->officer('RUKUNDO Augustin', 'Senior Inspector');
        $this->enrol($one);
        $this->enrol($senior);

        $report = $this->report($this->inspection([$one]));

        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($senior)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertForbidden();

        $this->assertNull($report->fresh()->sealed_at);
    }

    /** A Chief Inspector approves letters, not inspection reports. */
    public function test_a_chief_inspector_cannot_approve_a_report(): void
    {
        $one   = $this->officer('UWIKUNDA Idesbald');
        $chief = $this->officer('BAGAMBIKI Hubert', 'Chief Inspector');
        $this->enrol($one);
        $this->enrol($chief);

        $report = $this->report($this->inspection([$one]));

        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->actingAs($chief)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertForbidden();
    }

    /**
     * The Director still does, and is still told when it is ready.
     *
     * Compliant, so no letter is owed and the report is ready the moment
     * the officers have signed. Where one is owed the Director is told
     * when it reaches them instead - see LetterAccompaniesReportTest.
     */
    public function test_the_director_alone_is_asked_and_may_approve(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($one);
        $this->enrol($director);

        $report = $this->report($this->inspection([$one], needsLetter: false));

        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        $this->assertTrue($report->fresh()->awaitingSignatureFrom($director));

        Mail::assertSent(SignatureRequested::class, fn ($mail) =>
            $mail->hasTo($director->email) && $mail->isApprover === true);

        $this->actingAs($director)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()->assertRedirect();

        $this->assertNotNull($report->fresh()->sealed_at);
    }

    /* ==============================================================
       Telling the next person
       ============================================================== */

    public function test_signing_asks_the_other_inspectors_to_sign(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $two = $this->officer('MUGABO Serge');
        $this->enrol($one);

        $report = $this->report($this->inspection([$one, $two]));

        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        Mail::assertSent(SignatureRequested::class, fn ($mail) =>
            $mail->hasTo($two->email) && $mail->signedByName === 'UWIKUNDA Idesbald');
    }

    /** Nobody is asked to sign what they have just signed. */
    public function test_the_signer_is_not_asked_to_sign_again(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $two = $this->officer('MUGABO Serge');
        $this->enrol($one);

        $report = $this->report($this->inspection([$one, $two]));

        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        Mail::assertNotSent(SignatureRequested::class, fn ($mail) => $mail->hasTo($one->email));
    }

    /**
     * The Director is told only when they can actually act.
     *
     * A message about something they cannot do teaches them to ignore the
     * next one.
     */
    public function test_the_director_is_told_only_when_it_is_ready(): void
    {
        $one      = $this->officer('UWIKUNDA Idesbald');
        $two      = $this->officer('MUGABO Serge');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');
        $this->enrol($one);
        $this->enrol($two);

        $report = $this->report($this->inspection([$one, $two], needsLetter: false));

        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        Mail::assertNotSent(SignatureRequested::class, fn ($mail) => $mail->hasTo($director->email));

        $this->actingAs($two)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        Mail::assertSent(SignatureRequested::class, fn ($mail) =>
            $mail->hasTo($director->email) && $mail->isApprover === true);
    }

    /** The message names the premises and carries no findings. */
    public function test_the_message_names_the_premises_without_publishing_findings(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $two = $this->officer('MUGABO Serge');
        $this->enrol($one);

        $report = $this->report($this->inspection([$one, $two]));

        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1']);

        Mail::assertSent(SignatureRequested::class, function ($mail) use ($two) {
            $rendered = $mail->render();

            return $mail->hasTo($two->email)
                && str_contains($rendered, 'HARRINGTON GOLF RESIDENCES')
                && ! str_contains($rendered, '67%');
        });
    }

    /** It appears in the officer's own box as well as their inbox. */
    public function test_it_shows_in_my_box_for_whoever_must_sign(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $two = $this->officer('MUGABO Serge');

        $this->report($this->inspection([$one, $two]));

        $this->actingAs($two)->get(route('mybox'))
            ->assertOk()
            ->assertSee('HARRINGTON GOLF RESIDENCES');
    }

    /**
     * A mail failure must never cost a signature.
     *
     * The signature is recorded before anybody is told, so a mail server that
     * is down loses a message, not the officer's work.
     */
    public function test_a_mail_failure_does_not_lose_the_signature(): void
    {
        $one = $this->officer('UWIKUNDA Idesbald');
        $two = $this->officer('MUGABO Serge');
        $this->enrol($one);

        $report = $this->report($this->inspection([$one, $two]));

        Mail::shouldReceive('to')->andThrow(new \RuntimeException('mail server unreachable'));

        $this->actingAs($one)->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors()
            ->assertRedirect();

        $this->assertSame(1, $report->fresh()->signatures()->count());
    }
}
