<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\LetterAmendment;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Correcting a registry entry that is already standing.
 *
 * The reference is typed by hand off a paper book kept outside this
 * platform, and the signed copy is whatever was put on the scanner, so
 * both can be wrong - and the error is usually found after the letter
 * has gone out, which is exactly when the ordinary steps have closed.
 *
 * So both can be corrected, and neither quietly: it takes letter.amend,
 * it takes a written reason, the old value is kept, and a replaced scan
 * is displaced rather than destroyed. See the "Correcting an entry that
 * is already standing" block in SecretaryController.
 */
class RegistryCorrectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');
        Storage::fake('public');
    }

    private function secretary(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Secretary');

        return $user->fresh();
    }

    /** An officer with every field permission and none of the registry's. */
    private function inspector(?string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    /**
     * A letter already dispatched - referenced, signed, scanned and sent.
     *
     * printed_at, scan_path and dispatched_at are deliberately not
     * mass-assignable, so a fixture standing at this point has to set
     * them with forceFill() exactly as the controllers do.
     */
    private function dispatched(int $serial = 8300, array $overrides = []): Document
    {
        $inspector = $this->inspector();

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => 'KIMIHURURA ARCADE',
            'owner' => 'UWASE CLAUDINE', 'upi' => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district' => 'Kicukiro', 'sector' => 'Gahanga', 'cell' => 'Karembure',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 58,
        ]);

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement',
            'inspection_id' => $inspection->id, 'status' => Document::ISSUED,
            'district_id' => $inspection->district_id, 'title' => $entity->name,
            'subject' => 'Ibisabwa', 'created_by' => $inspector->id,
            'reference_number' => $serial . '/07.01.14/' . now()->format('y'),
            'serial' => $serial,
        ]);

        $letter->forceFill(array_merge([
            'approved_at'    => now()->subDays(3),
            'printed_at'     => now()->subDays(3),
            'referenced_at'  => now()->subDays(2),
            'issued_at'      => now()->subDays(2),
            'scan_path'      => 'letters/' . $letter->id . '/signed.pdf',
            'dispatched_at'  => now()->subDay(),
            'dispatched_to'  => 'owner@example.com',
        ], $overrides))->save();

        Storage::disk('local')->put('letters/' . $letter->id . '/signed.pdf', 'the-copy-that-was-served');

        return $letter->fresh();
    }

    /* ==============================================================
       Correcting the reference
       ============================================================== */

    public function test_a_secretary_can_correct_a_reference_after_dispatch(): void
    {
        $letter = $this->dispatched();
        $year   = now()->format('y');

        $this->actingAs($this->secretary())
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => 8301,
                'reason' => 'The registry book reads 8301; 8300 went on another unit\'s letter.',
            ])
            ->assertRedirect();

        $letter->refresh();

        $this->assertSame('8301/07.01.14/' . $year, $letter->reference_number);
        $this->assertSame(8301, (int) $letter->serial);
    }

    public function test_the_correction_is_kept_with_its_reason_and_its_author(): void
    {
        $letter    = $this->dispatched();
        $secretary = $this->secretary();
        $was       = $letter->reference_number;

        $this->actingAs($secretary)
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => 8302,
                'reason' => 'Transposed digits when the number was first recorded.',
            ])
            ->assertRedirect();

        $amendment = LetterAmendment::where('document_id', $letter->id)->sole();

        $this->assertSame(LetterAmendment::REFERENCE, $amendment->field);
        $this->assertSame($was, $amendment->old_value);
        $this->assertSame('8302/07.01.14/' . now()->format('y'), $amendment->new_value);
        $this->assertSame('Transposed digits when the number was first recorded.', $amendment->reason);
        $this->assertSame($secretary->id, $amendment->actor_id);
        $this->assertSame('Secretary', $amendment->actor_role);
        $this->assertNotNull($amendment->ip_address);
    }

    /** The reason is the whole price of the correction, so it is not optional. */
    public function test_a_reference_cannot_be_corrected_without_a_reason(): void
    {
        $letter = $this->dispatched();
        $was    = $letter->reference_number;

        $this->actingAs($this->secretary())
            ->put(route('secretary.reference.amend', $letter), ['serial' => 8303])
            ->assertSessionHasErrors('reason', null, 'letter' . $letter->id);

        $this->assertSame($was, $letter->fresh()->reference_number);
        $this->assertSame(0, LetterAmendment::count());
    }

    /** A keystroke is not a reason. */
    public function test_a_one_word_reason_is_refused(): void
    {
        $letter = $this->dispatched();

        $this->actingAs($this->secretary())
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => 8304, 'reason' => 'wrong',
            ])
            ->assertSessionHasErrors('reason', null, 'letter' . $letter->id);

        $this->assertSame(0, LetterAmendment::count());
    }

    /**
     * The corrected number is checked against the registry exactly as a
     * first recording is - a correction must not be a way round the one
     * rule the registry has.
     */
    public function test_a_number_already_used_this_year_is_refused(): void
    {
        $taken  = $this->dispatched(8350);
        $letter = $this->dispatched(8300);

        $this->actingAs($this->secretary())
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => $taken->serial,
                'reason' => 'Believed the two letters shared a number, which they do not.',
            ])
            ->assertSessionHasErrors('serial', null, 'letter' . $letter->id);

        $this->assertSame(8300, (int) $letter->fresh()->serial);
    }

    /**
     * A resubmitted form must not manufacture a correction that changed
     * nothing but sits in the trail as though it had.
     */
    public function test_correcting_a_reference_to_the_number_it_already_carries_is_refused(): void
    {
        $letter = $this->dispatched();

        $this->actingAs($this->secretary())
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => 8300,
                'reason' => 'Checked the book again and the number is right after all.',
            ])
            ->assertSessionHasErrors('serial', null, 'letter' . $letter->id);

        $this->assertSame(0, LetterAmendment::count());
    }

    /**
     * A letter referenced in one year and corrected in the next keeps the
     * year the number was taken from the book. Moving it into the new
     * year's series would put on it a number that book never issued.
     */
    public function test_the_correction_keeps_the_year_the_number_was_taken(): void
    {
        $letter = $this->dispatched(8300, [
            'referenced_at' => now()->subYear(),
            'issued_at'     => now()->subYear(),
        ]);
        $letter->forceFill(['reference_number' => '8300/07.01.14/' . now()->subYear()->format('y')])->save();

        $this->actingAs($this->secretary())
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => 8305,
                'reason' => 'Last year\'s entry was recorded against the wrong number.',
            ])
            ->assertRedirect();

        $this->assertSame(
            '8305/07.01.14/' . now()->subYear()->format('y'),
            $letter->fresh()->reference_number
        );
    }

    /* ==============================================================
       What the corrected reference carries with it
       ============================================================== */

    public function test_a_case_opened_on_this_letter_follows_the_correction(): void
    {
        $letter = $this->dispatched();
        $was    = $letter->reference_number;

        /* As assignReference() leaves them: the case was opened on this
           letter's own reference, and the fine was stamped with it. */
        $letter->forceFill(['case_reference' => $was])->save();
        $letter->inspection->forceFill(['case_reference' => $was])->save();

        $fine = Fine::create([
            'inspection_id' => $letter->inspection_id,
            'entity_id'     => $letter->inspection->entity_id,
            'district_id'   => $letter->district_id,
            'status'        => Fine::CONFIRMED,
            'amount'        => 300000,
            'reason'        => 'Unsafe wiring',
            'case_reference' => $was,
            'reference'      => $was . '/07.01.14/' . now()->format('y'),
            'proposed_by'    => $letter->created_by,
            'proposed_at'    => now(),
        ]);

        $this->actingAs($this->secretary())
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => 8306,
                'reason' => 'The number recorded belonged to a letter from another sector.',
            ])
            ->assertRedirect();

        $now = '8306/07.01.14/' . now()->format('y');

        $this->assertSame($now, $letter->fresh()->case_reference);
        $this->assertSame($now, $letter->inspection->fresh()->case_reference);
        $this->assertSame($now, $fine->fresh()->case_reference);
        $this->assertSame($now . '/07.01.14/' . now()->format('y'), $fine->fresh()->reference);
    }

    /** A case reference carried over from earlier correspondence is not this letter's to rewrite. */
    public function test_a_case_this_letter_did_not_open_is_left_alone(): void
    {
        $letter = $this->dispatched();

        $letter->forceFill(['case_reference' => '7001/07.01.14/24'])->save();
        $letter->inspection->forceFill(['case_reference' => '7001/07.01.14/24'])->save();

        $this->actingAs($this->secretary())
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => 8307,
                'reason' => 'The letter\'s own number was mistyped; the case is unaffected.',
            ])
            ->assertRedirect();

        $this->assertSame('7001/07.01.14/24', $letter->fresh()->case_reference);
        $this->assertSame('7001/07.01.14/24', $letter->inspection->fresh()->case_reference);
    }

    /* ==============================================================
       Replacing the signed copy
       ============================================================== */

    public function test_a_secretary_can_replace_the_signed_copy_after_dispatch(): void
    {
        $letter = $this->dispatched();
        $was    = $letter->scan_path;

        $this->actingAs($this->secretary())
            ->put(route('secretary.scan.replace', $letter), [
                'scan'   => UploadedFile::fake()->create('restamped.pdf', 120, 'application/pdf'),
                'reason' => 'The page uploaded was the annex, not the signed letter itself.',
            ])
            ->assertRedirect();

        $letter->refresh();

        $this->assertNotSame($was, $letter->scan_path);
        Storage::disk('local')->assertExists($letter->scan_path);
    }

    /**
     * The copy that was on file when the letter went out is what was
     * served on the owner. A replacement displaces it; it must not
     * destroy it.
     */
    public function test_the_copy_that_was_replaced_is_kept_and_still_served(): void
    {
        $letter = $this->dispatched();
        $was    = $letter->scan_path;

        $this->actingAs($this->secretary())
            ->put(route('secretary.scan.replace', $letter), [
                'scan'   => UploadedFile::fake()->create('restamped.pdf', 120, 'application/pdf'),
                'reason' => 'The first scan was unreadable where the stamp falls.',
            ])
            ->assertRedirect();

        $amendment = LetterAmendment::where('document_id', $letter->id)->sole();

        $this->assertSame(LetterAmendment::SCAN, $amendment->field);
        $this->assertSame($was, $amendment->superseded_path);
        Storage::disk('local')->assertExists($was);

        $this->actingAs($this->secretary())
            ->get(route('secretary.amendment.scan', $amendment))
            ->assertOk();
    }

    public function test_a_signed_copy_cannot_be_replaced_without_a_reason(): void
    {
        $letter = $this->dispatched();
        $was    = $letter->scan_path;

        $this->actingAs($this->secretary())
            ->put(route('secretary.scan.replace', $letter), [
                'scan' => UploadedFile::fake()->create('restamped.pdf', 120, 'application/pdf'),
            ])
            ->assertSessionHasErrors('reason', null, 'letter' . $letter->id);

        $this->assertSame($was, $letter->fresh()->scan_path);
        $this->assertSame(0, LetterAmendment::count());
    }

    public function test_there_is_nothing_to_replace_where_no_copy_was_ever_uploaded(): void
    {
        $letter = $this->dispatched();
        $letter->forceFill(['scan_path' => null])->save();

        $this->actingAs($this->secretary())
            ->put(route('secretary.scan.replace', $letter), [
                'scan'   => UploadedFile::fake()->create('signed.pdf', 120, 'application/pdf'),
                'reason' => 'Uploading the signed copy for the first time.',
            ])
            ->assertStatus(422);
    }

    /* ==============================================================
       Who may correct, and who may read a displaced copy
       ============================================================== */

    public function test_an_officer_without_the_permission_cannot_correct_a_reference(): void
    {
        $letter = $this->dispatched();

        $this->actingAs($this->inspector())
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => 8308, 'reason' => 'Trying it on from the field.',
            ])
            ->assertForbidden();

        $this->assertSame(8300, (int) $letter->fresh()->serial);
    }

    public function test_an_officer_without_the_permission_cannot_replace_a_signed_copy(): void
    {
        $letter = $this->dispatched();

        $this->actingAs($this->inspector())
            ->put(route('secretary.scan.replace', $letter), [
                'scan'   => UploadedFile::fake()->create('other.pdf', 120, 'application/pdf'),
                'reason' => 'Trying it on from the field.',
            ])
            ->assertForbidden();
    }

    /**
     * A displaced copy is if anything the more sensitive of the two -
     * it is the document that was actually served - so it sits behind
     * the same policy as the current one, and not an inch wider.
     */
    public function test_a_stranger_cannot_open_a_displaced_copy(): void
    {
        $letter = $this->dispatched();

        $this->actingAs($this->secretary())
            ->put(route('secretary.scan.replace', $letter), [
                'scan'   => UploadedFile::fake()->create('restamped.pdf', 120, 'application/pdf'),
                'reason' => 'The wrong page was scanned on the first attempt.',
            ])
            ->assertRedirect();

        $amendment = LetterAmendment::where('document_id', $letter->id)->sole();

        $this->actingAs($this->inspector('GASABO'))
            ->get(route('secretary.amendment.scan', $amendment))
            ->assertForbidden();
    }

    /**
     * Its own test rather than a line at the end of the one above:
     * actingAs() stands for the rest of a test, so a bare get() after
     * one is still that account's request and would prove nothing about
     * an unauthenticated reader.
     */
    public function test_an_unauthenticated_request_cannot_open_a_displaced_copy(): void
    {
        $letter = $this->dispatched();

        $amendment = LetterAmendment::create([
            'document_id'     => $letter->id,
            'field'           => LetterAmendment::SCAN,
            'old_value'       => 'signed.pdf',
            'new_value'       => 'restamped.pdf',
            'superseded_path' => $letter->scan_path,
            'reason'          => 'The wrong page was scanned on the first attempt.',
            'actor_id'        => $letter->created_by,
            'actor_role'      => 'Secretary',
            'ip_address'      => '127.0.0.1',
        ]);

        $this->get(route('secretary.amendment.scan', $amendment))
            ->assertRedirect(route('login'));
    }

    /* ==============================================================
       The registry, separated by stage
       ============================================================== */

    public function test_each_stage_shows_only_the_letters_standing_at_it(): void
    {
        $sent = $this->dispatched(8300);
        $sent->inspection->entity->update(['name' => 'ALREADY SENT ARCADE', 'owner' => 'SENT OWNER']);

        /* The same letter one step back: scanned, not yet dispatched.
           The status goes back with the two dispatch columns, because
           SecretaryController::dispatch() writes all three together and
           nothing in the platform ever un-dispatches a letter. Left at
           Issued this fixture described a state the application cannot
           produce - a letter the record calls issued with no dispatch
           behind it - which is the real and different case of a letter
           the reviewer issued without it ever passing this desk. The
           registry now reads that case as Issued, correctly, so the
           fixture has to say which of the two it means. */
        $waiting = $this->dispatched(8400);
        $waiting->forceFill([
            'status'        => Document::APPROVED,
            'dispatched_at' => null,
            'dispatched_to' => null,
        ])->save();
        $waiting->inspection->entity->update(['name' => 'NOT YET SENT ARCADE', 'owner' => 'WAITING OWNER']);

        $secretary = $this->secretary();

        $this->actingAs($secretary)->get(route('secretary.desk', ['stage' => 'dispatch']))
            ->assertOk()
            ->assertSee('WAITING OWNER')
            ->assertDontSee('SENT OWNER');

        $this->actingAs($secretary)->get(route('secretary.desk', ['stage' => 'issued']))
            ->assertOk()
            ->assertSee('SENT OWNER')
            ->assertDontSee('WAITING OWNER');
    }

    /** Every stage is counted, whichever one is being read. */
    public function test_the_strip_counts_every_stage(): void
    {
        $this->dispatched();

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.desk', ['stage' => 'print']))
            ->assertOk()->getContent();

        foreach (['print', 'reference', 'scan', 'dispatch', 'issued'] as $stage) {
            $this->assertStringContainsString('id="count-' . $stage . '"', $html);
            $this->assertStringContainsString(
                route('secretary.desk', ['stage' => $stage]), $html
            );
        }
    }

    /** An unknown stage is a first visit, not a 500 and not the whole registry. */
    public function test_an_unrecognised_stage_falls_back_to_a_real_one(): void
    {
        $this->dispatched();

        /* Only the Issued queue has anything in it, so that is where an
           unrecognised stage lands - not on an unfiltered registry. */
        $this->actingAs($this->secretary())
            ->get(route('secretary.desk', ['stage' => 'nonsense']))
            ->assertOk()
            ->assertSee('UWASE CLAUDINE')
            ->assertSee('Delivered to the owner', false);
    }

    /**
     * A stage longer than one page is paged, and the pager rendered is
     * the platform's own - ->links() with no argument renders Laravel's
     * Tailwind view, and this platform loads no Tailwind, so it came out
     * as a column of unstyled markup. See
     * resources/views/vendor/pagination/cok.blade.php.
     */
    public function test_a_long_stage_is_paged(): void
    {
        for ($serial = 8500; $serial < 8527; $serial++) {
            $this->dispatched($serial);
        }

        $html = $this->actingAs($this->secretary())
            ->get(route('secretary.desk', ['stage' => 'issued']))
            ->assertOk()
            ->assertSee('Showing')
            ->assertSee('Next', false)
            ->getContent();

        /* 27 letters, 25 to a page: the count names the whole queue, not
           the page, so a Secretary can see how much is left. */
        $this->assertStringContainsString('of <strong>27</strong>', $html);
        /* e() because the href is HTML - the query string's ampersand
           is &amp; on the page, and the raw URL is not in it. */
        $this->assertStringContainsString(
            e(route('secretary.desk', ['stage' => 'issued', 'page' => 2])), $html
        );
    }

    /** The correction panel and its trail are on the issued stage itself. */
    public function test_the_issued_stage_offers_the_correction_panel(): void
    {
        $letter = $this->dispatched();

        $this->actingAs($this->secretary())
            ->put(route('secretary.reference.amend', $letter), [
                'serial' => 8309,
                'reason' => 'The book reads 8309 against this premises.',
            ])
            ->assertRedirect();

        $this->actingAs($this->secretary())
            ->get(route('secretary.desk', ['stage' => 'issued']))
            ->assertOk()
            ->assertSee('Corrections')
            ->assertSee('Reference corrected')
            ->assertSee('The book reads 8309 against this premises.')
            ->assertSee(route('secretary.reference.amend', $letter), false);
    }
}
