<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * An Assistant Recovery Officer has the same view and the same
 * recording form a Recovery Officer does, but is not yet trusted the
 * same way: each payment it enters waits on confirmation before it
 * counts towards what the fine has collected.
 *
 * Two offices confirm. The Recovery Officer, across the whole city,
 * and the District Revenue Officer, across the district their account
 * is bound to and no further - the same fine.payment.confirm narrowed
 * by district_id on the account rather than by a second permission.
 * Correcting or removing a payment stays the Recovery Officer's alone.
 *
 * See User::needsPaymentConfirmation(), Fine::refreshSettlement(),
 * FinePayment::mayBeConfirmedBy() and
 * FineController::confirmPayment()/editPayment().
 */
class FinePaymentConfirmationTest extends TestCase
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

    /**
     * An account bound to one district - what makes a District Revenue
     * Officer's reach narrower than a Recovery Officer's. The role
     * alone does not: the binding is district_id on the account.
     */
    private function officerIn(string $role, string $district): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('name', $district)->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function confirmedFine(float $amount = 3000000, string $district = 'Kicukiro'): Fine
    {
        $inspector = $this->officer('Inspector');

        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => $district, 'sector' => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'status' => 'completed',
            'compliance' => 54, 'inspector_id' => $inspector->id, 'inspector_name' => $inspector->name,
        ]);

        return Fine::create([
            'entity_id' => $entity->id, 'inspection_id' => $inspection->id,
            'district_id' => District::where('name', $district)->value('id'),
            'status' => Fine::CONFIRMED, 'amount' => $amount, 'amount_paid' => 0,
            'currency' => 'RWF', 'reason' => 'Occupation without permit',
            'proposed_by' => $inspector->id, 'proposed_at' => now(),
            'confirmed_at' => now(), 'due_date' => now()->addDays(30),
        ])->fresh();
    }

    private function pay(User $user, Fine $fine, float $amount, array $overrides = [])
    {
        return $this->actingAs($user)->post(route('fine.pay', $fine), array_merge([
            'amount'    => $amount,
            'paid_on'   => now()->toDateString(),
            'method'    => 'Bank of Kigali',
            'reference' => 'DEP-' . fake()->unique()->numerify('#####'),
        ], $overrides));
    }

    public function test_a_recovery_officer_payment_counts_at_once(): void
    {
        $fine = $this->confirmedFine();

        $this->pay($this->officer('Recovery Officer'), $fine, 3000000)->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::PAID, $fine->status);
        $this->assertTrue($fine->payments->first()->confirmed_at !== null);
    }

    /** No behaviour change for the two existing bound roles. */
    public function test_a_district_revenue_officers_payment_also_counts_at_once(): void
    {
        $fine = $this->confirmedFine();

        $this->pay($this->officer('District Revenue Officer'), $fine, 3000000)->assertRedirect();

        $this->assertSame(Fine::PAID, $fine->fresh()->status);
    }

    public function test_a_recovery_interns_payment_does_not_count_until_confirmed(): void
    {
        $fine = $this->confirmedFine();
        $intern = $this->officer('Assistant Recovery Officer');

        $this->pay($intern, $fine, 3000000)->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::CONFIRMED, $fine->status, 'An unconfirmed payment must not settle the fine.');
        $this->assertSame(0.0, (float) $fine->amount_paid);

        $payment = $fine->payments->first();
        $this->assertTrue($payment->isPending());
        $this->assertNull($payment->confirmed_by);
    }

    public function test_a_recovery_officer_confirming_an_interns_payment_settles_the_fine(): void
    {
        $fine = $this->confirmedFine();
        $intern = $this->officer('Assistant Recovery Officer');
        $recoveryOfficer = $this->officer('Recovery Officer');

        $this->pay($intern, $fine, 3000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($recoveryOfficer)
            ->post(route('fine.payment.confirm', [$fine, $payment]))
            ->assertRedirect(route('fine.show', $fine));

        $fine->refresh();
        $this->assertSame(Fine::PAID, $fine->status);
        $this->assertSame($recoveryOfficer->id, $payment->fresh()->confirmed_by);
    }

    /**
     * The district's own revenue officer confirms the money collected
     * in their district - the point of granting them the permission at
     * all.
     */
    public function test_a_district_revenue_officer_confirms_a_payment_in_their_own_district(): void
    {
        $fine = $this->confirmedFine(3000000, 'Kicukiro');
        $this->pay($this->officer('Assistant Recovery Officer'), $fine, 3000000);
        $payment = $fine->fresh()->payments->first();

        $officer = $this->officerIn('District Revenue Officer', 'Kicukiro');

        $this->actingAs($officer)
            ->post(route('fine.payment.confirm', [$fine, $payment]))
            ->assertRedirect(route('fine.show', $fine));

        $this->assertSame(Fine::PAID, $fine->fresh()->status);
        $this->assertSame($officer->id, $payment->fresh()->confirmed_by);
    }

    /** And nobody else's district. */
    public function test_a_district_revenue_officer_cannot_confirm_another_districts_payment(): void
    {
        $fine = $this->confirmedFine(3000000, 'Gasabo');
        $this->pay($this->officer('Assistant Recovery Officer'), $fine, 3000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($this->officerIn('District Revenue Officer', 'Kicukiro'))
            ->post(route('fine.payment.confirm', [$fine, $payment]))
            ->assertForbidden();

        $this->assertSame(Fine::CONFIRMED, $fine->fresh()->status);
        $this->assertTrue($payment->fresh()->isPending());
    }

    /**
     * A fine with no district on record - a paper row whose district
     * never resolved - is the city-wide officer's to confirm. There is
     * nothing for a district-bound account to match against, so it is
     * not handed to whichever district opens it first.
     */
    public function test_a_fine_with_no_district_is_not_a_district_officers_to_confirm(): void
    {
        $fine = $this->confirmedFine();
        $fine->forceFill(['district_id' => null])->save();
        $this->pay($this->officer('Assistant Recovery Officer'), $fine, 3000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($this->officerIn('District Revenue Officer', 'Kicukiro'))
            ->post(route('fine.payment.confirm', [$fine, $payment]))
            ->assertForbidden();

        $this->actingAs($this->officer('Recovery Officer'))
            ->post(route('fine.payment.confirm', [$fine, $payment]))
            ->assertRedirect();

        $this->assertSame(Fine::PAID, $fine->fresh()->status);
    }

    /** A Sector Revenue Officer confirms nothing, in any district. */
    public function test_a_sector_revenue_officer_cannot_confirm_a_payment(): void
    {
        $fine = $this->confirmedFine(3000000, 'Kicukiro');
        $this->pay($this->officer('Assistant Recovery Officer'), $fine, 3000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($this->officerIn('Sector Revenue Officer', 'Kicukiro'))
            ->post(route('fine.payment.confirm', [$fine, $payment]))
            ->assertForbidden();
    }

    /** Confirming is not editing: that stays with the Recovery Officer. */
    public function test_a_district_revenue_officer_still_cannot_edit_a_payment_it_may_confirm(): void
    {
        $fine = $this->confirmedFine(3000000, 'Kicukiro');
        $this->pay($this->officer('Assistant Recovery Officer'), $fine, 1000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($this->officerIn('District Revenue Officer', 'Kicukiro'))
            ->put(route('fine.payment.edit', [$fine, $payment]), [
                'amount' => 1200000, 'paid_on' => now()->toDateString(),
                'method' => 'Equity Bank', 'reference' => 'DEP-CORRECTED',
                'reason' => 'Correcting a figure another officer recorded.',
            ])
            ->assertForbidden();
    }

    public function test_an_already_confirmed_payment_cannot_be_confirmed_again(): void
    {
        $fine = $this->confirmedFine();
        $this->pay($this->officer('Recovery Officer'), $fine, 3000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($this->officer('Recovery Officer'))
            ->post(route('fine.payment.confirm', [$fine, $payment]))
            ->assertStatus(422);
    }

    public function test_a_recovery_officer_may_edit_a_payment_someone_else_recorded_with_a_reason(): void
    {
        $fine = $this->confirmedFine();
        $district = $this->officer('District Revenue Officer');
        $this->pay($district, $fine, 1000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($this->officer('Recovery Officer'))
            ->put(route('fine.payment.edit', [$fine, $payment]), [
                'amount' => 1200000, 'paid_on' => now()->toDateString(),
                'method' => 'Equity Bank', 'reference' => 'DEP-CORRECTED',
                'reason' => 'Bank statement showed a larger deposit than first recorded.',
            ])
            ->assertRedirect(route('fine.show', $fine));

        $payment->refresh();
        $this->assertSame('1200000.00', $payment->amount);
        $this->assertNotNull($payment->edited_at);
        $this->assertSame(Fine::PART_PAID, $fine->fresh()->status);
    }

    public function test_editing_someone_elses_payment_without_a_reason_is_refused(): void
    {
        $fine = $this->confirmedFine();
        $this->pay($this->officer('District Revenue Officer'), $fine, 1000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($this->officer('Recovery Officer'))
            ->put(route('fine.payment.edit', [$fine, $payment]), [
                'amount' => 1200000, 'paid_on' => now()->toDateString(),
                'method' => 'Equity Bank', 'reference' => 'DEP-CORRECTED',
            ])
            ->assertSessionHasErrors('reason');
    }

    /** A District Revenue Officer has no edit right over anyone's payment, not even their own. */
    public function test_a_district_revenue_officer_cannot_edit_a_payment(): void
    {
        $fine = $this->confirmedFine();
        $district = $this->officer('District Revenue Officer');
        $this->pay($district, $fine, 1000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($district)
            ->put(route('fine.payment.edit', [$fine, $payment]), [
                'amount' => 1200000, 'paid_on' => now()->toDateString(),
                'method' => 'Equity Bank', 'reference' => 'DEP-CORRECTED',
            ])
            ->assertForbidden();
    }

    /** Editing one's own entry needs no reason. */
    public function test_a_recovery_officer_editing_their_own_payment_needs_no_reason(): void
    {
        $fine = $this->confirmedFine();
        $recoveryOfficer = $this->officer('Recovery Officer');
        $this->pay($recoveryOfficer, $fine, 1000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($recoveryOfficer)
            ->put(route('fine.payment.edit', [$fine, $payment]), [
                'amount' => 1200000, 'paid_on' => now()->toDateString(),
                'method' => 'Equity Bank', 'reference' => 'DEP-CORRECTED',
            ])
            ->assertSessionHasNoErrors();
    }

    /** A mistaken entry removed returns the fine to unpaid. */
    public function test_a_recovery_officer_may_remove_a_payment_and_the_fine_returns_to_unpaid(): void
    {
        $fine = $this->confirmedFine();
        $district = $this->officer('District Revenue Officer');
        $this->pay($district, $fine, 3000000);
        $payment = $fine->fresh()->payments->first();
        $this->assertSame(Fine::PAID, $fine->fresh()->status);

        $this->actingAs($this->officer('Recovery Officer'))
            ->delete(route('fine.payment.destroy', [$fine, $payment]), [
                'reason' => 'The owner never actually paid - this was recorded by mistake.',
            ])
            ->assertRedirect(route('fine.show', $fine));

        $fine->refresh();
        $this->assertSame(Fine::CONFIRMED, $fine->status);
        $this->assertSame('0.00', $fine->amount_paid);
        $this->assertSame(0, $fine->payments->count(), 'A removed payment must not still appear on the fine.');
    }

    /** Removing one of several payments leaves the fine part-paid rather than wiping it out. */
    public function test_removing_one_of_several_payments_leaves_the_fine_part_paid(): void
    {
        $fine = $this->confirmedFine(3000000);
        $recoveryOfficer = $this->officer('Recovery Officer');
        $this->pay($recoveryOfficer, $fine, 1000000);
        $this->pay($recoveryOfficer, $fine, 1000000);
        $firstPayment = $fine->fresh()->payments->last();

        $this->actingAs($recoveryOfficer)
            ->delete(route('fine.payment.destroy', [$fine, $firstPayment]), [
                'reason' => 'Duplicate entry - the same deposit was typed twice.',
            ])
            ->assertRedirect();

        $fine->refresh();
        $this->assertSame(Fine::PART_PAID, $fine->status);
        $this->assertSame('1000000.00', $fine->amount_paid);
    }

    public function test_removing_a_payment_without_a_reason_is_refused(): void
    {
        $fine = $this->confirmedFine();
        $recoveryOfficer = $this->officer('Recovery Officer');
        $this->pay($recoveryOfficer, $fine, 3000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($recoveryOfficer)
            ->delete(route('fine.payment.destroy', [$fine, $payment]))
            ->assertSessionHasErrors('reason');

        $this->assertSame(1, $fine->fresh()->payments->count());
    }

    /** Only a Recovery Officer may remove a payment - not the role that recorded it. */
    public function test_a_district_revenue_officer_cannot_remove_their_own_payment(): void
    {
        $fine = $this->confirmedFine();
        $district = $this->officer('District Revenue Officer');
        $this->pay($district, $fine, 3000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($district)
            ->delete(route('fine.payment.destroy', [$fine, $payment]), [
                'reason' => 'Trying to undo my own mistake.',
            ])
            ->assertForbidden();

        $this->assertSame(1, $fine->fresh()->payments->count());
    }

    public function test_the_register_shows_an_awaiting_confirmation_card_to_a_recovery_officer(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $this->pay($intern, $this->confirmedFine(), 3000000);

        $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('fine.index'))
            ->assertOk()
            ->assertSee('Awaiting confirmation')
            ->assertSee('Confirm selected');
    }

    /** And to a District Revenue Officer, for their own district's payments. */
    public function test_the_register_shows_the_card_to_a_district_revenue_officer_for_their_district(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $this->pay($intern, $this->confirmedFine(3000000, 'Kicukiro'), 3000000);

        $this->actingAs($this->officerIn('District Revenue Officer', 'Kicukiro'))
            ->get(route('fine.index'))
            ->assertOk()
            ->assertSee('Awaiting confirmation')
            ->assertSee('Confirm selected');
    }

    /** But not for another district's - there is nothing there for them to confirm. */
    public function test_the_card_is_hidden_from_a_district_revenue_officer_of_another_district(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $this->pay($intern, $this->confirmedFine(3000000, 'Gasabo'), 3000000);

        $this->actingAs($this->officerIn('District Revenue Officer', 'Kicukiro'))
            ->get(route('fine.index'))
            ->assertOk()
            ->assertDontSee('Awaiting confirmation');
    }

    /** A Sector Revenue Officer has no confirming rights at all, so no panel. */
    public function test_the_awaiting_confirmation_card_is_hidden_from_a_sector_revenue_officer(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $this->pay($intern, $this->confirmedFine(3000000, 'Kicukiro'), 3000000);

        $this->actingAs($this->officerIn('Sector Revenue Officer', 'Kicukiro'))
            ->get(route('fine.index'))
            ->assertOk()
            ->assertDontSee('Awaiting confirmation');
    }

    public function test_a_recovery_officer_may_confirm_several_payments_at_once(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $fineA = $this->confirmedFine(1000000);
        $fineB = $this->confirmedFine(2000000);
        $this->pay($intern, $fineA, 1000000);
        $this->pay($intern, $fineB, 2000000);

        $paymentIds = \App\Models\FinePayment::whereNull('confirmed_at')->pluck('id');
        $this->assertCount(2, $paymentIds);

        $this->actingAs($this->officer('Recovery Officer'))
            ->post(route('fine.payment.confirm.bulk'), ['payment_ids' => $paymentIds->all()])
            ->assertRedirect(route('fine.index'));

        $this->assertSame(Fine::PAID, $fineA->fresh()->status);
        $this->assertSame(Fine::PAID, $fineB->fresh()->status);
        $this->assertSame(0, \App\Models\FinePayment::whereNull('confirmed_at')->count());
    }

    /** Confirming only one of several leaves the other still pending. */
    public function test_confirming_some_but_not_all_leaves_the_rest_pending(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $fineA = $this->confirmedFine(1000000);
        $fineB = $this->confirmedFine(2000000);
        $this->pay($intern, $fineA, 1000000);
        $this->pay($intern, $fineB, 2000000);

        $chosen = $fineA->fresh()->payments->first();

        $this->actingAs($this->officer('Recovery Officer'))
            ->post(route('fine.payment.confirm.bulk'), ['payment_ids' => [$chosen->id]])
            ->assertRedirect();

        $this->assertSame(Fine::PAID, $fineA->fresh()->status);
        $this->assertSame(Fine::CONFIRMED, $fineB->fresh()->status, 'The one not chosen must stay pending.');
    }

    public function test_bulk_confirm_is_refused_to_a_sector_revenue_officer(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $fine = $this->confirmedFine();
        $this->pay($intern, $fine, 3000000);
        $payment = $fine->fresh()->payments->first();

        $this->actingAs($this->officerIn('Sector Revenue Officer', 'Kicukiro'))
            ->post(route('fine.payment.confirm.bulk'), ['payment_ids' => [$payment->id]])
            ->assertForbidden();
    }

    /**
     * A district officer's bulk confirm reaches their own district and
     * stops there - an id from elsewhere posted alongside it (a stale
     * page, a hand-made request) confirms nothing rather than
     * everything.
     */
    public function test_bulk_confirm_by_a_district_officer_leaves_other_districts_alone(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $mine   = $this->confirmedFine(1000000, 'Kicukiro');
        $theirs = $this->confirmedFine(2000000, 'Gasabo');
        $this->pay($intern, $mine, 1000000);
        $this->pay($intern, $theirs, 2000000);

        $paymentIds = \App\Models\FinePayment::whereNull('confirmed_at')->pluck('id');

        $this->actingAs($this->officerIn('District Revenue Officer', 'Kicukiro'))
            ->post(route('fine.payment.confirm.bulk'), ['payment_ids' => $paymentIds->all()])
            ->assertRedirect(route('fine.index'));

        $this->assertSame(Fine::PAID, $mine->fresh()->status);
        $this->assertSame(Fine::CONFIRMED, $theirs->fresh()->status,
            "Another district's payment must not be confirmed from here.");
    }

    /**
     * The recovery dashboard's chart of what is waiting - drawn for
     * whoever may confirm, and for nobody else on the same desk.
     */
    public function test_the_recovery_dashboard_charts_what_is_awaiting_confirmation(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $this->pay($intern, $this->confirmedFine(3000000, 'Kicukiro'), 3000000);

        $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Awaiting your confirmation');

        $this->actingAs($this->officerIn('District Revenue Officer', 'Kicukiro'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Awaiting your confirmation');
    }

    public function test_the_awaiting_confirmation_chart_is_hidden_from_those_who_cannot_confirm(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $this->pay($intern, $this->confirmedFine(3000000, 'Kicukiro'), 3000000);

        $this->actingAs($intern)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Awaiting your confirmation');

        $this->actingAs($this->officerIn('Sector Revenue Officer', 'Kicukiro'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Awaiting your confirmation');
    }

    /** A district officer's chart counts their district's payments only. */
    public function test_the_chart_counts_only_the_officers_own_district(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $this->pay($intern, $this->confirmedFine(2000000, 'Gasabo'), 2000000);

        $this->actingAs($this->officerIn('District Revenue Officer', 'Kicukiro'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Nothing waiting');
    }

    /**
     * A Recovery Officer's chart breaks the queue down by district -
     * every district of the city, including one with nothing waiting,
     * so a district that is sitting on nothing is visible as such
     * rather than simply absent from the chart.
     */
    public function test_the_chart_breaks_down_by_district_for_a_recovery_officer(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $this->pay($intern, $this->confirmedFine(2000000, 'Gasabo'), 2000000);

        $response = $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('data-value="district"', false);

        $districts = collect($response->viewData('awaitingByDistrict'));

        $this->assertSame(['Gasabo', 'Kicukiro', 'Nyarugenge'],
            $districts->pluck('label')->sort()->values()->all());
        $this->assertSame(2000000.0, (float) $districts->firstWhere('label', 'Gasabo')['amount']);
        $this->assertSame(0.0, (float) $districts->firstWhere('label', 'Kicukiro')['amount'],
            'A district with nothing waiting must still be drawn, at nought.');
    }

    /**
     * And is not offered to a district-bound officer, whose district
     * breakdown could only ever be the one district they are already
     * looking at.
     */
    public function test_the_district_breakdown_is_not_offered_to_a_district_officer(): void
    {
        $intern = $this->officer('Assistant Recovery Officer');
        $this->pay($intern, $this->confirmedFine(2000000, 'Kicukiro'), 2000000);

        $this->actingAs($this->officerIn('District Revenue Officer', 'Kicukiro'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Awaiting your confirmation')
            ->assertDontSee('data-value="district"', false);
    }
}
