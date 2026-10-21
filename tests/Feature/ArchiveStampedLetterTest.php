<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A letter that has been scanned and stamped but not yet dispatched
 * belongs in the Archive's "stamped" bucket - not nowhere.
 *
 * issued_at is set as soon as a registry reference is assigned (see
 * SecretaryController::assignReference() or similar, around line 219),
 * well before the scan is even uploaded. The "stamped" bucket used to
 * also require issued_at to be null, which no letter past that point
 * ever satisfies again - so a stamped-but-undispatched letter fell out
 * of every bucket at once. See ArchiveController::index().
 */
class ArchiveStampedLetterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /** Creates/references the letter - no permission needed for that, it's direct DB setup. */
    private function officer(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Secretary');

        return $user->fresh();
    }

    /** Views the archive - needs inspection.view.own, which Secretary does not hold. */
    private function viewer(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Chief Inspector');

        return $user->fresh();
    }

    /** A letter referenced and scanned, but never dispatched. */
    private function stampedLetter(User $officer): Document
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'owner'     => 'TEST OWNER',
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'status'          => 'completed',
            'compliance'      => 54,
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
        ]);

        $letter = Document::create([
            'type'          => 'letter',
            'letter_type'   => 'fine',
            'inspection_id' => $inspection->id,
            'status'        => Document::APPROVED,
            'title'         => $entity->name,
            'subject'       => 'Ihazabu',
            'created_by'    => $officer->id,
        ]);

        return $letter->forceFill([
            'scan_path'        => 'letters/' . $letter->id . '/scan.pdf',
            'serial'           => 1,
            'reference_number' => '1/REG/26',
            'referenced_at'    => now(),
            'referenced_by'    => $officer->id,
            /* Set at reference-assignment, exactly as the real
               controller action does - this is the crux of the bug. */
            'issued_at'        => now(),
        ])->fresh();
    }

    public function test_a_scanned_undispatched_letter_is_counted_as_stamped(): void
    {
        $officer = $this->officer();
        $this->stampedLetter($officer);

        $this->actingAs($this->viewer())
            ->get(route('archive.index', ['summary' => 1]))
            ->assertOk()
            ->assertSee('<span class="s-count">1</span>', false);
    }

    public function test_a_scanned_undispatched_letter_appears_in_the_stamped_list(): void
    {
        $officer = $this->officer();
        $letter = $this->stampedLetter($officer);

        $this->actingAs($this->viewer())
            ->get(route('archive.index', ['pane' => 'letters', 'letter_status' => 'stamped']))
            ->assertOk()
            ->assertSee($letter->reference_number);
    }

    /** It must not also appear under "signed" or "issued" - one letter, one bucket. */
    public function test_a_stamped_letter_does_not_also_appear_as_signed_or_issued(): void
    {
        $officer = $this->officer();
        $letter = $this->stampedLetter($officer);

        $this->actingAs($this->viewer())
            ->get(route('archive.index', ['pane' => 'letters', 'letter_status' => 'signed']))
            ->assertOk()
            ->assertDontSee($letter->reference_number);

        $this->actingAs($this->viewer())
            ->get(route('archive.index', ['pane' => 'letters', 'letter_status' => 'issued']))
            ->assertOk()
            ->assertDontSee($letter->reference_number);
    }

    /** Once dispatched, it moves to "issued" and leaves "stamped". */
    public function test_a_dispatched_letter_moves_from_stamped_to_issued(): void
    {
        $officer = $this->officer();
        $letter = $this->stampedLetter($officer);

        $letter->forceFill([
            'status'        => Document::ISSUED,
            'dispatched_at' => now(),
            'dispatched_to' => 'owner@example.com',
        ])->save();

        $this->actingAs($this->viewer())
            ->get(route('archive.index', ['pane' => 'letters', 'letter_status' => 'stamped']))
            ->assertOk()
            ->assertDontSee($letter->reference_number);

        $this->actingAs($this->viewer())
            ->get(route('archive.index', ['pane' => 'letters', 'letter_status' => 'issued']))
            ->assertOk()
            ->assertSee($letter->reference_number);
    }
}
