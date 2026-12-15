<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\OscAction;
use App\Models\OscPermit;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * The One Stop Center portal.
 *
 * The Center grants the permit and the Inspection Unit reads the file
 * afterwards. What is tested here is the join between those two, which is
 * the whole of what the portal adds: a permit register of the Center's
 * own, desk review status read from the Unit's findings without touching
 * them, the Center's answer to a file the Unit refused, and one page per
 * parcel carrying all of it.
 *
 * Four things are worth stating about what these tests pin down.
 *
 * The four OSC roles hold identical rights. That is what the office
 * asked for to start with, and it is asserted rather than assumed so
 * that narrowing one of them later is a deliberate act with a failing
 * test behind it.
 *
 * The portal is sealed off from the Unit's screens and the Unit from the
 * portal: an Inspector holds no osc.* permission and an OSC officer
 * holds no inspection permission, so neither can reach the other's work.
 *
 * A review is never written to. The Center's answer is its own row, and
 * the finding reads exactly as the Inspector recorded it afterwards.
 *
 * And the worklist turns on the decision, not a judgement call: a review
 * leaves "to answer" only once this office has recorded one of the two
 * decisions it is asked for - the permit is revoked or it is modified -
 * and neither decision opens the matter again afterwards.
 */
class OscPortalTest extends TestCase
{
    use RefreshDatabase;

    /** The Center's four offices, which hold the same rights. */
    private const OSC_ROLES = [
        'Chief of Urban Planning', 'Director of OSC', 'OSC Team Leader', 'OSC Officer',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /* ==============================================================
       Fixtures
       ============================================================== */

    private function osc(string $role = 'OSC Officer'): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function inspector(): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function premises(string $upi, array $overrides = []): Entity
    {
        return Entity::create(array_merge([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'owner'     => 'MUKAMANA Alice',
            'upi'       => $upi,
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
            'cell'      => 'Rukiri I',
        ], $overrides))->recordPrimaryParcel();
    }

    /**
     * A desk review as an Inspector records one, with its report sealed.
     *
     * Sealed by default, and that is not a detail of the fixture. An
     * unsealed review does not reach this portal at all - see
     * OscRegister::reviewQuery() - so a review created without a sealed
     * report is a fixture for a screen that shows nothing. Pass
     * ['sealed' => false] for the review that is meant to be invisible.
     */
    private function review(Entity $entity, array $overrides = []): Inspection
    {
        $sealed = $overrides['sealed'] ?? true;
        unset($overrides['sealed']);

        $inspector = $this->inspector();

        $review = Inspection::create(array_merge([
            'entity_id'       => $entity->id,
            'type_code'       => 'desk_review',
            'stage'           => 'ncp',
            'inspection_date' => now()->subDays(20)->toDateString(),
            'reviewed_on'     => now()->subDays(20)->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => Inspection::COMPLETED,
            'decision'        => [Inspection::DECISION_INCOMPLIANT],
            'observations'    => 'The structural drawings were not stamped by an engineer.',
        ], $overrides));

        $review->documents()->create([
            'type'        => 'report',
            'status'      => $sealed ? 'approved' : 'draft',
            'district_id' => $inspector->district_id,
            'title'       => 'Desk review report',
            'created_by'  => $inspector->id,
            'sealed_at'   => $sealed ? now() : null,
        ]);

        return $review;
    }

    /** A fine as the register records one: somebody proposed it. */
    private function fine(Entity $premises, array $overrides = []): Fine
    {
        return Fine::create(array_merge([
            'entity_id'   => $premises->id,
            'district_id' => District::where('code', 'GASABO')->value('id'),
            'status'      => Fine::CONFIRMED,
            'amount'      => 0,
            /* Not nullable on the table, so the fixture carries one. */
            'reason'      => 'Building beyond what the permit allowed.',
            'proposed_by' => $this->inspector()->id,
            'proposed_at' => now(),
        ], $overrides));
    }

    /**
     * A site visit with a fault on the record, and no letter yet.
     *
     * The stage before a fine, and the second of the two things that put
     * a parcel on the Center's issue register. The fault schedule is not
     * seeded for these tests - what is being checked is the register's
     * own narrowing, not which contravention was found - so one fault is
     * created directly to hang the InspectionFault off.
     */
    private function faultOn(Entity $premises, array $overrides = []): Inspection
    {
        $inspector = $this->inspector();

        $visit = Inspection::create(array_merge([
            'entity_id'       => $premises->id,
            'type_code'       => 'construction',
            'stage'           => 'superstructure',
            'inspection_date' => now()->subDays(10)->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => Inspection::COMPLETED,
            'decision'        => [Inspection::DECISION_INCOMPLIANT],
        ], $overrides));

        $fault = \App\Models\Fault::firstOrCreate(
            ['type_code' => 'construction', 'code' => 'T1'],
            ['title' => 'Building beyond what the permit allowed', 'is_active' => true, 'sort_order' => 1]
        );

        \App\Models\InspectionFault::create([
            'inspection_id' => $visit->id,
            'fault_id'      => $fault->id,
            'scope'         => 'whole site',
            'amount'        => 1_000_000,
            'action'        => 'Stop work and regularise',
            'recorded_by'   => $inspector->id,
        ]);

        return $visit;
    }

    /**
     * A visit whose decision orders something done to the premises.
     *
     * A removal, a temporary closure, a permanent closure - see
     * Inspection::ORDER_DECISIONS. Any kind of inspection may carry
     * one, which is the whole of what the Center asked for, so the
     * category is a parameter and the default is deliberately not
     * construction.
     *
     * Unsealed by default, which is the opposite of review()'s own
     * default and is the point: a review that is not sealed is invisible
     * to this portal, while an order reaches it at whatever stage its
     * record stands at. Pass ['sealed' => true] for the one that has
     * been signed off.
     */
    private function orderOn(Entity $premises, array $overrides = []): Inspection
    {
        $sealed = $overrides['sealed'] ?? false;
        unset($overrides['sealed']);

        $inspector = $this->inspector();

        $visit = Inspection::create(array_merge([
            'entity_id'       => $premises->id,
            'type_code'       => 'hyg_food_plant',
            'inspection_date' => now()->subDays(6)->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => Inspection::COMPLETED,
            /* Two codes, as the unit writes it: the requirements are
               unmet, and this is what follows. */
            'decision'        => [
                Inspection::DECISION_INCOMPLIANT,
                Inspection::DECISION_TEMPORARY_CLOSURE,
            ],
            'observations'    => 'The kitchen drains into the open yard behind the plot.',
            'recommendations' => 'Connect the kitchen to the sewer line before reopening.',
        ], $overrides));

        if ($sealed) {
            $visit->documents()->create([
                'type'        => 'report',
                'status'      => 'approved',
                'district_id' => $inspector->district_id,
                'title'       => 'Inspection report',
                'created_by'  => $inspector->id,
                'sealed_at'   => now(),
            ]);
        }

        return $visit;
    }

    private function permit(string $upi, array $overrides = []): OscPermit
    {
        return OscPermit::create(array_merge([
            'upi'           => $upi,
            'permit_number' => 'CoK/OSC/' . fake()->unique()->numerify('####'),
            'kind'          => 'ncp',
            'applicant'     => 'MUKAMANA Alice',
            'issued_on'     => now()->subMonths(2)->toDateString(),
            'loaded_by'     => $this->osc()->id,
        ], $overrides));
    }

    /* ==============================================================
       The four offices hold the same rights
       ============================================================== */

    public function test_the_four_osc_roles_hold_identical_permissions(): void
    {
        $sets = collect(self::OSC_ROLES)->mapWithKeys(fn (string $name) => [
            $name => Role::findByName($name, 'web')
                ->permissions->pluck('name')->sort()->values()->all(),
        ]);

        $first = $sets->first();

        foreach ($sets as $role => $permissions) {
            $this->assertSame($first, $permissions,
                "{$role} does not hold the same rights as the other OSC offices.");
        }

        /* And the three the portal is actually gated on are in there. */
        foreach (['osc.portal', 'osc.permit.load', 'osc.action.record'] as $permission) {
            $this->assertContains($permission, $first);
        }
    }

    /**
     * The Center reads a desk review's outcome and has no part in the
     * record behind it, so none of these roles may reach an inspection,
     * a letter, a report or a fine.
     */
    public function test_an_osc_role_holds_no_inspection_or_enforcement_permission(): void
    {
        $held = Role::findByName('Chief of Urban Planning', 'web')->permissions->pluck('name');

        foreach (['inspection.create', 'inspection.view.own', 'inspection.view.all',
                  'document.draft', 'document.approve', 'letter.reference',
                  'fine.view', 'fine.confirm', 'user.manage'] as $permission) {
            $this->assertNotContains($permission, $held,
                "The One Stop Center should not hold {$permission}.");
        }
    }

    public function test_an_inspector_cannot_reach_the_portal(): void
    {
        $this->actingAs($this->inspector())->get('/osc')->assertForbidden();
        $this->actingAs($this->inspector())->get('/osc/permits')->assertForbidden();
        $this->actingAs($this->inspector())->get('/osc/reviews')->assertForbidden();
        $this->actingAs($this->inspector())->get('/osc/issues')->assertForbidden();
    }

    public function test_every_osc_office_opens_the_portal(): void
    {
        foreach (self::OSC_ROLES as $role) {
            $this->actingAs($this->osc($role))
                ->get('/osc')
                ->assertOk()
                /* The structure, not the wording. The tiles and the
                   panels are the office's own to name - and have been
                   renamed twice already - so what is pinned here is
                   that the strip of figures and the charts are drawn at
                   all, which is what the screen is for.

                   The tiles are the executive dashboard's own indicator
                   widget now, shared from dashboard/partials/ops-skin,
                   which is why the class is .stat and not .kpi. */
                ->assertSee('class="ops-indicators"', false)
                ->assertSee('class="stat tone-', false)
                ->assertSee('id="oscTrend"', false)
                ->assertSee('id="oscOutcome"', false);
        }
    }

    /** Their dashboard is the portal, not an Inspector's. */
    public function test_the_dashboard_opens_the_portal_for_an_osc_office(): void
    {
        $this->actingAs($this->osc('Director of OSC'))
            ->get('/')
            ->assertRedirect(route('osc.index'));
    }

    /**
     * An Administrator can actually create one of these accounts, and
     * what they get is a city-wide one.
     *
     * The One Stop Center is one office for the whole city - it grants
     * permits across all three districts - so its roles belong in
     * UserController::CITY_WIDE. A role in neither of that controller's
     * lists keeps whatever district_id the form happened to post, and an
     * OSC account pinned to a district reads as district-bound to
     * everything that asks while the portal it opens is city-wide
     * regardless.
     */
    public function test_an_administrator_creates_a_city_wide_osc_account(): void
    {
        $admin = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $admin->assignRole('Administrator');

        $this->actingAs($admin->fresh())->post('/users', [
            'name'        => 'Uwimana Diane',
            'email'       => 'diane.uwimana@example.rw',
            'role'        => 'Director of OSC',
            /* Posted deliberately: the controller must drop it. */
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ])->assertRedirect(route('users.index'));

        $created = User::where('email', 'diane.uwimana@example.rw')->firstOrFail();

        $this->assertTrue($created->hasRole('Director of OSC'));
        $this->assertNull($created->district_id);
        $this->assertTrue($created->isCityWide());
        $this->assertTrue($created->can('osc.portal'));
    }

    /* ==============================================================
       Loading a permit
       ============================================================== */

    public function test_the_loading_form_opens_and_prefills_a_parcel(): void
    {
        $this->premises('1/02/05/03/4744', ['name' => 'KIMIHURURA HOUSE']);

        $this->actingAs($this->osc())
            ->get('/osc/permits/new?upi=1/02/05/03/4744')
            ->assertOk()
            ->assertSee('Load a permit')
            ->assertSee('1/02/05/03/4744')
            /* What already stands on the parcel, shown before anything
               is described. See App\Services\PremisesLookup. */
            ->assertSee('KIMIHURURA HOUSE');
    }

    /**
     * Reading the portal and writing to it are separate grants.
     *
     * The four offices happen to hold both today, so the separation is
     * pinned down with a role that holds neither - otherwise narrowing
     * one of them later would silently open every screen to whoever
     * could already read one.
     */
    public function test_loading_and_reporting_are_refused_without_their_own_permission(): void
    {
        $inspector = $this->inspector();

        $this->actingAs($inspector)->get('/osc/permits/new')->assertForbidden();
        $this->actingAs($inspector)->post('/osc/permits', [])->assertForbidden();

        $review = $this->review($this->premises('1/02/05/03/4743'));
        $this->actingAs($inspector)->get(route('osc.report', $review))->assertForbidden();
        $this->actingAs($inspector)->post(route('osc.action.store', $review), [])->assertForbidden();
    }

    public function test_a_permit_is_loaded_against_a_parcel(): void
    {
        $officer  = $this->osc();
        $premises = $this->premises('1/02/05/03/4745');

        $this->actingAs($officer)->post('/osc/permits', [
            'upi'                => '1/02/05/03/4745',
            'permit_number'      => 'CoK/OSC/2026/0881',
            'kind'               => 'ncp',
            'application_number' => 'APP-2026-311',
            'applicant'          => 'MUKAMANA Alice',
            'project'            => 'Four-storey commercial block',
            'issued_on'          => now()->subMonth()->toDateString(),
            'expires_on'         => now()->addYear()->toDateString(),
        ])->assertRedirect(route('osc.upi', ['upi' => '1/02/05/03/4745']));

        $permit = OscPermit::where('permit_number', 'CoK/OSC/2026/0881')->firstOrFail();

        $this->assertSame('1/02/05/03/4745', $permit->upi);
        $this->assertSame($officer->id, $permit->loaded_by);

        /* One premises stands on the parcel, so the permit is linked to
           it and takes its location. */
        $this->assertSame($premises->id, $permit->entity_id);
        $this->assertSame('Gasabo', $permit->district);
        $this->assertSame('Rukiri I', $permit->cell);
    }

    /**
     * A parcel carrying two buildings leaves the permit on the parcel.
     *
     * Guessing which of them a permit belongs to is how a record gets
     * written against the wrong building.
     */
    public function test_a_shared_parcel_leaves_the_permit_on_the_parcel(): void
    {
        $this->premises('1/02/05/03/4746', ['name' => 'BLOCK A']);
        $this->premises('1/02/05/03/4746', ['name' => 'BLOCK B']);

        $this->actingAs($this->osc())->post('/osc/permits', [
            'upi'           => '1/02/05/03/4746',
            'permit_number' => 'CoK/OSC/2026/0882',
            'kind'          => 'op',
            'issued_on'     => now()->subMonth()->toDateString(),
        ])->assertRedirect();

        $this->assertNull(OscPermit::where('permit_number', 'CoK/OSC/2026/0882')->value('entity_id'));
    }

    public function test_the_same_permit_number_is_refused_twice(): void
    {
        $this->permit('1/02/05/03/4747', ['permit_number' => 'CoK/OSC/2026/0900']);

        $this->actingAs($this->osc())
            ->post('/osc/permits', [
                'upi'           => '1/02/05/03/4748',
                'permit_number' => 'CoK/OSC/2026/0900',
                'kind'          => 'ncp',
                'issued_on'     => now()->subMonth()->toDateString(),
            ])
            ->assertSessionHasErrors('permit_number');

        $this->assertSame(1, OscPermit::where('permit_number', 'CoK/OSC/2026/0900')->count());
    }

    public function test_half_a_upi_is_refused(): void
    {
        $this->actingAs($this->osc())
            ->post('/osc/permits', [
                'upi'           => '1/02/05',
                'permit_number' => 'CoK/OSC/2026/0901',
                'kind'          => 'ncp',
                'issued_on'     => now()->subMonth()->toDateString(),
            ])
            ->assertSessionHasErrors('upi');

        $this->assertSame(0, OscPermit::count());
    }

    public function test_a_permit_cannot_run_out_before_it_was_given(): void
    {
        $this->actingAs($this->osc())
            ->post('/osc/permits', [
                'upi'           => '1/02/05/03/4749',
                'permit_number' => 'CoK/OSC/2026/0902',
                'kind'          => 'ncp',
                'issued_on'     => now()->subMonth()->toDateString(),
                'expires_on'    => now()->subMonths(2)->toDateString(),
            ])
            ->assertSessionHasErrors('expires_on');
    }

    /** The copy is kept on the private disk and served by the application. */
    public function test_the_loaded_copy_is_kept_off_the_public_disk(): void
    {
        Storage::fake('local');

        $this->actingAs($this->osc())->post('/osc/permits', [
            'upi'           => '1/02/05/03/4750',
            'permit_number' => 'CoK/OSC/2026/0903',
            'kind'          => 'fence',
            'issued_on'     => now()->subMonth()->toDateString(),
            'permit_file'   => UploadedFile::fake()->create('permit.pdf', 40, 'application/pdf'),
        ])->assertRedirect();

        $permit = OscPermit::where('permit_number', 'CoK/OSC/2026/0903')->firstOrFail();

        $this->assertNotNull($permit->file_path);
        $this->assertSame('permit.pdf', $permit->file_name);
        Storage::disk('local')->assertExists($permit->file_path);

        $this->actingAs($this->osc())
            ->get(route('osc.permit.file', $permit))
            ->assertOk();
    }

    /* ==============================================================
       Desk review status
       ============================================================== */

    public function test_an_incompliant_review_waits_for_this_office_to_answer(): void
    {
        $premises = $this->premises('1/02/05/03/4751');
        $review   = $this->review($premises);

        $this->actingAs($this->osc())
            ->get('/osc/reviews?standing=owed')
            ->assertOk()
            ->assertSee('1/02/05/03/4751');

        /* And the dashboard opens on it: the figure, and the way
           through to the rows behind it. The dashboard carries no list
           of its own - the worklist is one tab away - so what is
           asserted here is the tile and its link. */
        $this->actingAs($this->osc())
            ->get('/osc')
            ->assertOk()
            /* The way through to the rows, not the words on the tile:
               the tile's label is the office's to choose. */
            ->assertSee(e(route('osc.reviews', ['standing' => 'owed'])), false);

        $this->assertSame(1, app(\App\Services\OscRegister::class)
            ->reportsOwedQuery(['q' => '', 'district' => null, 'kind' => null])
            ->count());

        $this->assertSame('desk_review', $review->type_code);
    }

    /**
     * A compliant review is nothing this office has to act on, and this
     * list never shows one - under any tab, including the default.
     */
    public function test_a_compliant_review_is_never_shown_on_this_list(): void
    {
        $premises = $this->premises('1/02/05/03/4752');
        $this->review($premises, ['decision' => [Inspection::DECISION_COMPLIANT]]);

        foreach ([null, 'owed', 'revoked', 'modified'] as $standing) {
            $this->actingAs($this->osc())
                ->get('/osc/reviews' . ($standing ? '?standing=' . $standing : ''))
                ->assertOk()
                ->assertDontSee('1/02/05/03/4752');
        }
    }

    /**
     * An unsealed review is not presented in this portal at all.
     *
     * Not on the list, not in the figures, not on the parcel page, and
     * not reportable. Until the Director of Inspection has closed the
     * report the finding is the reviewer's working draft: it can still
     * be signed the other way, and a permit withheld on the strength of
     * one that is would be the Center answering for a decision the Unit
     * never made.
     */
    public function test_an_unsealed_review_is_nowhere_in_the_portal(): void
    {
        $premises = $this->premises('1/02/05/03/4753');
        $review   = $this->review($premises, ['sealed' => false]);

        $officer = $this->osc('OSC Team Leader');

        foreach ([null, 'owed', 'revoked', 'modified', 'undecided'] as $standing) {
            $this->actingAs($officer)
                ->get('/osc/reviews' . ($standing ? '?standing=' . $standing : ''))
                ->assertOk()
                ->assertDontSee('1/02/05/03/4753');
        }

        /* Nor in what the dashboard counts. */
        $this->assertSame(0, app(\App\Services\OscRegister::class)
            ->standingQuery(['q' => '', 'district' => null, 'kind' => null], null)
            ->count());

        /* Nor on the parcel's own page, where a sealed review would be. */
        $this->actingAs($officer)
            ->get(route('osc.upi', ['upi' => '1/02/05/03/4753']))
            ->assertOk()
            ->assertDontSee('The structural drawings were not stamped by an engineer.');

        /* And the office cannot record an answer to it by guessing at
           the address the list does not offer. */
        $this->actingAs($officer)->get(route('osc.report', $review))->assertNotFound();

        $this->actingAs($officer)->post(route('osc.action.store', $review), [
            'action'   => 'permit_withheld',
            'detail'   => 'Withheld the permit on the strength of a review nobody has signed.',
            'acted_on' => now()->toDateString(),
        ])->assertNotFound();

        $this->assertSame(0, OscAction::count());
    }

    /** And once it is sealed, the same review is all three of those. */
    public function test_a_sealed_review_is_read_by_the_portal(): void
    {
        $premises = $this->premises('1/02/05/03/4759');
        $this->review($premises);

        $this->actingAs($this->osc())
            ->get('/osc/reviews?standing=owed')
            ->assertOk()
            ->assertSee('1/02/05/03/4759');
    }

    /**
     * The reviewer is not named on this screen.
     *
     * The finding is the Unit's, recorded in the Unit's name and carried
     * on a report the Unit has signed off. Which officer held the pen is
     * the Unit's own business, and the Center has never had to answer
     * for it at the counter.
     */
    public function test_the_list_does_not_name_the_reviewer(): void
    {
        $premises = $this->premises('1/02/05/03/4760');
        $review   = $this->review($premises);

        $officer = $this->osc('OSC Team Leader');

        $this->actingAs($officer)->get('/osc/reviews')
            ->assertOk()
            ->assertSee('1/02/05/03/4760')
            ->assertDontSee($review->inspector_name)
            ->assertDontSee('Reviewer');

        /* Nor on the parcel page, nor on the form the office reports
           what it did on. */
        $this->actingAs($officer)->get(route('osc.upi', ['upi' => '1/02/05/03/4760']))
            ->assertOk()
            ->assertDontSee($review->inspector_name);

        $this->actingAs($officer)->get(route('osc.report', $review))
            ->assertOk()
            ->assertDontSee($review->inspector_name);
    }

    /**
     * The column the office reads down, in the Center's own words.
     *
     * Pending, Revoked Permit, Modification. Never "In draft", and never
     * "Not decided" either: a review that records no finding does not
     * reach this portal, by the Center's own decision - see
     * OscRegister::presentable(). And never "Compliant": a compliant
     * review is nothing on this worklist at all - see
     * OscRegister::incompliant().
     */
    public function test_the_status_column_reads_in_the_centers_own_words(): void
    {
        $officer = $this->osc('OSC Team Leader');

        /* Compliant - and so absent from the list entirely. */
        $this->review($this->premises('1/02/05/03/4770'),
            ['decision' => [Inspection::DECISION_COMPLIANT]]);

        /* Incompliant, and nothing recorded that settles it. */
        $this->review($this->premises('1/02/05/03/4771'));

        /* Incompliant, and this office has revoked the permit on it. */
        $revoked = $this->review($this->premises('1/02/05/03/4772'));

        OscAction::create([
            'inspection_id' => $revoked->id,
            'upi'           => '1/02/05/03/4772',
            'action'        => OscAction::PERMIT_REVOKED,
            'detail'        => 'The permit was withdrawn on this finding.',
            'acted_on'      => now()->toDateString(),
            'resolved'      => true,
            'actor_id'      => $officer->id,
            'actor_role'    => 'OSC Team Leader',
        ]);

        /* Incompliant, and this office has amended the permit instead. */
        $modified = $this->review($this->premises('1/02/05/03/4778'));

        OscAction::create([
            'inspection_id' => $modified->id,
            'upi'           => '1/02/05/03/4778',
            'action'        => OscAction::PERMIT_MODIFICATION,
            'detail'        => 'The permit was amended to require the missing stamp.',
            'acted_on'      => now()->toDateString(),
            'resolved'      => true,
            'actor_id'      => $officer->id,
            'actor_role'    => 'OSC Team Leader',
        ]);

        /* Read, signed off, and recording no finding - which is the
           state 180 of the production register's 644 are in, and which
           this screen does not show. */
        $this->review($this->premises('1/02/05/03/4779'), ['decision' => null]);

        $html = $this->actingAs($officer)->get('/osc/reviews')->assertOk()->getContent();

        foreach (['Pending', 'Revoked Permit', 'Modification'] as $word) {
            $this->assertStringContainsString('>' . $word . '</span>', $html,
                "The list does not read \"{$word}\" anywhere.");
        }

        $this->assertStringNotContainsString('In draft', $html);
        $this->assertStringNotContainsString('Not decided', $html);
        $this->assertStringNotContainsString('>Compliant</span>', $html);
        $this->assertStringNotContainsString('1/02/05/03/4770', $html);
        $this->assertStringNotContainsString('1/02/05/03/4779', $html);

        /* One tab per word and no more. */
        $this->assertSame(
            ['owed' => 'Pending', 'revoked' => 'Revoked Permit', 'modified' => 'Modification'],
            \App\Services\OscRegister::STANDINGS
        );
    }

    /**
     * The states add up to every incompliant review, whatever the
     * register holds - and a compliant one is never among them.
     *
     * They did not once add up, and the production register showed it:
     * 644 reviews over 312 compliant, 0 pending and 152 incompliant.
     * "All reviews" asked only whether the report was sealed while each
     * state also matched the decision with LIKE - and a NULL decision
     * satisfies neither a LIKE nor its negation, so the 180 reviews
     * signed off with no finding recorded fell through every state, and
     * no screen said so.
     *
     * Seeded here with one of every awkward row the register carries,
     * because the arithmetic is the assertion. A decision may be
     * missing, empty, or a code that says nothing about compliance at
     * all, and all three of those are the same answer to the Center:
     * nothing was decided.
     */
    public function test_the_states_add_up_to_every_incompliant_review(): void
    {
        $officer = $this->osc('OSC Team Leader');

        /* Compliant - counted nowhere on this register at all. */
        $this->review($this->premises('1/02/05/03/4780'),
            ['decision' => [Inspection::DECISION_COMPLIANT]]);
        $this->review($this->premises('1/02/05/03/4781'));
        $revoked = $this->review($this->premises('1/02/05/03/4782'));

        OscAction::create([
            'inspection_id' => $revoked->id,
            'upi'           => '1/02/05/03/4782',
            'action'        => OscAction::PERMIT_REVOKED,
            'detail'        => 'The permit was withdrawn on this finding.',
            'acted_on'      => now()->toDateString(),
            'resolved'      => true,
            'actor_id'      => $officer->id,
            'actor_role'    => 'OSC Team Leader',
        ]);

        $modified = $this->review($this->premises('1/02/05/03/4787'));

        OscAction::create([
            'inspection_id' => $modified->id,
            'upi'           => '1/02/05/03/4787',
            'action'        => OscAction::PERMIT_MODIFICATION,
            'detail'        => 'The permit was amended to require the missing stamp.',
            'acted_on'      => now()->toDateString(),
            'resolved'      => true,
            'actor_id'      => $officer->id,
            'actor_role'    => 'OSC Team Leader',
        ]);

        /* The three shapes of "decided nothing", none of which this
           portal counts: a reading with no finding is nothing the Center
           can act on, and they are on the Unit's own queue instead. */
        $this->review($this->premises('1/02/05/03/4784'), ['decision' => null]);
        $this->review($this->premises('1/02/05/03/4785'), ['decision' => []]);
        $this->review($this->premises('1/02/05/03/4786'), ['decision' => [Inspection::DECISION_FINE]]);

        /* And the one shape that is not presented at all: a sealed
           report on a review nobody finished. It should not exist -
           Inspection::sealRefusal() is meant to prevent it - so it is
           seeded to prove the figures hold if it ever does. */
        $this->review($this->premises('1/02/05/03/4783'), ['status' => Inspection::DRAFT]);

        $register = app(\App\Services\OscRegister::class);
        $filters  = \App\Services\OscRegister::filters(new \Illuminate\Http\Request());

        $counts = $register->standingCounts($filters);
        $total  = $register->standingQuery($filters, null)->count();

        $this->assertSame($total, $counts->sum(),
            'The states no longer add up to every incompliant review.');

        $this->assertSame(3, $total);
        $this->assertSame(1, $counts['owed']);
        $this->assertSame(1, $counts['revoked']);
        $this->assertSame(1, $counts['modified']);

        /* The outcome ring on the dashboard is a different split of a
           larger set - every decided review, compliant ones included -
           so it is not expected to equal this register's own total. */
        $outcomes = $register->outcomeMix($filters);
        $this->assertSame(4, array_sum($outcomes));
        $this->assertSame(2, count($outcomes));

        /* And the strip on the screen says so. */
        $html = $this->actingAs($officer)->get('/osc/reviews')->assertOk()->getContent();

        preg_match_all('~<b>(\d+)</b><span>~', $html, $m);

        $this->assertCount(4, $m[1], 'The strip should carry Incompliant and the three states under it.');
        $this->assertSame((int) $m[1][0], array_sum(array_map('intval', array_slice($m[1], 1))));
    }

    /**
     * The list as a spreadsheet, carrying the narrowing in force.
     *
     * Not the page of twenty-five that happened to be on screen: a sheet
     * the Center takes into a meeting is the whole of the list it was
     * exported from.
     */
    public function test_the_review_list_is_exported_as_a_spreadsheet(): void
    {
        $premises = $this->premises('1/02/05/03/4773', ['owner' => 'NSENGIYUMVA Felix']);
        $this->permit('1/02/05/03/4773', [
            'permit_number'      => 'CoK/OSC/2026/0775',
            'application_number' => 'APP-2026-775',
            'project'            => 'Four-storey commercial block',
        ]);
        $this->review($premises, [
            'permit_number'     => 'CoK/OSC/2026/0775',
            'building_category' => 'Category 3',
        ]);

        /* And one the narrowing must leave out. */
        $this->review($this->premises('1/02/05/03/4774', ['district' => 'Kicukiro']));

        $body = $this->actingAs($this->osc())
            ->get(route('osc.reviews.export', ['district' => 'Gasabo']))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->streamedContent();

        /* The byte order mark, without which Excel reads the file as
           Latin-1 and every Kinyarwanda name comes out wrong. */
        $this->assertStringStartsWith("\xEF\xBB\xBF", $body);

        foreach (['No,UPI,Owner,Project', '1/02/05/03/4773', 'NSENGIYUMVA Felix',
                  'Four-storey commercial block', 'New Construction Permit',
                  'APP-2026-775', 'Category 3', 'Pending'] as $expected) {
            $this->assertStringContainsString($expected, $body);
        }

        $this->assertStringNotContainsString('1/02/05/03/4774', $body);

        /* Numbered from one, across the whole list. */
        $this->assertStringContainsString("\n1,1/02/05/03/4773", $body);
    }

    /** An unsealed review is not in the sheet either. */
    public function test_the_export_leaves_out_an_unsealed_review(): void
    {
        $this->review($this->premises('1/02/05/03/4775'), ['sealed' => false]);

        $body = $this->actingAs($this->osc())
            ->get(route('osc.reviews.export'))
            ->assertOk()
            ->streamedContent();

        $this->assertStringNotContainsString('1/02/05/03/4775', $body);
    }

    /** The sheet is behind the portal's gate and the export right. */
    public function test_the_export_is_refused_without_the_rights_for_it(): void
    {
        $this->actingAs($this->inspector())
            ->get(route('osc.reviews.export'))
            ->assertForbidden();

        $officer = $this->osc();
        $officer->revokePermissionTo('export.excel');
        $officer->roles->each(fn ($role) => $role->revokePermissionTo('export.excel'));

        $this->actingAs($officer->fresh())
            ->get(route('osc.reviews.export'))
            ->assertForbidden();
    }

    /* ==============================================================
       Reporting what was done
       ============================================================== */

    public function test_the_office_decides_and_the_decision_closes_the_matter(): void
    {
        $officer  = $this->osc('OSC Team Leader');
        $premises = $this->premises('1/02/05/03/4754');
        $permit   = $this->permit('1/02/05/03/4754');
        $review   = $this->review($premises, ['permit_number' => $permit->permit_number]);

        $this->actingAs($officer)
            ->get(route('osc.report', $review))
            ->assertOk()
            ->assertSee('What did this office do?')
            ->assertSee($permit->permit_number);

        $this->actingAs($officer)->post(route('osc.action.store', $review), [
            'action'   => OscAction::PERMIT_REVOKED,
            'detail'   => 'The applicant was told on 2 November and the permit already '
                        . 'granted is withdrawn on this finding.',
            'acted_on' => now()->toDateString(),
        ])->assertRedirect(route('osc.reviews'));

        $action = OscAction::where('inspection_id', $review->id)->firstOrFail();

        $this->assertSame(OscAction::PERMIT_REVOKED, $action->action);
        /* Always true now - both decisions this office may choose
           between settle the matter, so there is no field left for the
           officer to leave unticked. */
        $this->assertTrue($action->resolved);
        $this->assertSame($officer->id, $action->actor_id);
        $this->assertSame($permit->id, $action->permit_id);
        $this->assertSame('1/02/05/03/4754', $action->upi);
        /* The office held at the moment of acting, stored on the row. */
        $this->assertNotEmpty($action->actor_role);

        /* Decided now, and off the pending worklist - onto the Revoked
           Permit tab instead. */
        $this->actingAs($officer)->get('/osc/reviews?standing=owed')
            ->assertDontSee('1/02/05/03/4754');
        $this->actingAs($officer)->get('/osc/reviews?standing=revoked')
            ->assertSee('1/02/05/03/4754');

        /* And the form does not open again for a review already
           decided. */
        $this->actingAs($officer)->get(route('osc.report', $review))
            ->assertOk()
            ->assertDontSee('name="action"', false);

        $this->actingAs($officer)->post(route('osc.action.store', $review), [
            'action'   => OscAction::PERMIT_MODIFICATION,
            'detail'   => 'A second decision, which this review should not be able to carry.',
            'acted_on' => now()->toDateString(),
        ])->assertForbidden();
    }

    /**
     * Only the two decisions this office is asked for, and a reason in
     * words for whichever one is chosen.
     */
    public function test_the_decision_is_one_of_two_and_needs_a_reason(): void
    {
        $officer  = $this->osc();
        $premises = $this->premises('1/02/05/03/4755');
        $review   = $this->review($premises);

        $this->actingAs($officer)->post(route('osc.action.store', $review), [
            'action'   => 'applicant_informed',
            'detail'   => 'Telephoned the applicant and sent the review by email.',
            'acted_on' => now()->toDateString(),
        ])->assertSessionHasErrors('action');

        $this->assertSame(0, OscAction::count());

        /* Nothing recorded, so still pending. */
        $this->actingAs($officer)->get('/osc/reviews?standing=owed')
            ->assertSee('1/02/05/03/4755');
    }

    public function test_the_review_itself_is_never_touched(): void
    {
        $officer  = $this->osc();
        $premises = $this->premises('1/02/05/03/4756');
        $review   = $this->review($premises);

        /* Read as values rather than as the model's own objects: two
           Carbon instances holding the same moment are not the same
           instance, and the question here is whether the record
           changed. */
        $state = fn (Inspection $i) => [
            'status'       => $i->status,
            'decisions'    => $i->decisions(),
            'observations' => $i->observations,
            'updated_at'   => $i->updated_at?->toDateTimeString(),
        ];

        $before = $state($review);

        $this->actingAs($officer)->post(route('osc.action.store', $review), [
            'action'   => 'permit_revoked',
            'detail'   => 'The permit granted in error was withdrawn by the Director of OSC.',
            'acted_on' => now()->toDateString(),
            'resolved' => '1',
        ])->assertRedirect();

        $this->assertSame($before, $state($review->fresh()));
        $this->assertSame([Inspection::DECISION_INCOMPLIANT], $review->fresh()->decisions());
    }

    public function test_a_report_with_nothing_said_is_refused(): void
    {
        $review = $this->review($this->premises('1/02/05/03/4757'));

        $this->actingAs($this->osc())
            ->post(route('osc.action.store', $review), [
                'action'   => OscAction::PERMIT_REVOKED,
                'detail'   => 'done',
                'acted_on' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('detail');

        $this->assertSame(0, OscAction::count());
    }

    /** This portal answers desk reviews and nothing else. */
    public function test_a_site_inspection_cannot_be_reported_on_here(): void
    {
        $premises = $this->premises('1/02/05/03/4758');
        $visit    = $this->review($premises, ['type_code' => 'building', 'stage' => null]);

        $this->actingAs($this->osc())
            ->get(route('osc.report', $visit))
            ->assertNotFound();

        $this->actingAs($this->osc())
            ->post(route('osc.action.store', $visit), [
                'action'   => OscAction::PERMIT_REVOKED,
                'detail'   => 'Nothing about this visit bears on a permit we hold.',
                'acted_on' => now()->toDateString(),
            ])
            ->assertNotFound();
    }

    /* ==============================================================
       Parcels carrying something
       ============================================================== */

    public function test_a_parcel_with_a_confirmed_fine_is_on_the_issue_register(): void
    {
        $premises = $this->premises('1/02/05/03/4759');

        $this->fine($premises, [
            'reference'   => 'FINE/2026/41',
            'status'      => Fine::CONFIRMED,
            'amount'      => 500000,
            'amount_paid' => 100000,
            'reason'      => 'Building without a permit.',
        ]);

        $this->actingAs($this->osc())
            ->get('/osc/issues')
            ->assertOk()
            ->assertSee('1/02/05/03/4759')
            /* The balance, not the amount imposed: a fine part paid is
               chased for what is left. */
            ->assertSee('FRW 400,000');
    }

    public function test_a_proposed_fine_is_not_yet_owed(): void
    {
        $premises = $this->premises('1/02/05/03/4760');

        $this->fine($premises, [
            'reference' => 'FINE/2026/42',
            'status'    => Fine::PROPOSED,
            'amount'    => 500000,
            'reason'    => 'Suggested by the inspection team, not yet confirmed.',
        ]);

        $this->actingAs($this->osc())
            ->get('/osc/issues')
            ->assertOk()
            ->assertDontSee('1/02/05/03/4760');
    }

    /**
     * A removal is drawn on the fine it was ordered on, and is no longer
     * a way onto the register by itself.
     *
     * The Center narrowed this register to what it is actually asked
     * about at the counter: money owed, and a fault whose letter has
     * not gone out. A removal is ordered on a fine, so a parcel with one
     * outstanding is on the list already under the first of those. What
     * leaves is the case below - a fine settled in full with the removal
     * never executed - and it leaves this LIST only: the parcel's own
     * page still carries it, which is where an officer with a UPI in
     * front of them is looking.
     */
    public function test_a_removal_on_a_settled_fine_is_read_on_the_parcel_not_the_register(): void
    {
        $premises = $this->premises('1/02/05/03/4761');

        $this->fine($premises, [
            'reference'       => 'FINE/2026/43',
            'status'          => Fine::PAID,
            'amount'          => 0,
            'removal_ordered' => true,
            'reason'          => 'Structure in a road reserve.',
        ]);

        $this->actingAs($this->osc())
            ->get('/osc/issues')
            ->assertOk()
            ->assertDontSee('1/02/05/03/4761');

        $this->actingAs($this->osc())
            ->get(route('osc.upi', ['upi' => '1/02/05/03/4761']))
            ->assertOk()
            ->assertSee('Removals ordered');
    }

    /* --------------------------------------------------------------
       An order on the premises itself

       The third kind of issue. A removal, a temporary closure or a
       permanent closure is the Unit's decision on an inspection - not a
       flag on a fine, which is what the old "removal ordered" kind was -
       so it stands on its own with no money behind it, it comes off any
       kind of inspection, and it reaches this portal at whatever stage
       its record has got to. Each of those three is a test below,
       because each of them was something the Center could not see
       before.
       -------------------------------------------------------------- */

    public function test_a_closure_order_puts_a_parcel_on_the_issue_register(): void
    {
        $premises = $this->premises('1/02/05/03/4771', ['name' => 'CLOSED PLANT']);

        /* No fine and no fault awaiting a letter: this parcel is on the
           register for the order and for nothing else. */
        $this->orderOn($premises, [
            'decision' => [
                Inspection::DECISION_INCOMPLIANT,
                Inspection::DECISION_PERMANENT_CLOSURE,
            ],
        ]);

        $this->actingAs($this->osc())
            ->get('/osc/issues')
            ->assertOk()
            ->assertSee('1/02/05/03/4771')
            ->assertSee('Permanent closure')
            /* And not as "a matter in hand, no letter served", which is
               what a parcel carrying no fine used to read as here. */
            ->assertDontSee('Ongoing');
    }

    /**
     * Any kind of inspection, which is the part the Center asked for.
     *
     * A hygiene visit shuts a food plant and a construction visit has
     * works taken out. Nothing in the register reads type_code, so both
     * are here under the same kind of issue.
     */
    public function test_an_order_comes_off_any_kind_of_inspection(): void
    {
        $hygiene = $this->premises('1/02/05/03/4772', ['name' => 'FOOD PLANT']);
        $this->orderOn($hygiene);

        $site = $this->premises('1/02/05/03/4773', ['name' => 'SITE WORKS']);
        $this->orderOn($site, [
            'type_code' => 'construction',
            'stage'     => 'superstructure',
            'decision'  => [Inspection::DECISION_REMOVAL],
        ]);

        $this->actingAs($this->osc())
            ->get('/osc/issues?issue=orders')
            ->assertOk()
            ->assertSee('FOOD PLANT')
            ->assertSee('Temporary closure')
            ->assertSee('SITE WORKS')
            ->assertSee('Removal');
    }

    public function test_the_issue_register_narrows_to_the_orders(): void
    {
        $fined = $this->premises('1/02/05/03/4774', ['name' => 'FINED ONLY']);
        $this->fine($fined, ['reference' => 'F/9', 'amount' => 100000]);

        $ordered = $this->premises('1/02/05/03/4775', ['name' => 'ORDERED ONLY']);
        $this->orderOn($ordered);

        $this->actingAs($this->osc())->get('/osc/issues?issue=orders')
            ->assertOk()->assertSee('ORDERED ONLY')->assertDontSee('FINED ONLY');

        $this->actingAs($this->osc())->get('/osc/issues?issue=fines')
            ->assertOk()->assertSee('FINED ONLY')->assertDontSee('ORDERED ONLY');

        /* Both, with no kind asked for. */
        $this->actingAs($this->osc())->get('/osc/issues')
            ->assertOk()->assertSee('ORDERED ONLY')->assertSee('FINED ONLY');
    }

    /**
     * An order still in draft is shown, and said to be in draft.
     *
     * This is the one place the portal reads a finding the Unit has not
     * sealed, and the stage beside it is what makes that safe: the
     * counter can tell an owner a closure is being drafted without
     * quoting it as settled. A desk review in the same state is still
     * invisible - see test_an_unsealed_review_is_nowhere_in_the_portal().
     */
    public function test_an_order_in_draft_reaches_the_portal_with_its_stage_said(): void
    {
        $premises = $this->premises('1/02/05/03/4776', ['name' => 'DRAFT ORDER']);

        $this->orderOn($premises, [
            'status'   => Inspection::DRAFT,
            'decision' => [Inspection::DECISION_REMOVAL],
        ]);

        $this->actingAs($this->osc())
            ->get('/osc/issues?issue=orders')
            ->assertOk()
            ->assertSee('DRAFT ORDER')
            ->assertSee('Removal')
            ->assertSee('Still in draft');

        $this->actingAs($this->osc())
            ->get(route('osc.upi', ['upi' => '1/02/05/03/4776']))
            ->assertOk()
            ->assertSee('Ordered closed or removed')
            ->assertSee('Removal')
            ->assertSee('Still in draft');
    }

    public function test_an_order_whose_report_is_sealed_says_so(): void
    {
        $premises = $this->premises('1/02/05/03/4777');

        $this->orderOn($premises, ['sealed' => true]);

        $this->actingAs($this->osc())
            ->get(route('osc.upi', ['upi' => '1/02/05/03/4777']))
            ->assertOk()
            ->assertSee('Temporary closure')
            ->assertSee('Signed off')
            ->assertDontSee('Still in draft');
    }

    /**
     * What was seen and what is asked for, on the parcel's own page.
     *
     * The register says which order stands; this is where the text
     * behind it is read, and it is the half of the request a pill on a
     * list cannot answer. An owner told "temporary closure" and nothing
     * more cannot act on it.
     */
    public function test_the_parcel_page_prints_the_observation_and_the_recommendation(): void
    {
        $premises = $this->premises('1/02/05/03/4778');

        $this->orderOn($premises, [
            'sealed'                => true,
            'owner_recommendations' => 'The owner asks for thirty days to lay the pipe.',
        ]);

        $this->actingAs($this->osc())
            ->get(route('osc.upi', ['upi' => '1/02/05/03/4778']))
            ->assertOk()
            ->assertSee('The kitchen drains into the open yard behind the plot.')
            ->assertSee('Connect the kitchen to the sewer line before reopening.')
            ->assertSee('The owner asks for thirty days to lay the pipe.');
    }

    /** And the Unit's own record is not touched by any of it. */
    public function test_an_order_is_never_written_to_from_this_portal(): void
    {
        $premises = $this->premises('1/02/05/03/4779');
        $order    = $this->orderOn($premises);

        $this->actingAs($this->osc())
            ->get(route('osc.upi', ['upi' => '1/02/05/03/4779']))
            ->assertOk();

        /* A site inspection is answered from no screen in this portal:
           the Center's report form is for a desk review alone. */
        $this->actingAs($this->osc())
            ->get(route('osc.report', $order))
            ->assertNotFound();

        $this->assertSame(
            [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_TEMPORARY_CLOSURE],
            $order->fresh()->decisions()
        );
    }

    /**
     * A withdrawn inspection takes its order with it.
     *
     * Its findings belong to a visit that is no longer on the record, so
     * the Center must not be telling an owner their premises stands
     * closed on the strength of one.
     */
    public function test_a_withdrawn_inspection_takes_its_order_with_it(): void
    {
        $premises = $this->premises('1/02/05/03/4780', ['name' => 'WITHDRAWN ORDER']);
        $order    = $this->orderOn($premises);

        $order->delete();

        $this->actingAs($this->osc())
            ->get('/osc/issues')
            ->assertOk()
            ->assertDontSee('WITHDRAWN ORDER');

        $this->actingAs($this->osc())
            ->get(route('osc.upi', ['upi' => '1/02/05/03/4780']))
            ->assertOk()
            ->assertSee('Nothing ordered closed or removed');
    }

    /* ==============================================================
       One parcel, and the way to it
       ============================================================== */

    public function test_a_whole_upi_opens_that_parcel(): void
    {
        $this->actingAs($this->osc())
            ->get('/osc/search?upi=1/02/05/03/4762')
            ->assertRedirect(route('osc.upi', ['upi' => '1/02/05/03/4762']));
    }

    public function test_a_partial_term_lists_the_parcels_it_could_mean(): void
    {
        $this->premises('1/02/05/03/4763', ['owner' => 'NSHIMIYIMANA Jean']);
        $this->premises('1/02/05/03/4764', ['owner' => 'NSHIMIYIMANA Jean']);

        $this->actingAs($this->osc())
            ->get('/osc/search?upi=NSHIMIYIMANA')
            ->assertOk()
            ->assertSee('1/02/05/03/4763')
            ->assertSee('1/02/05/03/4764');
    }

    public function test_the_parcel_page_carries_the_permit_the_review_and_the_answer(): void
    {
        $officer  = $this->osc();
        $premises = $this->premises('1/02/05/03/4765');
        $permit   = $this->permit('1/02/05/03/4765', ['permit_number' => 'CoK/OSC/2026/0999']);
        $review   = $this->review($premises, ['permit_number' => 'CoK/OSC/2026/0999']);

        OscAction::create([
            'inspection_id' => $review->id,
            'permit_id'     => $permit->id,
            'upi'           => '1/02/05/03/4765',
            'action'        => OscAction::PERMIT_MODIFICATION,
            'detail'        => 'The permit was amended to require the engineer\'s stamp.',
            'acted_on'      => now()->toDateString(),
            /* Unresolved only to exercise the parcel page's own "still
               owed" branch, which reads the row's resolved flag directly
               rather than assume a decision always closes it. */
            'resolved'      => false,
            'actor_id'      => $officer->id,
            'actor_role'    => 'OSC Officer',
        ]);

        $this->actingAs($officer)
            ->get(route('osc.upi', ['upi' => '1/02/05/03/4765']))
            ->assertOk()
            ->assertSee('CoK/OSC/2026/0999')
            ->assertSee('New Construction Permit')
            ->assertSee('Permit modification')
            ->assertSee('the engineer&#039;s stamp', false)
            /* And it says the office still owes an answer: the row on
               record does not close the matter. */
            ->assertSee('This office owes an answer');
    }

    /* ==============================================================
       The letter a fine was served on
       ============================================================== */

    /**
     * A fine names the letter it went out on, and the reference opens
     * the signed copy.
     *
     * "What is this fine on my plot" is asked at this counter, and the
     * answer is the letter the owner was served. The Unit's own route
     * for that scan gates on the document policy, which no OSC office
     * passes by design, so the portal serves the same file behind its
     * own gate - see OscController::letterScan().
     */
    public function test_a_fine_names_its_letter_and_opens_the_signed_copy(): void
    {
        Storage::fake('local');

        $officer   = $this->osc();
        $premises  = $this->premises('1/02/05/03/4766');
        $inspector = $this->inspector();

        $visit = Inspection::create([
            'entity_id' => $premises->id, 'type_code' => 'building',
            'inspection_date' => now()->subMonth()->toDateString(),
            'inspector_id' => $inspector->id, 'inspector_name' => $inspector->name,
            'district_id' => $inspector->district_id,
            'status' => Inspection::COMPLETED, 'compliance' => 51,
        ]);

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement',
            'inspection_id' => $visit->id, 'status' => Document::ISSUED,
            'district_id' => $inspector->district_id, 'title' => $premises->name,
            'created_by' => $inspector->id,
        ]);

        $letter->forceFill([
            'reference_number' => '4821/07.01.14/26',
            'scan_path'        => 'letters/' . $letter->id . '/signed.pdf',
        ])->save();

        Storage::disk('local')->put($letter->scan_path, 'a signed and stamped copy');

        $this->fine($premises, [
            'reference'     => 'CoK/FINE/2026/77',
            'inspection_id' => $visit->id,
            'document_id'   => $letter->id,
            'amount'        => 300000,
            'reason'        => 'Building beyond what the permit allowed.',
        ]);

        $this->actingAs($officer)
            ->get(route('osc.upi', ['upi' => '1/02/05/03/4766']))
            ->assertOk()
            ->assertSee('4821/07.01.14/26')
            ->assertSee(e(route('osc.letter.scan', $letter)), false);

        $this->actingAs($officer)
            ->get(route('osc.letter.scan', $letter))
            ->assertOk();
    }

    /** A letter with no signed copy on file is named, not offered. */
    public function test_a_letter_with_no_signed_copy_is_not_offered(): void
    {
        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement',
            'status' => Document::APPROVED, 'title' => 'NO SCAN',
            'created_by' => $this->inspector()->id,
        ]);

        $letter->forceFill(['reference_number' => '4900/07.01.14/26'])->save();

        $this->actingAs($this->osc())
            ->get(route('osc.letter.scan', $letter))
            ->assertNotFound();
    }

    /** And the portal's own gate holds on it, like every other screen. */
    public function test_an_inspector_cannot_use_the_portals_letter_route(): void
    {
        Storage::fake('local');

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement',
            'status' => Document::ISSUED, 'title' => 'ANOTHER OFFICE LETTER',
            'created_by' => $this->inspector()->id,
        ]);

        $letter->forceFill(['scan_path' => 'letters/' . $letter->id . '/signed.pdf'])->save();
        Storage::disk('local')->put($letter->scan_path, 'a signed and stamped copy');

        $this->actingAs($this->inspector())
            ->get(route('osc.letter.scan', $letter))
            ->assertForbidden();
    }

    /* ==============================================================
       Narrowing
       ============================================================== */

    /** The permit register narrows to one standing, and the pill agrees. */
    public function test_the_permit_register_narrows_by_standing(): void
    {
        $this->permit('1/02/05/03/4767', [
            'permit_number' => 'CoK/OSC/EXPIRED', 'expires_on' => now()->subMonth()->toDateString(),
        ]);
        $this->permit('1/02/05/03/4768', [
            'permit_number' => 'CoK/OSC/VALID', 'expires_on' => now()->addYear()->toDateString(),
        ]);

        $this->actingAs($this->osc())->get('/osc/permits?validity=expired')
            ->assertOk()->assertSee('CoK/OSC/EXPIRED')->assertDontSee('CoK/OSC/VALID');

        $this->actingAs($this->osc())->get('/osc/permits?validity=valid')
            ->assertOk()->assertSee('CoK/OSC/VALID')->assertDontSee('CoK/OSC/EXPIRED');
    }

    /**
     * And the issue register narrows to one kind of issue.
     *
     * The key is 'validity' on the permit register and not 'standing',
     * because the review list already spends ?standing= on its four
     * tabs and the tabs carry the whole narrowing between screens.
     */
    /**
     * The register narrows by its two kinds: money owed, and a fault
     * whose letter has not gone out.
     *
     * The second is the stage before the first. There is nothing to
     * chase and nothing to quote at the counter, and an owner is told a
     * matter is in hand rather than being read a finding the Unit has
     * not yet served on them.
     */
    public function test_the_issue_register_narrows_by_kind_of_issue(): void
    {
        $fined = $this->premises('1/02/05/03/4769', ['name' => 'FINED ONLY']);
        $this->fine($fined, ['reference' => 'F/1', 'amount' => 100000]);

        $ongoing = $this->premises('1/02/05/03/4770', ['name' => 'FAULT ONLY']);
        $this->faultOn($ongoing);

        $this->actingAs($this->osc())->get('/osc/issues?issue=ongoing')
            ->assertOk()->assertSee('FAULT ONLY')->assertDontSee('FINED ONLY');

        $this->actingAs($this->osc())->get('/osc/issues?issue=fines')
            ->assertOk()->assertSee('FINED ONLY')->assertDontSee('FAULT ONLY');

        /* Both, with neither kind asked for. */
        $this->actingAs($this->osc())->get('/osc/issues')
            ->assertOk()->assertSee('FAULT ONLY')->assertSee('FINED ONLY');
    }

    /**
     * And a fault whose letter HAS gone out is off the register: the
     * owner has been told, and what follows is a fine or nothing.
     */
    public function test_a_fault_whose_letter_was_served_leaves_the_register(): void
    {
        $premises = $this->premises('1/02/05/03/4778', ['name' => 'LETTER SERVED']);
        $visit    = $this->faultOn($premises);

        $visit->documents()->create([
            'type'          => 'letter',
            'letter_type'   => 'enforcement',
            'status'        => Document::ISSUED,
            'district_id'   => $visit->district_id,
            'title'         => 'LETTER SERVED',
            'created_by'    => $visit->inspector_id,
            'dispatched_at' => now(),
        ]);

        $this->actingAs($this->osc())->get('/osc/issues')
            ->assertOk()->assertDontSee('LETTER SERVED');
    }

    /**
     * The register narrows by building category and by zoning.
     *
     * Both are now carried by the permit as well as by the review - see
     * the a_permit_records_the_category_and_the_zoning migration - so
     * narrowing by either narrows both halves of the dashboard rather
     * than leaving the permits untouched beside the reviews.
     */
    public function test_the_permit_register_narrows_by_category_and_zoning(): void
    {
        $this->permit('1/02/05/03/4771', [
            'permit_number' => 'CoK/OSC/CAT1', 'building_category' => 'Category 1', 'zoning' => 'R1',
        ]);
        $this->permit('1/02/05/03/4772', [
            'permit_number' => 'CoK/OSC/CAT3', 'building_category' => 'Category 3', 'zoning' => 'C1',
        ]);

        $this->actingAs($this->osc())->get('/osc/permits?category=' . urlencode('Category 1'))
            ->assertOk()->assertSee('CoK/OSC/CAT1')->assertDontSee('CoK/OSC/CAT3');

        $this->actingAs($this->osc())->get('/osc/permits?zoning=C1')
            ->assertOk()->assertSee('CoK/OSC/CAT3')->assertDontSee('CoK/OSC/CAT1');
    }

    /**
     * And by a window of two dates, either end of which may be left
     * open.
     *
     * The named-period dropdown it replaces answered "this quarter"
     * well and the question the office is actually asked - a window
     * somebody else chose - not at all.
     */
    public function test_the_permit_register_narrows_by_a_date_window(): void
    {
        $this->permit('1/02/05/03/4773', [
            'permit_number' => 'CoK/OSC/OLD', 'issued_on' => '2026-01-15',
        ]);
        $this->permit('1/02/05/03/4774', [
            'permit_number' => 'CoK/OSC/NEW', 'issued_on' => '2026-11-15',
        ]);

        $this->actingAs($this->osc())->get('/osc/permits?from=2026-01-01&to=2026-01-31')
            ->assertOk()->assertSee('CoK/OSC/OLD')->assertDontSee('CoK/OSC/NEW');

        /* A from with no to runs to today. */
        $this->actingAs($this->osc())->get('/osc/permits?from=2026-06-01')
            ->assertOk()->assertSee('CoK/OSC/NEW')->assertDontSee('CoK/OSC/OLD');

        /* A to with no from runs from the beginning of the register. */
        $this->actingAs($this->osc())->get('/osc/permits?to=2026-06-01')
            ->assertOk()->assertSee('CoK/OSC/OLD')->assertDontSee('CoK/OSC/NEW');
    }

    /** Given back to front, the two dates still mean the window meant. */
    public function test_a_window_given_back_to_front_is_read_as_meant(): void
    {
        $this->permit('1/02/05/03/4775', [
            'permit_number' => 'CoK/OSC/MID', 'issued_on' => '2026-05-10',
        ]);

        $this->actingAs($this->osc())->get('/osc/permits?from=2026-06-30&to=2026-05-01')
            ->assertOk()->assertSee('CoK/OSC/MID');
    }

    /**
     * Every chart on the dashboard opens the rows behind it.
     *
     * The targets are built in PHP, where the route helper lives, and
     * handed to the chart code as plain addresses - so this asserts the
     * addresses are there and carry the narrowing in force.
     */
    public function test_the_dashboard_charts_carry_their_drill_down_targets(): void
    {
        $this->permit('1/02/05/03/4776', ['kind' => 'fence']);

        /* A parcel actually carrying something, or the district bars
           have no bar to click and the target they would carry is
           correctly absent. */
        $this->fine($this->premises('1/02/05/03/4777'),
            ['reference' => 'F/DRILL/1', 'amount' => 150000]);

        $html = $this->actingAs($this->osc())
            ->get('/osc?district=Gasabo')
            ->assertOk()->getContent();

        /* A month on the trend opens the permits approved in it, still
           narrowed to the district the dashboard was reading. The
           permits-by-type bars used to be asserted here by their
           kind=fence target; that panel has gone - the permit register
           answers what the work is made of, one tab away and by the
           same kind - so what is pinned is the panels that are on the
           screen. */
        $this->assertStringContainsString('osc\/permits?district=Gasabo', $html);
        $this->assertStringContainsString('from=', $html);

        /* The district bars open the issue register at that district. */
        $this->assertStringContainsString('osc\/issues?district=Gasabo', $html);

        /* And the rings open the review list at the matching state.
           Compliant is no longer one of them - a compliant review has
           no standing of its own to link to any more - so both rings'
           other slice points at the register unfiltered instead of at
           a standing that no longer exists. */
        $this->assertStringContainsString('standing=owed', $html);
        $this->assertStringContainsString('osc\/reviews?district=Gasabo"', $html);
        $this->assertStringNotContainsString('standing=clear', $html);
        $this->assertStringNotContainsString('standing=answered', $html);
    }

    /**
     * The filter bar carries no search box of its own.
     *
     * The band above it already has one, and two inputs on consecutive
     * rows asking for roughly the same thing is how a parcel number
     * ends up typed into the wrong one.
     */
    public function test_the_filter_bar_carries_no_second_search_box(): void
    {
        $html = $this->actingAs($this->osc())->get('/osc')->assertOk()->getContent();

        $this->assertStringNotContainsString('name="q"', $html);
        /* The one that remains is the parcel search, in the tab band. */
        $this->assertStringContainsString('name="upi"', $html);
    }

    /* ==============================================================
       Where they are
       ============================================================== */

    /**
     * The map plots what is carrying something and what has been
     * permitted, and plots nothing it cannot place.
     *
     * Coordinates come from the premises register and from nowhere
     * else. A permit is filed against a parcel rather than a point, so
     * a parcel this platform has never surveyed gets no pin - which is
     * honest, and visible in the figure beside the panel, rather than a
     * marker dropped at the centre of a district.
     */
    public function test_the_map_plots_incompliant_desk_reviews_coloured_by_their_finding(): void
    {
        $officer = $this->osc('OSC Team Leader');

        /* Compliant, on a parcel the register has placed - and absent
           from the map entirely, by the same gate the review list reads
           its rows through. See OscRegister::incompliant(). */
        $compliant = $this->premises('1/02/05/03/4781', [
            'name' => 'PLOTTED COMPLIANT', 'latitude' => -1.944, 'longitude' => 30.061,
        ]);
        $this->review($compliant, ['decision' => [Inspection::DECISION_COMPLIANT]]);

        $refused = $this->premises('1/02/05/03/4782', [
            'name' => 'PLOTTED INCOMPLIANT', 'latitude' => -1.951, 'longitude' => 30.072,
        ]);
        $this->review($refused);

        $revokedPremises = $this->premises('1/02/05/03/4785', [
            'name' => 'PLOTTED REVOKED', 'latitude' => -1.955, 'longitude' => 30.079,
        ]);
        $revoked = $this->review($revokedPremises);

        OscAction::create([
            'inspection_id' => $revoked->id,
            'upi'           => '1/02/05/03/4785',
            'action'        => OscAction::PERMIT_REVOKED,
            'detail'        => 'The permit was withdrawn on this finding.',
            'acted_on'      => now()->toDateString(),
            'resolved'      => true,
            'actor_id'      => $officer->id,
            'actor_role'    => 'OSC Team Leader',
        ]);

        $modifiedPremises = $this->premises('1/02/05/03/4788', [
            'name' => 'PLOTTED MODIFIED', 'latitude' => -1.958, 'longitude' => 30.082,
        ]);
        $modified = $this->review($modifiedPremises);

        OscAction::create([
            'inspection_id' => $modified->id,
            'upi'           => '1/02/05/03/4788',
            'action'        => OscAction::PERMIT_MODIFICATION,
            'detail'        => 'The permit was amended to require the missing stamp.',
            'acted_on'      => now()->toDateString(),
            'resolved'      => true,
            'actor_id'      => $officer->id,
            'actor_role'    => 'OSC Team Leader',
        ]);

        /* Signed off with no finding recorded. Not on the map and not
           in the portal's figures at all - the Center asked for the
           decided reviews only, and this one is on the Unit's queue
           instead. */
        $undecided = $this->premises('1/02/05/03/4786', [
            'name' => 'PLOTTED UNDECIDED', 'latitude' => -1.960, 'longitude' => 30.084,
        ]);
        $this->review($undecided, ['decision' => null]);

        /* Reviewed, but the register has never placed the parcel. */
        $unplaced = $this->premises('1/02/05/03/4783', ['name' => 'NO COORDINATES']);
        $this->review($unplaced);

        /* And a parcel carrying a fine with no desk review at all, which
           used to be the thing this map drew and is now none of its
           business: the issue register answers what is outstanding, in a
           list that can be worked down. */
        $fined = $this->premises('1/02/05/03/4787', [
            'name' => 'FINED NOT REVIEWED', 'latitude' => -1.965, 'longitude' => 30.090,
        ]);
        $this->fine($fined, ['reference' => 'F/MAP/1', 'amount' => 200000]);

        $map = app(\App\Services\OscRegister::class)->mapPoints(
            ['q' => '', 'district' => null, 'kind' => null]
        );

        $byUpi = $map['points']->keyBy('upi');

        $this->assertArrayNotHasKey('1/02/05/03/4781', $byUpi->all(),
            'a compliant review carries no pin at all');

        /* The pin wears the same word the review list counts the row
           under - see OscRegister::STANDINGS. */
        $this->assertSame('owed',     $byUpi['1/02/05/03/4782']['kind'] ?? null);
        $this->assertSame('revoked',  $byUpi['1/02/05/03/4785']['kind'] ?? null);
        $this->assertSame('modified', $byUpi['1/02/05/03/4788']['kind'] ?? null);

        $this->assertArrayNotHasKey('1/02/05/03/4786', $byUpi->all(),
            'a review that decided nothing is not on this map');

        $this->assertArrayNotHasKey('1/02/05/03/4783', $byUpi->all(),
            'a review whose parcel has no coordinates must not be plotted');

        $this->assertArrayNotHasKey('1/02/05/03/4787', $byUpi->all(),
            'a fine with no desk review behind it is not on this map');

        /* The pin carries what the popup needs: the kind of permit the
           review read, and the day it was read. */
        $this->assertSame('New Construction Permit', $byUpi['1/02/05/03/4782']['permit'] ?? null);
        $this->assertNotNull($byUpi['1/02/05/03/4782']['on'] ?? null);

        /* And the panel can say what it is leaving out: four incompliant
           reviews, three of them placeable - the compliant one was never
           a candidate to begin with. */
        $this->assertSame(4, $map['total']);
        $this->assertSame(3, $map['plotted']);

        /* Counted per finding, which is what the legend prints beside
           the control that takes each one off the map. */
        $this->assertSame(1, $map['counts']['owed']);
        $this->assertSame(1, $map['counts']['revoked']);
        $this->assertSame(1, $map['counts']['modified']);
        $this->assertArrayNotHasKey('clear', $map['counts']->all());
        $this->assertArrayNotHasKey('undecided', $map['counts']->all());
    }

    /** The dashboard draws the map panel when there is anything to plot. */
    public function test_the_dashboard_carries_the_map(): void
    {
        $reviewed = $this->premises('1/02/05/03/4784', [
            'name' => 'ON THE MAP', 'latitude' => -1.944, 'longitude' => 30.061,
        ]);
        $this->review($reviewed);

        $this->actingAs($this->osc())
            ->get('/osc')
            ->assertOk()
            /* The map carries the executive dashboard's own id, because
               the map chrome shared from dashboard/partials/ops-skin is
               written against it - a page naming its map something else
               gets none of it. */
            ->assertSee('id="cok-map"', false)
            /* No heading and no caption above it. The map is the panel
               edge to edge, with its controls standing on it, which is
               how the executive dashboard draws its own; what is plotted
               is counted in the panel that changes it - the legend, one
               button along - where a reader looking at the control can
               see the number it refers to. */
            ->assertSee('id="osc-map-tools"', false)
            ->assertSee('Desk reviews drawn')
            /* One row per finding, each with its own swatch colour. */
            ->assertSee('mt-sw mt-owed', false)
            ->assertSee('mt-sw mt-revoked', false)
            ->assertSee('mt-sw mt-modified', false)
            ->assertDontSee('mt-sw mt-clear', false)
            ->assertDontSee('mt-undecided', false)
            /* And the map opens full size from the same shared frame the
               executive dashboard uses. */
            ->assertSee('data-chart="cok-map"', false)
            ->assertSee('id="chart-modal"', false);
    }

    /**
     * Every chart box is bounded at every width.
     *
     * A canvas told to fill its box needs an ancestor with a definite
     * height. Given flex:1 inside a box whose height is decided by its
     * content, Chart.js grows the canvas, the grown canvas grows the
     * box, and the chart walks off the bottom of its card and down the
     * page - which is exactly what the answered ring did: flex:1 on
     * .plot-ring replaced the stated height .chart-box carries in the
     * shared skin, and below 900px, where the grid has no measured
     * height for anything to divide, nothing was left to bound it.
     *
     * The rule is that a height may only be traded for a share of the
     * column inside the one-screen layout. This checks the shape of
     * that rule rather than the pixels: outside any min-width:900px
     * block, every box a chart is drawn in states a height.
     */
    public function test_every_chart_box_states_a_height_outside_the_one_screen_layout(): void
    {
        /* The panel's own stylesheet rather than the page's. Both live
           in osc/partials/dashboard-skin.blade.php now, which the portal
           and the executive dashboard's Desk Review screen both include
           - so the rule that stops the growth loop is read from the one
           place it is written. */
        $portal = file_get_contents(resource_path('views/osc/partials/dashboard-skin.blade.php'));

        /* The panel's stylesheet with every min-width:900px block taken
           out of it - what is left is what a narrow window gets, and a
           narrow window is where the growth loop starts. */
        $css = $portal;
        $css = preg_replace('~@media\(min-width:900px\)\{.*?\n  \}~s', '', $css);

        foreach (['.plot-ring', '.ops-mix .chart-box', '.ops-answer .chart-box'] as $box) {
            $this->assertMatchesRegularExpression(
                /* height:, and not the tail of min-height: or
                   max-height:. Without the lookbehind this passed on the
                   very declaration that caused the bug - "min-height:74px"
                   contains "height:7" - which is a test that cannot fail
                   and so says nothing. */
                '~' . preg_quote($box, '~') . '[^{]*\{[^}]*(?<![-a-z])height:\s*\d~',
                $css,
                "{$box} must state a height outside the one-screen layout, "
                . 'or Chart.js grows it without bound.'
            );
        }

        /* And inside the layout, the share has to be able to reach the
           ring: the card is a flex column, or it stops at the card. */
        $this->assertStringContainsString(
            '.ops-mix,.ops-answer{flex:1;min-height:0;display:flex;flex-direction:column;overflow:hidden}',
            $portal
        );
    }

    /**
     * The rings take their numbers into the full view with them.
     *
     * The frame moves one element and resizes whatever is registered
     * under that element's id. Pointed at the canvas, the full view was
     * a coloured circle: the figure in the middle of the ring and the
     * key with the counts stayed behind in the small card. It is pointed
     * at the block around all three instead, and the chart is registered
     * under both ids so the moved block still resizes.
     */
    public function test_a_ring_opens_full_size_with_its_numbers(): void
    {
        $this->review($this->premises('1/02/05/03/4788'),
            ['decision' => [Inspection::DECISION_COMPLIANT]]);

        $html = $this->actingAs($this->osc())->get('/osc')->assertOk()->getContent();

        foreach (['oscOutcome', 'oscAnswer'] as $ring) {
            /* The button opens the block, not the canvas. */
            $this->assertStringContainsString('data-chart="' . $ring . 'Block"', $html);
            $this->assertStringContainsString('id="' . $ring . 'Block"', $html);
            /* And the block holds the canvas, the centre figure and the
               key, so all three travel into the frame. */
            $this->assertStringContainsString('id="' . $ring . '"', $html);
        }

        $this->assertStringContainsString('class="ring-mid"', $html);
        $this->assertStringContainsString('class="key"', $html);

        /* The chart answers to both ids, or the moved block would open
           at the size the small card had. */
        $this->assertStringContainsString("window.__charts[id + 'Block'] = chart;", $html);

        /* And the frame knows how to draw a ring at full size. */
        $this->assertStringContainsString('.chart-modal-body .ring{height:100%', $html);
    }

    /**
     * The portal and the executive dashboard are one look, not two.
     *
     * They were two for a while - the portal in Montserrat on a white
     * ground with its own tiles and its own map, the executive dashboard
     * in Inter on the ArcGIS skin - and the Center said so: the
     * background was wrong, the map was small, the charts would not open
     * full, the gaps were wrong and the header was the wrong colour.
     *
     * The fix was to stop imitating that page and start including it.
     * The skin, the panels, the map's chrome, the full-view frame and
     * the chart palette are partials both pages pull in, so there is one
     * answer to what these screens look like. This test is what keeps
     * it that way: copy the CSS back into either page and it fails.
     */
    public function test_the_portal_wears_the_same_skin_as_the_executive_dashboard(): void
    {
        $shared = [
            'dashboard.partials.ops-skin',
            'dashboard.partials.chart-base',
            'dashboard.partials.full-view',
        ];

        /* The portal and the partials it draws its own dashboard from,
           read as one body of source. The figures, the charts and the
           map moved into osc/partials/dashboard*.blade.php when the
           executive dashboard started drawing the same panel, and the
           chart palette is included from there rather than from the page
           - which is one level of indirection and not a copy, so the
           test follows the include rather than failing on it. */
        $portal = collect([
            'views/osc/portal.blade.php',
            'views/osc/partials/dashboard.blade.php',
            'views/osc/partials/dashboard-skin.blade.php',
            'views/osc/partials/dashboard-script.blade.php',
        ])->map(fn ($path) => file_get_contents(resource_path($path)))->implode("
");

        $exec = file_get_contents(resource_path('views/dashboard/executive.blade.php'));

        foreach ($shared as $partial) {
            $this->assertStringContainsString($partial, $portal,
                "The portal does not include {$partial}.");
            $this->assertStringContainsString($partial, $exec,
                "The executive dashboard does not include {$partial}.");

            $this->assertFileExists(
                resource_path('views/' . str_replace('.', '/', $partial) . '.blade.php')
            );
        }

        /* And the page actually wears it: these are the skin's own
           declarations, and they can only be in the response because
           the partial put them there. */
        $html = $this->actingAs($this->osc())->get('/osc')->assertOk()->getContent();

        foreach ([
            /* The skin's own names, pointed at the platform's tokens -
               it used to declare a palette of its own (--esri-page was
               the literal #e8ebe9) and now maps onto the layout's, so
               that one ground and one face serve every page. The
               header is not in this list any more for the same
               reason: it is the layout's, on every page, and finding
               it here would say nothing about this partial. */
            '--esri-page:var(--canvas)',
            '--esri-figure:#000000',
            'height:calc(100vh - var(--topbar-h))',
            'class="ops-grid"',
            'id="cok-map"',
            'id="chart-modal"',
        ] as $signature) {
            $this->assertStringContainsString($signature, $html,
                "The portal is missing the shared skin's {$signature}.");
        }

        /* Nothing on it explains itself in a sentence. The line that
           used to sit under the figures telling the reader that figures
           are clickable is the kind of thing the office asked to be rid
           of. */
        $this->assertStringNotContainsString('Every figure and every chart', $html);
    }

    /**
     * The global search is the Unit's, not the Center's.
     *
     * It returns cases, premises, letters and fines across every
     * district, and it had no gate at all - any signed-in account could
     * open it. The portal is sealed off from the Inspection Unit's work
     * and the Unit from the portal: an OSC officer holds no inspection,
     * letter or fine permission anywhere else in the platform, and this
     * was the one door in that wall left on the latch.
     *
     * Hidden from the menu and refused at the route, because a hidden
     * link is not a closed door and an address can be typed.
     */
    public function test_the_center_cannot_reach_the_units_global_search(): void
    {
        $officer = $this->osc('Director of OSC');

        $this->assertFalse($officer->can('entity.search'));

        $this->actingAs($officer)->get('/search')->assertForbidden();

        $html = $this->actingAs($officer)->get('/osc')->assertOk()->getContent();

        $this->assertStringNotContainsString('>Search</a>', $html);

        /* And the Unit still has it. */
        $inspector = $this->inspector();

        $this->assertTrue($inspector->can('entity.search'));
        $this->actingAs($inspector)->get('/search')->assertOk();
    }

    /**
     * Nor is a combined report offered to an office that has no part in
     * one.
     *
     * It covers inspections, so it is gated on the permission that reads
     * them - the same one the E-Archive beside it uses. The Center held
     * a link to a screen that could only ever be empty for it.
     */
    public function test_the_center_is_not_offered_a_combined_report(): void
    {
        $officer = $this->osc();

        $this->assertFalse($officer->can('inspection.view.own'));

        $html = $this->actingAs($officer)->get('/osc')->assertOk()->getContent();

        $this->assertStringNotContainsString('Combined Reports', $html);

        /* The Unit keeps it. */
        $html = $this->actingAs($this->inspector())->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('Combined Reports', $html);
    }

    /**
     * One typeface across the whole Center.
     *
     * The dashboard took Inter from the executive dashboard's skin while
     * the Center's other screens kept the platform's Montserrat and
     * Merriweather, so the face changed every time an officer moved
     * along the tab strip - and the tab strip is on all five screens.
     * One band of chrome rendering in two faces depending on which tab
     * is lit reads as a broken page rather than as a choice.
     */
    public function test_every_osc_screen_wears_one_typeface(): void
    {
        $officer = $this->osc('OSC Team Leader');

        $this->permit('1/02/05/03/4791');
        $this->review($this->premises('1/02/05/03/4792'));

        $screens = [
            '/osc',
            '/osc/permits',
            '/osc/reviews',
            '/osc/issues',
            '/osc/permits/new',
        ];

        foreach ($screens as $screen) {
            $html = $this->actingAs($officer)->get($screen)->assertOk()->getContent();

            $this->assertStringContainsString(
                "--f-head:'Inter'", $html,
                "{$screen} does not set the Center's own heading face."
            );
            $this->assertStringContainsString(
                "--f-body:'Inter'", $html,
                "{$screen} does not set the Center's own body face."
            );
        }

        /* The dashboard takes it from the shared skin and the rest from
           osc/partials/skin, so the Inter stylesheet is requested once
           per page and never twice. */
        $dash = $this->actingAs($officer)->get('/osc')->assertOk()->getContent();

        $this->assertSame(1, substr_count($dash, 'family=Inter'),
            'The dashboard asks for Inter more than once.');
    }

    public function test_a_malformed_parcel_is_not_a_page(): void
    {
        $this->actingAs($this->osc())
            ->get('/osc/parcel/not-a-upi')
            ->assertNotFound();
    }
}
