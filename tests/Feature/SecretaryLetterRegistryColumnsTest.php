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

    public function test_to_print_shows_the_premises_and_keeps_its_actions(): void
    {
        $letter = $this->letterFor('TO PRINT PLACE', [], ['approved_at' => now()]);

        $this->actingAs($this->secretary())->get(route('secretary.desk'))
            ->assertOk()
            ->assertSee('OWNER OF TO PRINT PLACE')
            ->assertSee($letter->inspection->entity->upi)
            ->assertSee('Gahanga')
            ->assertSee(route('letter.show', $letter), false)
            ->assertSee('Mark Printed');
    }

    /**
     * Desk Review has no approved Enforcement Notice form. The "To
     * print" row's own Download link used to go straight to
     * letter.docx - the approved-template-only route - which refused
     * every such letter with a 422 before the Secretary ever reached
     * the ordinary Word export that actually works for one. See
     * LetterTemplateController::download() and LetterController::word().
     */
    public function test_the_download_link_works_for_a_type_with_no_approved_form(): void
    {
        $inspector = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $inspector->assignRole('Inspector');

        $entity = Entity::create([
            'type_code' => 'DESK_REVIEW', 'name' => 'A FILE REVIEWED', 'owner' => 'SOME OWNER',
            'district' => 'Kicukiro', 'sector' => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'desk_review',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 60,
        ]);

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::APPROVED, 'district_id' => $inspection->district_id,
            'title' => $entity->name, 'created_by' => $inspector->id, 'approved_at' => now(),
            'subject' => 'Ibisabwa', 'salutation' => 'company',
            /* Desk Review's Enforcement Notice is not in config('letters.
               rendered'), so the platform refuses to serve its own
               machine-assembled clauses as if they were approved wording
               for this combination - the officer has to have actually
               written and saved something first, which is the realistic
               case by the time a letter reaches the Secretary at all. */
            'letter_body' => "Bwana/Madamu,\n\nTwasuzumye dosiye yanyu.",
        ]);

        $html = $this->actingAs($this->secretary())->get(route('secretary.desk'))
            ->assertOk()->getContent();

        $this->assertStringContainsString(route('letter.word', $letter), $html);
        $this->assertStringNotContainsString(route('letter.docx', $letter), $html);

        $this->actingAs($this->secretary())
            ->get(route('letter.word', $letter))
            ->assertOk();
    }

    public function test_awaiting_reference_shows_the_premises_and_keeps_its_actions(): void
    {
        $letter = $this->letterFor('AWAITING REFERENCE PLACE', [], ['approved_at' => now(), 'printed_at' => now()]);

        $this->actingAs($this->secretary())->get(route('secretary.desk'))
            ->assertOk()
            ->assertSee('OWNER OF AWAITING REFERENCE PLACE')
            ->assertSee($letter->inspection->entity->upi)
            ->assertSee('Record') // the reference-recording button
            ->assertSee(route('letter.show', $letter), false);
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

    /* ==============================================================
       Print, then reference, then sign & stamp, then scan, then dispatch
       ============================================================== */

    public function test_printing_is_offered_before_any_reference_exists(): void
    {
        $letter = $this->letterFor('UNPRINTED PLACE', [], ['approved_at' => now()]);

        $this->actingAs($this->secretary())
            ->post(route('secretary.printed', $letter))
            ->assertRedirect();

        $this->assertNotNull($letter->fresh()->printed_at);
        $this->assertNull($letter->fresh()->reference_number);
    }

    public function test_a_reference_cannot_be_recorded_before_the_letter_is_printed(): void
    {
        $letter = $this->letterFor('NOT YET PRINTED', [], ['approved_at' => now()]);

        $this->actingAs($this->secretary())
            ->post(route('secretary.reference', $letter), ['serial' => 1])
            ->assertStatus(422);

        $this->assertNull($letter->fresh()->reference_number);
    }

    public function test_a_reference_can_be_recorded_once_printed(): void
    {
        $letter = $this->letterFor('PRINTED AND READY', [], ['approved_at' => now(), 'printed_at' => now()]);

        $this->actingAs($this->secretary())
            ->post(route('secretary.reference', $letter), ['serial' => 777])
            ->assertRedirect();

        $this->assertNotNull($letter->fresh()->reference_number);
    }

    public function test_a_scan_cannot_be_uploaded_before_a_reference_is_recorded(): void
    {
        $letter = $this->letterFor('PRINTED NO REFERENCE', [], ['approved_at' => now(), 'printed_at' => now()]);

        $this->actingAs($this->secretary())
            ->post(route('secretary.scan', $letter), [
                'scan' => \Illuminate\Http\UploadedFile::fake()->create('signed.pdf', 100, 'application/pdf'),
            ])
            ->assertStatus(422);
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

    public function test_the_registry_can_be_filtered_by_owner_and_district(): void
    {
        $this->letterFor('KEPT PLACE', [], ['approved_at' => now()])
            ->inspection->entity->update(['owner' => 'MUKIZA JEAN', 'district' => 'Gasabo']);
        $this->letterFor('DROPPED PLACE', [], ['approved_at' => now()])
            ->inspection->entity->update(['owner' => 'NIYONSENGA PAUL', 'district' => 'Kicukiro']);

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.desk', ['q' => 'Mukiza']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('KEPT PLACE', $html);
        $this->assertStringNotContainsString('DROPPED PLACE', $html);

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.desk', ['district' => 'Gasabo']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('KEPT PLACE', $html);
        $this->assertStringNotContainsString('DROPPED PLACE', $html);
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
            // The per-row "Open" link to the letter itself. The page's
            // own button into the registry is now labelled "Registry",
            // so there is no longer any "Open" on this screen at all.
            ->assertDontSee('btn-ghost btn-sm">Open<', false);
    }
}
