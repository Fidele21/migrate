<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\Fine;
use App\Models\FineImport;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * A secretary posted to one district.
 *
 * The paper register arrives as one city-wide sheet and is confirmed row
 * by row, with a letter attached to each row as it goes - work several
 * secretaries now share. Each of them is posted to a district, and sees
 * that district: the register, the batches it arrived in, the letters on
 * the registry desk, and the figures over all of them.
 *
 * The City of Kigali's own Secretary is unchanged and still sees all
 * three, because loading the sheet and reading the report it produces
 * cannot be done one district at a time.
 *
 * One permission is the whole difference - inspection.view.district in
 * place of inspection.view.all - so these tests are mostly about what
 * follows from it at each screen, and about the acts that a scoped list
 * alone would not stop: a confirmation or an attached letter reached by
 * URL.
 */
class DistrictSecretaryTest extends TestCase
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

    /** The City of Kigali's own: no district, and every district. */
    private function citySecretary(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Secretary');

        return $user->fresh();
    }

    /** The same desk, posted to one district. */
    private function districtSecretary(string $district = 'Kicukiro'): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('name', $district)->value('id'),
        ]);
        $user->assignRole('District Secretary');

        return $user->fresh();
    }

    /** One proposed row of the register, in the district named. */
    private function proposal(string $district = 'Kicukiro', ?FineImport $import = null): Fine
    {
        $import ??= FineImport::create([
            'user_id' => $this->citySecretary()->id, 'filename' => 'Fines.csv',
            'file_hash' => hash('sha256', uniqid('', true)),
            'rows_read' => 2, 'fines_created' => 2,
        ]);

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'ARCADE ' . fake()->unique()->numerify('###'),
            'owner' => 'UWASE CLAUDINE', 'upi' => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district' => $district, 'district_id' => District::where('name', $district)->value('id'),
        ]);

        return Fine::create([
            'import_id'    => $import->id,
            'entity_id'    => $entity->id,
            'district_id'  => District::where('name', $district)->value('id'),
            'status'       => Fine::PROPOSED,
            'proposed_by'  => $import->user_id,
            'proposed_at'  => now(),
            'amount'       => 3000000,
            'amount_paid'  => 0,
            'inspected_on' => now()->subMonth()->toDateString(),
            'reason'       => 'Occupation without permit',
        ]);
    }

    /** A proposal with its scanned letter already attached. */
    private function served(string $district = 'Kicukiro', ?FineImport $import = null): Fine
    {
        $fine = $this->proposal($district, $import);

        $fine->forceFill([
            'evidence_path' => 'fine-evidence/' . $fine->id . '.pdf',
            'evidence_name' => 'letter.pdf',
            'evidence_uploaded_at' => now(),
        ])->save();

        Storage::disk('local')->put('fine-evidence/' . $fine->id . '.pdf', 'the-letter-served');

        return $fine->fresh();
    }

    /** A letter standing in the registry, awaiting its reference. */
    private function approvedLetter(string $district = 'Kicukiro'): Document
    {
        $districtId = District::where('name', $district)->value('id');

        $inspector = User::factory()->create(['is_active' => true, 'district_id' => $districtId]);
        $inspector->assignRole('Inspector');

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'PREMISES ' . fake()->unique()->numerify('###'),
            'owner' => 'MUKAMANA CLAIRE', 'upi' => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district' => $district, 'district_id' => $districtId,
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $districtId,
            'status' => 'completed', 'compliance' => 58,
        ]);

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement',
            'inspection_id' => $inspection->id, 'status' => Document::APPROVED,
            'district_id' => $districtId, 'title' => $entity->name,
            'subject' => 'Ibisabwa', 'created_by' => $inspector->id,
        ]);

        $letter->forceFill(['approved_at' => now()->subDays(2)])->save();

        return $letter->fresh();
    }

    /* ==============================================================
       The role itself
       ============================================================== */

    public function test_the_role_is_the_city_secretarys_desk_read_one_district_wide(): void
    {
        $city     = Role::findByName('Secretary');
        $district = Role::findByName('District Secretary');

        $this->assertTrue($district->hasPermissionTo('inspection.view.district'));
        $this->assertFalse($district->hasPermissionTo('inspection.view.all'));

        /* Everything else the office does, it still does: the registry's
           four steps, the correction of an entry already standing, and
           the confirming of a fine. */
        foreach (['letter.reference', 'letter.print', 'letter.upload_scan', 'letter.dispatch',
                  'letter.amend', 'fine.confirm', 'fine.view', 'fine.appeal.record'] as $permission) {
            $this->assertTrue($district->hasPermissionTo($permission),
                "A District Secretary should hold {$permission}.");
            $this->assertTrue($city->hasPermissionTo($permission));
        }
    }

    public function test_a_district_secretary_must_be_given_a_district(): void
    {
        $admin = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $admin->assignRole('Administrator');

        $this->actingAs($admin)
            ->post(route('users.store'), [
                'name' => 'MUKASINE Jeanne', 'email' => 'jeanne@kigalicity.gov.rw',
                'role' => 'District Secretary',
            ])
            ->assertSessionHasErrors('district_id');

        $this->assertDatabaseMissing('users', ['email' => 'jeanne@kigalicity.gov.rw']);
    }

    public function test_the_city_secretary_is_never_pinned_to_a_district(): void
    {
        $admin = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $admin->assignRole('Administrator');

        $this->actingAs($admin)
            ->post(route('users.store'), [
                'name' => 'KAMANZI Eric', 'email' => 'eric@kigalicity.gov.rw',
                'role' => 'Secretary',
                'district_id' => District::where('name', 'Gasabo')->value('id'),
            ])
            ->assertRedirect(route('users.index'));

        $this->assertNull(User::where('email', 'eric@kigalicity.gov.rw')->value('district_id'));
    }

    /* ==============================================================
       The register
       ============================================================== */

    public function test_the_loading_screen_counts_only_this_districts_rows(): void
    {
        $import = FineImport::create([
            'user_id' => $this->citySecretary()->id, 'filename' => 'Fines.csv',
            'file_hash' => hash('sha256', uniqid('', true)),
            'rows_read' => 3, 'fines_created' => 3,
        ]);

        $this->proposal('Kicukiro', $import);
        $this->proposal('Kicukiro', $import);
        $this->proposal('Gasabo', $import);

        $batches = $this->actingAs($this->districtSecretary('Kicukiro'))
            ->get(route('fine.import.index'))
            ->assertOk()
            ->viewData('batches');

        $this->assertCount(1, $batches);
        $this->assertSame(2, $batches->first()->fines_count);
        $this->assertSame(2, $batches->first()->proposed_count);
    }

    public function test_a_batch_holding_nothing_of_theirs_is_not_listed(): void
    {
        $this->proposal('Gasabo');

        $batches = $this->actingAs($this->districtSecretary('Kicukiro'))
            ->get(route('fine.import.index'))
            ->assertOk()
            ->viewData('batches');

        $this->assertCount(0, $batches);
    }

    public function test_a_batch_holding_nothing_of_theirs_cannot_be_opened(): void
    {
        $fine = $this->proposal('Gasabo');

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->get(route('fine.import.show', $fine->import_id))
            ->assertNotFound();
    }

    public function test_a_batch_shows_one_districts_rows_and_totals(): void
    {
        $import = FineImport::create([
            'user_id' => $this->citySecretary()->id, 'filename' => 'Fines.csv',
            'file_hash' => hash('sha256', uniqid('', true)),
            'rows_read' => 2, 'fines_created' => 2,
        ]);

        $mine   = $this->proposal('Kicukiro', $import);
        $theirs = $this->proposal('Gasabo', $import);

        $response = $this->actingAs($this->districtSecretary('Kicukiro'))
            ->get(route('fine.import.show', $import))
            ->assertOk();

        $this->assertSame([$mine->id], $response->viewData('fines')->pluck('id')->all());
        $this->assertSame(1, $response->viewData('totals')['all']);
        $this->assertSame(1, $response->viewData('totals')['proposed']);

        /* The city's own Secretary still reads the sheet whole - the
           office that loaded it has to be able to check what it brought
           in, district by district. */
        $city = $this->actingAs($this->citySecretary())
            ->get(route('fine.import.show', $import))
            ->assertOk();

        $this->assertEqualsCanonicalizing(
            [$mine->id, $theirs->id],
            $city->viewData('fines')->pluck('id')->all()
        );
        $this->assertSame(2, $city->viewData('totals')['all']);
    }

    public function test_the_register_file_is_the_city_secretarys_to_load(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'reg') . '.csv';
        file_put_contents($path, "District,UPI\nKicukiro,1/03/03/03/000700\n");

        $this->actingAs($this->districtSecretary())
            ->post(route('fine.import.store'), [
                'file' => new UploadedFile($path, 'Fines.csv', 'text/csv', null, true),
            ])
            ->assertForbidden();

        $this->assertSame(0, FineImport::count());
    }

    public function test_the_loading_screen_offers_a_district_secretary_only_their_district(): void
    {
        $response = $this->actingAs($this->districtSecretary('Kicukiro'))
            ->get(route('fine.import.index'))
            ->assertOk();

        $this->assertFalse($response->viewData('mayLoadRegister'));
        $this->assertSame(['Kicukiro'], $response->viewData('districts'));

        $city = $this->actingAs($this->citySecretary())
            ->get(route('fine.import.index'))
            ->assertOk();

        $this->assertTrue($city->viewData('mayLoadRegister'));
        $this->assertCount(3, $city->viewData('districts'));
    }

    public function test_a_fine_cannot_be_typed_into_another_district(): void
    {
        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('fine.import.manual'), [
                'district'          => 'Gasabo',
                'upi'               => '1/03/03/03/000700',
                'owner'             => 'MUKAMANA Claire',
                'building_category' => 'CAT 4',
                'faults'            => [Fault::first()->id],
                'amount'            => '3,000,000',
                'inspection_date'   => now()->subMonth()->toDateString(),
            ])
            ->assertSessionHasErrors(['district'], null, 'manual');

        $this->assertSame(0, Fine::count());
    }

    public function test_a_fine_is_typed_into_their_own_district(): void
    {
        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('fine.import.manual'), [
                'district'          => 'Kicukiro',
                'upi'               => '1/03/03/03/000700',
                'owner'             => 'MUKAMANA Claire',
                'building_category' => 'CAT 4',
                'faults'            => [Fault::first()->id],
                'amount'            => '3,000,000',
                'inspection_date'   => now()->subMonth()->toDateString(),
            ])
            ->assertRedirect();

        $this->assertSame(1, Fine::count());
        $this->assertSame(
            District::where('name', 'Kicukiro')->value('id'),
            Fine::first()->district_id
        );
    }

    /* ==============================================================
       Confirming, and attaching the letter
       ============================================================== */

    public function test_a_fine_in_their_district_is_confirmed(): void
    {
        $fine = $this->served('Kicukiro');

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('fine.import.fine.confirm', $fine))
            ->assertRedirect();

        $this->assertSame(Fine::CONFIRMED, $fine->fresh()->status);
    }

    public function test_another_districts_fine_is_not_confirmed_by_url(): void
    {
        $fine = $this->served('Gasabo');

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('fine.import.fine.confirm', $fine))
            ->assertForbidden();

        $this->assertSame(Fine::PROPOSED, $fine->fresh()->status);
    }

    public function test_a_letter_is_not_attached_to_another_districts_fine(): void
    {
        $fine = $this->proposal('Gasabo');

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('fine.import.fine.attach', $fine), [
                'evidence' => UploadedFile::fake()->create('letter.pdf', 20, 'application/pdf'),
            ])
            ->assertForbidden();

        $this->assertNull($fine->fresh()->evidence_path);
    }

    public function test_a_letter_is_attached_to_a_fine_in_their_own_district(): void
    {
        $fine = $this->proposal('Kicukiro');

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('fine.import.fine.attach', $fine), [
                'evidence' => UploadedFile::fake()->create('letter.pdf', 20, 'application/pdf'),
            ])
            ->assertRedirect();

        $this->assertNotNull($fine->fresh()->evidence_path);
    }

    public function test_another_districts_proposal_is_not_removed_by_url(): void
    {
        $fine = $this->proposal('Gasabo');

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->delete(route('fine.import.fine.destroy', $fine))
            ->assertForbidden();

        $this->assertNotSoftDeleted($fine);
    }

    public function test_confirming_the_batch_confirms_this_districts_rows_only(): void
    {
        $import = FineImport::create([
            'user_id' => $this->citySecretary()->id, 'filename' => 'Fines.csv',
            'file_hash' => hash('sha256', uniqid('', true)),
            'rows_read' => 2, 'fines_created' => 2,
        ]);

        $mine   = $this->served('Kicukiro', $import);
        $theirs = $this->served('Gasabo', $import);

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('fine.import.confirmAll', $import))
            ->assertRedirect();

        $this->assertSame(Fine::CONFIRMED, $mine->fresh()->status);
        $this->assertSame(Fine::PROPOSED, $theirs->fresh()->status);
    }

    public function test_a_whole_register_is_not_deleted_by_one_district(): void
    {
        $fine = $this->proposal('Kicukiro');

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->delete(route('fine.import.destroy', $fine->import_id), [
                'reason'  => 'Loaded twice.',
                'confirm' => 'DELETE',
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('fine_imports', ['id' => $fine->import_id]);
    }

    public function test_the_removals_list_is_this_districts_premises(): void
    {
        $mine = $this->proposal('Kicukiro');
        $mine->forceFill(['removal_ordered' => true])->save();

        $theirs = $this->proposal('Gasabo');
        $theirs->forceFill(['removal_ordered' => true])->save();

        $fines = $this->actingAs($this->districtSecretary('Kicukiro'))
            ->get(route('fine.import.removals'))
            ->assertOk()
            ->viewData('fines');

        $this->assertSame([$mine->id], $fines->pluck('id')->all());
    }

    /* ==============================================================
       The registry desk
       ============================================================== */

    public function test_the_registry_desk_holds_one_districts_letters(): void
    {
        $mine   = $this->approvedLetter('Kicukiro');
        $theirs = $this->approvedLetter('Gasabo');

        $letters = $this->actingAs($this->districtSecretary('Kicukiro'))
            ->get(route('secretary.desk'))
            ->assertOk()
            ->viewData('letters');

        $this->assertSame([$mine->id], $letters->pluck('id')->all());

        $city = $this->actingAs($this->citySecretary())
            ->get(route('secretary.desk'))
            ->assertOk()
            ->viewData('letters');

        $this->assertEqualsCanonicalizing([$mine->id, $theirs->id], $city->pluck('id')->all());
    }

    public function test_another_districts_letter_is_not_printed_by_url(): void
    {
        $letter = $this->approvedLetter('Gasabo');

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('secretary.printed', $letter))
            ->assertForbidden();

        $this->assertNull($letter->fresh()->printed_at);
    }

    public function test_another_districts_letter_takes_no_reference(): void
    {
        $letter = $this->approvedLetter('Gasabo');
        $letter->forceFill(['printed_at' => now()])->save();

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('secretary.reference', $letter), ['serial' => 8300])
            ->assertForbidden();

        $this->assertNull($letter->fresh()->reference_number);
    }

    public function test_their_own_districts_letter_is_printed_and_referenced(): void
    {
        $letter = $this->approvedLetter('Kicukiro');

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('secretary.printed', $letter))
            ->assertRedirect();

        $this->assertNotNull($letter->fresh()->printed_at);

        $this->actingAs($this->districtSecretary('Kicukiro'))
            ->post(route('secretary.reference', $letter), ['serial' => 8300])
            ->assertRedirect();

        $this->assertNotNull($letter->fresh()->reference_number);
    }

    public function test_the_dashboard_counts_one_districts_registry(): void
    {
        $this->approvedLetter('Kicukiro');
        $this->approvedLetter('Gasabo');
        $this->approvedLetter('Gasabo');

        $counts = $this->actingAs($this->districtSecretary('Kicukiro'))
            ->get(route('dashboard'))
            ->assertOk()
            ->viewData('counts');

        $this->assertSame(1, $counts->sum());

        $city = $this->actingAs($this->citySecretary())
            ->get(route('dashboard'))
            ->assertOk()
            ->viewData('counts');

        $this->assertSame(3, $city->sum());
    }
}
