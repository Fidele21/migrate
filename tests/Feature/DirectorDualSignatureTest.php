<?php

namespace Tests\Feature;

use App\Http\Controllers\ReportSignatureController;
use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\InspectionTeamMember;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * When the Director of Inspection was on the visit.
 *
 * This file exists because of a deadlock found on the live platform. A
 * petrol station in Kicukiro was inspected by the district's Director of
 * Inspection, working alone. He signed as a member of the team, and the
 * report could then never be approved: the rule that nobody signs twice
 * meant he could not be asked again, and Kicukiro has one Director. The
 * report would have waited for a signature that no account in the City
 * could give. Three of the four reports awaiting signature were stuck the
 * same way.
 *
 * The rule now: one officer holding both signatures gives one signature
 * that serves both, last - once every other officer on the team has signed.
 */
class DirectorDualSignatureTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
        Mail::fake();
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(string $name, string $role, string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /**
     * A report open for signature, with the given officers on the team.
     *
     * The first is the recorder. Team rows carry the account link, because
     * an unlinked row names somebody the platform can neither count as
     * outstanding nor ask to sign.
     */
    private function report(array $team): Document
    {
        $lead = $team[0];

        $entity = Entity::create([
            'type_code' => 'petrol',
            'name'      => 'ENGEN GAHANGA',
            'upi'       => '1/02/13/02/762',
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'petrol',
            'inspection_date' => '2026-09-30',
            'inspector_id'    => $lead->id,
            'inspector_name'  => $lead->name,
            'district_id'     => $lead->district_id,
            'status'          => 'completed',
            'compliance'      => 60.5,
        ]);

        foreach ($team as $i => $member) {
            InspectionTeamMember::create([
                'inspection_id' => $inspection->id,
                'user_id'       => $member->id,
                'name'          => $member->name,
                'position'      => $member->position,
                'institution'   => 'City of Kigali',
                'is_lead'       => $i === 0,
            ]);
        }

        return Document::create([
            'type'            => 'report',
            'inspection_id'   => $inspection->id,
            'status'          => Document::DRAFT,
            'district_id'     => $inspection->district_id,
            'title'           => $entity->name,
            'created_by'      => $lead->id,
            'signature_stage' => 'pending_signatures',
        ])->fresh();
    }

    /** The stage this officer owes, as the controller decides it. */
    private function stageFor(Document $report, User $user): ?string
    {
        $controller = app(ReportSignatureController::class);
        $method = new \ReflectionMethod($controller, 'stageFor');
        $method->setAccessible(true);

        return $method->invoke($controller, $report, $user);
    }

    /**
     * Is a signature owed by this person at all?
     *
     * This file's subject is whose signature a stage belongs to and
     * when it falls due - not whether it can be given today, which is
     * the narrower question Document::awaitingSignatureFrom() answers
     * for the inboxes. The two part company on a report still waiting
     * on its letter: the Director's seal is genuinely owed, and just as
     * genuinely cannot be given until the letter arrives. Asked of
     * signatureOwedBy() here so these tests stay on their own subject.
     */
    private function owesSignature(Document $report, User $user): bool
    {
        return $report->signatureOwedBy($user) !== null;
    }

    /** Record a signature the way the controller does, without the password. */
    private function sign(Document $report, User $user, string $stage): void
    {
        \App\Models\DocumentSignature::create([
            'document_id'  => $report->id,
            'signer_id'    => $user->id,
            'signer_name'  => $user->name,
            'signer_role'  => $user->position,
            'stage'        => $stage,
            'content_hash' => $report->computeHash(),
            'signed_at'    => now(),
        ]);
    }

    /* ==============================================================
       The stage one officer owes
       ============================================================== */

    public function test_a_director_on_the_team_owes_one_signature_for_both_roles(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        $this->assertSame(
            ReportSignatureController::BOTH,
            $this->stageFor($report, $director),
            'the officer who is both must be offered the signature that is both'
        );
    }

    public function test_an_inspector_on_the_team_owes_the_team_signature(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');

        $this->assertSame(
            ReportSignatureController::INSPECTOR,
            $this->stageFor($this->report([$inspector]), $inspector)
        );
    }

    public function test_a_director_who_was_not_on_the_team_owes_the_approval_alone(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('MUKAMANA Claire', 'Director of Inspection');

        $report = $this->report([$inspector]);

        /* Not yet - the Director signs last, so nothing is owed while the
           team is outstanding. */
        $this->assertNull($this->stageFor($report, $director));

        $this->sign($report, $inspector, ReportSignatureController::INSPECTOR);

        $this->assertSame(
            ReportSignatureController::DIRECTOR,
            $this->stageFor($report->fresh(), $director)
        );
    }

    /**
     * And the refusal while they wait names who is holding it up.
     *
     * The ordering rule moved into the question of what is owed, which
     * briefly made this read "You are not among those who must sign this
     * report" - wrong for the Director, and useless. They are among them;
     * it is not their turn, and the names say when it will be.
     */
    public function test_a_director_waiting_their_turn_is_told_who_is_outstanding(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('MUKAMANA Claire', 'Director of Inspection');

        $report = $this->report([$inspector]);

        $controller = app(ReportSignatureController::class);
        $method = new \ReflectionMethod($controller, 'refusal');
        $method->setAccessible(true);

        $message = $method->invoke($controller, $report, $director);

        $this->assertStringContainsString('The Director signs last', $message);
        $this->assertStringContainsString('UWIKUNDA Idesbald', $message);
    }

    public function test_somebody_outside_the_report_is_told_plainly(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $stranger  = $this->officer('HABIMANA Eric', 'Inspector');

        $controller = app(ReportSignatureController::class);
        $method = new \ReflectionMethod($controller, 'refusal');
        $method->setAccessible(true);

        $this->assertStringContainsString(
            'not among those who must sign',
            $method->invoke($controller, $this->report([$inspector]), $stranger)
        );
    }

    public function test_somebody_with_neither_role_owes_nothing(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $stranger  = $this->officer('HABIMANA Eric', 'Inspector');

        $this->assertNull($this->stageFor($this->report([$inspector]), $stranger));
    }

    /* ==============================================================
       Inspecting alone: the signature is owed at once
       ============================================================== */

    public function test_a_director_inspecting_alone_may_sign_immediately(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        $this->assertTrue(
            $this->owesSignature($report, $director),
            'with nobody else on the team there is nothing to wait for'
        );
    }

    /**
     * The deadlock itself.
     *
     * Before this, the Director inspecting alone signed as a team member and
     * the report could never be approved by anybody.
     */
    public function test_a_report_inspected_by_the_director_alone_is_not_deadlocked(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        $this->assertSame(ReportSignatureController::BOTH, $this->stageFor($report, $director));

        /* And that one signature closes it: the stage is a sealing one. */
        $sealing = new \ReflectionMethod(app(ReportSignatureController::class), 'seals');
        $sealing->setAccessible(true);

        $this->assertTrue($sealing->invoke(
            app(ReportSignatureController::class), $report, ReportSignatureController::BOTH
        ));
    }

    /* ==============================================================
       Inspecting with others: the signature is owed last
       ============================================================== */

    public function test_a_director_on_a_team_may_not_sign_before_the_others(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $other    = $this->officer('UWIKUNDA Idesbald', 'Inspector');

        $report = $this->report([$director, $other]);

        $this->assertFalse(
            $this->owesSignature($report, $director),
            'the Director signs last, even when the Director was on the visit'
        );
    }

    public function test_the_other_officers_are_asked_first(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $other    = $this->officer('UWIKUNDA Idesbald', 'Inspector');

        $report = $this->report([$director, $other]);

        $this->assertTrue($this->owesSignature($report, $other));
    }

    public function test_the_director_may_sign_once_the_others_have(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $other    = $this->officer('UWIKUNDA Idesbald', 'Inspector');

        $report = $this->report([$director, $other]);

        $this->sign($report, $other, ReportSignatureController::INSPECTOR);

        $this->assertTrue(
            $this->owesSignature($report->fresh(), $director),
            'with the team finished, the signature that seals is now owed'
        );
    }

    /** And the Director is never counted as waiting for themselves. */
    public function test_the_director_is_not_counted_against_their_own_signature(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $other    = $this->officer('UWIKUNDA Idesbald', 'Inspector');

        $report = $this->report([$director, $other]);

        $this->sign($report, $other, ReportSignatureController::INSPECTOR);

        $this->assertSame(0, $report->fresh()->awaitingOtherThan($director));
    }

    /* ==============================================================
       What the record shows
       ============================================================== */

    /** One signature, counted as the approval. */
    public function test_the_one_signature_is_read_as_the_approval(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        $this->sign($report, $director, ReportSignatureController::BOTH);

        $progress = $report->fresh()->signatureProgress();

        $this->assertNotNull($progress['director'],
            'the report must not read as unapproved when the approval was given');
        $this->assertSame('ITANGISHAKA Fidele', $progress['director']->signer_name);
    }

    /** And as the team's signature, in the same breath. */
    public function test_the_one_signature_is_read_as_the_team_signature_too(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        $this->sign($report, $director, ReportSignatureController::BOTH);

        $progress = $report->fresh()->signatureProgress();

        $this->assertSame(0, $progress['awaiting']);
        $this->assertTrue($progress['officers'][0]['signed']);
    }

    /** A plain Director approval is still read as the approval. */
    public function test_an_approval_given_alone_is_still_read_as_the_approval(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director  = $this->officer('MUKAMANA Claire', 'Director of Inspection');

        $report = $this->report([$inspector]);

        $this->sign($report, $inspector, ReportSignatureController::INSPECTOR);
        $this->sign($report, $director, ReportSignatureController::DIRECTOR);

        $this->assertNotNull($report->fresh()->signatureProgress()['director']);
    }

    /* ==============================================================
       Nobody signs twice
       ============================================================== */

    public function test_the_director_is_not_asked_again_after_signing(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        $this->sign($report, $director, ReportSignatureController::BOTH);

        $this->assertFalse($this->owesSignature($report->fresh(), $director));
    }

    /* ==============================================================
       The reports already stuck when the rule changed
       ============================================================== */

    /**
     * Four reports on the live platform were deadlocked this way.
     *
     * The Director had signed as a team member, under the rule that asked
     * two signatures of one officer and then refused the second. Changing
     * the rule is not enough on its own: the signature already on record
     * says "inspector", and rewriting it would claim an approval nobody
     * gave. So the approval is still owed, and is given now as its own act
     * with its own timestamp.
     */
    public function test_an_officer_who_signed_as_a_team_member_may_still_approve(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        /* As the old rule recorded it. */
        $this->sign($report, $director, ReportSignatureController::INSPECTOR);

        $report = $report->fresh();

        $this->assertTrue($this->owesSignature($report, $director),
            'the approval was never given, so it is still owed');

        $this->assertSame(
            ReportSignatureController::DIRECTOR,
            $this->stageFor($report, $director),
            'the approval alone - the team signature is already on record'
        );
    }

    /** The signature already given is never rewritten. */
    public function test_the_earlier_signature_is_left_exactly_as_it_was(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        $this->sign($report, $director, ReportSignatureController::INSPECTOR);

        $before = $report->signatures()->first();

        /* Asking the question must not change the answer. */
        $this->owesSignature($report->fresh(), $director);

        $after = $report->fresh()->signatures()->first();

        $this->assertSame($before->id, $after->id);
        $this->assertSame(
            ReportSignatureController::INSPECTOR,
            $after->stage,
            'an approval must never be manufactured by relabelling a signature'
        );
    }

    /** Once the approval is given, nothing further is owed. */
    public function test_nothing_is_owed_after_the_approval_is_given(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        $this->sign($report, $director, ReportSignatureController::INSPECTOR);
        $this->sign($report, $director, ReportSignatureController::DIRECTOR);

        $this->assertNull($report->fresh()->signatureOwedBy($director));
    }

    /** And the record then shows both acts, each with its own time. */
    public function test_the_record_shows_both_acts_separately(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $report   = $this->report([$director]);

        $this->sign($report, $director, ReportSignatureController::INSPECTOR);
        $this->sign($report, $director, ReportSignatureController::DIRECTOR);

        $report = $report->fresh();

        $this->assertCount(2, $report->signatures);
        $this->assertNotNull($report->signatureProgress()['director']);
        $this->assertSame(0, $report->signatureProgress()['awaiting']);
    }

    /** An officer still owing the team signature does not skip to approving. */
    public function test_a_director_on_a_team_still_waits_for_the_others_after_signing(): void
    {
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');
        $other    = $this->officer('UWIKUNDA Idesbald', 'Inspector');

        $report = $this->report([$director, $other]);

        $this->sign($report, $director, ReportSignatureController::INSPECTOR);

        $this->assertNull(
            $report->fresh()->signatureOwedBy($director),
            'the approval is not owed while a colleague is still to sign'
        );

        $this->sign($report, $other, ReportSignatureController::INSPECTOR);

        $this->assertSame(
            ReportSignatureController::DIRECTOR,
            $report->fresh()->signatureOwedBy($director)
        );
    }

    /* ==============================================================
       A district with no Director
       ============================================================== */

    /**
     * Two of the four stuck reports are Nyarugenge, which has no Director
     * of Inspection account at all. No rule about signatures can mend
     * that, and it should not look as though it has: nobody can approve
     * them until the account exists.
     */
    public function test_a_report_in_a_district_with_no_director_has_nobody_to_approve_it(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector', 'NYARUGENGE');
        $report    = $this->report([$inspector]);

        $this->sign($report, $inspector, ReportSignatureController::INSPECTOR);

        $report = $report->fresh();

        $approvers = User::where('is_active', true)->get()
            ->filter(fn ($u) => $this->owesSignature($report, $u));

        $this->assertCount(0, $approvers,
            'with no Director for the district there is nobody who can approve');
    }

    /** And appointing one unsticks it, without any change to the report. */
    public function test_appointing_the_district_director_unsticks_it(): void
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector', 'NYARUGENGE');
        $report    = $this->report([$inspector]);

        $this->sign($report, $inspector, ReportSignatureController::INSPECTOR);

        $director = $this->officer('MUKAMANA Claire', 'Director of Inspection', 'NYARUGENGE');

        $this->assertTrue($this->owesSignature($report->fresh(), $director));
    }

    /* ==============================================================
       The recorder who was left off the team
       ============================================================== */

    /**
     * An officer deliberately left off the team does not hold the report open.
     *
     * outstandingAccounts() pushed inspector_id in regardless, on the
     * reasoning that the team list might have forgotten the lead. Once the
     * recorder stopped being added to the team automatically, that turned
     * into a report waiting forever for somebody who was never on the visit.
     */
    public function test_a_recorder_left_off_the_team_does_not_hold_the_report_open(): void
    {
        $recorder = $this->officer('MUKAMANA Claire', 'Inspector');
        $onVisit  = $this->officer('UWIKUNDA Idesbald', 'Inspector');
        $director = $this->officer('ITANGISHAKA Fidele', 'Director of Inspection');

        $report = $this->report([$onVisit]);

        /* Recorded by somebody who was not on the visit. */
        $report->inspection->update([
            'inspector_id'   => $recorder->id,
            'inspector_name' => $recorder->name,
        ]);

        $this->sign($report, $onVisit, ReportSignatureController::INSPECTOR);

        $controller = app(ReportSignatureController::class);
        $method = new \ReflectionMethod($controller, 'outstandingOfficers');
        $method->setAccessible(true);

        $outstanding = $method->invoke($controller, $report->fresh(), null);

        $this->assertCount(0, $outstanding,
            'the recorder was not on the visit and owes no signature');

        $this->assertTrue($this->owesSignature($report->fresh(), $director),
            'the approval is owed, because the team has finished');
    }
}
