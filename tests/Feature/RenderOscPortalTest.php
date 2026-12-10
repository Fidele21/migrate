<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\InspectionFault;
use App\Models\OscAction;
use App\Models\OscPermit;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\FaultScheduleSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * Writes the One Stop Center portal to a file so a real browser can open
 * it - the same arrangement RenderDashboardTest uses for the recovery
 * desk, and for the same reason: PHPUnit proves the server hands over
 * the right rows and can say nothing at all about whether the charts
 * draw, the tiles line up, or a long applicant name pushes a table off
 * the page.
 *
 *   php artisan test --filter=RenderOscPortalTest
 *   node tests/Browser/osc-portal.mjs
 *
 * Not an assertion about the page so much as a fixture for one. The
 * register is seeded with a spread that exercises every panel: permits
 * across several kinds and several months so both chart series have
 * more than one point; reviews compliant, incompliant and signed off
 * deciding nothing, so the outcome ring draws all three of its
 * segments; one incompliant review answered and two not, so the
 * worklist and the "Pending" tab are both populated; one review left
 * unsealed, which must appear on none of these pages at all; fines, a
 * removal order and a fault so the issue register is not empty; and two
 * orders to close or remove, one signed off and one still in draft, so
 * the parcel page's own panel for them draws both stages side by side.
 *
 * Grouped as 'render' so it stays out of the ordinary run - it exists to
 * produce a file, and a build server has no browser to open it with.
 */
#[Group('render')]
class RenderOscPortalTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_writes_the_osc_portal(): void
    {
        /* Faked so the scanned letter below actually exists: a scan is
           only a scan if the file is on a disk - see
           Document::hasScan() - and without one the parcel page draws
           the reference without the link, which is the state this
           fixture is not trying to show. */
        \Illuminate\Support\Facades\Storage::fake('local');

        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $inspector = User::factory()->create(['is_active' => true, 'name' => 'Habimana Eric']);
        $inspector->assignRole('Inspector');

        $officer = User::factory()->create([
            'is_active' => true, 'name' => 'Uwimana Diane', 'district_id' => null,
        ]);
        $officer->assignRole('Director of OSC');

        /* [UPI, premises, owner, district, sector, kind, months ago, outcome] */
        $files = [
            ['1/01/02/03/1201', 'KIMIHURURA PLAZA',  'MUGISHA Patrick', 'Gasabo',     'Kacyiru',     'ncp',   1, 'incompliant'],
            ['1/01/02/03/1202', 'REMERA COURT',      'MUKAMANA Alice',  'Gasabo',     'Remera',      'op',    2, 'compliant'],
            ['1/01/02/03/1203', 'GISOZI WORKS',      'NDAYISABA Jean',  'Gasabo',     'Gisozi',      'renew', 3, 'incompliant'],
            /* Unsealed: the Unit has started reading this file and
               nobody has signed it off, so the portal must not present
               it - see OscRegister::reviewQuery(). The permit is still
               loaded, and the register is meant to show a permit
               nobody has read yet. */
            ['1/02/05/03/4745', 'GAHANGA STORES',    'UWASE Clarisse',  'Kicukiro',   'Gahanga',     'mod',   4, 'unsealed'],
            ['1/02/05/03/4746', 'NIBOYE RESIDENCE',  'KAYITESI Grace',  'Kicukiro',   'Niboye',      'rwi',   5, 'compliant'],
            ['1/03/01/02/0881', 'NYAMIRAMBO HOUSE',  'BIZIMANA Eric',   'Nyarugenge', 'Nyamirambo',  'fence', 6, 'incompliant'],
            /* Read, signed off, and recording no finding either way.
               More than a quarter of the production register is in this
               state, so the fixture carries one: it is the third segment
               of the outcome ring and the fourth tab on the review
               list. */
            ['1/03/01/02/0882', 'KIYOVU OFFICES',    'MUTONI Sandrine', 'Nyarugenge', 'Nyarugenge',  'ncp',   8, 'undecided'],
            ['1/01/02/03/1204', 'KIMIRONKO MARKET',  'HAKIZIMANA Paul', 'Gasabo',     'Kimironko',   'rwo',  10, 'incompliant'],
        ];

        $incompliant = [];

        foreach ($files as $i => [$upi, $name, $owner, $district, $sector, $kind, $ago, $outcome]) {
            $premises = Entity::create([
                'type_code' => 'BUILDING',
                'name'      => $name,
                'owner'     => $owner,
                'upi'       => $upi,
                'telephone' => '078' . str_pad((string) (1000000 + $i), 7, '0'),
                'district'  => $district,
                'sector'    => $sector,
                'cell'      => $sector . ' I',
                'use_type'  => $i % 2 ? 'Commercial' : 'Residential',
                'zoning'    => $i % 2 ? 'C1' : 'R1',
                /* Spread across Kigali so the map has something with
                   real extent to fit its bounds to. */
                'latitude'  => -1.935 - ($i * 0.006),
                'longitude' => 30.055 + ($i * 0.009),
            ])->recordPrimaryParcel()->recordPrimaryZoning();

            $permitNumber = sprintf('CoK/OSC/2026/%04d', 800 + $i);

            OscPermit::create([
                'upi'                => $upi,
                'entity_id'          => $premises->id,
                'permit_number'      => $permitNumber,
                'kind'               => $kind,
                'application_number' => sprintf('APP-2026-%03d', 100 + $i),
                'applicant'          => $owner,
                'telephone'          => $premises->telephone,
                'project'            => ['Four-storey commercial block', 'Boundary wall',
                                         'Two-storey dwelling', 'Workshop extension'][$i % 4],
                'use_type'           => $premises->use_type,
                'district'           => $district,
                'sector'             => $sector,
                'cell'               => $premises->cell,
                'issued_on'          => now()->subMonths($ago)->toDateString(),
                /* One running out inside the month, one already past, the
                   rest well clear - so all three standings are drawn. */
                'expires_on'         => match ($i) {
                    0       => now()->addDays(12)->toDateString(),
                    2       => now()->subDays(30)->toDateString(),
                    default => now()->addMonths(12 - $ago)->toDateString(),
                },
                'loaded_by'          => $officer->id,
                'note'               => $i === 0
                    ? 'Granted on condition that the parking layout is resubmitted.'
                    : null,
            ]);

            $review = Inspection::create([
                'entity_id'       => $premises->id,
                'type_code'       => 'desk_review',
                'stage'           => $kind,
                'case_reference'  => sprintf('CoK/IU/2026/%04d', 500 + $i),
                'inspection_date' => now()->subMonths($ago)->addDays(9)->toDateString(),
                'reviewed_on'     => now()->subMonths($ago)->addDays(9)->toDateString(),
                'permit_number'   => $permitNumber,
                'inspector_id'    => $inspector->id,
                'inspector_name'  => $inspector->name,
                'district_id'     => District::where('name', $district)->value('id'),
                'status'          => $outcome === 'unsealed' ? Inspection::DRAFT : Inspection::COMPLETED,
                'decision'        => match ($outcome) {
                    'compliant'   => [Inspection::DECISION_COMPLIANT],
                    'incompliant' => [Inspection::DECISION_INCOMPLIANT],
                    default       => null,
                },
                'application_number' => sprintf('APP-2026-%03d', 100 + $i),
                'building_category'  => 'Category ' . (($i % 4) + 1),
                'observations'    => 'The structural drawings submitted with the application '
                                   . 'carry no engineer\'s stamp, and the site plan does not '
                                   . 'show the setback from the road reserve.',
                'recommendations' => 'Resubmit the stamped structural drawings and a site plan '
                                   . 'showing the setback before the permit is acted upon.',
            ]);

            /* The report behind the review, sealed for everything the
               portal is meant to show and left open for the one it is
               not. The seal is what admits a review to this portal at
               all - see OscRegister::reviewQuery(). */
            $review->documents()->create([
                'type'        => 'report',
                'status'      => $outcome === 'unsealed' ? 'draft' : 'approved',
                'district_id' => District::where('name', $district)->value('id'),
                'title'       => 'Desk review report',
                'created_by'  => $inspector->id,
                'sealed_at'   => $outcome === 'unsealed' ? null : now()->subMonths($ago)->addDays(12),
            ]);

            if ($outcome === 'incompliant') {
                $incompliant[] = $review;
            }
        }

        /* One of the three refused files answered and closed, so both the
           worklist and the "answered" tab have something in them. */
        $closed = $incompliant[0];

        OscAction::create([
            'inspection_id' => $closed->id,
            'upi'           => $closed->entity->upi,
            'action'        => 'applicant_informed',
            'detail'        => 'Telephoned the applicant on the day the review came back and '
                             . 'sent them the reviewer\'s findings by email.',
            'acted_on'      => now()->subDays(21)->toDateString(),
            'resolved'      => false,
            'actor_id'      => $officer->id,
            'actor_role'    => 'Director of OSC',
        ]);

        OscAction::create([
            'inspection_id' => $closed->id,
            'upi'           => $closed->entity->upi,
            'action'        => 'permit_withheld',
            'detail'        => 'No permit issues on this file until the stamped structural '
                             . 'drawings and the corrected site plan are supplied. The '
                             . 'applicant has been told in writing.',
            'acted_on'      => now()->subDays(14)->toDateString(),
            'resolved'      => true,
            'actor_id'      => $officer->id,
            'actor_role'    => 'Director of OSC',
        ]);

        /* Something owed, something ordered removed, and a fault - so the
           issue register and the district bars are not empty. */
        $register = [
            ['1/01/02/03/1201', 9_400_000,         0, false],
            ['1/01/02/03/1203', 6_200_000, 1_200_000, false],
            ['1/02/05/03/4745', 3_100_000, 3_100_000, true],
            ['1/03/01/02/0881', 4_800_000,         0, true],
        ];

        foreach ($register as $i => [$upi, $amount, $paid, $removal]) {
            $premises = Entity::where('upi', $upi)->firstOrFail();

            Fine::create([
                'entity_id'       => $premises->id,
                'district_id'     => District::where('name', $premises->district)->value('id'),
                'reference'       => sprintf('CoK/FINE/2026/%03d', 40 + $i),
                'status'          => $paid >= $amount && $amount > 0 ? Fine::PAID
                                   : ($paid > 0 ? Fine::PART_PAID : Fine::CONFIRMED),
                'amount'          => $amount,
                'amount_paid'     => $paid,
                'currency'        => 'RWF',
                'removal_ordered' => $removal,
                'reason'          => 'Building beyond what the permit allowed.',
                'proposed_by'     => $inspector->id,
                'proposed_at'     => now()->subMonths(2),
                'confirmed_at'    => now()->subMonths(2)->addDays(3),
            ]);
        }

        /* One fine served on a letter that was referenced, signed and
           scanned, so the parcel page's Letter column has a reference
           to link and a copy to open. */
        $served = Entity::where('upi', '1/01/02/03/1201')->firstOrFail();

        $letter = \App\Models\Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement',
            'inspection_id' => $served->inspections()->first()?->id,
            'status' => \App\Models\Document::ISSUED,
            'district_id' => District::where('name', 'Gasabo')->value('id'),
            'title' => $served->name, 'created_by' => $inspector->id,
        ]);

        $letter->forceFill([
            'approved_at'      => now()->subDays(30),
            'printed_at'       => now()->subDays(29),
            'reference_number' => '4821/07.01.14/' . now()->format('y'),
            'serial'           => 4821,
            'referenced_at'    => now()->subDays(28),
            'scan_path'        => 'letters/' . $letter->id . '/signed.pdf',
            'dispatched_at'    => now()->subDays(27),
            'dispatched_to'    => 'owner@example.rw',
            'issued_at'        => now()->subDays(27),
        ])->save();

        \Illuminate\Support\Facades\Storage::disk('local')
            ->put($letter->scan_path, 'a signed and stamped copy');

        Fine::where('entity_id', $served->id)->update(['document_id' => $letter->id]);

        /* A fault on the record, so the second kind of issue is drawn
           too. Seeded from the schedule where it is available; recorded
           straight onto the visit where it is not, since this fixture is
           about the portal and not about the schedule. */
        $this->seed(FaultScheduleSeeder::class);

        $visitPremises = Entity::where('upi', '1/01/02/03/1204')->firstOrFail();

        $visit = Inspection::create([
            'entity_id'       => $visitPremises->id,
            'type_code'       => 'construction',
            'stage'           => 'superstructure',
            'inspection_date' => now()->subMonth()->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => District::where('name', $visitPremises->district)->value('id'),
            'status'          => Inspection::COMPLETED,
            'compliance'      => 48,
            'decision'        => [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_FINE],
        ]);

        InspectionFault::create([
            'inspection_id' => $visit->id,
            'fault_id'      => \App\Models\Fault::query()->value('id'),
            'scope'         => 'whole site',
            'amount'        => 1_000_000,
            'action'        => 'Stop work and regularise',
            'note'          => 'Work proceeding beyond the approved drawings.',
            'recorded_by'   => $inspector->id,
        ]);

        /* And the third kind of issue: an order to close or to remove.
           Two of them, because the stage each stands at is the half of
           that panel worth looking at and a sealed order must not draw
           as a draft one does.

           The sealed one is put on 1/01/02/03/1201, which is the parcel
           page written out below, so the panel on it is not empty. Both
           carry an observation and a recommendation - printing those is
           what the panel is for, and a card with neither tells a reader
           nothing a pill on the register had not already told them. */
        $closure = Inspection::create([
            'entity_id'             => $served->id,
            'type_code'             => 'hyg_food_plant',
            'inspection_date'       => now()->subWeeks(3)->toDateString(),
            'inspector_id'          => $inspector->id,
            'inspector_name'        => $inspector->name,
            'district_id'           => District::where('name', $served->district)->value('id'),
            'status'                => Inspection::COMPLETED,
            'decided_at'            => now()->subWeeks(3),
            'decision'              => [
                Inspection::DECISION_INCOMPLIANT,
                Inspection::DECISION_TEMPORARY_CLOSURE,
            ],
            'observations'          => 'The kitchen drains into the open yard behind the plot, '
                                     . 'and the hand-washing point at the service counter was dry '
                                     . 'at the time of the visit.',
            'recommendations'       => 'Connect the kitchen waste to the sewer line and restore '
                                     . 'running water at the service counter before reopening. '
                                     . 'A re-inspection is required before trading resumes.',
            'owner_recommendations' => 'The owner asks for thirty days to lay the pipe to the '
                                     . 'sewer at the road.',
        ]);

        $closure->documents()->create([
            'type'        => 'report',
            'status'      => 'approved',
            'district_id' => $closure->district_id,
            'title'       => 'Hygiene inspection report',
            'created_by'  => $inspector->id,
            'sealed_at'   => now()->subWeeks(2),
        ]);

        /* Still in draft, on another parcel, so the register shows the
           two stages one under the other. No report at all, which is
           the state a draft order is actually in. */
        Inspection::create([
            'entity_id'       => $visitPremises->id,
            'type_code'       => 'construction',
            'stage'           => 'superstructure',
            'inspection_date' => now()->subDays(9)->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => District::where('name', $visitPremises->district)->value('id'),
            'status'          => Inspection::DRAFT,
            'decision'        => [Inspection::DECISION_REMOVAL],
            'observations'    => 'Two rooms of the rear block stand inside the road reserve.',
            'recommendations' => 'The works inside the reserve are to be taken down at the '
                               . "owner's cost.",
        ]);

        $path = storage_path('app/smoke');
        is_dir($path) || mkdir($path, 0777, true);

        $pages = [
            'osc-portal'  => route('osc.index'),
            'osc-permits' => route('osc.permits'),
            'osc-reviews' => route('osc.reviews'),
            'osc-issues'  => route('osc.issues'),
            'osc-parcel'  => route('osc.upi', ['upi' => '1/01/02/03/1201']),
            'osc-report'  => route('osc.report', $incompliant[1]),
            'osc-load'    => route('osc.permit.create', ['upi' => '1/01/02/03/1201']),
            /* A term that could mean more than one parcel, so the page
               that lists the candidates is the one written out. A term
               answering with exactly one redirects to it by design. */
            'osc-find'    => route('osc.search', ['upi' => 'KIMI']),
        ];

        foreach ($pages as $name => $url) {
            $html = $this->actingAs($officer->fresh())->get($url)->assertOk()->getContent();

            file_put_contents("{$path}/{$name}.html", $html);

            $this->assertStringContainsString('One Stop Center', $html);
        }
    }
}
