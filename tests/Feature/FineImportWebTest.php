<?php

namespace Tests\Feature;

use App\Models\Fault;
use App\Models\Fine;
use App\Models\FineImport;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Loading the paper register through the browser.
 *
 * An uploaded row becomes a proposal at once. The safety is not a staging
 * area but the status itself: a proposal is owed by nobody and the Recovery
 * Officer cannot see it, so a register can be loaded whole and corrected
 * afterwards in the same table.
 */
class FineImportWebTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $fault = Fault::create(['code' => '5', 'title' => 'Occupation without permit']);

        \DB::table('fault_sanctions')->insert([
            ['fault_id' => $fault->id, 'scope_kind' => 'building_category', 'scope' => 'Category 4',
             'liable' => 'Defaulter', 'amount' => 3000000, 'action' => 'Fine',
             'created_at' => now(), 'updated_at' => now()],
        ]);
    }

    private function officer(string $role = 'Secretary'): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function register(?array $rows = null): UploadedFile
    {
        $rows ??= [[
            '1', 'Kicukiro', 'Gahanga', '0780488578', 'MUKAMANA Claire', '1/03/03/03/000700',
            'CAT 4', 'Occupation without permit', '3,000,000', 'Request for Permit',
            '2026-08-19', '435/07.01.14/26', '',
        ]];

        $path = tempnam(sys_get_temp_dir(), 'reg') . '.csv';
        $out  = fopen($path, 'w');
        fputcsv($out, ['S/N', 'District', 'Sector', 'Phone Number ', 'Name of Owner ', 'UPI',
                       'Building Category', 'Faults', 'Fines', 'Action Taken', 'Inspection date',
                       'Letter Ref. Number ', 'Issued date']);
        foreach ($rows as $row) {
            fputcsv($out, $row);
        }
        fclose($out);

        return new UploadedFile($path, 'Fines.csv', 'text/csv', null, true);
    }

    private function upload(User $actor, ?UploadedFile $file = null)
    {
        return $this->actingAs($actor)->post(route('fine.import.store'), [
            'file' => $file ?? $this->register(),
        ]);
    }

    /** The scanned letter that has to be attached before a fine is owed. */
    private function scan(): UploadedFile
    {
        return UploadedFile::fake()->create('letter-435.pdf', 120, 'application/pdf');
    }

    /** Attach the letter to a proposal, the way the edit row does. */
    private function attachScan(User $actor, Fine $fine, ?UploadedFile $scan = null)
    {
        return $this->actingAs($actor)->put(route('fine.import.fine.update', $fine), [
            'amount'      => (float) $fine->amount,
            'amount_paid' => (float) $fine->amount_paid,
            'evidence'    => $scan ?? $this->scan(),
        ]);
    }

    /* ==============================================================
       Who may load a register
       ============================================================== */

    public function test_a_secretary_may(): void
    {
        $this->actingAs($this->officer('Secretary'))
            ->get(route('fine.import.index'))->assertOk();
    }

    public function test_a_senior_inspector_may(): void
    {
        $this->actingAs($this->officer('Senior Inspector'))
            ->get(route('fine.import.index'))->assertOk();
    }

    /** Collecting is not confirming. */
    public function test_a_recovery_officer_may_not(): void
    {
        $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('fine.import.index'))->assertForbidden();
    }

    /* ==============================================================
       Uploading proposes, it does not charge
       ============================================================== */

    public function test_uploading_creates_proposed_fines(): void
    {
        $this->upload($this->officer())->assertRedirect();

        $fine = Fine::firstOrFail();

        $this->assertSame(Fine::PROPOSED, $fine->status);
        $this->assertSame('3000000.00', $fine->amount);
        $this->assertSame('0.00', $fine->amount_paid);
        $this->assertSame('435/07.01.14/26', $fine->case_reference);
        $this->assertNotNull($fine->import_id);
    }

    /** A proposal is owed by nobody, which is the whole safety of this. */
    public function test_a_proposal_is_not_yet_payable(): void
    {
        $this->upload($this->officer());

        $this->assertFalse(Fine::firstOrFail()->isPayable());
    }

    /** Nobody has confirmed it, so no name is recorded against it. */
    public function test_a_proposal_records_no_confirmer(): void
    {
        $this->upload($this->officer());

        $fine = Fine::firstOrFail();

        $this->assertNull($fine->confirmed_by);
        $this->assertNull($fine->confirmed_at);
    }

    public function test_the_batch_keeps_the_name_the_officer_recognises(): void
    {
        $this->upload($this->officer());

        $this->assertSame('Fines.csv', FineImport::firstOrFail()->filename);
    }

    public function test_the_same_file_cannot_be_loaded_twice(): void
    {
        $officer = $this->officer();

        $this->upload($officer)->assertRedirect();
        $this->upload($officer)->assertSessionHasErrors('file');

        $this->assertSame(1, Fine::count());
    }

    /* ==============================================================
       Correcting and confirming
       ============================================================== */

    public function test_a_proposal_can_be_corrected(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->actingAs($officer)->put(route('fine.import.fine.update', $fine), [
            'amount'         => 2500000,
            'amount_paid'    => 0,
            'case_reference' => '999/07.01.14/26',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $fine->refresh();

        $this->assertSame('2500000.00', $fine->amount);
        $this->assertSame('999/07.01.14/26', $fine->case_reference);
    }

    public function test_paid_cannot_exceed_the_fine(): void
    {
        $officer = $this->officer();
        $this->upload($officer);

        $this->actingAs($officer)->put(route('fine.import.fine.update', Fine::first()), [
            'amount' => 1000, 'amount_paid' => 5000,
        ])->assertSessionHasErrors('amount_paid');
    }

    public function test_confirming_makes_it_owed(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->attachScan($officer, $fine)->assertSessionHasNoErrors();

        $this->actingAs($officer)
            ->post(route('fine.import.fine.confirm', $fine))
            ->assertSessionHasNoErrors();

        $fine->refresh();

        $this->assertSame(Fine::CONFIRMED, $fine->status);
        $this->assertTrue($fine->isPayable());
        $this->assertSame($officer->id, $fine->confirmed_by);
        // Without a due date nothing can ever be overdue.
        $this->assertNotNull($fine->due_date);
    }

    /** Once confirmed the business has been told; changing it is an adjustment. */
    public function test_a_confirmed_fine_cannot_be_edited_here(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->attachScan($officer, $fine);
        $this->actingAs($officer)->post(route('fine.import.fine.confirm', $fine));

        $this->actingAs($officer)->put(route('fine.import.fine.update', $fine->fresh()), [
            'amount' => 1, 'amount_paid' => 0,
        ])->assertStatus(422);

        $this->assertSame('3000000.00', $fine->fresh()->amount);
    }

    public function test_confirming_the_whole_batch(): void
    {
        $officer = $this->officer();

        $this->upload($officer, $this->register([
            ['1', 'Kicukiro', 'Gahanga', '078', 'ONE', '1/03/03/03/000001', 'CAT 4',
             'Occupation without permit', '3,000,000', 'Request for Permit', '2026-08-19',
             '001/07.01.14/26', ''],
            ['2', 'Gasabo', 'Remera', '078', 'TWO', '1/01/01/01/000002', 'CAT 4',
             'Occupation without permit', '1,000,000', 'Request for Permit', '2026-08-20',
             '002/07.01.14/26', ''],
        ]));

        $this->assertSame(2, Fine::where('status', Fine::PROPOSED)->count());

        foreach (Fine::all() as $fine) {
            $this->attachScan($officer, $fine);
        }

        $this->actingAs($officer)
            ->post(route('fine.import.confirmAll', FineImport::first()))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Fine::where('status', Fine::PROPOSED)->count());
        $this->assertSame(2, Fine::where('status', Fine::CONFIRMED)->count());
    }

    /* ==============================================================
       The scanned letter
       ============================================================== */

    /**
     * Nothing becomes owed on a typed row alone.
     *
     * The register is a spreadsheet somebody typed. The letter is what was
     * signed and delivered, and what would be produced if the debt were
     * disputed - so it is what turns a proposal into money owed.
     */
    public function test_a_fine_cannot_be_confirmed_without_the_letter(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->assertFalse($fine->hasEvidence());

        $this->actingAs($officer)
            ->post(route('fine.import.fine.confirm', $fine))
            ->assertSessionHasErrors('evidence');

        $this->assertSame(Fine::PROPOSED, $fine->fresh()->status);
    }

    public function test_attaching_the_letter_records_who_and_when(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->attachScan($officer, $fine)->assertSessionHasNoErrors();

        $fine->refresh();

        $this->assertTrue($fine->hasEvidence());
        $this->assertSame('letter-435.pdf', $fine->evidence_name);
        $this->assertSame($officer->id, $fine->evidence_uploaded_by);
        $this->assertNotNull($fine->evidence_uploaded_at);
        Storage::disk('local')->assertExists($fine->evidence_path);
    }

    /** A scan of a letter about a named person is not a public file. */
    public function test_the_letter_is_stored_privately(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->attachScan($officer, $fine);

        $this->assertStringStartsWith('fine-evidence/', $fine->fresh()->evidence_path);
        Storage::disk('public')->assertMissing($fine->fresh()->evidence_path);
    }

    public function test_the_letter_can_be_read_back(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->attachScan($officer, $fine);

        $this->actingAs($officer)
            ->get(route('fine.import.fine.evidence', $fine))
            ->assertOk()
            ->assertHeader('content-disposition', 'inline; filename="letter-435.pdf"');
    }

    /** An enforcement letter is not for anyone who guesses the address. */
    public function test_the_letter_is_not_served_to_an_outsider(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();
        $this->attachScan($officer, $fine);

        $outsider = User::factory()->create(['is_active' => true]);

        $this->actingAs($outsider)
            ->get(route('fine.import.fine.evidence', $fine))
            ->assertForbidden();
    }

    /** Replacing a scan must not leave the old one lying in storage. */
    public function test_replacing_the_letter_removes_the_old_file(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->attachScan($officer, $fine);
        $first = $fine->fresh()->evidence_path;

        $this->attachScan($officer, $fine->fresh(),
            UploadedFile::fake()->create('corrected-letter.pdf', 90, 'application/pdf'));

        $fine->refresh();

        $this->assertNotSame($first, $fine->evidence_path);
        $this->assertSame('corrected-letter.pdf', $fine->evidence_name);
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($fine->evidence_path);
    }

    /** Correcting a figure must not demand the scan all over again. */
    public function test_an_edit_without_a_file_keeps_the_attached_letter(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->attachScan($officer, $fine);
        $path = $fine->fresh()->evidence_path;

        $this->actingAs($officer)->put(route('fine.import.fine.update', $fine), [
            'amount' => 2500000, 'amount_paid' => 0,
        ])->assertSessionHasNoErrors();

        $this->assertSame($path, $fine->fresh()->evidence_path);
    }

    /** A spreadsheet is not a letter. */
    public function test_only_a_scan_or_a_pdf_is_accepted(): void
    {
        $officer = $this->officer();
        $this->upload($officer);

        $this->actingAs($officer)->put(route('fine.import.fine.update', Fine::first()), [
            'amount'      => 3000000,
            'amount_paid' => 0,
            'evidence'    => UploadedFile::fake()->create('notes.xlsx', 20),
        ])->assertSessionHasErrors('evidence');
    }

    /**
     * A batch is not held up by the rows still waiting for their scan.
     *
     * Confirming in bulk takes the ones that have their letter and leaves the
     * rest as proposals, because a register of a thousand rows is collected as
     * the scans arrive, not all at once.
     */
    public function test_confirming_the_batch_skips_those_without_a_letter(): void
    {
        $officer = $this->officer();

        $this->upload($officer, $this->register([
            ['1', 'Kicukiro', 'Gahanga', '078', 'HAS LETTER', '1/03/03/03/000001', 'CAT 4',
             'Occupation without permit', '3,000,000', 'Request for Permit', '2026-08-19',
             '001/07.01.14/26', ''],
            ['2', 'Gasabo', 'Remera', '078', 'NO LETTER', '1/01/01/01/000002', 'CAT 4',
             'Occupation without permit', '1,000,000', 'Request for Permit', '2026-08-20',
             '002/07.01.14/26', ''],
        ]));

        $this->attachScan($officer, Fine::orderBy('id')->first());

        $this->actingAs($officer)
            ->post(route('fine.import.confirmAll', FineImport::first()))
            ->assertSessionHasNoErrors();

        $this->assertSame(1, Fine::where('status', Fine::CONFIRMED)->count());
        $this->assertSame(1, Fine::where('status', Fine::PROPOSED)->count());
        $this->assertFalse(Fine::where('status', Fine::PROPOSED)->first()->hasEvidence());
    }

    /** Deleting a proposal must not leave its letter in storage for good. */
    public function test_removing_a_proposal_removes_its_letter(): void
    {
        $officer = $this->officer();
        $this->upload($officer);
        $fine = Fine::firstOrFail();

        $this->attachScan($officer, $fine);
        $path = $fine->fresh()->evidence_path;

        $this->actingAs($officer)->delete(route('fine.import.fine.destroy', $fine))
            ->assertSessionHasNoErrors();

        Storage::disk('local')->assertMissing($path);
    }

    public function test_the_table_marks_what_is_still_waiting(): void
    {
        $this->upload($this->officer());

        $this->actingAs($this->officer())
            ->get(route('fine.import.show', [FineImport::first(), 'status' => 'unevidenced']))
            ->assertOk()
            ->assertSee('No letter')
            ->assertSee('still have no scanned letter');
    }

    public function test_a_proposal_loaded_in_error_can_be_removed(): void
    {
        $officer = $this->officer();
        $this->upload($officer);

        $this->actingAs($officer)
            ->delete(route('fine.import.fine.destroy', Fine::first()))
            ->assertSessionHasNoErrors();

        $this->assertSame(0, Fine::count());
    }

    /* ==============================================================
       Nil values and removals
       ============================================================== */

    public function test_a_row_with_no_money_is_still_proposed(): void
    {
        $this->upload($this->officer(), $this->register([
            ['1', 'Kicukiro', 'Gahanga', '078', 'THREE', '1/03/03/03/000003', 'CAT 4',
             'Occupation without permit', '-', 'Remove of building', '2026-08-19',
             '003/07.01.14/26', ''],
        ]));

        $fine = Fine::firstOrFail();

        $this->assertSame('0.00', $fine->amount);
        $this->assertSame(Fine::PROPOSED, $fine->status);
        $this->assertTrue((bool) $fine->removal_ordered);
    }

    public function test_the_removal_list_shows_only_removals(): void
    {
        $this->upload($this->officer(), $this->register([
            ['1', 'Kicukiro', 'Gahanga', '078', 'REMOVE ME', '1/03/03/03/000004', 'CAT 4',
             'Occupation without permit', '-', 'Remove of building', '2026-08-19',
             '004/07.01.14/26', ''],
            ['2', 'Gasabo', 'Remera', '078', 'KEEP ME', '1/01/01/01/000005', 'CAT 4',
             'Occupation without permit', '3,000,000', 'Request for Permit', '2026-08-20',
             '005/07.01.14/26', ''],
        ]));

        $this->actingAs($this->officer())->get(route('fine.import.removals'))
            ->assertOk()
            ->assertSee('REMOVE ME')
            ->assertDontSee('KEEP ME');
    }

    /* ==============================================================
       The table
       ============================================================== */

    public function test_the_table_shows_the_fines(): void
    {
        $this->upload($this->officer());

        $this->actingAs($this->officer())
            ->get(route('fine.import.show', FineImport::first()))
            ->assertOk()
            ->assertSee('1/03/03/03/000700')
            ->assertSee('MUKAMANA Claire')
            ->assertSee('Proposed');
    }

    public function test_the_table_can_be_filtered_to_proposals(): void
    {
        $officer = $this->officer();

        $this->upload($officer, $this->register([
            ['1', 'Kicukiro', 'Gahanga', '078', 'ONE', '1/03/03/03/000001', 'CAT 4',
             'Occupation without permit', '3,000,000', 'Request for Permit', '2026-08-19',
             '001/07.01.14/26', ''],
            ['2', 'Gasabo', 'Remera', '078', 'TWO', '1/01/01/01/000002', 'CAT 4',
             'Occupation without permit', '1,000,000', 'Request for Permit', '2026-08-20',
             '002/07.01.14/26', ''],
        ]));

        $first = Fine::orderBy('id')->first();
        $this->attachScan($officer, $first);
        $this->actingAs($officer)->post(route('fine.import.fine.confirm', $first))
            ->assertSessionHasNoErrors();

        $this->actingAs($officer)
            ->get(route('fine.import.show', [FineImport::first(), 'status' => 'proposed']))
            ->assertOk()
            ->assertSee('TWO')
            ->assertDontSee('ONE');
    }
}
