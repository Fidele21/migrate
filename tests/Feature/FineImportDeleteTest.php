<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Fault;
use App\Models\Fine;
use App\Models\FineAppeal;
use App\Models\FineImport;
use App\Models\FinePayment;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Deleting a register loaded in error.
 *
 * The same sheet was loaded twice - once before its Fines column had been
 * filled in, once after - and the wrong load has to go whole: the fines it
 * created, the premises it invented, the scans attached to them and the
 * uploaded spreadsheet itself. Removing hundreds of rows one at a time is
 * not a correction.
 *
 * What it must not take with it is anything somebody has since done about
 * one of those fines: a payment received, an appeal filed. Those batches
 * stay, and the bad rows in them are cancelled one at a time.
 */
class FineImportDeleteTest extends TestCase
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

    /** The register as the city's own sheet exports it. */
    private function register(string $amount = '3,000,000'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'reg') . '.csv';
        $out  = fopen($path, 'w');
        fputcsv($out, ['S/N', 'District', 'Sector', 'Phone Number ', 'Name of Owner ', 'UPI',
                       'Building Category', 'Faults', 'Fines', 'Action Taken', 'Inspection date',
                       'Letter Ref. Number ', 'Issued date']);
        fputcsv($out, [
            '1', 'Kicukiro', 'Gahanga', '0780488578', 'MUKAMANA Claire', '1/03/03/03/000700',
            'CAT 4', 'Occupation without permit', $amount, 'Request for Permit',
            '2026-08-19', '435/07.01.14/26', '',
        ]);
        fclose($out);

        return new UploadedFile($path, 'Fines.csv', 'text/csv', null, true);
    }

    private function upload(User $actor, ?UploadedFile $file = null): FineImport
    {
        $this->actingAs($actor)->post(route('fine.import.store'), [
            'file' => $file ?? $this->register(),
        ])->assertRedirect();

        return FineImport::latest('id')->firstOrFail();
    }

    private function deleteBatch(User $actor, FineImport $batch, array $fields = [])
    {
        return $this->actingAs($actor)->delete(route('fine.import.destroy', $batch), $fields + [
            'reason'  => 'Loaded twice - this is the copy with no figures.',
            'confirm' => 'DELETE',
        ]);
    }

    /* ==============================================================
       The batch goes whole
       ============================================================== */

    public function test_the_fines_the_load_created_go_with_it(): void
    {
        $officer = $this->officer();
        $batch   = $this->upload($officer);

        $this->assertSame(1, Fine::count());

        $this->deleteBatch($officer, $batch)->assertRedirect(route('fine.import.index'));

        $this->assertSame(0, FineImport::count());
        /* Force-deleted, not hidden: a soft-deleted fine would be left
           pointing at a batch that no longer exists. */
        $this->assertSame(0, Fine::withTrashed()->count());
    }

    /** The spreadsheet names owners and their parcels. It does not outlive the rows. */
    public function test_the_uploaded_file_is_deleted_too(): void
    {
        $officer = $this->officer();
        $batch   = $this->upload($officer);

        $this->assertNotNull($batch->stored_path);
        Storage::disk('local')->assertExists($batch->stored_path);

        $this->deleteBatch($officer, $batch);

        Storage::disk('local')->assertMissing($batch->stored_path);
    }

    /** A confirmed fine is owed - and still goes, with the scan that served it. */
    public function test_a_confirmed_fine_and_its_letter_go_too(): void
    {
        $officer = $this->officer();
        $batch   = $this->upload($officer);
        $fine    = Fine::firstOrFail();

        $this->actingAs($officer)->put(route('fine.import.fine.update', $fine), [
            'amount'      => (float) $fine->amount,
            'amount_paid' => 0,
            'evidence'    => UploadedFile::fake()->create('letter-435.pdf', 120, 'application/pdf'),
        ])->assertRedirect();

        $this->actingAs($officer)->post(route('fine.import.fine.confirm', $fine))->assertRedirect();

        $scan = $fine->fresh()->evidence_path;
        Storage::disk('local')->assertExists($scan);

        $this->deleteBatch($officer, $batch);

        $this->assertSame(0, Fine::withTrashed()->count());
        Storage::disk('local')->assertMissing($scan);
    }

    /** A proposal already removed by hand belongs to the batch as well. */
    public function test_a_proposal_removed_earlier_does_not_survive_the_batch(): void
    {
        $officer = $this->officer();
        $batch   = $this->upload($officer);

        $this->actingAs($officer)
            ->delete(route('fine.import.fine.destroy', Fine::firstOrFail()))
            ->assertRedirect();

        $this->assertSame(1, Fine::withTrashed()->count());

        $this->deleteBatch($officer, $batch);

        $this->assertSame(0, Fine::withTrashed()->count());
    }

    /* ==============================================================
       The premises
       ============================================================== */

    public function test_a_premises_the_load_invented_is_removed(): void
    {
        $officer = $this->officer();
        $batch   = $this->upload($officer);

        $this->assertSame(1, Entity::count());

        $this->deleteBatch($officer, $batch);

        $this->assertSame(0, Entity::count());
    }

    /** A building the city already knew about is not swept up with the sheet. */
    public function test_a_premises_that_existed_before_is_kept(): void
    {
        $existing = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'Gahanga workshop',
            'upi'       => '1/03/03/03/000700',
            'district'  => 'Kicukiro',
        ]);
        $existing->forceFill(['created_at' => now()->subMonths(2)])->save();

        $officer = $this->officer();
        $batch   = $this->upload($officer);

        $this->assertSame($existing->id, Fine::firstOrFail()->entity_id);

        $this->deleteBatch($officer, $batch);

        $this->assertNotNull(Entity::find($existing->id));
    }

    /* ==============================================================
       What the deletion may not erase
       ============================================================== */

    public function test_a_batch_with_a_payment_recorded_against_it_is_refused(): void
    {
        $officer = $this->officer();
        $batch   = $this->upload($officer);

        FinePayment::create([
            'fine_id'     => Fine::firstOrFail()->id,
            'amount'      => 500000,
            'paid_on'     => now()->toDateString(),
            'recorded_by' => $officer->id,
        ]);

        $this->deleteBatch($officer, $batch)->assertSessionHasErrors('reason');

        $this->assertSame(1, FineImport::count());
        $this->assertSame(1, Fine::count());
    }

    public function test_a_batch_with_an_appeal_against_it_is_refused(): void
    {
        $officer = $this->officer();
        $batch   = $this->upload($officer);

        FineAppeal::create([
            'fine_id'     => Fine::firstOrFail()->id,
            'grounds'     => 'The permit was applied for before the visit.',
            'filed_on'    => now()->toDateString(),
            'recorded_by' => $officer->id,
        ]);

        $this->deleteBatch($officer, $batch)->assertSessionHasErrors('reason');

        $this->assertSame(1, FineImport::count());
    }

    /* ==============================================================
       Deliberate, and by somebody entitled to it
       ============================================================== */

    public function test_the_word_delete_must_be_typed(): void
    {
        $officer = $this->officer();
        $batch   = $this->upload($officer);

        $this->deleteBatch($officer, $batch, ['confirm' => 'yes'])->assertSessionHasErrors('confirm');

        $this->assertSame(1, FineImport::count());
        $this->assertSame(1, Fine::count());
    }

    public function test_a_reason_is_required(): void
    {
        $officer = $this->officer();
        $batch   = $this->upload($officer);

        $this->deleteBatch($officer, $batch, ['reason' => ''])->assertSessionHasErrors('reason');

        $this->assertSame(1, FineImport::count());
    }

    /** Collecting is not confirming, and it is not deleting either. */
    public function test_a_recovery_officer_may_not_delete_a_register(): void
    {
        $batch = $this->upload($this->officer());

        $this->deleteBatch($this->officer("Recovery Officer"), $batch)->assertForbidden();

        $this->assertSame(1, FineImport::count());
    }
}
