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
        $this->assertStringContainsString('fb-reset live', $html);
        $this->assertStringContainsString('<i>1</i>', $html);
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

    /**
     * Awaiting your action is split by inspection type, so an officer
     * whose work is really only one or two types can see at a glance
     * how much of a mixed pile is actually theirs.
     *
     * It was a row of clickable counting boxes above a flat table. It
     * is now a band inside the table itself, which says the same thing
     * in the same glance without a row of its own, and leaves the rows
     * underneath each band ordered by how long they have waited. The
     * filter still narrows the page to one type, which is what the
     * boxes were for.
     */
    public function test_mybox_splits_awaiting_action_by_inspection_type(): void
    {
        $chief = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $chief->assignRole('Chief Inspector');
        $chief = $chief->fresh();

        $building = $this->inspection($this->officer(), ['type_code' => 'building']);
        $petrol   = $this->inspection($this->officer(), ['type_code' => 'petrol']);

        Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'status' => Document::PENDING_CHIEF,
            'district_id' => $building->district_id, 'title' => 'Notice', 'inspection_id' => $building->id,
            'created_by' => $building->inspector_id, 'submitted_at' => now(),
        ]);
        Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement', 'status' => Document::PENDING_CHIEF,
            'district_id' => $petrol->district_id, 'title' => 'Notice', 'inspection_id' => $petrol->id,
            'created_by' => $petrol->inspector_id, 'submitted_at' => now(),
        ]);

        $html = $this->actingAs($chief)->get(route('mybox'))
            ->assertOk()
            ->assertSee('Occupied Building')
            ->assertSee('Petrol Station')
            ->getContent();

        $this->assertSame(2, substr_count($html, 'tr class="grp"'),
            'a band per inspection type in the review queue');

        $this->actingAs($chief)
            ->get(route('mybox', ['type' => 'petrol']))
            ->assertOk()
            ->assertDontSee($building->entity->upi)
            ->assertSee($petrol->entity->upi);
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

    public function test_dashboard_narrows_recent_inspections_by_cell(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['status' => 'completed', 'cell' => 'Karembure']);
        $kept = $this->inspection($officer, ['status' => 'completed', 'cell' => 'Kamashashi']);

        $html = $this->actingAs($officer)
            ->get(route('dashboard', ['cell' => 'Kamashashi']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($kept->entity->name, $html);
    }

    public function test_dashboard_narrows_recent_inspections_by_date_range(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['status' => 'completed', 'inspection_date' => '2026-01-10']);
        $recent = $this->inspection($officer, ['status' => 'completed', 'inspection_date' => '2026-09-10']);

        $html = $this->actingAs($officer)
            ->get(route('dashboard', ['from' => '2026-06-01']))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString($recent->entity->name, $html);
    }

    /**
     * The Inspector dashboard's From/To inputs are plain date fields, not
     * the date-button/popover the Recovery dashboard uses - the shared
     * filter-bar script must bind them generically (any input[type=date]
     * outside a .date-pop) rather than only through that popover's own
     * wiring, or picking a date here would silently do nothing.
     */
    public function test_the_date_inputs_are_wired_to_auto_submit_without_a_popover(): void
    {
        $officer = $this->officer();
        $this->inspection($officer);

        $html = $this->actingAs($officer)->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString(
            "querySelectorAll('input[type=date]')", $html,
            'the shared script no longer auto-binds plain date inputs'
        );
    }

    /** An Inspector's own district is fixed, not a filter they chose. */
    public function test_dashboard_district_is_locked_and_not_counted_as_a_filter(): void
    {
        $officer = $this->officer();
        $this->inspection($officer, ['status' => 'completed']);

        $html = $this->actingAs($officer)->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('fb-reset live', $html);
    }
}
