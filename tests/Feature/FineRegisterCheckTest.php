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
 * Looking before recording, and cleaning what was recorded twice.
 *
 * The importer only ever compared a sheet against itself. Load the same
 * register again, or type in a letter a sheet had already brought, and
 * nothing noticed - the business is then charged twice for one decision.
 *
 * Two screens answer that: one searches the whole register before anything
 * is recorded, and one lists what is already held more than once. The
 * manual form refuses a letter it can see is already there, unless the
 * officer says they mean it.
 */
class FineRegisterCheckTest extends TestCase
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

    /** One row of the city's register, with the reference it was served under. */
    private function register(string $reference = '435/07.01.14/26',
                              string $amount = '3,000,000'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'reg') . '.csv';
        $out  = fopen($path, 'w');
        fputcsv($out, ['S/N', 'District', 'Sector', 'Phone Number ', 'Name of Owner ', 'UPI',
                       'Building Category', 'Faults', 'Fines', 'Action Taken', 'Inspection date',
                       'Letter Ref. Number ', 'Issued date']);
        fputcsv($out, [
            '1', 'Kicukiro', 'Gahanga', '0780488578', 'MUKAMANA Claire', '1/03/03/03/000700',
            'CAT 4', 'Occupation without permit', $amount, 'Request for Permit',
            '2026-08-19', $reference, '',
        ]);
        fclose($out);

        return new UploadedFile($path, 'Fines.csv', 'text/csv', null, true);
    }

    private function load(User $actor, ?UploadedFile $file = null): FineImport
    {
        $this->actingAs($actor)->post(route('fine.import.store'), [
            'file' => $file ?? $this->register(),
        ])->assertRedirect();

        return FineImport::latest('id')->firstOrFail();
    }

    /** The manual form, as the officer fills it in. */
    private function typed(array $overrides = []): array
    {
        return array_merge([
            'district'         => 'Kicukiro',
            'sector'           => 'Gahanga',
            'upi'              => '1/03/03/03/000700',
            'owner'            => 'MUKAMANA Claire',
            'faults'           => [Fault::firstOrFail()->id],
            'amount'           => '3,000,000',
            'inspection_date'  => '2026-08-19',
            'letter_reference' => '435/07.01.14/26',
        ], $overrides);
    }

    /* ==============================================================
       Checking before recording
       ============================================================== */

    public function test_the_check_screen_opens_empty(): void
    {
        $this->actingAs($this->officer())
            ->get(route('fine.import.check'))
            ->assertOk()
            ->assertSee('Type what is on the letter');
    }

    public function test_a_letter_already_loaded_is_found_by_its_reference(): void
    {
        $officer = $this->officer();
        $this->load($officer);

        $this->actingAs($officer)
            ->get(route('fine.import.check', ['q' => '435/07.01.14/26']))
            ->assertOk()
            ->assertSee('already recorded')
            ->assertSee('Entered, not yet confirmed')
            ->assertSee('Review &amp; confirm', false);
    }

    /** The premises, not only the letter - an officer may have neither to hand. */
    public function test_a_premises_is_found_by_upi_and_by_owner(): void
    {
        $officer = $this->officer();
        $this->load($officer);

        $this->actingAs($officer)
            ->get(route('fine.import.check', ['q' => '1/03/03/03/000700']))
            ->assertOk()->assertSee('already recorded');

        $this->actingAs($officer)
            ->get(route('fine.import.check', ['q' => 'MUKAMANA']))
            ->assertOk()->assertSee('already recorded');
    }

    /** The answer that means "go ahead", and the way on to the form. */
    public function test_a_letter_not_in_the_register_says_so(): void
    {
        $this->load($this->officer());

        $this->actingAs($this->officer())
            ->get(route('fine.import.check', ['q' => '999/07.01.14/26']))
            ->assertOk()
            ->assertSee('Nothing recorded for')
            ->assertSee('Record this premises');
    }

    /** A confirmed fine wants nothing done to it. */
    public function test_a_confirmed_fine_is_reported_as_finished(): void
    {
        $officer = $this->officer();
        $this->load($officer);

        $fine = Fine::firstOrFail();

        $this->actingAs($officer)->put(route('fine.import.fine.update', $fine), [
            'amount'      => (float) $fine->amount,
            'amount_paid' => 0,
            'evidence'    => UploadedFile::fake()->create('letter.pdf', 100, 'application/pdf'),
        ])->assertRedirect();

        $this->actingAs($officer)->post(route('fine.import.fine.confirm', $fine))->assertRedirect();

        $this->actingAs($officer)
            ->get(route('fine.import.check', ['q' => '435/07.01.14/26']))
            ->assertOk()
            ->assertSee('Entered and confirmed. Leave it as it is.');
    }

    /** Collecting is not confirming, but a collector may still look. */
    public function test_a_recovery_officer_may_check_the_register(): void
    {
        $this->load($this->officer());

        $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('fine.import.check', ['q' => '435/07.01.14/26']))
            ->assertOk();
    }

    /* ==============================================================
       Retyping what is already held
       ============================================================== */

    public function test_typing_a_letter_already_loaded_is_refused(): void
    {
        $officer = $this->officer();
        $this->load($officer);

        $this->actingAs($officer)
            ->post(route('fine.import.manual'), $this->typed())
            ->assertSessionHasErrors(['manual'], null, 'manual');

        $this->assertSame(1, Fine::count());
    }

    /** Refused, not forbidden: a second fine on one letter is possible. */
    public function test_it_may_be_recorded_anyway_when_the_officer_says_so(): void
    {
        $officer = $this->officer();
        $this->load($officer);

        $this->actingAs($officer)
            ->post(route('fine.import.manual'), $this->typed(['record_anyway' => '1']))
            ->assertRedirect();

        $this->assertSame(2, Fine::count());
    }

    /** A different letter to the same premises is ordinary enforcement. */
    public function test_a_different_letter_to_the_same_premises_is_allowed(): void
    {
        $officer = $this->officer();
        $this->load($officer);

        $this->actingAs($officer)
            ->post(route('fine.import.manual'), $this->typed(['letter_reference' => '999/07.01.14/26']))
            ->assertRedirect();

        $this->assertSame(2, Fine::count());
    }

    /* ==============================================================
       What is already held twice
       ============================================================== */

    public function test_the_duplicate_list_is_empty_when_nothing_repeats(): void
    {
        $this->load($this->officer());

        $this->actingAs($this->officer())
            ->get(route('fine.import.duplicates'))
            ->assertOk()
            ->assertSee('Nothing is recorded twice');
    }

    /** The same letter, loaded a second time from a sheet with the figures in. */
    public function test_the_same_letter_loaded_twice_is_grouped(): void
    {
        $officer = $this->officer();
        $this->load($officer);

        /* A second file: the hash guard only stops the identical file being
           loaded again, which is not what went wrong - the sheet was filled
           in between the two loads. */
        $this->load($officer, $this->register('435/07.01.14/26', '3,500,000'));

        $this->assertSame(2, Fine::count());

        $this->actingAs($officer)
            ->get(route('fine.import.duplicates'))
            ->assertOk()
            ->assertSee('Letter 435/07.01.14/26')
            ->assertSee('2 copies')
            ->assertSee('Remove copy');
    }

    /** Two letters to one premises are two decisions, not a duplicate. */
    public function test_different_letters_are_not_called_duplicates(): void
    {
        $officer = $this->officer();
        $this->load($officer);
        $this->load($officer, $this->register('999/07.01.14/26'));

        $this->actingAs($officer)
            ->get(route('fine.import.duplicates'))
            ->assertOk()
            ->assertSee('Nothing is recorded twice');
    }

    /** The count is on the loading screen, so nobody has to go looking. */
    public function test_the_loading_screen_announces_duplicates(): void
    {
        $officer = $this->officer();
        $this->load($officer);
        $this->load($officer, $this->register('435/07.01.14/26', '3,500,000'));

        $this->actingAs($officer)
            ->get(route('fine.import.index'))
            ->assertOk()
            ->assertSee('recorded more than once')
            ->assertSee('Clean duplicates');
    }

    /** A copy can be taken out of the group while it is still a proposal. */
    public function test_a_duplicate_proposal_can_be_removed_from_the_list(): void
    {
        $officer = $this->officer();
        $this->load($officer);
        $this->load($officer, $this->register('435/07.01.14/26', '3,500,000'));

        $copy = Fine::orderByDesc('id')->firstOrFail();

        $this->actingAs($officer)
            ->delete(route('fine.import.fine.destroy', $copy))
            ->assertRedirect();

        $this->assertSame(1, Fine::count());

        $this->actingAs($officer)
            ->get(route('fine.import.duplicates'))
            ->assertOk()
            ->assertSee('Nothing is recorded twice');
    }
}
