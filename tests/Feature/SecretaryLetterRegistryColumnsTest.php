<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Letter Registry names the premises behind every letter - Owner,
 * UPI, Entity name, Location - alongside whichever actions that
 * letter's own step still offers: adding a reference, viewing it, and
 * recording what was done. See SecretaryController::desk() and
 * resources/views/secretary/desk.blade.php.
 */
class SecretaryLetterRegistryColumnsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function secretary(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Secretary');

        return $user->fresh();
    }

    /**
     * printed_at, dispatched_at, dispatched_to, approved_at and
     * scan_path are deliberately not mass-assignable - the workflow
     * controllers set them with forceFill(), one step at a time, so a
     * stray field in a form can never fast-forward a letter past a
     * step it has not actually been through. A fixture building a
     * letter already at a given step has to set them the same way.
     */
    private function letterFor(string $name, array $fillable = [], array $guarded = []): Document
    {
        $inspector = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $inspector->assignRole('Inspector');

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => $name,
            'owner' => 'OWNER OF ' . $name, 'upi' => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district' => 'Kicukiro', 'sector' => 'Gahanga', 'cell' => 'Karembure',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 60,
        ]);

        $letter = Document::create(array_merge([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::APPROVED, 'district_id' => $inspection->district_id,
            'title' => $entity->name, 'created_by' => $inspector->id,
        ], $fillable));

        if ($guarded) {
            $letter->forceFill($guarded)->save();
        }

        return $letter->fresh();
    }

    public function test_awaiting_reference_shows_the_premises_and_keeps_its_actions(): void
    {
        $letter = $this->letterFor('AWAITING REFERENCE PLACE', [], ['approved_at' => now()]);

        $this->actingAs($this->secretary())->get(route('secretary.desk'))
            ->assertOk()
            ->assertSee('OWNER OF AWAITING REFERENCE PLACE')
            ->assertSee($letter->inspection->entity->upi)
            ->assertSee('Gahanga')
            ->assertSee('Record') // the reference-recording button
            ->assertSee(route('letter.show', $letter), false);
    }

    public function test_to_print_shows_the_premises_and_keeps_its_actions(): void
    {
        $letter = $this->letterFor('TO PRINT PLACE', ['reference_number' => '1/07.01.14/26']);

        $this->actingAs($this->secretary())->get(route('secretary.desk'))
            ->assertOk()
            ->assertSee('OWNER OF TO PRINT PLACE')
            ->assertSee($letter->inspection->entity->upi)
            ->assertSee(route('letter.show', $letter), false)
            ->assertSee('Mark Printed');
    }

    public function test_to_scan_shows_the_premises_and_keeps_its_actions(): void
    {
        $letter = $this->letterFor('TO SCAN PLACE',
            ['reference_number' => '2/07.01.14/26'],
            ['printed_at' => now()]
        );

        $this->actingAs($this->secretary())->get(route('secretary.desk'))
            ->assertOk()
            ->assertSee('OWNER OF TO SCAN PLACE')
            ->assertSee($letter->inspection->entity->upi)
            ->assertSee(route('letter.show', $letter), false)
            ->assertSee('Upload');
    }

    public function test_to_dispatch_shows_the_premises_and_keeps_its_actions(): void
    {
        $letter = $this->letterFor('TO DISPATCH PLACE',
            ['reference_number' => '3/07.01.14/26'],
            ['printed_at' => now(), 'scan_path' => 'letters/fake/' . uniqid() . '.pdf']
        );

        $this->actingAs($this->secretary())->get(route('secretary.desk'))
            ->assertOk()
            ->assertSee('OWNER OF TO DISPATCH PLACE')
            ->assertSee($letter->inspection->entity->upi)
            ->assertSee(route('letter.show', $letter), false)
            ->assertSee('Dispatch');
    }

    /**
     * Once issued, a reference opens the stamped copy directly - the
     * proof the letter was actually sent - not the working page behind
     * it, and there is no separate "Open" button to the latter either.
     */
    public function test_issued_opens_the_stamped_copy_directly_and_nothing_else(): void
    {
        $letter = $this->letterFor('ISSUED PLACE',
            ['status' => Document::ISSUED, 'reference_number' => '4/07.01.14/26'],
            [
                'printed_at' => now(), 'dispatched_at' => now(), 'dispatched_to' => 'owner@example.com',
                'scan_path' => 'letters/fake/' . uniqid() . '.pdf',
            ]
        );

        $this->actingAs($this->secretary())->get(route('secretary.desk'))
            ->assertOk()
            ->assertSee('OWNER OF ISSUED PLACE')
            ->assertSee($letter->inspection->entity->upi)
            ->assertSee(route('letter.scan', $letter), false)
            ->assertDontSee('href="' . route('letter.show', $letter) . '"', false)
            ->assertDontSee('Open');
    }

    /** The dashboard's own "Recently issued" list follows the same rule. */
    public function test_the_dashboards_recently_issued_list_opens_the_scan_directly(): void
    {
        $letter = $this->letterFor('DASHBOARD ISSUED PLACE',
            ['status' => Document::ISSUED, 'reference_number' => '5/07.01.14/26'],
            [
                'printed_at' => now(), 'dispatched_at' => now(), 'dispatched_to' => 'owner@example.com',
                'scan_path' => 'letters/fake/' . uniqid() . '.pdf',
            ]
        );

        $this->actingAs($this->secretary())->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('letter.scan', $letter), false)
            ->assertDontSee('href="' . route('letter.show', $letter) . '"', false)
            // "Open the Registry" is a different, legitimate button on this
            // page - only the per-row "Open" link to the letter itself
            // is gone.
            ->assertDontSee('btn-ghost btn-sm">Open<', false);
    }
}
