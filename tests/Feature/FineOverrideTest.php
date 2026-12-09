<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\FineAmendment;
use App\Models\FinePayment;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A confirmed fine may be corrected, and only by the Senior Inspector.
 *
 * Every other route into a fine is one-way - the Secretary confirms and
 * may then change nothing, an adjustment may only reduce and only before
 * the letter is signed, the import screen's edit form locks on
 * confirmation - which left a row confirmed with the wrong premises
 * name, paid figure or status with no remedy at all.
 *
 * What is tested here is both halves of that: that the Senior Inspector
 * can now reach all of it - a fine settled in full included, putting it
 * back to part paid, to unpaid or to a proposal, and deleting one - and
 * that nobody else can: not the Secretary who holds fine.confirm, not
 * the Chief Inspector, not the Recovery Officer who collects.
 *
 * And the two things that follow from reaching that far. The paid figure
 * is derived from the payment entries, so a correction that moves it
 * reverses the entries behind the old figure and restates the new one,
 * and the result survives Fine::refreshSettlement() running again. And
 * waiving - the one correction that gives money away - takes the signed
 * letter that waived it.
 *
 * See FineOverrideController.
 */
class FineOverrideTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function officer(string $role): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function confirmedFine(array $overrides = []): Fine
    {
        $inspector = $this->officer('Inspector');

        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'MUHIRE HOUSE',
            'owner'     => 'MUHIRE J',
            'district'  => 'Kicukiro', 'sector' => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'status' => 'completed',
            'compliance' => 54, 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name,
        ]);

        return Fine::create(array_merge([
            'entity_id' => $entity->id, 'inspection_id' => $inspection->id,
            'district_id' => District::where('name', 'Kicukiro')->value('id'),
            'status' => Fine::CONFIRMED, 'amount' => 1000000, 'amount_paid' => 0,
            'currency' => 'RWF', 'reason' => 'Occupation without permit',
            'reference' => 'CoK/FINE/2026/0001',
            'proposed_by' => $inspector->id, 'proposed_at' => now(),
            'confirmed_by' => $inspector->id, 'confirmed_at' => now(),
            'due_date' => now()->addDays(30),
        ], $overrides))->fresh();
    }

    /**
     * The whole form, as the page posts it - every field, carrying what
     * the fine already says. The page works that way, so a test that
     * posted only the field it was changing would be testing a request
     * the application never makes, and would read a cleared due date or
     * reference as a correction nobody asked for.
     */
    private function correction(Fine $fine, array $overrides = []): array
    {
        return array_merge([
            'status'            => $fine->status,
            'amount'            => (float) $fine->amount,
            'amount_paid'       => (float) $fine->amount_paid,
            'premises_name'     => $fine->entity->name,
            'premises_owner'    => $fine->entity->owner,
            'faults'            => $fine->reason,
            'legal_basis'       => $fine->legal_basis,
            'case_reference'    => $fine->case_reference,
            'building_category' => $fine->building_category,
            'issued_on'         => $fine->issued_on?->toDateString(),
            'inspected_on'      => $fine->inspected_on?->toDateString(),
            'due_date'          => $fine->due_date?->toDateString(),
            'removal_ordered'   => $fine->removal_ordered ? 1 : 0,
            'reason'            => 'Typed from the wrong line of the paper register.',
        ], $overrides);
    }

    private function correct(User $user, Fine $fine, array $overrides = [])
    {
        return $this->actingAs($user)
            ->put(route('fine.override', $fine), $this->correction($fine, $overrides));
    }

    /* ---------------------------------------------------------------
       Who may
       --------------------------------------------------------------- */

    public function test_the_senior_inspector_holds_the_permission_and_nobody_else_does(): void
    {
        $this->assertTrue($this->officer('Senior Inspector')->can('fine.override'));

        foreach (['Chief Inspector', 'Secretary', 'Director of Inspection', 'Inspector',
                  'Recovery Officer', 'Administrator', 'Lord Mayor'] as $role) {
            $this->assertFalse($this->officer($role)->can('fine.override'),
                $role . ' must not be able to rewrite a confirmed fine.');
        }
    }

    public function test_the_secretary_who_confirms_may_not_correct(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Secretary'), $fine, ['amount' => 1])
             ->assertForbidden();

        $this->assertSame('1000000.00', $fine->fresh()->amount);
    }

    public function test_the_chief_inspector_may_not_correct_either(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Chief Inspector'), $fine, ['amount' => 1])
             ->assertForbidden();
    }

    public function test_nobody_else_may_delete_a_fine(): void
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Chief Inspector'))
             ->delete(route('fine.destroy', $fine), ['reason' => 'Loaded twice in error, this is the duplicate.'])
             ->assertForbidden();

        $this->assertNull($fine->fresh()->deleted_at);
    }

    /* ---------------------------------------------------------------
       What the Senior Inspector may do
       --------------------------------------------------------------- */

    public function test_the_figure_may_be_raised_as_well_as_reduced(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, ['amount' => 2500000])
             ->assertRedirect(route('fine.show', $fine));

        $fine->refresh();
        $this->assertSame('2500000.00', $fine->amount);
        /* What the schedule first set is kept, exactly as an adjustment
           keeps it - otherwise the new figure simply reads as the one
           the faults produced. */
        $this->assertSame(1000000.0, (float) $fine->original_amount);
    }

    public function test_an_unpaid_fine_may_be_marked_paid_in_full(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, ['status' => Fine::PAID])
             ->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::PAID, $fine->status);
        /* "Paid in full" says what the figure is, so it is taken from
           the status rather than asked for twice. */
        $this->assertSame('1000000.00', $fine->amount_paid);
        $this->assertNotNull($fine->settled_at);
    }

    public function test_a_paid_fine_may_be_put_back_to_unpaid(): void
    {
        $fine = $this->confirmedFine([
            'status' => Fine::PAID, 'amount_paid' => 1000000, 'settled_at' => now(),
        ]);

        $this->correct($this->officer('Senior Inspector'), $fine, ['status' => Fine::CONFIRMED])
             ->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::CONFIRMED, $fine->status);
        $this->assertSame('0.00', $fine->amount_paid);
        $this->assertNull($fine->settled_at);
    }

    public function test_a_part_payment_off_the_paper_register_may_be_recorded(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'status'      => Fine::PART_PAID,
            'amount_paid' => 400000,
        ])->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::PART_PAID, $fine->status);
        $this->assertSame('400000.00', $fine->amount_paid);
    }

    /** Part paid means a part: neither nothing, nor all of it. */
    public function test_part_paid_in_full_is_refused_and_says_which_status_to_use(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'status'      => Fine::PART_PAID,
            'amount_paid' => 1000000,
        ])->assertSessionHasErrors('amount_paid');

        $this->assertSame(Fine::CONFIRMED, $fine->fresh()->status);
    }

    public function test_more_cannot_have_been_paid_than_was_charged(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'status'      => Fine::PART_PAID,
            'amount_paid' => 1200000,
        ])->assertSessionHasErrors('amount_paid');
    }

    public function test_the_premises_name_and_owner_may_be_corrected(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'premises_name'  => 'MUHIRE HOUSE - BLOCK B',
            'premises_owner' => 'MUHIRE JEAN',
        ])->assertRedirect();

        $entity = $fine->fresh()->entity;
        $this->assertSame('MUHIRE HOUSE - BLOCK B', $entity->name);
        $this->assertSame('MUHIRE JEAN', $entity->owner);
    }

    public function test_a_confirmed_fine_may_be_sent_back_to_being_a_proposal(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, ['status' => Fine::PROPOSED])
             ->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::PROPOSED, $fine->status);
        /* A proposal is owed by nobody, so it carries no confirmation -
           a fine that is a proposal and was confirmed by a named officer
           at a named time is not a state that means anything. */
        $this->assertNull($fine->confirmed_by);
        $this->assertNull($fine->confirmed_at);
        /* The reference stays: it is already quoted on the letter that
           went out, and a second number for one decision would be worse
           than the correction. */
        $this->assertSame('CoK/FINE/2026/0001', $fine->reference);
    }

    public function test_a_fine_may_be_deleted_with_a_reason(): void
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Senior Inspector'))
             ->delete(route('fine.destroy', $fine), [
                 'reason' => 'The same letter was loaded twice; this is the duplicate row.',
             ])
             ->assertRedirect(route('fine.index'));

        /* Soft-deleted: it stops counting in the register and in every
           arrears total, and what it was worth stays retrievable. */
        $this->assertSoftDeleted('fines', ['id' => $fine->id]);

        $record = FineAmendment::where('fine_id', $fine->id)
            ->where('field', FineAmendment::DELETED)->first();

        $this->assertNotNull($record);
        $this->assertStringContainsString('1,000,000', $record->old_value);
        $this->assertStringContainsString('duplicate row', $record->reason);
    }

    /* ---------------------------------------------------------------
       Nothing happens without a reason, and nothing happens unrecorded
       --------------------------------------------------------------- */

    public function test_a_correction_without_a_reason_is_refused(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'amount' => 2000000,
            'reason' => '',
        ])->assertSessionHasErrors('reason');

        $this->assertSame('1000000.00', $fine->fresh()->amount);
    }

    public function test_a_deletion_without_a_reason_is_refused(): void
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Senior Inspector'))
             ->delete(route('fine.destroy', $fine), ['reason' => ''])
             ->assertSessionHasErrors('reason');

        $this->assertNull($fine->fresh()->deleted_at);
    }

    public function test_each_field_changed_is_recorded_once_and_nothing_else_is(): void
    {
        $fine   = $this->confirmedFine();
        $senior = $this->officer('Senior Inspector');

        $this->correct($senior, $fine, [
            'amount'        => 1500000,
            'premises_name' => 'MUHIRE HOUSE - BLOCK B',
            'reason'        => 'Two lines of the register were read as one row.',
        ])->assertRedirect();

        $records = FineAmendment::where('fine_id', $fine->id)->get();

        /* Two fields moved, so two rows - not eleven that all say the
           field is what it was. */
        $this->assertEqualsCanonicalizing(['amount', 'premises_name'],
            $records->pluck('field')->all());

        $amount = $records->firstWhere('field', 'amount');
        $this->assertSame('1000000.00', $amount->old_value);
        $this->assertSame('1500000.00', $amount->new_value);
        $this->assertSame($senior->id, $amount->actor_id);
        $this->assertSame('Senior Inspector', $amount->actor_role);
        $this->assertSame('Two lines of the register were read as one row.', $amount->reason);
    }

    public function test_a_correction_that_changes_nothing_records_nothing(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine)->assertRedirect();

        $this->assertSame(0, FineAmendment::where('fine_id', $fine->id)->count());
    }

    /* ---------------------------------------------------------------
       A fine with recorded payments, settled in full included

       amount_paid is a derived column - Fine::refreshSettlement() sums
       the confirmed payments and writes the total - so a figure merely
       typed over it would revert the next time any payment on the fine
       was touched. The correction therefore brings the entries into
       line with it rather than refusing to be made. See
       FineOverrideController::reconcileLedger().
       --------------------------------------------------------------- */

    private function paidInFull(): Fine
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Recovery Officer'))->post(route('fine.pay', $fine), [
            'amount' => 1000000, 'paid_on' => now()->toDateString(),
            'method' => 'Bank of Kigali (BK)', 'reference' => 'DEP-00041',
        ])->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::PAID, $fine->status);

        return $fine;
    }

    public function test_a_fine_settled_in_full_may_be_put_back_to_unpaid(): void
    {
        $fine = $this->paidInFull();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'status'      => Fine::CONFIRMED,
            'amount_paid' => 0,
            'reason'      => 'The deposit slip belonged to a different premises entirely.',
        ])->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::CONFIRMED, $fine->status);
        $this->assertSame('0.00', $fine->amount_paid);

        /* The entry that said otherwise is reversed, not left to
           contradict the figure - and kept, with the reason. */
        $this->assertSame(0, $fine->payments()->count());

        $reversed = FinePayment::onlyTrashed()->where('fine_id', $fine->id)->first();
        $this->assertNotNull($reversed);
        $this->assertStringContainsString('different premises', $reversed->delete_reason);

        /* And the figure holds: the one thing a typed-over column could
           never do. */
        $fine->refreshSettlement();
        $this->assertSame('0.00', $fine->fresh()->amount_paid);
        $this->assertSame(Fine::CONFIRMED, $fine->fresh()->status);
    }

    public function test_a_fine_settled_in_full_may_be_sent_back_to_being_a_proposal(): void
    {
        $fine = $this->paidInFull();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'status'      => Fine::PROPOSED,
            'amount_paid' => 0,
        ])->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::PROPOSED, $fine->status);
        $this->assertSame('0.00', $fine->amount_paid);
        $this->assertNull($fine->confirmed_at);
        $this->assertSame(0, $fine->payments()->count());
    }

    public function test_the_paid_amount_on_a_settled_fine_may_be_reduced_and_the_ledger_follows(): void
    {
        $fine = $this->paidInFull();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'status'      => Fine::PART_PAID,
            'amount_paid' => 600000,
            'reason'      => 'Only six hundred thousand was ever banked against this letter.',
        ])->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::PART_PAID, $fine->status);
        $this->assertSame('600000.00', $fine->amount_paid);

        /* One entry now stands for what was received, confirmed by the
           officer who corrected it, and it names what it replaced. */
        $entries = $fine->payments()->get();
        $this->assertCount(1, $entries);
        $this->assertSame('600000.00', $entries->first()->amount);
        $this->assertNotNull($entries->first()->confirmed_at);
        $this->assertStringContainsString('DEP-00041', $entries->first()->note);

        $fine->refreshSettlement();
        $this->assertSame('600000.00', $fine->fresh()->amount_paid);
    }

    /** The fine itself - what is to be paid - moves too. */
    public function test_the_amount_due_on_a_settled_fine_may_be_raised_and_it_is_no_longer_settled(): void
    {
        $fine = $this->paidInFull();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'amount'      => 1600000,
            'status'      => Fine::PART_PAID,
            'amount_paid' => 1000000,
        ])->assertRedirect();

        $fine->refresh();
        $this->assertSame('1600000.00', $fine->amount);
        $this->assertSame('1000000.00', $fine->amount_paid);
        $this->assertSame(Fine::PART_PAID, $fine->status);
        $this->assertSame(600000.0, $fine->outstanding());

        /* The money did not change, so the entry that recorded it is
           left exactly where it was. */
        $this->assertSame(1, $fine->payments()->count());
        $this->assertSame('DEP-00041', $fine->payments()->first()->reference);
    }

    /**
     * The ordinary case: a name or a reference fixed on a fine somebody
     * has paid, without the money being touched at all.
     */
    public function test_correcting_a_name_leaves_the_payments_alone(): void
    {
        $fine = $this->paidInFull();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'premises_name'  => 'MUHIRE HOUSE - BLOCK B',
            'case_reference' => 'CoK/IU/2026/114',
        ])->assertRedirect();

        $fine->refresh();
        $this->assertSame('MUHIRE HOUSE - BLOCK B', $fine->entity->name);
        $this->assertSame('CoK/IU/2026/114', $fine->case_reference);
        $this->assertSame(Fine::PAID, $fine->status);
        $this->assertSame('1000000.00', $fine->amount_paid);
        $this->assertSame(1, $fine->payments()->count());
        $this->assertSame('DEP-00041', $fine->payments()->first()->reference);
    }

    /* ---------------------------------------------------------------
       Waiving takes the letter that waived it
       --------------------------------------------------------------- */

    public function test_a_fine_cannot_be_waived_without_the_signed_letter(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, ['status' => Fine::WAIVED])
             ->assertSessionHasErrors('waiver');

        /* Nothing else about the correction lands either - it is applied
           whole or not at all. */
        $this->assertSame(Fine::CONFIRMED, $fine->fresh()->status);
    }

    public function test_a_fine_is_waived_with_the_letter_attached(): void
    {
        Storage::fake('local');

        $fine   = $this->confirmedFine();
        $senior = $this->officer('Senior Inspector');

        $this->actingAs($senior)->put(route('fine.override', $fine), $this->correction($fine, [
            'status' => Fine::WAIVED,
            'waiver' => UploadedFile::fake()->create('waiver-signed.pdf', 400, 'application/pdf'),
            'reason' => 'Waived on the instruction of 2 December; the signed letter is attached.',
        ]))->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::WAIVED, $fine->status);
        $this->assertTrue($fine->hasWaiverLetter());
        $this->assertSame('waiver-signed.pdf', $fine->waiver_name);
        $this->assertSame($senior->id, $fine->waiver_uploaded_by);
        Storage::disk('local')->assertExists($fine->waiver_path);

        /* Attaching it is itself a change the record keeps. */
        $this->assertTrue(FineAmendment::where('fine_id', $fine->id)
            ->where('field', 'waiver_letter')->exists());
    }

    /** A fine waived once keeps its letter; it is not asked for twice. */
    public function test_a_fine_already_carrying_a_waiver_may_be_corrected_without_re_uploading(): void
    {
        Storage::fake('local');

        $fine   = $this->confirmedFine();
        $senior = $this->officer('Senior Inspector');

        $this->actingAs($senior)->put(route('fine.override', $fine), $this->correction($fine, [
            'status' => Fine::WAIVED,
            'waiver' => UploadedFile::fake()->create('waiver-signed.pdf', 120, 'application/pdf'),
        ]))->assertRedirect();

        $this->correct($senior, $fine->fresh(), [
            'status'        => Fine::WAIVED,
            'premises_name' => 'MUHIRE HOUSE - BLOCK B',
        ])->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::WAIVED, $fine->status);
        $this->assertSame('waiver-signed.pdf', $fine->waiver_name);
        $this->assertSame('MUHIRE HOUSE - BLOCK B', $fine->entity->name);
    }

    /**
     * The letter is read by whoever may read the fine, not only by the
     * office that attached it - the Recovery Officer who would be
     * chasing this money is who most needs to see why they are not.
     */
    public function test_the_waiver_letter_is_served_to_anyone_who_may_read_the_fine(): void
    {
        Storage::fake('local');

        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Senior Inspector'))
             ->put(route('fine.override', $fine), $this->correction($fine, [
                 'status' => Fine::WAIVED,
                 'waiver' => UploadedFile::fake()->create('waiver-signed.pdf', 120, 'application/pdf'),
             ]))->assertRedirect();

        $this->actingAs($this->officer('Recovery Officer'))
             ->get(route('fine.waiver', $fine->fresh()))
             ->assertOk();

        $this->actingAs($this->officer('Recovery Officer'))
             ->get(route('fine.show', $fine))
             ->assertOk()
             ->assertSee('waiver-signed.pdf');
    }

    /**
     * Only waiving asks for it. Cancelling, unpaid, paid and the rest
     * restate what was already true and need no document.
     */
    public function test_no_other_status_asks_for_a_waiver_letter(): void
    {
        foreach ([Fine::CANCELLED, Fine::PAID, Fine::CONFIRMED, Fine::PROPOSED] as $status) {
            $fine = $this->confirmedFine(['reference' => 'CoK/FINE/2026/' . random_int(1000, 9999)]);

            $this->correct($this->officer('Senior Inspector'), $fine, ['status' => $status])
                 ->assertRedirect();

            $this->assertSame($status, $fine->fresh()->status);
        }
    }

    /* ---------------------------------------------------------------
       The page
       --------------------------------------------------------------- */

    public function test_the_correction_form_is_offered_to_the_senior_inspector_alone(): void
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Senior Inspector'))
             ->get(route('fine.show', $fine))
             ->assertOk()
             ->assertSee('Correct this fine')
             ->assertSee('Delete this fine');

        $this->actingAs($this->officer('Secretary'))
             ->get(route('fine.show', $fine))
             ->assertOk()
             ->assertDontSee('Correct this fine')
             ->assertDontSee('Delete this fine');
    }

    public function test_the_corrections_made_are_shown_on_the_fine(): void
    {
        $fine = $this->confirmedFine();

        $this->correct($this->officer('Senior Inspector'), $fine, [
            'amount' => 1500000,
            'reason' => 'Two lines of the register were read as one row.',
        ])->assertRedirect();

        /* Read by the officer who chases the figure, not only by the one
           who changed it. */
        $this->actingAs($this->officer('Recovery Officer'))
             ->get(route('fine.show', $fine))
             ->assertOk()
             ->assertSee('Fine amount corrected')
             ->assertSee('Two lines of the register were read as one row.');
    }
}
