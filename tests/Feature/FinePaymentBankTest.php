<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Recording a fine payment names the bank the money actually went
 * through, rather than a generic method (cash/mobile money/cheque) -
 * City of Kigali fines are settled by bank deposit. The underlying
 * column is still "method" (no migration, no behaviour change beyond
 * the choices offered), see resources/views/fine/show.blade.php.
 */
class FinePaymentBankTest extends TestCase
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

    private function confirmedFine(): Fine
    {
        $inspector = $this->officer('Inspector');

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
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
        ]);

        return Fine::create([
            'entity_id'     => $entity->id,
            'inspection_id' => $inspection->id,
            'status'        => Fine::CONFIRMED,
            'amount'        => 3000000,
            'amount_paid'   => 0,
            'currency'      => 'RWF',
            'reason'        => 'Occupation without permit',
            'proposed_by'   => $inspector->id,
            'proposed_at'   => now(),
            'confirmed_at'  => now(),
            'due_date'      => now()->addDays(30),
        ])->fresh();
    }

    public function test_the_payment_form_offers_a_choice_of_bank_rather_than_a_method(): void
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertSee('Bank of Kigali')
            ->assertSee('I&M Bank')
            ->assertDontSee('Mobile money')
            ->assertDontSee('Cheque')
            ->assertDontSee('Urwego');
    }

    public function test_recording_a_payment_with_a_bank_name_settles_the_fine(): void
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Recovery Officer'))
            ->post(route('fine.pay', $fine), [
                'amount'    => 3000000,
                'paid_on'   => now()->toDateString(),
                'method'    => 'Bank of Kigali',
                'reference' => 'DEP-00123',
            ])
            ->assertRedirect(route('fine.show', $fine));

        $fine->refresh();

        $this->assertSame(Fine::PAID, $fine->status);
        $this->assertSame('Bank of Kigali', $fine->payments->first()->method);
        $this->assertSame('DEP-00123', $fine->payments->first()->reference);
    }

    public function test_the_payment_history_shows_a_bank_column(): void
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Recovery Officer'))
            ->post(route('fine.pay', $fine), [
                'amount'    => 1000000,
                'paid_on'   => now()->toDateString(),
                'method'    => 'Equity Bank Rwanda',
                'reference' => 'DEP-00456',
            ]);

        $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertSee('Bank')
            ->assertSee('Equity Bank Rwanda');
    }

    /** Every field but the note is required - a payment with no reference is refused. */
    public function test_a_payment_without_a_reference_is_refused(): void
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Recovery Officer'))
            ->post(route('fine.pay', $fine), [
                'amount'  => 3000000,
                'paid_on' => now()->toDateString(),
                'method'  => 'Bank of Kigali',
            ])
            ->assertSessionHasErrors('reference');

        $this->assertSame(0, $fine->fresh()->payments->count());
    }

    /** The note is the one field that may stay blank. */
    public function test_a_payment_with_no_note_still_succeeds(): void
    {
        $fine = $this->confirmedFine();

        $this->actingAs($this->officer('Recovery Officer'))
            ->post(route('fine.pay', $fine), [
                'amount'    => 3000000,
                'paid_on'   => now()->toDateString(),
                'method'    => 'Bank of Kigali',
                'reference' => 'DEP-00789',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(1, $fine->fresh()->payments->count());
    }
}
