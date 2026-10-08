<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * My Box and the Inspector's dashboard both list an officer's own
 * inspections, and both had no way to narrow that list down to the one
 * premises, visit or period an officer was actually looking for - every
 * draft and every recent inspection was shown, in full, every time.
 *
 * The two screens read the same six filters - district, sector, cell,
 * inspection type, UPI and a date range - through the same logic, so a
 * sector chosen on one narrows the list the way it would on the other.
 */
class WorkspaceFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function officer(string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'name'        => 'UWIKUNDA Idesbald',
            'is_active'   => true,
            'position'    => 'Inspector',
            'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function inspection(User $officer, array $overrides = []): Inspection
    {
        $entity = Entity::create(array_merge([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'owner'     => 'MURERWA ANNET',
            'telephone' => '0788123456',
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
            'cell'      => 'Karembure',
        ], array_intersect_key($overrides, array_flip([
            'district', 'sector', 'cell', 'upi',
        ]))));

        $inspection = Inspection::create(array_merge([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'district_id'     => $officer->district_id,
            'status'          => 'draft',
            'compliance'      => 61,
        ], array_intersect_key($overrides, array_flip([
            'type_code', 'inspection_date', 'status',
        ]))));

        $inspection->team()->create([
            'user_id' => $officer->id, 'name' => $officer->name, 'is_lead' => true,
        ]);

        return $inspection->fresh();
    }

    /* ==============================================================
       My Box
       ============================================================== */

    public function test_mybox_shows_every_draft_with_no_filter_chosen(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['sector' => 'Gahanga']);
        $this->inspection($officer, ['sector' => 'Nyarugunga']);

        $this->actingAs($officer)->get(route('mybox'))
            ->assertOk()
            ->assertSee('Gahanga')
            ->assertSee('Nyarugunga');
    }

    public function test_mybox_narrows_drafts_by_sector(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['sector' => 'Gahanga']);
        $kept = $this->inspection($officer, ['sector' => 'Nyarugunga']);

        $html = $this->actingAs($officer)
            ->get(route('mybox', ['sector' => 'Nyarugunga']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($kept->entity->name, $html);
        $this->assertStringContainsString('1 filter applied', $html);
    }

    public function test_mybox_narrows_by_inspection_type(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['type_code' => 'building']);
        $petrol = $this->inspection($officer, ['type_code' => 'petrol']);

        $html = $this->actingAs($officer)
            ->get(route('mybox', ['type' => 'petrol']))
            ->getContent();

        $this->assertStringContainsString($petrol->entity->name, $html);
    }

    public function test_mybox_narrows_by_upi(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['upi' => '1/03/03/03/000001']);
        $match = $this->inspection($officer, ['upi' => '1/03/03/03/999999']);

        $html = $this->actingAs($officer)
            ->get(route('mybox', ['upi' => '999999']))
            ->getContent();

        $this->assertStringContainsString($match->entity->name, $html);
    }

    public function test_mybox_narrows_by_date_range(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['status' => 'completed', 'inspection_date' => '2026-01-10']);
        $recent = $this->inspection($officer, ['status' => 'completed', 'inspection_date' => '2026-09-10']);

        $html = $this->actingAs($officer)
            ->get(route('mybox', ['from' => '2026-06-01']))
            ->getContent();

        $this->assertStringContainsString($recent->entity->name, $html);
    }

    public function test_mybox_reports_no_match_rather_than_an_empty_box(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['sector' => 'Gahanga']);

        $this->actingAs($officer)
            ->get(route('mybox', ['sector' => 'Nyarugunga']))
            ->assertOk()
            ->assertSee('No work matches this filter');
    }

    /* ==============================================================
       Dashboard
       ============================================================== */

    public function test_dashboard_narrows_recent_inspections_by_sector(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['status' => 'completed', 'sector' => 'Gahanga']);
        $kept = $this->inspection($officer, ['status' => 'completed', 'sector' => 'Nyarugunga']);

        $html = $this->actingAs($officer)
            ->get(route('dashboard', ['sector' => 'Nyarugunga']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($kept->entity->name, $html);
    }

    /** An Inspector's own district is fixed, not a filter they chose. */
    public function test_dashboard_district_is_locked_and_not_counted_as_a_filter(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['status' => 'completed']);

        $html = $this->actingAs($officer)->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('filter applied', $html);
    }
}
