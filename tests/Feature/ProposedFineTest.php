<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Fault;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use App\Services\CertificateSigner;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\FaultScheduleSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The fine the faults carry, and when it becomes a proposal.
 *
 * Two failures this covers, both reported from the live platform.
 *
 * An inspector corrected a report before the Director had signed it - the
 * point of being able to edit - and the fine did not follow. update() saved
 * the answers, the team and the photos and then recomputed the fine, but it
 * never saved the faults: ticking a fault on an edit did nothing and
 * unticking one left it on the record, so the figure was recomputed from
 * faults that had not changed. Changing the building category was the same
 * failure wearing different clothes, because the category is what prices
 * thirty-nine of the fifty-seven sanctions.
 *
 * And the proposal was raised by the inspection being completed. A
 * completed inspection is one officer's account of what they saw; the
 * report the Director signs is the City's. So a figure was standing against
 * a premises before anyone with the authority to say so had said it. The
 * signature that seals the report now raises it.
 */
class ProposedFineTest extends TestCase
{
    use RefreshDatabase;

    /** Fault 1, as the schedule prices it by building category. */
    private const CAT_3 = 1000000.0;
    private const CAT_5 = 7000000.0;

    /** Fault 4, Category 3. */
    private const OTHER = 300000.0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FaultScheduleSeeder::class);
        Storage::fake('public');
        Storage::fake('local');
        Mail::fake();
    }

    /* ==============================================================
       Nothing is proposed until the Director signs
       ============================================================== */

    public function test_completing_an_inspection_proposes_nothing(): void
    {
        $officer    = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->complete($officer, [$this->fault(1)]);

        $this->assertSame('completed', $inspection->status);
        $this->assertCount(1, $inspection->faults, 'the fault is on the record');
        $this->assertSame(self::CAT_3, (float) $inspection->faults->first()->amount,
            'and priced, so the officer can see what the schedule sets');

        $this->assertCount(0, $inspection->fines,
            'but nothing is proposed: the City has not yet said anything');
    }

    public function test_a_draft_proposes_nothing(): void
    {
        $officer = $this->officer('UWIKUNDA Idesbald');

        $inspection = $this->complete($officer, [$this->fault(1)], action: 'draft');

        $this->assertSame('draft', $inspection->status);
        $this->assertCount(0, $inspection->fines);
    }

    public function test_the_directors_signature_raises_the_proposal(): void
    {
        $officer  = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        $inspection = $this->complete($officer, [$this->fault(1)]);

        $this->seal($inspection, $officer, $director);

        $fine = $inspection->fresh()->fines()->sole();

        $this->assertSame(Fine::PROPOSED, $fine->status,
            'proposed only - nothing is owed until the Secretary confirms it');
        $this->assertSame(self::CAT_3, (float) $fine->amount);
        $this->assertSame($inspection->case_reference, $fine->case_reference);
    }

    /**
     * And the one signature that serves both roles raises it too.
     *
     * A Director who was on the visit gives one signature for both stages.
     * It seals the report, so it must carry the same consequence as the
     * approval given separately - otherwise a report signed that way would
     * be sealed with no proposal behind it.
     */
    public function test_the_signature_that_serves_both_roles_raises_it(): void
    {
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        $inspection = $this->complete($director, [$this->fault(1)]);
        $report     = $this->report($inspection);
        $this->letterAtDirector($inspection, $director);

        $this->actingAs($director)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        $this->assertNotNull($report->fresh()->sealed_at, 'one signature seals it');
        $this->assertSame(self::CAT_3, (float) $inspection->fresh()->fines()->sole()->amount);
    }

    /* ==============================================================
       An edit moves the figure
       ============================================================== */

    public function test_an_edit_changes_which_faults_the_proposal_rests_on(): void
    {
        $officer  = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        $inspection = $this->complete($officer, [$this->fault(1)]);

        $this->edit($inspection, $officer, [$this->fault(4)]);

        $recorded = $inspection->fresh()->faults;

        $this->assertCount(1, $recorded, 'the fault chosen on the edit, and only it');
        $this->assertSame($this->fault(4)->id, $recorded->first()->fault_id);
        $this->assertSame(self::OTHER, (float) $recorded->first()->amount);

        $this->seal($inspection, $officer, $director);

        $this->assertSame(self::OTHER, (float) $inspection->fresh()->fines()->sole()->amount,
            'the proposal rests on what the report says, not on the first draft of it');
    }

    public function test_changing_the_building_category_re_prices_the_faults(): void
    {
        $officer  = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        $inspection = $this->complete($officer, [$this->fault(1)], category: 'Category 3');

        $this->assertSame(self::CAT_3, (float) $inspection->faults->first()->amount);

        $this->edit($inspection, $officer, [$this->fault(1)], category: 'Category 5');

        $this->assertSame('Category 5', $inspection->fresh()->building_category);
        $this->assertSame(self::CAT_5, (float) $inspection->fresh()->faults->first()->amount,
            'the category is what the schedule prices by, so a correction to it re-prices');

        $this->seal($inspection, $officer, $director);

        $this->assertSame(self::CAT_5, (float) $inspection->fresh()->fines()->sole()->amount);
    }

    public function test_unticking_a_fault_takes_it_off_the_record(): void
    {
        $officer  = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        $inspection = $this->complete($officer, [$this->fault(1)]);

        $this->edit($inspection, $officer, []);

        $this->assertCount(0, $inspection->fresh()->faults,
            'a fault recorded in error must be removable, or the edit is no remedy');

        $this->seal($inspection, $officer, $director);

        $this->assertCount(0, $inspection->fresh()->fines,
            'and nothing is proposed, because nothing is contravened');
    }

    /**
     * A proposal raised under the earlier rule is still kept in step.
     *
     * Those figures exist on the live platform, raised when completing an
     * inspection was enough. A deployment is not the place to delete money
     * records, so where one already stands an edit maintains it - the rule
     * changed about raising a proposal, not about keeping a standing one
     * true to the faults it rests on.
     */
    public function test_a_proposal_already_standing_is_kept_in_step_before_sealing(): void
    {
        $officer    = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->complete($officer, [$this->fault(1)]);

        $inspection->fines()->create([
            'entity_id'   => $inspection->entity_id,
            'district_id' => $inspection->district_id,
            'status'      => Fine::PROPOSED,
            'amount'      => self::CAT_3,
            'reason'      => 'Raised when the inspection was completed.',
            'proposed_by' => $officer->id,
            'proposed_at' => now(),
        ]);

        $this->edit($inspection, $officer, [$this->fault(4)]);

        $fine = $inspection->fresh()->fines()->sole();

        $this->assertSame(self::OTHER, (float) $fine->amount);
        $this->assertStringContainsString(
            rtrim($this->fault(4)->title, '. '), $fine->reason,
            'and it names the fault it now rests on'
        );
    }

    /**
     * A fine the Secretary has confirmed is what was served.
     *
     * By then the report is sealed and the faults cannot change, so this
     * cannot arise through the screens. Asserted because the guard is what
     * makes that true rather than incidental: a second proposal beside a
     * confirmed fine would double what the premises owes.
     */
    public function test_a_confirmed_fine_is_not_joined_by_a_second_proposal(): void
    {
        $officer  = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        $inspection = $this->complete($officer, [$this->fault(1)]);

        $inspection->fines()->create([
            'entity_id'   => $inspection->entity_id,
            'district_id' => $inspection->district_id,
            'status'      => Fine::CONFIRMED,
            'amount'      => self::CAT_3,
            'reason'      => 'Confirmed against the letter that issued.',
            'proposed_by' => $officer->id,
            'proposed_at' => now(),
        ]);

        $this->seal($inspection, $officer, $director);

        $this->assertCount(1, $inspection->fresh()->fines);
        $this->assertSame(Fine::CONFIRMED, $inspection->fresh()->fines->first()->status);
    }

    /* ==============================================================
       The reason reads as the Secretary needs it
       ============================================================== */

    public function test_the_reason_lists_every_fault_with_what_the_schedule_sets(): void
    {
        $officer  = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        $inspection = $this->complete($officer, [$this->fault(1), $this->fault(4)]);

        $this->seal($inspection, $officer, $director);

        $fine = $inspection->fresh()->fines()->sole();

        $this->assertSame(self::CAT_3 + self::OTHER, (float) $fine->amount);

        foreach ([1, 4] as $code) {
            $this->assertStringContainsString(
                $this->fault($code)->nameInKinyarwanda(), $fine->reason,
                'Kinyarwanda first: this is read against the letter, and the letter is in Kinyarwanda'
            );
        }

        $this->assertStringContainsString('FRW ' . number_format(self::CAT_3), $fine->reason);
        $this->assertStringContainsString('FRW ' . number_format(self::OTHER), $fine->reason);
    }

    /**
     * The fine carries the same building category as the inspection it
     * was raised from, and a removal order chosen on the inspection
     * carries onto it too - so the register shows both without a join
     * back through the inspection for every fine on the list.
     */
    public function test_building_category_and_a_removal_decision_carry_onto_the_fine(): void
    {
        $officer  = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('IYAMUREMYE Jean', 'Director of Inspection');

        $this->checklist();

        $payload = $this->payload($officer, [$this->fault(1)], 'Category 5', 'complete');
        $payload['decision'] = [Inspection::DECISION_FINE, Inspection::DECISION_REMOVAL];

        $this->actingAs($officer)->post(route('inspection.store', 'petrol'), $payload)
            ->assertSessionHasNoErrors();

        $inspection = Inspection::where('type_code', 'petrol')->firstOrFail();

        $this->seal($inspection, $officer, $director);

        $fine = $inspection->fresh()->fines()->sole();

        $this->assertSame('Category 5', $fine->building_category);
        $this->assertTrue((bool) $fine->removal_ordered);
    }

    /* ==============================================================
       A desk review carries no money
       ============================================================== */

    /**
     * A desk review records no fault, so there is nothing to price.
     *
     * A fault is a contravention and it carries a sanction, which is
     * served by letter and - where the sanction is a payment - confirmed
     * and collected on that letter's reference. A desk review is answered
     * by its report and by nothing else, so the schedule does not reach
     * it: the panel is not offered and a fault posted anyway is dropped.
     * See config('construction.fault_schedules').
     */
    public function test_a_desk_review_records_no_fault_to_price(): void
    {
        $officer    = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->completeDeskReview($officer, [$this->fault(1)]);

        $this->assertSame(0, $inspection->faults()->count());
        $this->assertSame(0.0, $inspection->fineTotal());
    }

    /** And the same fault on a petrol station is priced as it always was. */
    public function test_a_site_inspection_still_prices_the_same_fault(): void
    {
        $officer    = $this->officer('UWIKUNDA Idesbald');
        $inspection = $this->complete($officer, [$this->fault(1)]);

        $this->assertSame(self::CAT_3, (float) $inspection->faults()->sole()->amount);
    }

    /** Sealing it proposes nothing. */
    public function test_a_sealed_desk_review_raises_no_fine(): void
    {
        $officer  = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('MUKAMANA Claudine', 'Director of Inspection');

        $inspection = $this->completeDeskReview($officer, [$this->fault(1)]);

        $this->seal($inspection, $officer, $director);

        $this->assertSame(0, $inspection->fines()->count());
    }

    /**
     * And nothing is proposed even where a figure is on the record.
     *
     * A review recorded before the schedule stopped reaching it still
     * holds its faults, priced as they were. The service refuses on the
     * category rather than on the total, so such a row cannot raise a
     * proposal that could never afterwards be confirmed, served or
     * collected. The rows are left alone: a record is a record.
     */
    public function test_an_amount_on_a_desk_review_still_proposes_nothing(): void
    {
        $officer  = $this->officer('UWIKUNDA Idesbald');
        $director = $this->officer('MUKAMANA Claudine', 'Director of Inspection');

        $inspection = $this->completeDeskReview($officer, []);

        /* As an older record would hold it. */
        $inspection->faults()->create([
            'fault_id'    => $this->fault(1)->id,
            'scope'       => 'Category 3',
            'amount'      => self::CAT_3,
            'action'      => 'Works halted',
            'recorded_by' => $officer->id,
        ]);

        $this->seal($inspection->fresh(), $officer, $director);

        $this->assertSame(0, $inspection->fresh()->fines()->count());
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    /**
     * A desk review completed through the form.
     *
     * The same payload the other categories post, with what a desk review
     * asks for instead: the kind of application, a decision that says only
     * whether it complies - the sanctions are not offered on its form and
     * would not be accepted - and the recommendations it cannot be
     * completed without, because no letter follows to carry them. Faults
     * may be passed in; the save drops them, which is what
     * test_a_desk_review_records_no_fault_to_price asserts. See
     * Inspection::decisionsFor().
     */
    private function completeDeskReview(
        User $officer, array $faults, string $category = 'Category 3'
    ): Inspection {
        $this->checklist('desk_review', 'ncp');

        $payload = $this->payload($officer, $faults, $category, 'complete') + [
            'stage'              => 'ncp',
            'application_number' => 'APP/2026/0114',
        ];

        $payload['decision']        = [Inspection::DECISION_INCOMPLIANT];
        $payload['recommendations'] = 'Submit the structural drawings stamped by the engineer.';

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'), $payload)
            ->assertSessionHasNoErrors();

        return Inspection::where('type_code', 'desk_review')->firstOrFail();
    }

    private function fault(int $code): Fault
    {
        return Fault::forType('construction')->where('code', (string) $code)->sole();
    }

    private function officer(string $name, string $role = 'Inspector'): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => $role,
            'district_id' => \App\Models\District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole($role);

        /* The work is theirs: a field officer may only start the
           categories dispatched to them. See TestCase. */
        $this->dispatchEveryActivityTo($user->fresh());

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

        $this->enrol($user->fresh());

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

    /** A checklist with one item, so an inspection of that kind can complete. */
    private function checklist(string $typeCode = 'petrol', ?string $stage = null): int
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code'    => $typeCode,
            'stage'        => $stage,
            'name'         => 'Checklist',
            'version'      => 1,
            'published_at' => now(),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id'    => $templateId,
            'section_number' => 1,
            'title'          => 'Statutory Compliance',
            'sort_order'     => 1,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return DB::table('checklist_items')->insertGetId([
            'section_id'     => $sectionId,
            'item_code'      => '1.1',
            'label'          => 'Requirement one',
            'max_score'      => 10,
            'sort_order'     => 1,
            'allows_na'      => true,
            'is_prohibition' => false,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    /** @param array<int, Fault> $faults */
    private function payload(User $officer, array $faults, string $category, string $action): array
    {
        $item = DB::table('checklist_items')->value('id');

        return [
            'action'            => $action,
            'visit_type'        => 'routine',
            'name'              => 'ENGEN GAHANGA',
            'inspection_date'   => '2026-09-20',
            'owner'             => 'MURERWA ANNET',
            'telephone'         => '0788123456',
            'zonings'            => ['R1'],
            'use_type'          => 'Commercial',
            'district'          => 'Gasabo',
            'sector'            => 'Remera',
            'cell'              => 'Rukiri I',
            'upis'              => ['1/02/13/02/762'],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'              => [['user_id' => $officer->id]],
            'building_category' => $category,
            /* Required to complete an inspection: it settles whether a
               letter is owed. These inspections carry faults, so the
               team's decision is that the premises is incompliant and a
               fine follows. */
            'decision'          => [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_FINE],
            'answers'           => [$item => ['status' => 'yes']],
            'faults'            => collect($faults)
                ->mapWithKeys(fn ($f) => [$f->id => ['selected' => '1']])->all(),
        ];
    }

    /** @param array<int, Fault> $faults */
    private function complete(
        User $officer, array $faults,
        string $category = 'Category 3', string $action = 'complete'
    ): Inspection {
        $this->checklist();

        $this->actingAs($officer)
            ->post(route('inspection.store', 'petrol'),
                   $this->payload($officer, $faults, $category, $action))
            ->assertSessionHasNoErrors();

        return Inspection::where('type_code', 'petrol')->firstOrFail();
    }

    /** @param array<int, Fault> $faults */
    private function edit(
        Inspection $inspection, User $officer, array $faults, string $category = 'Category 3'
    ): void {
        $this->actingAs($officer)
            ->put(route('inspection.update', $inspection),
                  $this->payload($officer, $faults, $category, 'complete'))
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('inspection.show', $inspection));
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
        ])->fresh();
    }

    /**
     * The letter the report has to travel with, on the Director's desk.
     *
     * A report that owes a letter is not sealed without it - see
     * Inspection::sealRefusal(). How the letter is written and verified
     * is LetterAccompaniesReportTest's subject; here it only has to be
     * there alongside the report.
     */
    private function letterAtDirector(Inspection $inspection, User $drafter): void
    {
        if (! $inspection->letterIsRequired()) {
            return;
        }

        Document::create([
            'type'          => 'letter',
            'letter_type'   => 'enforcement',
            'inspection_id' => $inspection->id,
            'district_id'   => $inspection->district_id,
            'title'         => 'Enforcement letter',
            'status'        => Document::PENDING_DIRECTOR,
            'created_by'    => $drafter->id,
        ]);
    }

    /**
     * The officer signs, then the Director approves and the report seals.
     *
     * A desk review's report takes a third signature above the
     * Director's own - see Document::isDeskReviewReport() - so the
     * Director's here only verifies it, and a Senior Inspector is
     * raised to give the signature that actually seals it.
     */
    private function seal(Inspection $inspection, User $officer, User $director): Document
    {
        $report = $this->report($inspection);

        $this->letterAtDirector($inspection, $officer);

        $this->actingAs($officer)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        $this->actingAs($director)
            ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
            ->assertSessionHasNoErrors();

        if ($inspection->type_code === 'desk_review') {
            $senior = $this->officer('RUKUNDO Augustin', 'Senior Inspector');

            $this->actingAs($senior)
                ->post(route('report.sign', $report), ['password' => 'Cert-Pass-1'])
                ->assertSessionHasNoErrors();
        }

        $report = $report->fresh();

        $this->assertNotNull($report->sealed_at, 'the report must actually have sealed');

        return $report;
    }
}
