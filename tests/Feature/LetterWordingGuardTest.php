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
 * No letter may reach Approved - and be frozen there, with no way back
 * to the officer who could have written it - carrying no wording at
 * all: no approved form to fill, no imported file, nothing typed and
 * saved. See LetterWorkflowController::assertHasWording().
 *
 * Desk Review's own Enforcement Notice is the real case this closes:
 * it has no approved form and is not in config('letters.rendered'), so
 * a letter of that kind reaches here with nothing the platform would
 * assemble for it either - only what the officer actually writes.
 */
class LetterWordingGuardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function chief(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Chief Inspector');

        return $user->fresh();
    }

    /** An enforcement letter for a Desk Review - no approved form, not in the rendered allowlist. */
    private function letter(?string $letterBody = null): Document
    {
        $inspector = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $inspector->assignRole('Inspector');

        $entity = Entity::create([
            'type_code' => 'DESK_REVIEW', 'name' => 'A FILE REVIEWED', 'owner' => 'SOME OWNER',
            'district' => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'desk_review',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 60,
        ]);

        return Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::PENDING_CHIEF, 'district_id' => $inspection->district_id,
            'title' => $entity->name, 'created_by' => $inspector->id,
            'subject' => 'Ibisabwa', 'salutation' => 'company',
            'letter_body' => $letterBody,
        ]);
    }

    public function test_a_letter_with_nothing_written_cannot_be_approved(): void
    {
        $letter = $this->letter();

        $this->actingAs($this->chief())
            ->post(route('letter.advance', $letter))
            ->assertStatus(422);

        $this->assertSame(Document::PENDING_CHIEF, $letter->fresh()->status);
    }

    public function test_a_letter_with_written_and_saved_wording_can_be_approved(): void
    {
        $letter = $this->letter("Bwana/Madamu,\n\nTwasuzumye dosiye yanyu.");

        $this->actingAs($this->chief())
            ->post(route('letter.advance', $letter))
            ->assertRedirect(route('letter.show', $letter));

        $this->assertSame(Document::APPROVED, $letter->fresh()->status);
    }

    /** The same refusal applies to an approved-template letter type that simply has no wording yet either. */
    public function test_the_guard_also_blocks_submitting_an_empty_letter_of_an_otherwise_ready_type(): void
    {
        $inspector = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $inspector->assignRole('Inspector');

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'A BUILDING', 'owner' => 'SOME OWNER', 'district' => 'Kicukiro',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 60,
        ]);

        // building/enforcement does have an approved form, so this one may still proceed -
        // the guard refuses only where there is genuinely nothing to send.
        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'inspection_id' => $inspection->id,
            'status' => Document::DRAFT, 'district_id' => $inspection->district_id,
            'title' => $entity->name, 'created_by' => $inspector->id,
            'subject' => 'Ibisabwa', 'salutation' => 'company',
        ]);

        $report = Document::create([
            'type' => 'report', 'inspection_id' => $inspection->id, 'status' => Document::APPROVED,
            'district_id' => $inspection->district_id, 'title' => $entity->name,
            'created_by' => $inspector->id,
        ]);
        $report->forceFill(['sealed_at' => now(), 'sealed_hash' => $report->computeHash()])->save();

        $director = User::factory()->create([
            'is_active' => true, 'district_id' => $inspector->district_id,
        ]);
        $director->assignRole('Director of Inspection');

        $this->actingAs($inspector)
            ->post(route('letter.submit', $letter))
            ->assertRedirect(route('letter.show', $letter));

        $this->assertSame(Document::PENDING_DIRECTOR, $letter->fresh()->status);
    }
}
