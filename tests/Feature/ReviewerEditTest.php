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
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The reviewer holding a letter may correct it where it stands.
 *
 * A letter was editable by its drafter and by nobody else, and only while
 * it was a draft or had been returned. So a Director who found a wrong
 * deadline had one move available: send the whole letter back down the
 * chain, wait for the inspector to retype one line, and wait for it to
 * climb again - for a correction they were about to sign off anyway.
 *
 * Returning it is still there, and is still the right move where the fault
 * is the inspector's to answer for. This is for the small corrections that
 * do not need the journey.
 *
 * Who holds it is read off the transition table rather than listed again,
 * so there is one statement of who may act at each stage.
 */
class ReviewerEditTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
    }

    /* ==============================================================
       Each reviewer, at their own stage
       ============================================================== */

    /** The Director, while it is with the Director. */
    public function test_the_director_may_edit_a_letter_waiting_on_them(): void
    {
        $letter = $this->letter(Document::PENDING_DIRECTOR);

        $this->assertTrue($letter->mayBeEditedBy($this->reviewer('Director of Inspection')));
    }

    /** The Senior Inspector, while it is with the Senior Inspector. */
    public function test_the_senior_inspector_may_edit_at_their_stage(): void
    {
        $letter = $this->letter(Document::PENDING_SENIOR);

        $this->assertTrue($letter->mayBeEditedBy($this->reviewer('Senior Inspector')));
    }

    /** And the Chief, while it awaits signature. */
    public function test_the_chief_inspector_may_edit_before_signing(): void
    {
        $letter = $this->letter(Document::PENDING_CHIEF);

        $this->assertTrue($letter->mayBeEditedBy($this->reviewer('Chief Inspector')));
    }

    /**
     * But not at a stage that is not theirs.
     *
     * A letter with the Senior Inspector is not the Director's to change:
     * they have already passed it on, and a document edited behind the
     * person currently reading it is how two people come to approve two
     * different letters.
     */
    public function test_a_reviewer_may_not_edit_at_somebody_else_s_stage(): void
    {
        $letter = $this->letter(Document::PENDING_SENIOR);

        $this->assertFalse($letter->mayBeEditedBy($this->reviewer('Director of Inspection')));
    }

    /** Nor in a district they do not cover. */
    public function test_a_reviewer_from_another_district_may_not_edit(): void
    {
        $letter = $this->letter(Document::PENDING_DIRECTOR);

        $this->assertFalse(
            $letter->mayBeEditedBy($this->reviewer('Director of Inspection', 'GASABO'))
        );
    }

    /* ==============================================================
       And nobody once it is signed
       ============================================================== */

    /**
     * An approved or issued letter is nobody's to change.
     *
     * A signature that does not fix the content is not a signature.
     */
    public function test_a_signed_letter_cannot_be_edited_by_anybody(): void
    {
        foreach ([Document::APPROVED, Document::ISSUED] as $status) {
            $letter = $this->letter($status);

            foreach (['Director of Inspection', 'Senior Inspector', 'Chief Inspector'] as $role) {
                $this->assertFalse($letter->mayBeEditedBy($this->reviewer($role)),
                    "a {$status} letter must not be editable by the {$role}");
            }
        }
    }

    /* ==============================================================
       Through the route an officer actually uses
       ============================================================== */

    /** The Director opens the form and saves a correction. */
    public function test_the_director_can_open_and_save_the_letter(): void
    {
        $letter   = $this->letter(Document::PENDING_DIRECTOR);
        $director = $this->reviewer('Director of Inspection');

        $this->actingAs($director)
            ->get(route('letter.edit', $letter))
            ->assertOk();

        $this->actingAs($director)
            ->put(route('letter.update', $letter), [
                'letter_type'   => $letter->letter_type,
                'subject'       => $letter->subject,
                'salutation'    => $letter->salutation,
                'deadline_days' => 45,
                'letter_body'   => 'Igika cyakosowe n' . "'" . 'Umuyobozi.',
            ])
            ->assertRedirect(route('letter.show', $letter));

        $letter->refresh();

        $this->assertSame(45, (int) $letter->deadline_days);
        $this->assertStringContainsString('cyakosowe', (string) $letter->letter_body);

        /* Corrected where it stands: still with the Director, not sent
           back down the chain for one line. */
        $this->assertSame(Document::PENDING_DIRECTOR, $letter->status);
    }

    /** And the Edit button is offered to them. */
    public function test_the_edit_button_is_offered_to_the_reviewer(): void
    {
        $letter   = $this->letter(Document::PENDING_DIRECTOR);
        $director = $this->reviewer('Director of Inspection');

        $this->actingAs($director)
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee(route('letter.edit', $letter), false);
    }

    /** An officer at the wrong stage is refused by the route too. */
    public function test_the_route_refuses_a_reviewer_at_the_wrong_stage(): void
    {
        $letter = $this->letter(Document::PENDING_SENIOR);

        $this->actingAs($this->reviewer('Director of Inspection'))
            ->get(route('letter.edit', $letter))
            ->assertStatus(422);
    }

    /* ==============================================================
       The report the letter rests on
       ============================================================== */

    /** Both screens link to the report as a PDF. */
    public function test_the_letter_links_to_its_report_as_a_pdf(): void
    {
        $letter = $this->letter(Document::PENDING_DIRECTOR);
        $pdf    = route('inspection.preview', $letter->inspection_id);

        foreach ([route('letter.show', $letter), route('letter.review', $letter)] as $url) {
            $this->actingAs($this->reviewer('Director of Inspection'))
                ->get($url)->assertOk()->assertSee($pdf, false);
        }
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function reviewer(string $role, string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'name'        => $role . ' ' . fake()->unique()->numberBetween(1, 9999),
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function letter(string $status): Document
    {
        $inspector = User::factory()->create([
            'name'        => 'UWIKUNDA Idesbald ' . fake()->unique()->numberBetween(1, 9999),
            'is_active'   => true,
            'position'    => 'Inspector',
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $inspector->assignRole('Inspector');
        $inspector = $inspector->fresh();

        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'owner'     => 'MURERWA ANNET',
            'telephone' => '0788123456',
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => 'completed',
            'compliance'      => 61,
            'recommendations' => 'Shyira ahagaragara icyapa.',
        ]);

        $inspection->team()->create([
            'user_id' => $inspector->id,
            'name'    => $inspector->name,
            'is_lead' => true,
        ]);

        return Document::create([
            'type'          => 'letter',
            'letter_type'   => 'enforcement',
            'inspection_id' => $inspection->id,
            'status'        => $status,
            'district_id'   => $inspection->district_id,
            'title'         => $entity->name,
            'subject'       => 'Ibisabwa nyuma y' . "'" . 'ubugenzuzi bwakozwe',
            'salutation'    => 'company',
            'deadline_days' => 30,
            'created_by'    => $inspector->id,
        ])->fresh();
    }
}
