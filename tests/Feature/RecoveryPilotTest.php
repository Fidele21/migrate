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
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The Vue/Inertia recovery dashboard, at its own address beside the
 * Blade one.
 *
 * What is tested here is the contract, not the pixels: who may open
 * it, and that it is handed the same figures the Blade screen is
 * handed - both come from App\Services\RecoveryDashboard, and the
 * point of the pilot is that the two can differ in layout and in
 * nothing else.
 */
class RecoveryPilotTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function officer(string $role, ?string $district = null): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => $district ? District::where('name', $district)->value('id') : null,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function fine(string $district = 'Kicukiro', float $amount = 3000000): Fine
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

    public function test_the_pilot_renders_the_recovery_page_with_its_figures(): void
    {
        $this->fine('Kicukiro', 4000000);

        $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('recovery.pilot'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Recovery/Dashboard')
                ->where('role', 'Recovery Officer')
                ->where('empty', false)
                /* Through JSON a float with no fraction comes back an
                   int, so the figure is compared by value rather than
                   by type - what matters is that it is four million. */
                ->where('stats.total', fn ($v) => (float) $v === 4000000.0)
                ->where('cityWide', true)
                ->has('locations.Kicukiro')
                ->has('periodOptions')
                ->has('monthly')
                ->has('links.overdue'));
    }

    /** The viewer travels with every page, so the shell never has to ask for them. */
    public function test_the_viewer_is_shared_with_every_page(): void
    {
        $this->fine();
        $officer = $this->officer('District Revenue Officer', 'Kicukiro');

        $this->actingAs($officer)
            ->get(route('recovery.pilot'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('auth.user.name', $officer->name)
                ->where('auth.user.role', 'District Revenue Officer')
                ->where('auth.user.district', 'Kicukiro')
                ->where('auth.user.cityWide', false));
    }

    /**
     * The same narrowing the Blade screen applies: a district-bound
     * account reads its own district and cannot pick another.
     */
    public function test_a_district_officer_is_locked_to_their_own_district(): void
    {
        $this->fine('Kicukiro', 1000000);
        $this->fine('Gasabo', 9000000);

        $this->actingAs($this->officer('District Revenue Officer', 'Kicukiro'))
            ->get(route('recovery.pilot', ['district' => 'Gasabo']))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('district', 'Kicukiro')
                ->where('cityWide', false)
                ->where('stats.total', fn ($v) => (float) $v === 1000000.0));
    }

    /** An officer who may confirm gets the awaiting panel; one who may not, does not. */
    public function test_the_awaiting_panel_follows_the_right_to_confirm(): void
    {
        $this->fine();

        $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('recovery.pilot'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canConfirmPayment', true)
                ->has('awaitingByDistrict', 3));

        $this->actingAs($this->officer('Sector Revenue Officer', 'Kicukiro'))
            ->get(route('recovery.pilot'))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canConfirmPayment', false)
                ->where('awaitingCount', 0));
    }

    /**
     * A bar chart should not navigate you off the screen you are on.
     * The district drill-through is built from the request's own path,
     * so each dashboard keeps its own address.
     */
    public function test_the_district_drill_through_stays_on_the_screen_it_was_clicked_from(): void
    {
        $this->fine('Kicukiro');
        $officer = $this->officer('Recovery Officer');

        $pilot = $this->actingAs($officer)->get(route('recovery.pilot'))->assertOk();
        $urls = $pilot->viewData('page')['props']['awaitingDistrictUrls'];

        foreach ($urls as $url) {
            $this->assertStringContainsString('/recovery?district=', (string) $url);
        }

        $blade = $this->actingAs($officer)->get(route('dashboard'))->assertOk();

        foreach ($blade->viewData('awaitingDistrictUrls') as $url) {
            $this->assertStringNotContainsString('/recovery', (string) $url);
        }
    }

    /**
     * Arrears are bucketed by how long they have been owed, not by
     * status - and every band is drawn even at nought, because
     * "nothing over ninety days" is the reading the chart exists to
     * give and an absent band cannot give it.
     */
    public function test_the_arrears_are_aged_into_bands(): void
    {
        $fresh = $this->fine('Kicukiro', 1000000);
        $fresh->forceFill(['due_date' => now()->addDays(10)])->save();

        $stale = $this->fine('Kicukiro', 4000000);
        $stale->forceFill(['due_date' => now()->subDays(140)])->save();

        $pilot = $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('recovery.pilot'))->assertOk();

        $ageing = collect($pilot->viewData('page')['props']['ageing']);

        $this->assertSame(
            ['Not yet due', '1-30 days', '31-60 days', '61-90 days', 'Over 90 days'],
            $ageing->pluck('label')->all(),
            'Every band is drawn, in order, whether or not it holds anything.'
        );

        $this->assertEquals(1000000, $ageing->firstWhere('label', 'Not yet due')['amount']);
        $this->assertEquals(4000000, $ageing->firstWhere('label', 'Over 90 days')['amount']);
        $this->assertEquals(0, $ageing->firstWhere('label', '31-60 days')['amount']);
    }

    /** A fine settled in full is not an arrear and is aged nowhere. */
    public function test_a_settled_fine_is_not_counted_as_an_arrear(): void
    {
        $paid = $this->fine('Kicukiro', 2000000);
        $paid->forceFill([
            'status'      => Fine::PAID,
            'amount_paid' => 2000000,
            'due_date'    => now()->subDays(200),
        ])->save();

        $pilot = $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('recovery.pilot'))->assertOk();

        $props = $pilot->viewData('page')['props'];

        $this->assertEquals(0, collect($props['ageing'])->sum('amount'),
            'Nothing is outstanding, so no band holds anything.');
        $this->assertCount(0, $props['topDebtors'],
            'A settled fine is nobody to chase.');
    }

    /**
     * The worklist is ranked by what is still owed, never by the
     * fine's face value - a large fine already paid down is not this
     * week's problem.
     */
    public function test_the_debtor_list_ranks_by_what_is_still_owed(): void
    {
        $big = $this->fine('Kicukiro', 9000000);
        $big->forceFill(['status' => Fine::PART_PAID, 'amount_paid' => 8900000])->save();

        $small = $this->fine('Kicukiro', 2000000);

        $pilot = $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('recovery.pilot'))->assertOk();

        $debtors = collect($pilot->viewData('page')['props']['topDebtors']);

        $this->assertSame($small->entity->name, $debtors->first()['premises'],
            'The larger outstanding balance leads, not the larger fine.');
        $this->assertEquals(100000, $debtors->last()['outstanding']);
        $this->assertEquals(99, $debtors->last()['recovered']);
    }

    /** The state mix counts cases, which the money totals cannot show. */
    public function test_the_register_is_also_counted_by_state(): void
    {
        $this->fine('Kicukiro', 1000000);

        $part = $this->fine('Kicukiro', 4000000);
        $part->forceFill(['status' => Fine::PART_PAID, 'amount_paid' => 1000000])->save();

        $pilot = $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('recovery.pilot'))->assertOk();

        $mix = collect($pilot->viewData('page')['props']['statusMix'])->keyBy('key');

        $this->assertSame(1, $mix['confirmed']['count']);
        $this->assertSame(1, $mix['part_paid']['count']);
        $this->assertSame(0, $mix['paid']['count']);
    }

    /** Nothing on the register at all is a state of its own, not an error. */
    public function test_an_empty_register_renders_its_own_state(): void
    {
        $this->actingAs($this->officer('Recovery Officer'))
            ->get(route('recovery.pilot'))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('empty', false)
                ->where('stats.count', 0));
    }

    /** This desk is the four revenue roles'. Nobody else reaches it by URL. */
    public function test_the_pilot_is_refused_to_roles_who_do_not_work_this_desk(): void
    {
        foreach (['Secretary', 'Chief Inspector', 'Inspector', 'Administrator'] as $role) {
            $this->actingAs($this->officer($role))
                ->get(route('recovery.pilot'))
                ->assertForbidden();
        }
    }

    public function test_the_pilot_is_refused_to_a_guest(): void
    {
        $this->get(route('recovery.pilot'))->assertRedirect();
    }

    /**
     * The whole point of the pilot: both screens are handed the same
     * figures, because both read the same service. If this ever fails,
     * one of them has grown a figure of its own.
     */
    public function test_the_pilot_and_the_blade_dashboard_agree_on_every_figure(): void
    {
        $this->fine('Kicukiro', 2500000);
        $this->fine('Gasabo', 1750000);

        $officer = $this->officer('Recovery Officer');

        $blade = $this->actingAs($officer)->get(route('dashboard'))->assertOk();
        $pilot = $this->actingAs($officer)->get(route('recovery.pilot'))->assertOk();

        $props = $pilot->viewData('page')['props'];

        foreach (['stats', 'locationPrimary', 'monthly', 'yearly', 'awaitingByAge'] as $key) {
            $expected = $blade->viewData($key);

            $this->assertEquals(
                json_decode(json_encode($expected), true),
                json_decode(json_encode($props[$key] ?? null), true),
                "The two screens disagree about [{$key}]."
            );
        }
    }
}
