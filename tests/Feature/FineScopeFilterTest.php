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
 * The Fine Register's "scope" filter - a drill-through from the
 * Recovery dashboard's own stat cards, naming a set no single
 * Fine::STATUS value can: confirmed-or-part-paid-or-paid
 * ("recoverable"), confirmed-or-part-paid ("unpaid"), and that same
 * set split by whether the due date has passed ("pending"/"overdue").
 * See FineController::index() and DashboardController::recovery().
 */
class FineScopeFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_recoverable_scope_includes_confirmed_part_paid_and_paid(): void
    {
        $this->fine(Fine::CONFIRMED, 'KEEP CONFIRMED');
        $this->fine(Fine::PART_PAID, 'KEEP PART PAID');
        $this->fine(Fine::PAID, 'KEEP PAID');
        $this->fine(Fine::PROPOSED, 'DROP PROPOSED');
        $this->fine(Fine::WAIVED, 'DROP WAIVED');

        $html = $this->actingAs($this->secretary())
            ->get(route('fine.index', ['scope' => 'recoverable']))->assertOk()->getContent();

        $this->assertStringContainsString('KEEP CONFIRMED', $html);
        $this->assertStringContainsString('KEEP PART PAID', $html);
        $this->assertStringContainsString('KEEP PAID', $html);
        $this->assertStringNotContainsString('DROP PROPOSED', $html);
        $this->assertStringNotContainsString('DROP WAIVED', $html);
    }

    public function test_unpaid_scope_excludes_paid(): void
    {
        $this->fine(Fine::CONFIRMED, 'KEEP CONFIRMED');
        $this->fine(Fine::PAID, 'DROP PAID');

        $html = $this->actingAs($this->secretary())
            ->get(route('fine.index', ['scope' => 'unpaid']))->assertOk()->getContent();

        $this->assertStringContainsString('KEEP CONFIRMED', $html);
        $this->assertStringNotContainsString('DROP PAID', $html);
    }

    public function test_pending_scope_excludes_a_fine_past_its_due_date(): void
    {
        $this->fine(Fine::CONFIRMED, 'KEEP NOT DUE YET', now()->addDays(10));
        $this->fine(Fine::CONFIRMED, 'DROP OVERDUE', now()->subDays(10));

        $html = $this->actingAs($this->secretary())
            ->get(route('fine.index', ['scope' => 'pending']))->assertOk()->getContent();

        $this->assertStringContainsString('KEEP NOT DUE YET', $html);
        $this->assertStringNotContainsString('DROP OVERDUE', $html);
    }

    public function test_overdue_scope_includes_only_a_fine_past_its_due_date(): void
    {
        $this->fine(Fine::CONFIRMED, 'KEEP OVERDUE', now()->subDays(10));
        $this->fine(Fine::CONFIRMED, 'DROP NOT DUE YET', now()->addDays(10));

        $html = $this->actingAs($this->secretary())
            ->get(route('fine.index', ['scope' => 'overdue']))->assertOk()->getContent();

        $this->assertStringContainsString('KEEP OVERDUE', $html);
        $this->assertStringNotContainsString('DROP NOT DUE YET', $html);
    }

    /** An unrecognised scope value is dropped rather than erroring the page. */
    public function test_an_unrecognised_scope_value_is_ignored(): void
    {
        $this->fine(Fine::CONFIRMED, 'STILL SHOWN');

        $this->actingAs($this->secretary())
            ->get(route('fine.index', ['scope' => 'not-a-real-scope']))
            ->assertOk()
            ->assertSee('STILL SHOWN');
    }

    private ?User $officer = null;

    private function officer(): User
    {
        return $this->officer ??= User::factory()->create(['is_active' => true]);
    }

    private function secretary(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Secretary');

        return $user->fresh();
    }

    private function fine(string $status, string $ownerTag, $dueDate = null): Fine
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'owner'     => $ownerTag,
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'status'          => 'completed',
            'compliance'      => 54,
            'inspector_id'    => $this->officer()->id,
            'inspector_name'  => $this->officer()->name,
        ]);

        return Fine::create([
            'entity_id'     => $entity->id,
            'inspection_id' => $inspection->id,
            'status'        => $status,
            'amount'        => 3000000,
            'amount_paid'   => $status === Fine::PAID ? 3000000 : 0,
            'currency'      => 'RWF',
            'reason'        => 'Occupation without permit',
            'proposed_by'   => $this->officer()->id,
            'proposed_at'   => now(),
            'confirmed_at'  => in_array($status, [Fine::CONFIRMED, Fine::PART_PAID, Fine::PAID], true) ? now() : null,
            'due_date'      => $dueDate ?: now()->addDays(30),
        ])->fresh();
    }
}
