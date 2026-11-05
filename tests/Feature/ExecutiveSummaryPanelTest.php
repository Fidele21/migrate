<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\Inspection;
use App\Models\User;
use App\Services\TypeSummary;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\FaultScheduleSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Summary — each inspection type read through its own named
 * findings. See TypeSummary and the panel in dashboard/executive.
 *
 * What is asserted here is the one thing the panel exists for: that a
 * figure and the list it opens are the same set. The unit works from
 * these counts — "thirty-one without permit" becomes thirty-one site
 * visits — so a number that does not match its own rows is worse than
 * no number at all.
 */
class ExecutiveSummaryPanelTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FaultScheduleSeeder::class);
    }

    private function mayor(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Lord Mayor');

        return $user->fresh();
    }

    private function site(string $name, string $district = 'Gasabo'): Entity
    {
        return Entity::create([
            'type_code' => 'BUILDING',
            'name'      => $name,
            'district'  => $district,
            'sector'    => 'Remera',
            'latitude'  => -1.9706,
            'longitude' => 30.1044,
        ]);
    }

    /** One completed construction inspection, optionally with faults against it. */
    private function visit(Entity $site, float $compliance, array $faultCodes = [],
                           ?array $decision = null, array $overrides = []): Inspection
    {
        $officer = User::factory()->create(['is_active' => true]);
        $officer->assignRole('Inspector');

        $inspection = Inspection::create(array_merge([
            'entity_id'       => $site->id,
            'type_code'       => 'construction',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'district_id'     => District::where('name', $site->district)->value('id'),
            'status'          => 'completed',
            'compliance'      => $compliance,
            'decision'        => $decision,
        ], $overrides));

        foreach ($faultCodes as $code) {
            DB::table('inspection_faults')->insert([
                'inspection_id' => $inspection->id,
                'fault_id'      => Fault::where('type_code', 'construction')
                                        ->where('code', $code)->value('id'),
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        return $inspection;
    }

    private function table(array $query = []): array
    {
        $this->actingAs($this->mayor());

        return app(TypeSummary::class)->table($query, 'construction');
    }

    private function figure(array $table, string $key): int
    {
        return collect($table['columns'])->firstWhere('key', $key)['count'];
    }

    public function test_the_tile_is_named_the_summary_and_opens_the_panel(): void
    {
        $this->visit($this->site('A SITE'), 60);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('<span>The Summary</span>', $html);
        $this->assertStringContainsString('data-chart="list-summary"', $html);
        $this->assertStringContainsString('id="list-summary"', $html);

        /* The name it used to carry is gone, not merely joined. */
        $this->assertStringNotContainsString('Activities with work', $html);
        $this->assertStringNotContainsString('id="list-activities"', $html);
    }

    /** Every column of the construction table is drawn, in the unit's own words. */
    public function test_the_panel_carries_the_ongoing_construction_table(): void
    {
        $this->visit($this->site('A SITE'), 60);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Ongoing construction', $html);

        foreach ([
            'Total Inspection', 'Comply', 'Expired Permit', 'Without permit',
            'Without foundation Inspection', 'Deviation', 'No Insurance',
            'Without occupation permit', 'Without contractor or supervisor',
            'Removal (full or partial)', 'Not Comply',
        ] as $column) {
            $this->assertStringContainsString($column, $html);
        }
    }

    /**
     * Each named finding is counted from the fault recorded against
     * the visit, not from the checklist mark. A site scoring badly on
     * "permit valid and not expired" has not been found to be building
     * on an expired permit; fault 10 is the City saying so.
     */
    public function test_each_column_counts_the_faults_it_stands_for(): void
    {
        $this->visit($this->site('EXPIRED'), 60, ['10']);
        $this->visit($this->site('NO PERMIT'), 60, ['1']);
        $this->visit($this->site('NO PERMIT TOO'), 60, ['3']);
        $this->visit($this->site('NO FOUNDATION'), 60, ['4']);
        $this->visit($this->site('DEVIATED'), 60, ['13']);
        $this->visit($this->site('UNINSURED'), 60, ['16']);
        $this->visit($this->site('OCCUPIED'), 60, ['5']);
        $this->visit($this->site('NOBODY IN CHARGE'), 60, ['9']);
        $this->visit($this->site('CLEAN'), 99);

        $table = $this->table();

        $this->assertSame(9, $table['total']);
        $this->assertSame(1, $this->figure($table, 'expired_permit'));
        $this->assertSame(2, $this->figure($table, 'without_permit'));
        $this->assertSame(1, $this->figure($table, 'without_foundation'));
        $this->assertSame(1, $this->figure($table, 'deviation'));
        $this->assertSame(1, $this->figure($table, 'no_insurance'));
        $this->assertSame(1, $this->figure($table, 'without_occupation'));
        $this->assertSame(1, $this->figure($table, 'without_contractor'));
    }

    /**
     * A column standing for several faults counts the site once. Three
     * ways of starting without a permit are one question to the reader
     * of this row, and a site flagged with two of them is one site.
     */
    public function test_a_site_flagged_with_two_faults_of_one_column_is_counted_once(): void
    {
        $this->visit($this->site('TWICE FLAGGED'), 60, ['1', '2', '3']);

        $this->assertSame(1, $this->figure($this->table(), 'without_permit'));
    }

    /**
     * Comply and Not Comply partition the scope: they add to the
     * total and nothing is in both. Comply is Inspection::isCompliant()
     * exactly — the team's decision where they made one, the score
     * where they did not — so the panel and the inspection record can
     * never disagree about a single visit.
     */
    public function test_comply_and_not_comply_partition_the_total(): void
    {
        $this->visit($this->site('BY SCORE'), 99);
        $this->visit($this->site('BY SCORE TOO'), 97.9);
        $this->visit($this->site('DECIDED COMPLIANT'), 40, [], [Inspection::DECISION_COMPLIANT]);

        /* Compliant must stand alone: chosen alongside a fine, it is
           not a compliant premises. */
        $this->visit($this->site('COMPLIANT AND FINED'), 99,
            [], [Inspection::DECISION_COMPLIANT, Inspection::DECISION_FINE]);

        $table = $this->table();

        $this->assertSame(4, $table['total']);
        $this->assertSame(2, $this->figure($table, 'comply'));
        $this->assertSame(2, $this->figure($table, 'not_comply'));
        $this->assertSame(
            $table['total'],
            $this->figure($table, 'comply') + $this->figure($table, 'not_comply')
        );
    }

    /** Removal is the decision the team recorded, however it was reached. */
    public function test_removal_counts_the_recorded_decision(): void
    {
        $this->visit($this->site('TO BE REMOVED'), 30,
            [], [Inspection::DECISION_FINE, Inspection::DECISION_REMOVAL]);
        $this->visit($this->site('FINED ONLY'), 30, [], [Inspection::DECISION_FINE]);

        $this->assertSame(1, $this->figure($this->table(), 'removal'));
    }

    /**
     * The scope the page is read under is the scope the figures are
     * counted under — a draft is not an inspection, and neither is a
     * deleted one or one outside the district being read.
     */
    public function test_the_figures_answer_to_the_scope_the_page_is_read_under(): void
    {
        $this->visit($this->site('GASABO SITE', 'Gasabo'), 60, ['1']);
        $this->visit($this->site('KICUKIRO SITE', 'Kicukiro'), 60, ['1']);
        $this->visit($this->site('STILL A DRAFT'), 60, ['1'], null, ['status' => 'draft']);
        $this->visit($this->site('DELETED'), 60, ['1'])->delete();

        $this->assertSame(2, $this->table()['total']);
        $this->assertSame(1, $this->table(['district' => 'Gasabo'])['total']);
        $this->assertSame(1, $this->figure($this->table(['district' => 'Gasabo']), 'without_permit'));
    }

    /**
     * The point of the whole panel: every figure opens exactly the
     * rows it counted.
     */
    public function test_every_figure_opens_exactly_the_rows_it_counted(): void
    {
        $this->visit($this->site('EXPIRED SITE'), 60, ['10']);
        $this->visit($this->site('UNPERMITTED SITE'), 44, ['1', '16']);
        $this->visit($this->site('CLEAN SITE'), 99);

        $table = $this->table();

        foreach ($table['columns'] as $col) {
            $rows = $this->actingAs($this->mayor())
                ->get(route('dashboard.list', [
                    'pane' => 'summary', 'for' => 'construction', 'col' => $col['key'],
                ]))
                ->assertOk()
                ->getContent();

            $this->assertSame(
                $col['count'],
                substr_count($rows, '<tr class="rowclick"'),
                $col['label'] . ' opened a list that does not match its own figure'
            );
        }

        /* And the rows are the right ones, not merely the right
           number of them. */
        $expired = $this->actingAs($this->mayor())
            ->get(route('dashboard.list', [
                'pane' => 'summary', 'for' => 'construction', 'col' => 'expired_permit',
            ]))->assertOk()->getContent();

        $this->assertStringContainsString('EXPIRED SITE', $expired);
        $this->assertStringNotContainsString('UNPERMITTED SITE', $expired);
    }

    /** A figure that counted nothing is a zero, not a link to an empty panel. */
    public function test_a_column_with_nothing_in_it_is_not_offered_as_a_link(): void
    {
        $this->visit($this->site('A CLEAN SITE'), 99);

        $html = $this->actingAs($this->mayor())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString(
            route('dashboard.list', ['pane' => 'summary', 'for' => 'construction', 'col' => 'removal']),
            $html
        );
        $this->assertStringContainsString('<span class="sum-nil">0</span>', $html);
    }

    /**
     * An invented type or column is a 404 and not an empty list. A
     * figure that opens nothing is a bug, and the panel has to say so
     * for it to be found.
     */
    public function test_an_unknown_type_or_column_is_not_served(): void
    {
        $this->actingAs($this->mayor())
            ->get(route('dashboard.list', ['pane' => 'summary', 'for' => 'construction', 'col' => 'invented']))
            ->assertNotFound();

        $this->actingAs($this->mayor())
            ->get(route('dashboard.list', ['pane' => 'summary', 'for' => 'petrol', 'col' => 'total']))
            ->assertNotFound();

        $this->actingAs($this->mayor())
            ->get(route('dashboard.list', ['pane' => 'summary']))
            ->assertNotFound();
    }

    /**
     * The panel is the dashboard's own data and may not become a way
     * around who the dashboard is for.
     */
    public function test_an_officer_may_not_open_the_summary(): void
    {
        $officer = User::factory()->create(['is_active' => true]);
        $officer->assignRole('Inspector');

        $this->actingAs($officer)
            ->get(route('dashboard.list', ['pane' => 'summary', 'for' => 'construction', 'col' => 'total']))
            ->assertForbidden();
    }

    /**
     * Narrowed to an activity with no table of its own, the Summary
     * shows none rather than showing construction's figures under
     * somebody else's heading.
     */
    public function test_a_type_without_a_table_shows_none(): void
    {
        $this->visit($this->site('A SITE'), 60, ['1']);

        $html = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'building']))
            ->assertOk()->getContent();

        $this->assertStringNotContainsString('Ongoing construction', $html);
        $this->assertStringContainsString('id="list-summary"', $html);

        /* And narrowed to construction, it shows that one. */
        $narrowed = $this->actingAs($this->mayor())
            ->get(route('dashboard', ['type' => 'construction']))
            ->assertOk()->getContent();

        $this->assertStringContainsString('Ongoing construction', $narrowed);
    }
}
