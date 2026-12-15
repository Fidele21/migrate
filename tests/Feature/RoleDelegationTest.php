<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\DocumentTransition;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\InspectionTeamMember;
use App\Models\RoleDelegation;
use App\Models\User;
use App\Support\Kigali;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Standing in for an officer who is away.
 *
 * The approval chain gives each stage one holder, which is what makes it
 * answerable and also what makes an absence stop it: a Director away for
 * a fortnight is a district's reports unapprovable for a fortnight. An
 * officer may hand their office to a colleague for the days they are
 * absent, and these tests hold the four things that has to get right.
 *
 * That the authority actually arrives. It is granted in one place -
 * Gate::after in AppServiceProvider - and reaches the hundred and fifty
 * places that ask "may you?" without any of them being changed, which
 * only works because of how the Gate composes before, ability and after
 * results. If that composition ever changes under us, these tests are
 * where it shows.
 *
 * That it ends by itself. There is no scheduler in this application, so
 * nothing can be relied on to run at midnight; the handover lapses
 * because it is derived from its dates on every read, and the dates are
 * read as Kigali days rather than UTC ones.
 *
 * That two consecutive stages held by one officer are not passed off as
 * two reviews.
 *
 * That borrowed authority is not turned backwards onto the stand-in's
 * own earlier fieldwork.
 */
class RoleDelegationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        /* The seeder has just rewritten what each role may do, and
           RoleDelegation keeps an office's permissions for the life of
           the process. */
        RoleDelegation::forgetOffices();
        Storage::fake('public');
        Mail::fake();
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(string $name, string $role, ?string $district = 'GASABO'): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => $role,
            'district_id' => $district ? District::where('code', $district)->value('id') : null,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /** Record a signature the way the controller does, without the password. */
    private function sign(Document $report, User $user, string $stage): void
    {
        \App\Models\DocumentSignature::create([
            'document_id'  => $report->id,
            'signer_id'    => $user->id,
            'signer_name'  => $user->name,
            'signer_role'  => $user->roleForRecord(),
            'stage'        => $stage,
            'content_hash' => $report->computeHash(),
            'signed_at'    => now(),
        ]);
    }

    /** A handover already agreed, over the days given. */
    private function handover(User $from, User $to, string $office, $startsOn, $endsOn): RoleDelegation
    {
        return RoleDelegation::create([
            'delegator_id' => $from->id,
            'delegate_id'  => $to->id,
            'office'       => $office,
            'district_id'  => $from->district_id,
            'starts_on'    => $startsOn,
            'ends_on'      => $endsOn,
            'status'       => RoleDelegation::ACCEPTED,
            'reason'       => 'Annual leave',
            'requested_at' => now(),
            'responded_at' => now(),
        ]);
    }

    /* ==============================================================
       The authority arrives, and only for its days
       ============================================================== */

    public function test_an_acting_director_holds_the_office_s_permissions(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->assertFalse($standIn->can('report.approve'),
            'An inspector does not approve reports in their own right.');

        $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        $this->assertTrue($standIn->fresh()->can('report.approve'),
            'The handover grants the office, through Gate::after and nothing else.');
    }

    public function test_the_handover_grants_nothing_before_it_starts_or_after_it_ends(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $future = $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today()->addDays(3), Kigali::today()->addDays(10));

        $this->assertFalse($standIn->fresh()->can('report.approve'),
            'Agreed is not the same as in force.');

        $future->forceFill([
            'starts_on' => Kigali::today()->subDays(10),
            'ends_on'   => Kigali::today()->subDay(),
        ])->save();

        $this->assertFalse($standIn->fresh()->can('report.approve'),
            'The day after its last day, the office is gone - with nothing having run.');
    }

    /**
     * A handover that starts today is in force today.
     *
     * This failed once. Kigali::today() is midnight in Kigali, which is
     * 22:00 the previous day in UTC, and a date column casts to midnight
     * UTC - so comparing the two as moments in time rather than as
     * calendar days put a handover beginning today out of force until
     * tomorrow. Leave is not always planned in advance, so a handover
     * agreed for the day it is needed is the ordinary case, not an edge.
     */
    public function test_a_handover_beginning_today_is_in_force_today(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $handover = $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today(), Kigali::today());

        $this->assertTrue($handover->isActive());
        $this->assertFalse($handover->isScheduled(), 'Today is not the future.');
        $this->assertFalse($handover->hasLapsed(), 'Nor is it the past.');
        $this->assertSame('in force', $handover->state());
        $this->assertTrue($standIn->fresh()->can('report.approve'));
    }

    /**
     * The boundary is a Kigali day, not a UTC one.
     *
     * The application runs in UTC and Kigali is two hours ahead. A
     * handover ending yesterday in Kigali has ended, even though UTC is
     * still on yesterday for the first two hours of the Kigali morning -
     * which is exactly when an acting officer would otherwise still be
     * holding a signature they no longer have.
     */
    public function test_the_last_day_is_read_in_kigali_time(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        /* 00:30 in Kigali on 11 November is 22:30 UTC on the 10th. A
           handover whose last day was the 10th must be over. */
        $this->travelTo(new \DateTimeImmutable('2026-11-10 22:30:00', new \DateTimeZone('UTC')));

        $this->assertSame('2026-11-11', Kigali::today()->toDateString(),
            'It is already the 11th where the City of Kigali is.');

        $this->handover($director, $standIn, 'Director of Inspection',
            '2026-11-01', '2026-11-10');

        $this->assertFalse($standIn->fresh()->can('report.approve'),
            'Read in UTC this would still be in force for another ninety minutes.');

        $this->travelBack();
    }

    public function test_a_revoked_handover_grants_nothing(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $handover = $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        $this->assertTrue($standIn->fresh()->can('report.approve'));

        $handover->forceFill([
            'status' => RoleDelegation::REVOKED, 'revoked_at' => now(), 'revoked_by' => $director->id,
        ])->save();

        $this->assertFalse($standIn->fresh()->can('report.approve'),
            'An officer back early takes their office back with them.');
    }

    public function test_an_unanswered_request_grants_nothing(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        RoleDelegation::create([
            'delegator_id' => $director->id, 'delegate_id' => $standIn->id,
            'office' => 'Director of Inspection', 'district_id' => $director->district_id,
            'starts_on' => Kigali::today()->subDay(), 'ends_on' => Kigali::today()->addDays(7),
            'status' => RoleDelegation::REQUESTED, 'requested_at' => now(),
        ]);

        $this->assertFalse($standIn->fresh()->can('report.approve'),
            'Asking is not agreeing. Nothing moves until the colleague says yes.');
    }

    /**
     * The hook adds authority and never takes any away.
     *
     * Gate::after must return null rather than false where it does not
     * grant, or it would start denying permissions the account already
     * holds - see the comment on the hook itself.
     */
    public function test_the_hook_never_removes_an_officer_s_own_authority(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today(), Kigali::today()->addDays(3));

        $standIn = $standIn->fresh();

        $this->assertTrue($standIn->can('inspection.create'),
            'Still an inspector, and still holds everything an inspector holds.');
        $this->assertTrue($standIn->can('report.approve'));
        $this->assertFalse($standIn->can('document.approve'),
            'A Director does not hold the Chief Inspector\'s final signature, so nor does an acting one.');
    }

    public function test_an_acting_officer_keeps_their_own_post_in_the_org_chart(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today(), Kigali::today()->addDays(3));

        $standIn = $standIn->fresh();

        $this->assertFalse($standIn->hasRole('Director of Inspection'),
            'A stand-in is an inspector doing a Director\'s work, not a Director.');
        $this->assertTrue($standIn->holdsInOwnRight('inspection.create'));
        $this->assertFalse($standIn->holdsInOwnRight('report.approve'),
            'holdsInOwnRight() is the one question that cannot see a handover.');
    }

    public function test_the_absent_officer_keeps_their_own_authority(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today(), Kigali::today()->addDays(3));

        $this->assertTrue($director->fresh()->can('report.approve'),
            'Leave gets cut short and people work from home. Handing the office over '
            . 'must not lock its holder out of it.');
    }

    /* ==============================================================
       The record says whose authority was used
       ============================================================== */

    public function test_the_record_names_the_borrowed_office(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->assertSame('Inspector', $standIn->roleForRecord());

        $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today(), Kigali::today()->addDays(3));

        $this->assertSame('Inspector (acting for Director of Inspection)',
            $standIn->fresh()->roleForRecord());
    }

    /* ==============================================================
       Consecutive stages held by one officer
       ============================================================== */

    /** A letter sitting at the Senior Inspector's stage. */
    private function letterAwaitingSenior(User $drafter): Document
    {
        $entity = Entity::create([
            'type_code' => 'petrol', 'name' => 'ENGEN REMERA',
            'upi' => '1/01/09/03/431', 'district' => 'Gasabo', 'sector' => 'Remera',
        ]);

        return Document::create([
            'type'        => 'letter',
            'letter_type' => 'warning',
            'status'      => Document::PENDING_SENIOR,
            'district_id' => $drafter->district_id,
            'title'       => $entity->name,
            /* Wording an officer actually stored, which is what
               assertHasWording() requires before a letter may move on.
               No inspection_id, so the letter rests on no report and the
               seal is not asked for - that rule has its own tests. */
            'letter_body' => 'The premises is required to correct the findings below.',
            'created_by'  => $drafter->id,
        ])->fresh();
    }

    public function test_one_officer_holding_two_stages_passes_both_in_one_act(): void
    {
        $senior = $this->officer('SENIOR', 'Senior Inspector', null);
        $chief  = $this->officer('CHIEF', 'Chief Inspector', null);

        $letter = $this->letterAwaitingSenior($senior);

        /* On its own the Senior Inspector carries the letter one stage,
           to the Chief Inspector, whose stage is somebody else's. */
        $this->assertSame([Document::PENDING_CHIEF], $letter->reviewPathFor($senior));
        $this->assertFalse($letter->collapsesStagesFor($senior));

        $this->handover($chief, $senior, 'Chief Inspector',
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        $senior = $senior->fresh();

        $this->assertSame([Document::PENDING_CHIEF, Document::APPROVED],
            $letter->reviewPathFor($senior),
            'Holding both consecutive stages is one act, not two clicks.');
        $this->assertTrue($letter->collapsesStagesFor($senior));
    }

    public function test_a_collapsed_run_is_logged_as_every_stage_it_passed(): void
    {
        $senior = $this->officer('SENIOR', 'Senior Inspector', null);
        $chief  = $this->officer('CHIEF', 'Chief Inspector', null);

        $this->handover($chief, $senior, 'Chief Inspector',
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        $letter = $this->letterAwaitingSenior($senior);

        $this->actingAs($senior->fresh())
            ->post(route('letter.advance', $letter), ['comment' => 'Checked and approved.'])
            ->assertRedirect();

        $this->assertSame(Document::APPROVED, $letter->fresh()->status);

        $trail = DocumentTransition::where('document_id', $letter->id)
            ->orderBy('id')->get();

        $this->assertCount(2, $trail,
            'A row per stage: the letter really did pass both, and which authority '
            . 'carried it through each has to survive in the trail.');

        $this->assertSame(Document::PENDING_SENIOR, $trail[0]->from_status);
        $this->assertSame(Document::PENDING_CHIEF,  $trail[0]->to_status);
        $this->assertSame('Senior Inspector', $trail[0]->actor_role,
            'The first stage is the officer\'s own office.');

        $this->assertSame(Document::PENDING_CHIEF, $trail[1]->from_status);
        $this->assertSame(Document::APPROVED,      $trail[1]->to_status);
        $this->assertSame('Senior Inspector (acting for Chief Inspector)', $trail[1]->actor_role,
            'The second is borrowed, and says so.');

        $this->assertStringContainsString('same act', $trail[1]->comment,
            'So that nobody later reads a collapsed run as two independent reviews.');
    }

    public function test_a_letter_still_stops_at_approved(): void
    {
        $senior = $this->officer('SENIOR', 'Senior Inspector', null);
        $chief  = $this->officer('CHIEF', 'Chief Inspector', null);

        $this->handover($chief, $senior, 'Chief Inspector',
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        $letter = $this->letterAwaitingSenior($senior);

        /* A Senior Inspector holds document.issue as well. Issuing is the
           registry sending a letter to a premises owner and must never be
           swept up in an approval. */
        $this->assertNotContains(Document::ISSUED, $letter->reviewPathFor($senior->fresh()));
    }

    public function test_an_officer_holding_one_stage_cannot_reach_past_it(): void
    {
        $senior = $this->officer('SENIOR', 'Senior Inspector', null);
        $letter = $this->letterAwaitingSenior($senior);

        $this->actingAs($senior)
            ->post(route('letter.advance', $letter), ['comment' => 'Verified.'])
            ->assertRedirect();

        $this->assertSame(Document::PENDING_CHIEF, $letter->fresh()->status,
            'Without the Chief Inspector\'s office the letter stops at their stage, '
            . 'and the collapse does not happen: it is a handover that joins two '
            . 'stages, never the mere holding of one.');

        $this->assertCount(1, DocumentTransition::where('document_id', $letter->id)->get());
    }

    /* ==============================================================
       An acting Director meeting their own fieldwork
       ============================================================== */

    /** A report open for signature, inspected on the given day by one officer. */
    private function reportInspectedOn(User $officer, string $date): Document
    {
        $entity = Entity::create([
            'type_code' => 'petrol', 'name' => 'SP KIMIRONKO',
            'upi' => '1/01/09/04/118', 'district' => 'Gasabo', 'sector' => 'Kimironko',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'petrol',
            'inspection_date' => $date,
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'district_id'     => $officer->district_id,
            'status'          => 'completed',
            'compliance'      => 72.0,
        ]);

        InspectionTeamMember::create([
            'inspection_id' => $inspection->id,
            'user_id'       => $officer->id,
            'name'          => $officer->name,
            'position'      => $officer->position,
            'institution'   => 'City of Kigali',
            'is_lead'       => true,
        ]);

        return Document::create([
            'type'            => 'report',
            'inspection_id'   => $inspection->id,
            'status'          => Document::DRAFT,
            'district_id'     => $inspection->district_id,
            'title'           => $entity->name,
            'created_by'      => $officer->id,
            'signature_stage' => 'pending_signatures',
        ])->fresh();
    }

    public function test_an_acting_director_may_close_a_report_of_work_done_while_acting(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            '2026-11-10', '2026-11-20');

        $this->travelTo(new \DateTimeImmutable('2026-11-15 09:00:00', new \DateTimeZone('Africa/Kigali')));

        $report = $this->reportInspectedOn($standIn, '2026-11-15');

        $this->assertSame(Document::STAGE_BOTH, $report->signatureOwedBy($standIn->fresh()),
            'Work done during the handover was done by whoever held the office that day, '
            . 'and they held it - so they may close it, as a Director who joined a visit does.');

        $this->travelBack();
    }

    public function test_an_acting_director_may_not_close_a_report_of_work_done_before_acting(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            '2026-11-10', '2026-11-20');

        $this->travelTo(new \DateTimeImmutable('2026-11-15 09:00:00', new \DateTimeZone('Africa/Kigali')));

        /* Inspected as a plain Inspector, a week before the handover. */
        $report = $this->reportInspectedOn($standIn, '2026-11-03');

        $this->assertSame(Document::STAGE_INSPECTOR, $report->signatureOwedBy($standIn->fresh()),
            'Borrowed authority is not turned backwards onto their own earlier findings. '
            . 'They owe the team signature and nothing more; the approval waits for the Director.');

        $this->travelBack();
    }

    public function test_a_real_director_may_still_close_a_report_of_their_own_visit(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');

        $report = $this->reportInspectedOn($director, '2026-09-30');

        $this->assertSame(Document::STAGE_BOTH, $report->signatureOwedBy($director->fresh()),
            'The office is theirs, so the date of the visit is beside the point - '
            . 'this is the arrangement DirectorDualSignatureTest already holds.');
    }

    public function test_an_acting_director_may_close_a_colleague_s_report_whenever_it_was_done(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');
        $other    = $this->officer('THIERRY', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            '2026-11-10', '2026-11-20');

        $this->travelTo(new \DateTimeImmutable('2026-11-15 09:00:00', new \DateTimeZone('Africa/Kigali')));

        /* A colleague's visit, from before the handover began. Clearing
           this is the whole purpose of the handover: the restriction is
           about the stand-in's own fieldwork, not about the backlog. */
        $report = $this->reportInspectedOn($other, '2026-11-03');

        /* The approval is owed last, once the team has signed - the rule
           that was already there, and which the handover does not change. */
        $this->sign($report, $other, Document::STAGE_INSPECTOR);

        $this->assertSame(Document::STAGE_DIRECTOR, $report->fresh()->signatureOwedBy($standIn->fresh()));

        $this->travelBack();
    }

    /* ==============================================================
       The inbox
       ============================================================== */

    public function test_an_acting_officer_is_handed_the_office_s_queue(): void
    {
        $senior = $this->officer('SENIOR', 'Senior Inspector', null);
        $chief  = $this->officer('CHIEF', 'Chief Inspector', null);

        $letter = $this->letterAwaitingSenior($senior);
        $letter->forceFill(['status' => Document::PENDING_CHIEF])->save();

        $this->assertSame(0, Document::query()->awaitingAction($senior)->count(),
            'The Chief Inspector\'s stage is not the Senior Inspector\'s to act on.');

        $this->handover($chief, $senior, 'Chief Inspector',
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        $this->assertSame(1, Document::query()->awaitingAction($senior->fresh())->count(),
            'Handed the office, they are handed its queue - or the handover is '
            . 'nothing but a permission nobody can find the work for.');
    }

    /* ==============================================================
       The work stays the absent officer's
       ============================================================== */

    /**
     * Unfinished work keeps the name of the office it belongs to.
     *
     * A handover lends the authority to act, not the work itself. The
     * stand-in finds the letter through the queue - the test below holds
     * that - so writing their name on it buys nothing, and costs
     * something: the handover lapses on its own at midnight on its last
     * day, and a letter still unverified would be left recorded against
     * an Inspector who no longer holds the authority to touch it, while
     * the returning Director's own unfinished work no longer said it was
     * theirs. See LetterWorkflowController::holderFor().
     */
    public function test_a_letter_still_to_be_verified_stays_the_absent_director_s(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');
        $drafter  = $this->officer('INSPECTOR', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        $letter = $this->letterAwaitingSenior($drafter);
        $letter->forceFill(['status' => Document::DRAFT])->save();

        $this->actingAs($drafter)->post(route('letter.submit', $letter))->assertRedirect();

        $letter = $letter->fresh();

        $this->assertSame(Document::PENDING_DIRECTOR, $letter->status,
            'The letter is at the Director of Inspection, who is away.');

        $this->assertSame($director->id, $letter->current_holder_id,
            'And it is still the Director of Inspection whose work it is.');

        $this->assertNotSame($standIn->id, $letter->current_holder_id,
            'Standing in for an office does not take its unfinished work over.');
    }

    /**
     * And the stand-in reaches it anyway, which is what makes the rule
     * above cost nothing.
     */
    public function test_the_stand_in_still_finds_work_recorded_against_the_absent_officer(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');
        $drafter  = $this->officer('INSPECTOR', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        $letter = $this->letterAwaitingSenior($drafter);
        $letter->forceFill([
            'status'            => Document::PENDING_DIRECTOR,
            'current_holder_id' => $director->id,
        ])->save();

        $this->assertSame(1, Document::query()->awaitingAction($standIn->fresh())->count(),
            'The queue is the status and the permissions, never current_holder_id - '
            . 'which is exactly why that column is free to keep saying whose work it is.');

        $this->assertTrue(
            $standIn->fresh()->can('transition', [$letter, Document::PENDING_SENIOR]),
            'And they may move it on, which is the whole of what was lent to them.');
    }

    /**
     * A handover that has run its course leaves nothing behind it.
     *
     * The case the old rule got wrong. Written to the stand-in, this
     * letter would now name an Inspector with no authority over it, and
     * the Director whose stage it is sitting at would have no record
     * that it was ever theirs.
     */
    public function test_a_lapsed_handover_leaves_the_work_with_the_returning_officer(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');
        $drafter  = $this->officer('INSPECTOR', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today()->subDays(9), Kigali::today()->subDay());

        $letter = $this->letterAwaitingSenior($drafter);
        $letter->forceFill(['status' => Document::DRAFT])->save();

        $this->actingAs($drafter)->post(route('letter.submit', $letter))->assertRedirect();

        $this->assertSame($director->id, $letter->fresh()->current_holder_id);

        $this->assertSame(0, Document::query()->awaitingAction($standIn->fresh())->count(),
            'The authority went back with the office.');

        $this->assertSame(1, Document::query()->awaitingAction($director->fresh())->count(),
            'And the work was waiting where it had always been recorded.');
    }

    /**
     * The one case a stand-in is named: an office with no active holder
     * at all, where there is nobody else to record it against.
     */
    public function test_the_stand_in_is_named_only_where_the_office_has_no_holder(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');
        $drafter  = $this->officer('INSPECTOR', 'Inspector');

        $this->handover($director, $standIn, 'Director of Inspection',
            Kigali::today()->subDay(), Kigali::today()->addDays(7));

        /* The post stands empty - the account deactivated rather than the
           officer merely away. */
        $director->forceFill(['is_active' => false])->save();

        $letter = $this->letterAwaitingSenior($drafter);
        $letter->forceFill(['status' => Document::DRAFT])->save();

        $this->actingAs($drafter)->post(route('letter.submit', $letter))->assertRedirect();

        $this->assertSame($standIn->id, $letter->fresh()->current_holder_id,
            'With no holder to name, the officer actually covering the office is named.');
    }
}
