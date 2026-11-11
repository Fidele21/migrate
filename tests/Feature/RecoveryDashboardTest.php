<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The Recovery Officer's own dashboard: what is owed, what has been
 * paid, and where - narrowed by district, sector, status and time, the
 * same filter bar every other screen in the app uses.
 */
class RecoveryDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    public function test_the_dashboard_loads_for_a_recovery_officer(): void
    {
        $this->fine(Fine::CONFIRMED, 'Kicukiro');

        $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('IDMS Fine recovery')
            ->assertSee('Total Fine');
    }

    /** An Assistant Recovery Officer reaches the same city-wide register a Recovery Officer does. */
    public function test_the_dashboard_also_loads_for_an_assistant_recovery_officer(): void
    {
        $this->fine(Fine::CONFIRMED, 'Kicukiro');

        $intern = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $intern->assignRole('Assistant Recovery Officer');

        $this->actingAs($intern->fresh())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('IDMS Fine recovery');
    }

    /** A proposal is not a debt - it never reaches the totals at all. */
    public function test_a_proposed_fine_is_excluded_from_the_totals(): void
    {
        $this->fine(Fine::PROPOSED, 'Kicukiro', 1000000);
        $this->fine(Fine::CONFIRMED, 'Kicukiro', 2000000);

        $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('2,000,000')
            ->assertDontSee('3,000,000');
    }

    /** Waived and cancelled fines are no longer a debt either. */
    public function test_waived_and_cancelled_fines_are_excluded(): void
    {
        $this->fine(Fine::WAIVED, 'Kicukiro', 5000000);
        $this->fine(Fine::CONFIRMED, 'Kicukiro', 2000000);

        $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('2,000,000')
            ->assertDontSee('7,000,000');
    }

    /** The status filter narrows the whole page to one sub-status. */
    public function test_the_status_filter_narrows_to_one_sub_status(): void
    {
        $this->fine(Fine::CONFIRMED, 'Kicukiro', 1000000);
        $this->fine(Fine::PAID, 'Kicukiro', 4000000);

        $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard', ['status' => Fine::PAID]))
            ->assertOk()
            ->assertSee('4,000,000')
            ->assertDontSee('1,000,000');
    }

    /** The district filter narrows it the same way as every other screen. */
    public function test_the_district_filter_narrows_the_totals(): void
    {
        $this->fine(Fine::CONFIRMED, 'Kicukiro', 1000000);
        $this->fine(Fine::CONFIRMED, 'Gasabo', 3000000);

        $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard', ['district' => 'Gasabo']))
            ->assertOk()
            ->assertSee('3,000,000')
            ->assertDontSee('4,000,000');
    }

    /** A custom date range is read from its own from/to pair. */
    public function test_a_custom_period_range_is_honoured(): void
    {
        $inFine  = $this->fine(Fine::CONFIRMED, 'Kicukiro', 1000000);
        $inFine->forceFill(['proposed_at' => '2026-02-10'])->save();

        $outFine = $this->fine(Fine::CONFIRMED, 'Kicukiro', 9000000);
        $outFine->forceFill(['proposed_at' => '2020-01-01'])->save();

        $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard', [
                'period' => 'custom', 'from' => '2026-01-01', 'to' => '2026-03-01',
            ]))
            ->assertOk()
            ->assertSee('1,000,000')
            ->assertDontSee('9,000,000');
    }

    /** With no fines at all, the dashboard still renders. */
    public function test_the_dashboard_renders_with_no_fines(): void
    {
        $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('IDMS Fine recovery');
    }

    /**
     * The collection trend buckets by when a fine was confirmed, not
     * when it happened to be paid - paid and unpaid are two outcomes
     * of the same cohort, not two series pulled from different dates.
     */
    public function test_a_confirmed_fine_splits_into_collected_and_unpaid_in_the_trend(): void
    {
        $fine = $this->fine(Fine::PART_PAID, 'Kicukiro', 5000000);
        $fine->forceFill(['amount_paid' => 2000000, 'confirmed_at' => now()])->save();

        DB::table('fine_payments')->insert([
            'fine_id'     => $fine->id,
            'amount'      => 2000000,
            'paid_on'     => now()->toDateString(),
            'recorded_by' => $this->officer()->id,
            'created_at'  => now(),
        ]);

        $html = $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))->assertOk()->getContent();

        preg_match('/var monthly\s*=\s*(\[.*?\]);/s', $html, $m);
        $this->assertNotEmpty($m, 'monthly data was not found in the page');
        $monthly = json_decode($m[1], true);

        $this->assertEquals(2000000, $monthly[0]['collected']);
        $this->assertEquals(3000000, $monthly[0]['unpaid']);
    }

    /**
     * The trend's time axis is the day the letter went out, not the
     * day the platform confirmed the fine - that is the day the
     * premises was actually told what it owes, and so the day the
     * debt was registered. A fine served in June and confirmed here
     * today belongs to June.
     */
    public function test_the_trend_dates_a_fine_by_its_paper_letter(): void
    {
        $fine = $this->fine(Fine::CONFIRMED, 'Kicukiro', 4000000);
        $fine->forceFill([
            'issued_on'    => now()->subMonths(5)->startOfMonth()->toDateString(),
            'confirmed_at' => now(),
        ])->save();

        $monthly = $this->monthly();

        $this->assertCount(1, $monthly);
        $this->assertSame(now()->subMonths(5)->format('M Y'), $monthly[0]['label'],
            'The bar belongs to the month the letter was issued, not the month it was confirmed.');
    }

    /** And for a fine raised here, the City's own letter once it is issued. */
    public function test_the_trend_dates_a_fine_by_its_issued_platform_letter(): void
    {
        $fine = $this->fine(Fine::CONFIRMED, 'Kicukiro', 4000000);

        Document::create([
            'inspection_id' => $fine->inspection_id,
            'type'          => 'letter',
            'status'        => Document::ISSUED,
            'title'         => 'Enforcement letter',
            'created_by'    => $this->officer()->id,
        ])->forceFill(['issued_at' => now()->subMonths(3)])->save();

        $monthly = $this->monthly();

        $this->assertCount(1, $monthly);
        $this->assertSame(now()->subMonths(3)->format('M Y'), $monthly[0]['label']);
    }

    /**
     * A fine whose letter has not gone out yet still has to appear, or
     * every total on the trend quietly shrinks. It falls back to the
     * day it was confirmed here - the nearest registration date the
     * platform still holds.
     */
    public function test_a_fine_with_no_issued_letter_falls_back_to_its_confirmation(): void
    {
        $this->fine(Fine::CONFIRMED, 'Kicukiro', 4000000);

        $monthly = $this->monthly();

        $this->assertCount(1, $monthly);
        $this->assertSame(now()->format('M Y'), $monthly[0]['label']);
        $this->assertEquals(4000000, $monthly[0]['unpaid']);
    }

    /** The monthly trend series the page hands to its chart. */
    private function monthly(): array
    {
        $html = $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))->assertOk()->getContent();

        preg_match('/var monthly\s*=\s*(\[.*?\]);/s', $html, $m);
        $this->assertNotEmpty($m, 'monthly data was not found in the page');

        return json_decode($m[1], true);
    }

    /**
     * The year picker offers every year back to 2022, and each one
     * holds all twelve months - zero-filled where nothing was
     * confirmed - so a fine from one month never lands anywhere but
     * its own slot in its own year.
     */
    public function test_the_year_picker_offers_every_year_back_to_2022_zero_filled(): void
    {
        $fine = $this->fine(Fine::CONFIRMED, 'Kicukiro', 4000000);
        $fine->forceFill(['confirmed_at' => '2023-03-15'])->save();

        $html = $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))->assertOk()->getContent();

        preg_match('/var monthlyByYear\s*=\s*(\{.*?\});/s', $html, $m);
        $this->assertNotEmpty($m, 'monthlyByYear data was not found in the page');
        $byYear = json_decode($m[1], true);

        $this->assertArrayHasKey('2022', $byYear);
        $this->assertArrayHasKey((string) now()->year, $byYear);

        $this->assertCount(12, $byYear['2023']);
        $this->assertSame('Mar', $byYear['2023'][2]['label']);
        $this->assertEquals(4000000, $byYear['2023'][2]['unpaid']);
        $this->assertEquals(0, $byYear['2023'][2]['collected']);

        $this->assertEquals(0, $byYear['2023'][0]['unpaid'],
            'a month with nothing confirmed is zero, not absent');
    }

    /**
     * The yearly chart is zero-filled the same way the monthly one is
     * - every year from 2022 to the current one gets a bar, whether or
     * not it has a confirmed fine yet, so the current year is never
     * simply missing from the trend for having nothing confirmed so far.
     */
    public function test_the_yearly_trend_includes_every_year_even_with_nothing_confirmed_yet(): void
    {
        $fine = $this->fine(Fine::CONFIRMED, 'Kicukiro', 1500000);
        $fine->forceFill(['confirmed_at' => '2022-06-01'])->save();

        $html = $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))->assertOk()->getContent();

        preg_match('/var yearly\s*=\s*(\[.*?\]);/s', $html, $m);
        $this->assertNotEmpty($m, 'yearly data was not found in the page');
        $yearly = json_decode($m[1], true);

        $labels = array_column($yearly, 'label');
        $this->assertContains('2022', $labels);
        $this->assertContains((string) now()->year, $labels,
            'the current year must appear even with nothing confirmed in it yet');

        $currentYearRow = $yearly[array_search((string) now()->year, $labels, true)];
        $this->assertEquals(0, $currentYearRow['collected']);
        $this->assertEquals(0, $currentYearRow['unpaid']);

        $this->assertSame($labels, array_values(array_unique($labels)),
            'each year appears exactly once');
    }

    /** Each stat card opens the Fine Register already scoped to the rows it totals. */
    public function test_each_stat_card_links_to_its_own_scope_in_the_register(): void
    {
        $this->fine(Fine::CONFIRMED, 'Kicukiro');

        $html = $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))->assertOk()->getContent();

        $this->assertStringContainsString(route('fine.index', ['scope' => 'recoverable']), $html);
        $this->assertStringContainsString(route('fine.index', ['status' => Fine::PAID]), $html);
        $this->assertStringContainsString(route('fine.index', ['scope' => 'unpaid']), $html);
        $this->assertStringContainsString(route('fine.index', ['scope' => 'pending']), $html);
        $this->assertStringContainsString(route('fine.index', ['scope' => 'overdue']), $html);
    }

    /** A district bar's drill-through keeps the dashboard's own filters and narrows by that district. */
    public function test_a_location_bar_links_to_the_register_filtered_to_that_district(): void
    {
        $this->fine(Fine::CONFIRMED, 'Kicukiro');

        $html = $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard'))->assertOk()->getContent();

        $this->assertContains(route('fine.index', ['district' => 'Kicukiro']), $this->locationPrimaryUrls($html));
    }

    /** The current status filter rides along into a location drill-through too. */
    public function test_a_location_bar_keeps_the_active_status_filter(): void
    {
        $this->fine(Fine::PAID, 'Kicukiro');

        $html = $this->actingAs($this->recoveryOfficer())
            ->get(route('dashboard', ['status' => Fine::PAID]))->assertOk()->getContent();

        $this->assertContains(
            route('fine.index', ['status' => Fine::PAID, 'district' => 'Kicukiro']),
            $this->locationPrimaryUrls($html)
        );
    }

    /**
     * The chart's urls are embedded as a JS array via @json(), which
     * HTML/JS-escapes "&" and "/" - so a raw route() string never
     * appears verbatim in the markup. Pulling the array back out and
     * decoding it is what a browser would actually receive. "primary"
     * is the district dimension for a Recovery Officer (district/sector
     * toggle) - see DashboardController::recovery()'s isSectorBound()
     * branch for the sector/cell equivalent a Sector Revenue Officer gets.
     */
    private function locationPrimaryUrls(string $html): array
    {
        preg_match('/var locationPrimaryUrls\s*=\s*(\[.*?\]);/s', $html, $m);
        $this->assertNotEmpty($m, 'locationPrimaryUrls was not found in the page');

        return json_decode($m[1], true);
    }

    private function recoveryOfficer(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Recovery Officer');

        return $user->fresh();
    }

    private ?User $officer = null;

    private function officer(): User
    {
        return $this->officer ??= User::factory()->create(['is_active' => true]);
    }

    private function fine(string $status, string $district, float $amount = 3000000): Fine
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'owner'     => 'TEST OWNER',
            'district'  => $district,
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
            'amount'        => $amount,
            'amount_paid'   => in_array($status, [Fine::PAID], true) ? $amount : 0,
            'currency'      => 'RWF',
            'reason'        => 'Occupation without permit',
            'proposed_by'   => $this->officer()->id,
            'proposed_at'   => now(),
            'confirmed_at'  => in_array($status, [Fine::CONFIRMED, Fine::PART_PAID, Fine::PAID], true) ? now() : null,
            'due_date'      => now()->addDays(30),
        ])->fresh();
    }
}
