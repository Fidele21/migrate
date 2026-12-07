<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\FineAppeal;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * An owner's appeal against a fine, start to finish: recording it,
 * drafting the response, and the moment the outcome becomes real.
 *
 * Who may do each step is FineAppeal's own rule - the district's
 * Director of Inspection drafts, never the inspection team - so this
 * exercises the actual routes rather than the model methods alone.
 */
class FineAppealTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
    }

    private function officer(string $role, string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /** A fine whose enforcement letter has already been signed and served. */
    private function signedFine(): Fine
    {
        $inspector = $this->officer('Inspector');

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'HARRINGTON PLAZA',
            'owner' => 'MURERWA ANNET', 'telephone' => '0788123456', 'district' => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 55,
        ]);

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'fine', 'inspection_id' => $inspection->id,
            'status' => Document::ISSUED, 'district_id' => $inspection->district_id,
            'title' => $entity->name, 'created_by' => $inspector->id,
        ]);

        return Fine::create([
            'entity_id' => $entity->id, 'inspection_id' => $inspection->id, 'document_id' => $letter->id,
            'district_id' => $inspection->district_id,
            'status' => Fine::CONFIRMED, 'amount' => 500000, 'currency' => 'RWF',
            'reason' => 'Non-compliance', 'proposed_by' => $inspector->id, 'proposed_at' => now(),
        ])->fresh();
    }

    /** A signed fine whose amount rests on two recorded faults, 300000 and 200000. */
    private function signedFineWithFaults(): Fine
    {
        $fine = $this->signedFine();

        $catalogueA = \App\Models\Fault::create(['type_code' => 'BUILDING', 'code' => '9', 'title' => 'No building contractor', 'is_active' => true, 'sort_order' => 1]);
        $catalogueB = \App\Models\Fault::create(['type_code' => 'BUILDING', 'code' => '14', 'title' => 'No fire-safety equipment', 'is_active' => true, 'sort_order' => 2]);

        $fine->inspection->faults()->createMany([
            ['fault_id' => $catalogueA->id, 'amount' => 300000, 'action' => 'Correct and resubmit', 'recorded_by' => $fine->proposed_by],
            ['fault_id' => $catalogueB->id, 'amount' => 200000, 'action' => 'Install equipment', 'recorded_by' => $fine->proposed_by],
        ]);

        return $fine->fresh();
    }

    private function fileAppeal(Fine $fine): FineAppeal
    {
        $secretary = $this->officer('Secretary');

        $this->actingAs($secretary)
            ->post(route('fine.appeal.store', $fine), [
                'appellant_name' => 'MURERWA ANNET',
                'grounds'        => 'The works had in fact been authorised before the visit.',
                'filed_on'       => now()->toDateString(),
            ])
            ->assertRedirect();

        return FineAppeal::where('fine_id', $fine->id)->firstOrFail();
    }

    public function test_a_secretary_can_record_an_appeal_against_a_signed_fine(): void
    {
        $fine = $this->signedFine();

        $this->actingAs($this->officer('Secretary'))
            ->post(route('fine.appeal.store', $fine), [
                'appellant_name' => 'MURERWA ANNET',
                'grounds'        => 'The works had in fact been authorised before the visit.',
                'filed_on'       => now()->toDateString(),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('fine_appeals', [
            'fine_id' => $fine->id, 'status' => FineAppeal::OPEN,
        ]);
    }

    /**
     * The owner's name and phone are already on the premises' own
     * record - typing them again on every appeal is work the system
     * already has the answer to, not information the Secretary adds.
     */
    public function test_the_filing_form_is_prefilled_from_the_premises_own_record(): void
    {
        $fine = $this->signedFine();

        $this->actingAs($this->officer('Secretary'))
            ->get(route('fine.appeal.create', $fine))
            ->assertOk()
            ->assertSee('value="MURERWA ANNET"', false)
            ->assertSee('value="0788123456"', false);
    }

    public function test_a_senior_inspector_can_also_record_an_appeal(): void
    {
        $fine = $this->signedFine();

        $this->actingAs($this->officer('Senior Inspector'))
            ->post(route('fine.appeal.store', $fine), [
                'grounds'  => 'Filed directly with the City rather than through the district.',
                'filed_on' => now()->toDateString(),
            ])
            ->assertRedirect();

        $this->assertDatabaseHas('fine_appeals', ['fine_id' => $fine->id]);
    }

    public function test_an_appeal_may_not_be_filed_against_an_unsigned_letter(): void
    {
        $fine = $this->signedFine();
        $fine->document->forceFill(['status' => Document::PENDING_CHIEF])->save();

        $this->actingAs($this->officer('Secretary'))
            ->post(route('fine.appeal.store', $fine), [
                'grounds'  => 'Too soon to appeal anything.',
                'filed_on' => now()->toDateString(),
            ])
            ->assertStatus(422);
    }

    public function test_the_inspection_team_may_not_draft_the_response(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Inspector'))
            ->get(route('appeal.response.create', $appeal))
            ->assertForbidden();
    }

    public function test_the_district_director_may_draft_the_response(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);

        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)
            ->get(route('appeal.response.create', $appeal))
            ->assertOk();

        $this->actingAs($director)
            ->post(route('appeal.response.store', $appeal), [
                'outcome'         => FineAppeal::PARTLY_UPHELD,
                'proposed_amount' => 300000,
                'proposal_reason' => 'Partial authorisation found on file.',
            ])
            ->assertRedirect();

        $appeal->refresh();
        $this->assertNotNull($appeal->response_document_id);
        $this->assertSame('300000.00', $appeal->proposed_amount);
        $this->assertSame(FineAppeal::PARTLY_UPHELD, $appeal->outcome);

        $this->assertDatabaseHas('documents', [
            'id' => $appeal->response_document_id, 'type' => 'appeal_response', 'status' => Document::DRAFT,
        ]);

        /* Started, not finished: the letter still goes through the
           ordinary edit screen for its actual wording. */
        $this->actingAs($director)
            ->get(route('letter.edit', $appeal->response_document_id))
            ->assertOk();
    }

    /** Visiting the start screen again once drafted goes straight to the ordinary edit screen. */
    public function test_revisiting_the_start_screen_once_drafted_goes_to_the_letter_edit_screen(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'         => FineAppeal::UPHELD,
            'proposed_amount' => 300000,
        ]);
        $appeal->refresh();

        $this->actingAs($director)
            ->get(route('appeal.response.create', $appeal))
            ->assertRedirect(route('letter.edit', $appeal->response_document_id));
    }

    public function test_a_director_of_another_district_may_not_draft_the_response(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Director of Inspection', 'GASABO'))
            ->get(route('appeal.response.create', $appeal))
            ->assertForbidden();
    }

    public function test_the_response_may_not_raise_the_fine(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Director of Inspection'))
            ->post(route('appeal.response.store', $appeal), [
                'outcome'         => FineAppeal::UPHELD,
                'proposed_amount' => (float) $fine->amount + 1,
            ])
            ->assertSessionHasErrors('proposed_amount');
    }

    public function test_approving_the_response_applies_the_outcome_to_the_fine(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);

        $director = $this->officer('Director of Inspection');
        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'         => FineAppeal::PARTLY_UPHELD,
            'proposed_amount' => 200000,
            'proposal_reason' => 'Reduced on review.',
        ]);

        $appeal->refresh();
        $this->assertSame(FineAppeal::OPEN, $appeal->status);
        $this->assertSame((float) $fine->amount, (float) $fine->fresh()->amount,
            'nothing changes on the fine before the response is actually approved');

        $chief = $this->officer('Chief Inspector');
        $appeal->applyOutcome($chief);

        $this->assertSame(FineAppeal::RESPONDED, $appeal->fresh()->status);
        $this->assertSame(200000.0, (float) $fine->fresh()->amount);
    }

    /* ==============================================================
       The revised amount comes from which faults are kept, not typed
       ============================================================== */

    public function test_the_start_screen_offers_the_faults_to_check_or_uncheck(): void
    {
        $fine   = $this->signedFineWithFaults();
        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Director of Inspection'))
            ->get(route('appeal.response.create', $appeal))
            ->assertOk()
            ->assertSee('No building contractor')
            ->assertSee('No fire-safety equipment')
            ->assertDontSee('Revised amount (RWF)');
    }

    public function test_unchecking_a_fault_reduces_the_proposed_amount_to_what_remains(): void
    {
        $fine   = $this->signedFineWithFaults();
        $appeal = $this->fileAppeal($fine);
        $kept   = $fine->inspection->faults->first(); // the 300000 fault only

        $this->actingAs($this->officer('Director of Inspection'))
            ->post(route('appeal.response.store', $appeal), [
                'outcome'         => FineAppeal::PARTLY_UPHELD,
                'kept_fault_ids'  => [$kept->id],
                'proposal_reason' => 'The second fault was already corrected before the visit.',
            ])
            ->assertRedirect();

        $this->assertSame('300000.00', $appeal->fresh()->proposed_amount);
    }

    /** The appeal can correct a fault the visit characterised wrongly, not only drop one. */
    public function test_checking_another_fault_from_the_catalogue_adds_its_amount(): void
    {
        $fine = $this->signedFine();

        $catalogueA = \App\Models\Fault::create(['type_code' => 'construction', 'code' => '9', 'title' => 'No building contractor', 'is_active' => true, 'sort_order' => 1]);
        $catalogueB = \App\Models\Fault::create(['type_code' => 'construction', 'code' => '20', 'title' => 'Obstructing right of way', 'is_active' => true, 'sort_order' => 2]);

        \App\Models\FaultSanction::create([
            'fault_id' => $catalogueB->id, 'scope_kind' => 'all', 'scope' => 'all', 'amount' => 150000, 'action' => 'Clear the obstruction',
        ]);

        $fine->inspection->faults()->create([
            'fault_id' => $catalogueA->id, 'amount' => 300000, 'action' => 'Correct and resubmit', 'recorded_by' => $fine->proposed_by,
        ]);

        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Director of Inspection'))
            ->post(route('appeal.response.store', $appeal), [
                'outcome'         => FineAppeal::PARTLY_UPHELD,
                'kept_fault_ids'  => [$fine->inspection->faults->first()->id],
                'added_fault_ids' => [$catalogueB->id],
                'proposal_reason' => 'The visit also missed an obstruction of the right of way.',
            ])
            ->assertRedirect();

        $this->assertSame('450000.00', $appeal->fresh()->proposed_amount);
    }

    public function test_the_catalogue_cannot_be_used_to_raise_the_fine_above_what_is_on_record(): void
    {
        $fine = $this->signedFine();

        $catalogueA = \App\Models\Fault::create(['type_code' => 'construction', 'code' => '9', 'title' => 'No building contractor', 'is_active' => true, 'sort_order' => 1]);
        \App\Models\FaultSanction::create([
            'fault_id' => $catalogueA->id, 'scope_kind' => 'all', 'scope' => 'all', 'amount' => 999999999, 'action' => 'Correct and resubmit',
        ]);

        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Director of Inspection'))
            ->post(route('appeal.response.store', $appeal), [
                'outcome'         => FineAppeal::UPHELD,
                'added_fault_ids' => [$catalogueA->id],
            ])
            ->assertStatus(422);
    }

    /** Keeping every fault sums back to the figure already on record - not a proposal at all. */
    public function test_keeping_every_fault_proposes_no_change(): void
    {
        $fine   = $this->signedFineWithFaults();
        $appeal = $this->fileAppeal($fine);
        $allIds = $fine->inspection->faults->pluck('id')->all();

        $this->actingAs($this->officer('Director of Inspection'))
            ->post(route('appeal.response.store', $appeal), [
                'outcome'        => FineAppeal::REJECTED,
                'kept_fault_ids' => $allIds,
            ])
            ->assertRedirect();

        $this->assertNull($appeal->fresh()->proposed_amount);
        $this->assertSame(FineAppeal::REJECTED, $appeal->fresh()->outcome);
    }

    /** A free-typed amount is refused once there is something to check or uncheck instead. */
    public function test_a_typed_amount_is_refused_when_faults_exist(): void
    {
        $fine   = $this->signedFineWithFaults();
        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Director of Inspection'))
            ->post(route('appeal.response.store', $appeal), [
                'outcome'         => FineAppeal::UPHELD,
                'proposed_amount' => 100000,
            ])
            ->assertSessionHasErrors('proposed_amount');
    }

    /* ==============================================================
       Once started, it is an ordinary letter: edit, review, export
       ============================================================== */

    public function test_the_response_reaches_the_full_letter_screens_without_error(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'         => FineAppeal::UPHELD,
            'proposed_amount' => 300000,
        ]);
        $document = $appeal->fresh()->responseDocument;

        $this->actingAs($director)->get(route('letter.edit', $document))->assertOk();

        $this->actingAs($director)
            ->put(route('letter.update', $document), [
                'letter_type' => 'appeal_response',
                'subject'     => 'Igisubizo ku bujurire bwanyu',
                'salutation'  => 'company',
                'letter_body' => "Bwana/Madamu,\n\nTwasuzumye ubujurire bwanyu...",
            ])
            ->assertRedirect(route('letter.show', $document));

        $this->actingAs($director)->get(route('letter.show', $document))->assertOk();
        $this->actingAs($director)->get(route('letter.review', $document))->assertOk();

        /* The Word export must not 404 - appeal_response is a distinct
           Document type from 'letter', and LetterTemplateController's
           own type guard used to refuse it outright. */
        $this->actingAs($director)->get(route('letter.word', $document))->assertOk();
    }

    /**
     * The Word export is offered on the screen, not merely reachable by
     * typing its address.
     *
     * The route worked all along - LetterController::word() has always
     * served a letter whose wording is on the row - but the letter page
     * hid the button behind $pending, which asked the letter's TYPE
     * whether the unit had supplied a form or a set of clauses for it.
     * An appeal response has neither by design, so it read as pending
     * for ever and the Director saw no way to generate the letter at
     * all. See LetterTemplates::isPendingFor().
     */
    public function test_the_letter_screen_offers_the_word_export_for_the_response(): void
    {
        $fine     = $this->signedFine();
        $appeal   = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'         => FineAppeal::UPHELD,
            'proposed_amount' => 300000,
        ]);
        $document = $appeal->fresh()->responseDocument;

        $this->assertFalse(
            \App\Services\LetterTemplates::isPendingFor($document),
            'a response carrying its own wording is not awaiting wording'
        );

        $this->actingAs($director)->get(route('letter.show', $document))
            ->assertOk()
            ->assertSee(route('letter.word', $document), false);

        /* And what the button points at actually serves a Word file. */
        $this->actingAs($director)->get(route('letter.word', $document))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/msword; charset=UTF-8');
    }

    /**
     * The standard form names the premises, its parcel and the day it
     * was inspected - it does not print its own placeholders.
     *
     * Three of the five placeholders the forms use were never
     * substituted, so the first sentence of every response reached the
     * Director reading ":premises" and ":upi" on City stationery. See
     * AppealResponseController::responseBody() and
     * config('letters.appeal_bodies').
     */
    public function test_the_standard_form_fills_in_the_premises_and_the_parcel(): void
    {
        $fine = $this->signedFine();

        /* The parcel on the premises register, which the helper's own
           fixture leaves off - the forms name it in their first
           sentence, so this test is the one that needs it. */
        $fine->entity->forceFill(['upi' => '1/04/01/02/0912'])->save();

        $appeal   = $this->fileAppeal($fine->fresh());
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'         => FineAppeal::UPHELD,
            'proposed_amount' => 300000,
        ]);

        $body = $appeal->fresh()->responseDocument->letter_body;

        foreach ([':premises', ':upi', ':inspection_date', ':appeal_date', ':revision'] as $placeholder) {
            $this->assertStringNotContainsString($placeholder, $body,
                "the form still prints {$placeholder} instead of filling it in");
        }

        $this->assertStringContainsString('HARRINGTON PLAZA', $body);
        $this->assertStringContainsString('1/04/01/02/0912', $body);
        $this->assertStringContainsString(
            $fine->inspection->inspection_date->format('d/m/Y'), $body
        );
    }

    /**
     * And a fine with no premises register behind it says so, rather
     * than printing the placeholder's own name.
     *
     * The fines loaded from the paper register carry no parcel and
     * sometimes no inspection: an em dash is the register's own way of
     * saying "not recorded", and it is what the Director then fills in
     * by hand.
     */
    public function test_the_standard_form_reads_as_not_recorded_where_there_is_no_parcel(): void
    {
        $fine     = $this->signedFine();
        $appeal   = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'         => FineAppeal::UPHELD,
            'proposed_amount' => 300000,
        ]);

        $body = $appeal->fresh()->responseDocument->letter_body;

        $this->assertStringNotContainsString(':upi', $body);
        $this->assertStringContainsString('—', $body);
    }

    public function test_the_director_may_import_a_word_file_for_the_response(): void
    {
        Storage::fake('local');

        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'         => FineAppeal::UPHELD,
            'proposed_amount' => 300000,
        ]);
        $document = $appeal->fresh()->responseDocument;

        $this->actingAs($director)
            ->post(route('letter.import', $document), [
                'letter_file'   => UploadedFile::fake()->create('response.docx', 50,
                    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'),
                'import_reason' => 'Drafted in Word with the owner\'s own cited permit attached.',
            ])
            ->assertRedirect(route('letter.show', $document));

        /* Downloading it must not 404 either - LetterController::word()
           redirects an imported letter straight to letter.docx, and that
           route's own type guard used to refuse anything but 'letter'. */
        $this->actingAs($director)
            ->get(route('letter.word', $document))
            ->assertRedirect(route('letter.docx', $document));

        $this->actingAs($director)->get(route('letter.docx', $document))->assertOk();
    }

    /* ==============================================================
       What the Director found, and the form the letter takes from it
       ============================================================== */

    public function test_the_outcome_must_be_recorded(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Director of Inspection'))
            ->post(route('appeal.response.store', $appeal), ['proposed_amount' => 300000])
            ->assertSessionHasErrors('outcome');

        $this->assertNull($appeal->fresh()->response_document_id);
    }

    /** A refusal that nonetheless reduces the fine is a letter at odds with its own register. */
    public function test_a_refused_appeal_may_not_reduce_the_fine(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Director of Inspection'))
            ->post(route('appeal.response.store', $appeal), [
                'outcome'         => FineAppeal::REJECTED,
                'proposed_amount' => 200000,
            ])
            ->assertStatus(422);
    }

    /** Nor the reverse: an appeal allowed has to allow something. */
    public function test_an_allowed_appeal_must_change_something(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);

        $this->actingAs($this->officer('Director of Inspection'))
            ->post(route('appeal.response.store', $appeal), ['outcome' => FineAppeal::UPHELD])
            ->assertStatus(422);
    }

    /**
     * A refused appeal is still answered in writing, and still goes up
     * the chain for signature - the owner appealed and is owed the
     * finding, not silence.
     */
    public function test_a_refused_appeal_still_produces_a_letter_and_leaves_the_fine_alone(): void
    {
        $fine     = $this->signedFine();
        $appeal   = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)
            ->post(route('appeal.response.store', $appeal), [
                'outcome'         => FineAppeal::REJECTED,
                'proposal_reason' => 'The authorisation produced post-dates the visit.',
            ])
            ->assertRedirect();

        $appeal   = $appeal->fresh();
        $document = $appeal->responseDocument;

        $this->assertNotNull($document);
        $this->assertSame('appeal_response', $document->type);
        $this->assertStringContainsString('butemewe', $document->letter_body);

        $appeal->applyOutcome($this->officer('Chief Inspector'));

        $this->assertSame(FineAppeal::RESPONDED, $appeal->fresh()->status);
        $this->assertSame(500000.0, (float) $fine->fresh()->amount,
            'a refusal leaves the figure exactly as it was served');
        $this->assertSame(Fine::CONFIRMED, $fine->fresh()->status);
    }

    /** The draft is the unit's standard form for that outcome, not an empty box. */
    public function test_the_draft_comes_from_the_standard_form_for_the_outcome(): void
    {
        $fine     = $this->signedFine();
        $appeal   = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'         => FineAppeal::UPHELD,
            'proposed_amount' => 200000,
        ]);

        $body = $appeal->fresh()->responseDocument->letter_body;

        $this->assertStringContainsString('bwemewe', $body);

        /* The computed sentence: the figure the register will carry once
           this letter is approved, and the one it was served at. */
        $this->assertStringContainsString('200,000', $body);
        $this->assertStringContainsString('500,000', $body);

        /* And the unit's own note that the Chief Inspector has not
           approved this standard wording yet. */
        $this->assertStringContainsString('UMWANDIKO NTIWEMEJWE', $body);
    }

    /** A fine lifted altogether leaves the arrears list rather than sitting in it at nought. */
    public function test_waiving_the_fine_outright_marks_it_waived(): void
    {
        $fine     = $this->signedFine();
        $appeal   = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'         => FineAppeal::UPHELD,
            'proposed_amount' => 0,
            'proposal_reason' => 'The works were authorised throughout.',
        ]);

        $appeal = $appeal->fresh();
        $this->assertTrue($appeal->waivesTheFine());

        $appeal->applyOutcome($this->officer('Chief Inspector'));

        $fine = $fine->fresh();
        $this->assertSame(Fine::WAIVED, $fine->status);
        $this->assertSame(0.0, (float) $fine->amount);
        $this->assertSame(500000.0, (float) $fine->original_amount);
    }

    /* ==============================================================
       Paying closes the route
       ============================================================== */

    public function test_a_fine_already_being_paid_is_no_longer_open_to_appeal(): void
    {
        $fine = $this->signedFine();

        $fine->payments()->create([
            'amount' => 100000, 'paid_on' => now()->toDateString(),
            'recorded_by' => $fine->proposed_by,
        ]);
        $fine->refresh();

        $this->assertFalse($fine->isAppealable());

        $secretary = $this->officer('Secretary');

        $this->actingAs($secretary)
            ->get(route('fine.appeal.create', $fine))
            ->assertStatus(422);

        $this->actingAs($secretary)
            ->post(route('fine.appeal.store', $fine), [
                'grounds'  => 'The works had in fact been authorised before the visit.',
                'filed_on' => now()->toDateString(),
            ])
            ->assertStatus(422);

        $this->assertDatabaseCount('fine_appeals', 0);
    }

    /** A fine carrying other measures but no payment is appealable like any other. */
    public function test_an_unpaid_fine_is_appealable_whatever_else_was_ordered(): void
    {
        $fine = $this->signedFine();
        $fine->inspection->forceFill(['decision' => ['temporary_closure']])->save();

        $this->assertTrue($fine->fresh()->isAppealable());

        $this->fileAppeal($fine);

        $this->assertDatabaseCount('fine_appeals', 1);
    }

    /* ==============================================================
       The sealed report keeps saying what was found on the day
       ============================================================== */

    public function test_an_amended_decision_keeps_what_the_sealed_report_states(): void
    {
        $fine     = $this->signedFine();
        $fine->inspection->forceFill(['decision' => ['permanent_closure']])->save();
        $appeal   = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)->post(route('appeal.response.store', $appeal), [
            'outcome'           => FineAppeal::PARTLY_UPHELD,
            'proposed_decision' => ['temporary_closure'],
            'proposal_reason'   => 'Closure to stand only until the works are corrected.',
        ]);

        $appeal = $appeal->fresh();
        $appeal->applyOutcome($this->officer('Chief Inspector'));

        $inspection = $fine->inspection->fresh();

        $this->assertSame(['temporary_closure'], $inspection->decisions());
        $this->assertSame(['permanent_closure'], $inspection->originalDecisions());
        $this->assertTrue($inspection->decisionAmendedOnAppeal());
        $this->assertStringContainsString('Permanent closure', $inspection->decisionAmendmentNote());
    }

    /** A second appeal amends the current decision without rewriting what the report states. */
    public function test_the_sealed_reports_own_decision_is_recorded_once_and_kept(): void
    {
        $fine = $this->signedFine();
        $fine->inspection->forceFill(['decision' => ['permanent_closure']])->save();

        $first = FineAppeal::create([
            'fine_id' => $fine->id, 'district_id' => $fine->district_id,
            'grounds' => 'First appeal.', 'filed_on' => now()->toDateString(),
            'recorded_by' => $fine->proposed_by, 'status' => FineAppeal::OPEN,
            'outcome' => FineAppeal::PARTLY_UPHELD, 'proposed_decision' => ['temporary_closure'],
        ]);

        $fine->inspection->applyAppealDecision($first);

        $second = FineAppeal::create([
            'fine_id' => $fine->id, 'district_id' => $fine->district_id,
            'grounds' => 'Second appeal.', 'filed_on' => now()->toDateString(),
            'recorded_by' => $fine->proposed_by, 'status' => FineAppeal::OPEN,
            'outcome' => FineAppeal::UPHELD, 'proposed_decision' => ['improvement'],
        ]);

        $fine->inspection->fresh()->applyAppealDecision($second);

        $inspection = $fine->inspection->fresh();

        $this->assertSame(['improvement'], $inspection->decisions());
        $this->assertSame(['permanent_closure'], $inspection->originalDecisions(),
            'the signed report says what it has always said, however many appeals follow');
    }

    /**
     * letterSigned() used to read 'sealed_at' on the letter - a column
     * only a report's own signing ever sets, never a letter's - so it
     * was never true for one and this never actually gated anything.
     * A fine stayed adjustable forever, letter approved or not.
     */
    public function test_a_fine_is_no_longer_adjustable_once_its_letter_is_frozen(): void
    {
        $inspector = $this->officer('Inspector');

        $entity = Entity::create(['type_code' => 'BUILDING', 'name' => 'KEZA COMPLEX', 'district' => 'Kicukiro']);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 55,
        ]);

        Document::create([
            'type' => 'report', 'inspection_id' => $inspection->id, 'status' => Document::APPROVED,
            'district_id' => $inspection->district_id, 'title' => $entity->name,
            'created_by' => $inspector->id, 'sealed_at' => now(),
        ]);

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'fine', 'inspection_id' => $inspection->id,
            'status' => Document::DRAFT, 'district_id' => $inspection->district_id,
            'title' => $entity->name, 'created_by' => $inspector->id,
        ]);

        $fine = Fine::create([
            'entity_id' => $entity->id, 'inspection_id' => $inspection->id, 'document_id' => $letter->id,
            'district_id' => $inspection->district_id,
            'status' => Fine::CONFIRMED, 'amount' => 500000, 'currency' => 'RWF',
            'reason' => 'Non-compliance', 'proposed_by' => $inspector->id, 'proposed_at' => now(),
        ]);

        $this->assertTrue($fine->isAdjustable(), 'a fine should still be adjustable before its letter is frozen');

        $letter->forceFill(['status' => Document::APPROVED])->save();

        $this->assertFalse($fine->fresh()->isAdjustable(),
            'once the letter is approved its figure is the one the owner was told, and must not silently change');
    }

    public function test_the_appeal_page_shows_the_evidence_link_when_one_was_uploaded(): void
    {
        $fine = $this->signedFine();

        $this->actingAs($this->officer('Secretary'))
            ->post(route('fine.appeal.store', $fine), [
                'grounds'  => 'See the attached letter.',
                'filed_on' => now()->toDateString(),
                'evidence' => UploadedFile::fake()->create('appeal.pdf', 100, 'application/pdf'),
            ])
            ->assertRedirect();

        $appeal = FineAppeal::where('fine_id', $fine->id)->firstOrFail();

        $this->actingAs($this->officer('Secretary'))
            ->get(route('appeal.show', $appeal))
            ->assertOk()
            ->assertSee(route('appeal.evidence', $appeal), false);
    }

    public function test_the_appeals_list_shows_what_was_filed(): void
    {
        $fine = $this->signedFine();
        $this->fileAppeal($fine);

        $this->actingAs($this->officer('Secretary'))
            ->get(route('appeal.index'))
            ->assertOk()
            ->assertSee($fine->entity->name);
    }

    /**
     * Secretary and the oversight roles hold inspection.view.all and see
     * every district, same as the Fines register itself - a Director of
     * Inspection does not, and is the one role this scoping actually
     * narrows.
     */
    public function test_the_appeals_list_is_scoped_to_the_viewers_district(): void
    {
        $kicukiro = $this->signedFine();
        $this->fileAppeal($kicukiro);

        $html = $this->actingAs($this->officer('Director of Inspection', 'GASABO'))
            ->get(route('appeal.index'))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString($kicukiro->entity->name, $html);
    }

    /** The sidebar offers "Appeals" to anyone who may see fines, and nowhere for an Administrator, who may not. */
    public function test_the_appeals_link_is_offered_to_fine_viewers_only(): void
    {
        $this->actingAs($this->officer('Secretary'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('appeal.index'), false);

        $admin = User::factory()->create(['is_active' => true]);
        $admin->assignRole('Administrator');

        $this->actingAs($admin->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee(route('appeal.index'), false);
    }

    /* ==============================================================
       Easy to find, from wherever the Director happens to be
       ============================================================== */

    public function test_the_director_sees_a_mybox_badge_for_an_appeal_awaiting_them(): void
    {
        $fine     = $this->signedFine();
        $appeal   = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $html = $this->actingAs($director)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString('tb-count-appeal', $html);
        $this->assertStringContainsString('1 appeal awaiting your response', $html);
    }

    public function test_the_badge_is_gone_once_the_response_is_started(): void
    {
        $fine     = $this->signedFine();
        $appeal   = $this->fileAppeal($fine);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)
            ->post(route('appeal.response.store', $appeal), [
                'outcome'         => FineAppeal::UPHELD,
                'proposed_amount' => 300000,
            ])
            ->assertSessionHasNoErrors();

        $html = $this->actingAs($director)->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringNotContainsString('awaiting your response', $html);
    }

    public function test_the_appeal_screens_show_the_upi_and_link_the_inspection_report(): void
    {
        $fine   = $this->signedFine();
        $appeal = $this->fileAppeal($fine);
        $fine->entity->update(['upi' => '1/03/03/03/000712012']);
        $director = $this->officer('Director of Inspection');

        $this->actingAs($director)
            ->get(route('appeal.show', $appeal))
            ->assertOk()
            ->assertSee('1/03/03/03/000712012')
            ->assertSee(route('inspection.preview', $fine->inspection), false);

        $this->actingAs($director)
            ->get(route('appeal.response.create', $appeal))
            ->assertOk()
            ->assertSee('1/03/03/03/000712012')
            ->assertSee(route('inspection.preview', $fine->inspection), false);
    }
}
