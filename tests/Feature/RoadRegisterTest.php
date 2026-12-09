<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Road;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RoadPermissionSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The road register, reachable.
 *
 * Every part of it was built - model, controller, routes, screens, the
 * table itself - and none of it was reachable: road.manage was granted
 * to no role, so the route group refused everybody, and nothing in the
 * sidebar pointed at it. These tests hold both ends of that open.
 *
 * The register is recorded, not scored. It must therefore stay out of
 * liveTypes(): a type dashboard would put a compliance figure on a road
 * that has none, and the type filters would offer a category with no
 * inspections behind it.
 */
class RoadRegisterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(RoadPermissionSeeder::class);
    }

    private function officer(string $role): User
    {
        $user = User::factory()->create([
            'name'        => 'MUKAMANA Josiane',
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::value('id'),
        ]);
        $user->assignRole($role);

        return $user;
    }

    public function test_the_register_opens_for_an_officer_who_maintains_it(): void
    {
        $road = Road::create([
            'category'  => 'main_corridor',
            'name'      => 'KN 1 Rd',
            'code'      => 'KN 1',
            'surface'   => 'paved',
            'length_km' => 3.4,
            'paved_km'  => 3.4,
        ]);

        $this->actingAs($this->officer('Inspector'))
            ->get(route('road.index'))
            ->assertOk()
            ->assertSee($road->name)
            ->assertSee($road->code);
    }

    /** The seeder is the grant: without it the route group refuses every office. */
    public function test_every_office_that_maintains_the_register_can_reach_it(): void
    {
        foreach (['Chief Inspector', 'Senior Inspector', 'Director of Inspection',
                  'Inspector', 'DEA', 'Lord Mayor', 'Vice Mayor'] as $role) {
            $this->actingAs($this->officer($role))
                ->get(route('road.index'))
                ->assertOk();
        }
    }

    /**
     * Not the Administrator.
     *
     * That office configures the platform and reads the inspection
     * record city-wide, which is not the same as holding one of the
     * City's operational registers. It holds inspection.view.all but
     * not inspection.view.own, so the Inspection group in the sidebar
     * is not offered to it either - the register is not reachable from
     * that account by menu or by URL, and that is deliberate.
     */
    public function test_the_administrator_does_not_hold_the_register(): void
    {
        $admin = $this->officer('Administrator');

        $this->assertFalse($admin->can('road.manage'));

        $this->actingAs($admin)
            ->get(route('road.index'))
            ->assertForbidden();

        $this->actingAs($admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Road Register');
    }

    public function test_an_officer_without_the_permission_is_refused(): void
    {
        $this->actingAs($this->officer('Hygiene and Sanitation Officer'))
            ->get(route('road.index'))
            ->assertForbidden();
    }

    /** The way in: the sidebar's own entry, under Roads & Utilities. */
    public function test_the_sidebar_offers_the_register_to_the_officers_who_hold_it(): void
    {
        $this->actingAs($this->officer('Inspector'))
            ->get(route('road.index'))
            ->assertOk()
            ->assertSee('href="' . route('road.index') . '"', false)
            ->assertSee('Road Register');
    }

    /**
     * And does not offer it to anyone who would only be refused at it -
     * the link would answer 403, which is worse than no link.
     */
    public function test_the_sidebar_withholds_the_register_without_the_permission(): void
    {
        $this->actingAs($this->officer('Hygiene and Sanitation Officer'))
            ->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee('Road Register');
    }

    /**
     * Recorded, not scored: the register has no type dashboard, so its
     * sidebar link goes to the register and the type never joins the
     * live ones a dashboard would try to score.
     */
    public function test_the_register_is_not_a_live_inspection_type(): void
    {
        $this->assertFalse(config('inspection_types.groups.road.types.road_register.live'));

        $this->actingAs($this->officer('Inspector'))
            ->get(route('road.index'))
            ->assertOk()
            ->assertDontSee(route('dashboard', ['type' => 'road_register']), false)
            ->assertDontSee(route('type.show', 'road_register'), false);
    }

    public function test_a_road_is_added_to_the_register(): void
    {
        $this->actingAs($this->officer('Inspector'))
            ->post(route('road.store'), [
                'category'    => 'district_1',
                'name'        => 'Kimironko - Remera',
                'code'        => 'KG 11',
                'start_point' => 'Kimironko market',
                'end_point'   => 'Remera junction',
                'surface'     => 'mixed',
                'length_km'   => 5.2,
                'paved_km'    => 4,
                'unpaved_km'  => 1.2,
                'district'    => 'Gasabo',
            ])
            ->assertRedirect(route('road.index'));

        $road = Road::where('code', 'KG 11')->firstOrFail();

        $this->assertSame('district_1', $road->category);
        $this->assertTrue($road->lengthsAgree());
    }
}
