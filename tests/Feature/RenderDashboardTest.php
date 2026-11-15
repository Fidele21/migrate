<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Writes the recovery dashboard to a file so a real browser can open
 * it - see tests/Browser/smoke.mjs, and `npm run smoke`.
 *
 * Not an assertion about the page so much as a fixture for one. The
 * register is seeded with a spread that exercises every panel: fines
 * settled, part paid and untouched; arrears in the 61-90 and over-90
 * bands and one not yet due; letters issued in different months so
 * the trend has more than one bar; and a payment left unconfirmed so
 * the awaiting panel has something in it.
 *
 * Grouped as 'render' so it stays out of the ordinary run - it exists
 * to produce a file, and a build server has no browser to open it
 * with: `php artisan test --filter=RenderDashboardTest`.
 */
#[Group('render')]
class RenderDashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_writes_the_recovery_dashboard(): void
    {
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $inspector = User::factory()->create(['is_active' => true]);
        $inspector->assignRole('Inspector');

        $assistant = User::factory()->create(['is_active' => true, 'name' => 'Mukamana Alice']);
        $assistant->assignRole('Assistant Recovery Officer');

        /* [district, sector, amount, paid, days to due (negative = past), letter issued N months ago] */
        $register = [
            ['Kicukiro', 'Gahanga',    9_400_000,         0, -200, 3],
            ['Kicukiro', 'Niboye',     6_200_000, 6_200_000,  -40, 0],
            ['Gasabo',   'Remera',    12_350_000, 1_000_000,  -75, 9],
            ['Gasabo',   'Kimironko',  3_100_000,         0,   20, 0],
            ['Nyarugenge', 'Nyamirambo', 4_800_000, 4_800_000, -15, 0],
            ['Gasabo',   'Gisozi',     7_700_000,         0, -310, 0],
        ];

        foreach ($register as [$district, $sector, $amount, $paid, $due, $letterAge]) {
            $entity = Entity::create([
                'type_code' => 'BUILDING',
                'name'      => strtoupper(fake()->company()),
                'owner'     => fake()->name(),
                'district'  => $district,
                'sector'    => $sector,
            ]);

            $inspection = Inspection::create([
                'entity_id' => $entity->id, 'type_code' => 'building',
                'inspection_date' => now()->subMonths(6)->toDateString(), 'status' => 'completed',
                'compliance' => 54, 'inspector_id' => $inspector->id, 'inspector_name' => $inspector->name,
            ]);

            Fine::create([
                'entity_id'    => $entity->id,
                'inspection_id' => $inspection->id,
                'district_id'  => District::where('name', $district)->value('id'),
                'status'       => $paid >= $amount ? Fine::PAID : ($paid > 0 ? Fine::PART_PAID : Fine::CONFIRMED),
                'amount'       => $amount,
                'amount_paid'  => $paid,
                'currency'     => 'RWF',
                'reason'       => 'Occupation without permit',
                'proposed_by'  => $inspector->id,
                'proposed_at'  => now(),
                'confirmed_at' => now(),
                'due_date'     => now()->addDays($due),
            ]);

            if ($letterAge) {
                Document::create([
                    'inspection_id' => $inspection->id, 'type' => 'letter',
                    'status' => Document::ISSUED, 'title' => 'Enforcement letter',
                    'created_by' => $inspector->id,
                ])->forceFill(['issued_at' => now()->subMonths($letterAge)])->save();
            }
        }

        /* One payment left waiting, so the awaiting panel is not empty. */
        $this->actingAs($assistant)->post(
            route('fine.pay', Fine::where('status', Fine::CONFIRMED)->first()),
            [
                'amount' => 150000, 'paid_on' => now()->subDays(20)->toDateString(),
                'method' => 'Bank of Kigali (BK)', 'reference' => 'DEP-0001',
            ]
        );

        $officer = User::factory()->create(['is_active' => true, 'name' => 'Uwase Clarisse']);
        $officer->assignRole('Recovery Officer');

        $html = $this->actingAs($officer->fresh())
            ->get(route('recovery.pilot'))->assertOk()->getContent();

        $path = storage_path('app/smoke');
        is_dir($path) || mkdir($path, 0777, true);
        file_put_contents("{$path}/recovery.html", $html);

        /* JSON escapes the slash in the component name, so the page
           object is checked for rather than the literal path. */
        $this->assertStringContainsString('data-page', $html);
        $this->assertStringContainsString('Dashboard', $html);
    }
}
