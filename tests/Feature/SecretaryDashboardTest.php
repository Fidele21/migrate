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
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The Secretary's dashboard.
 *
 * It reads the same five stages the registry does, from the same
 * definition - Document::REGISTRY_STAGES and scopeAtRegistryStage() -
 * because it used to carry its own copy in an older order where the
 * reference came before the printing, and the two screens then gave
 * different totals for one queue.
 *
 * It also offers only what this role can actually use. A Secretary holds
 * inspection.view.all but not inspection.view.own, and both the E-Archive
 * and the inspection-type screens gate on the latter, so the menu was
 * offering a column of links that answered 403.
 */
class SecretaryDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function secretary(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Secretary');

        return $user->fresh();
    }

    private function inspector(): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    /**
     * A letter standing at one named stage.
     *
     * The guarded columns are set with forceFill() exactly as the
     * registry controllers set them, one step at a time, so a fixture
     * cannot fast-forward a letter past a step it never went through.
     */
    private function letterAt(string $stage, string $owner): Document
    {
        $inspector = $this->inspector();

        $entity = Entity::create([
            'type_code' => 'BUILDING', 'name' => $owner . ' PLACE', 'owner' => $owner,
            'upi' => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district' => 'Kicukiro', 'sector' => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'building',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => 60,
        ]);

        $serial = fake()->unique()->numberBetween(1000, 99999);

        $letter = Document::create([
            'type' => 'letter', 'letter_type' => 'enforcement',
            'inspection_id' => $inspection->id, 'status' => Document::APPROVED,
            'district_id' => $inspection->district_id, 'title' => $entity->name,
            'created_by' => $inspector->id,
        ]);

        /* Each stage is the one before it plus the step that leaves it. */
        $state = ['approved_at' => now()->subDays(10)];

        if (in_array($stage, ['reference', 'scan', 'dispatch', 'issued'], true)) {
            $state['printed_at'] = now()->subDays(9);
        }
        if (in_array($stage, ['scan', 'dispatch', 'issued'], true)) {
            $state['reference_number'] = $serial . '/07.01.14/' . now()->format('y');
            $state['serial']           = $serial;
            $state['referenced_at']    = now()->subDays(8);
            $state['issued_at']        = now()->subDays(8);
        }
        if (in_array($stage, ['dispatch', 'issued'], true)) {
            $state['scan_path'] = 'letters/' . $letter->id . '/signed.pdf';
        }
        if ($stage === 'issued') {
            $state['dispatched_at'] = now()->subDays(7);
            $state['dispatched_to'] = 'owner@example.com';
            $state['status']        = Document::ISSUED;
        }

        $letter->forceFill($state)->save();

        return $letter->fresh();
    }

    /**
     * A letter that went out without ever passing this desk.
     *
     * LetterWorkflowController::issue() records a letter as issued and
     * writes no registry column at all - no printed_at, no reference,
     * no scan, no dispatched_at. So does the import that carried the
     * old system's correspondence in. Hundreds of letters on the live
     * platform are in exactly this state, and the registry read every
     * one of them as "To print": the first step of a journey they had
     * already finished, which invites a Secretary to print and serve
     * again a letter the owner already holds.
     */
    private function letterIssuedOutsideTheRegistry(string $owner): Document
    {
        $letter = $this->letterAt('print', $owner);

        $letter->forceFill([
            'status'    => Document::ISSUED,
            'issued_at' => now()->subDays(5),
        ])->save();

        return $letter->fresh();
    }

    /* ==============================================================
       One definition of the stages
       ============================================================== */

    /**
     * The per-letter reading and the query agree, at every stage.
     *
     * Document::registryStage() and scopeAtRegistryStage() ask the same
     * five conditions of the same columns, one of a letter in hand and
     * one of the database. Two statements of one rule drift, so this is
     * the test that says they have not.
     */
    public function test_the_letter_and_the_query_agree_on_every_stage(): void
    {
        foreach (array_keys(Document::REGISTRY_STAGES) as $stage) {
            $letter = $this->letterAt($stage, 'AT ' . strtoupper($stage));

            $this->assertSame($stage, $letter->registryStage(),
                "registryStage() disagrees for a letter built at '{$stage}'");

            $this->assertTrue(
                Document::inTheRegistry()->atRegistryStage($stage)
                    ->whereKey($letter->id)->exists(),
                "scopeAtRegistryStage('{$stage}') does not find the letter built at it"
            );
        }
    }

    /** No letter is at two stages, so no letter is counted twice. */
    public function test_the_stages_do_not_overlap(): void
    {
        foreach (array_keys(Document::REGISTRY_STAGES) as $stage) {
            $this->letterAt($stage, 'AT ' . strtoupper($stage));
        }

        $total = Document::inTheRegistry()->count();

        $counted = collect(array_keys(Document::REGISTRY_STAGES))
            ->sum(fn ($stage) => Document::inTheRegistry()->atRegistryStage($stage)->count());

        $this->assertSame(5, $total);
        $this->assertSame($total, $counted);
    }

    /**
     * A letter issued outside the registry stands at Issued.
     *
     * The status column is the record's own statement that the letter
     * went out. The four registry columns say how this office handled
     * it, which for these letters is: not at all. Read from the columns
     * alone the answer was "To print", and both the per-letter reading
     * and the query have to agree on the correction - see
     * Document::registryStage() and the 'issued' arm of
     * scopeAtRegistryStage().
     */
    public function test_a_letter_issued_outside_the_registry_is_issued_not_waiting_to_print(): void
    {
        $letter = $this->letterIssuedOutsideTheRegistry('ISSUED ELSEWHERE');

        $this->assertNull($letter->dispatched_at, 'the fixture must carry no dispatch');
        $this->assertSame('issued', $letter->registryStage());

        $this->assertTrue(
            Document::inTheRegistry()->atRegistryStage('issued')->whereKey($letter->id)->exists(),
            'the query does not find it at Issued'
        );

        $this->assertFalse(
            Document::inTheRegistry()->atRegistryStage('print')->whereKey($letter->id)->exists(),
            'it is still being counted as waiting to be printed'
        );
    }

    /** It is counted once, not once at Issued and again at To print. */
    public function test_a_letter_issued_outside_the_registry_is_counted_once(): void
    {
        $this->letterIssuedOutsideTheRegistry('ISSUED ELSEWHERE');

        foreach (array_keys(Document::REGISTRY_STAGES) as $stage) {
            $this->letterAt($stage, 'AT ' . strtoupper($stage));
        }

        $total = Document::inTheRegistry()->count();

        $counted = collect(array_keys(Document::REGISTRY_STAGES))
            ->sum(fn ($stage) => Document::inTheRegistry()->atRegistryStage($stage)->count());

        $this->assertSame(6, $total);
        $this->assertSame($total, $counted);
    }

    /**
     * And the dashboard's own figures agree with the pipeline.
     *
     * issuedMonth, issuedYear and the "last issued" list all read the
     * dispatch date, which these letters do not carry. Counted on
     * dispatched_at alone they fell out of all three, which is how a
     * register of hundreds came to show nought issued this year beside
     * an In hand figure carrying every one of them.
     */
    public function test_the_dashboard_counts_a_letter_issued_outside_the_registry(): void
    {
        $this->letterIssuedOutsideTheRegistry('ISSUED ELSEWHERE');

        $html = $this->actingAs($this->secretary())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="count-issued">1<', $html);
        $this->assertStringContainsString('id="count-print">0<', $html);

        /* Nothing is in hand, and the year's figure has it. */
        $this->assertStringContainsString('ISSUED ELSEWHERE', $html,
            'the letter is missing from the "last issued" list');
    }

    /**
     * The figure a printed letter with no reference contributes to.
     *
     * It belongs to "awaiting reference" and nothing else. The dashboard
     * used to count it there and again under "awaiting scan", because its
     * own copy of the stages put the reference before the printing.
     */
    public function test_a_printed_letter_without_a_reference_is_counted_once(): void
    {
        $this->letterAt('reference', 'PRINTED NOT REFERENCED');

        $html = $this->actingAs($this->secretary())->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('id="count-reference">1<', $html);
        $this->assertStringContainsString('id="count-scan">0<', $html);
        $this->assertStringContainsString('id="count-print">0<', $html);
    }

    /* ==============================================================
       What the screen shows
       ============================================================== */

    public function test_the_pipeline_counts_every_stage_and_links_to_it(): void
    {
        foreach (array_keys(Document::REGISTRY_STAGES) as $stage) {
            $this->letterAt($stage, 'AT ' . strtoupper($stage));
        }

        $html = $this->actingAs($this->secretary())->get(route('dashboard'))
            ->assertOk()->getContent();

        foreach (array_keys(Document::REGISTRY_STAGES) as $stage) {
            $this->assertStringContainsString('id="count-' . $stage . '">1<', $html);
            $this->assertStringContainsString(
                e(route('secretary.desk', ['stage' => $stage])), $html
            );
        }
    }

    /** Four stages are in hand; the fifth is finished and is not. */
    public function test_the_in_hand_figure_excludes_what_has_been_issued(): void
    {
        foreach (array_keys(Document::REGISTRY_STAGES) as $stage) {
            $this->letterAt($stage, 'AT ' . strtoupper($stage));
        }

        $this->actingAs($this->secretary())->get(route('dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['>4<', 'In hand'], false);
    }

    /** Oldest first: what has waited longest is the most overdue. */
    public function test_the_waiting_list_is_oldest_first(): void
    {
        $old = $this->letterAt('reference', 'WAITED LONGEST');
        $old->forceFill(['approved_at' => now()->subDays(40)])->save();

        $new = $this->letterAt('reference', 'ARRIVED TODAY');
        $new->forceFill(['approved_at' => now()->subDay()])->save();

        $this->actingAs($this->secretary())->get(route('dashboard'))
            ->assertOk()
            ->assertSeeInOrder(['WAITED LONGEST', 'ARRIVED TODAY']);
    }

    /** A dispatched letter is done, so it is not in the waiting list. */
    public function test_an_issued_letter_is_not_waiting(): void
    {
        $this->letterAt('issued', 'ALREADY GONE');

        $html = $this->actingAs($this->secretary())->get(route('dashboard'))
            ->assertOk()->assertSee('ALREADY GONE')->getContent();

        /* It is in "Last issued" and not in "Longest waiting", which is
           empty and says so. */
        $this->assertStringContainsString('Clear', $html);
    }

    /* ==============================================================
       Nothing offered that this role cannot use
       ============================================================== */

    /**
     * The E-Archive gates on inspection.view.own, which the Secretary
     * does not hold - so the link is not offered to them. The 403 is
     * asserted alongside it, because the day the gate changes is the day
     * this expectation should be revisited rather than quietly kept.
     */
    public function test_the_secretary_is_not_offered_the_e_archive(): void
    {
        $secretary = $this->secretary();

        $this->actingAs($secretary)->get(route('archive.index'))->assertForbidden();

        $this->actingAs($secretary)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee(route('archive.index'), false)
            ->assertDontSee('E-Archive');
    }

    public function test_the_secretary_is_not_offered_the_inspection_type_screens(): void
    {
        $secretary = $this->secretary();

        $this->actingAs($secretary)->get(route('type.show', 'building'))->assertForbidden();

        $this->actingAs($secretary)->get(route('dashboard'))
            ->assertOk()
            ->assertDontSee(route('type.show', 'building'), false);
    }

    /** An officer who holds the permission still gets both. */
    public function test_an_inspector_is_still_offered_both(): void
    {
        $inspector = $this->inspector();

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee(route('archive.index'), false)
            ->assertSee(route('type.show', 'building'), false);
    }

    /** Every link the dashboard offers a Secretary actually opens. */
    public function test_every_link_the_dashboard_offers_can_be_opened(): void
    {
        $this->letterAt('reference', 'SOMETHING WAITING');
        $secretary = $this->secretary();

        $html = $this->actingAs($secretary)->get(route('dashboard'))
            ->assertOk()->getContent();

        /* The hrefs this page puts on the screen, as the browser would
           read them - internal, non-anchor, de-duplicated. */
        preg_match_all('/href="([^"#]+)"/', $html, $matches);

        $links = collect($matches[1])
            ->map(fn ($u) => html_entity_decode($u))
            ->filter(fn ($u) => Str::startsWith($u, [config('app.url'), 'http://localhost']))
            ->unique()
            ->values();

        $this->assertGreaterThan(3, $links->count(), 'No links found to check.');

        foreach ($links as $url) {
            $status = $this->actingAs($secretary)->get($url)->getStatusCode();

            $this->assertNotSame(403, $status, $url . ' is offered but answers 403');
            $this->assertNotSame(500, $status, $url . ' is offered but answers 500');
        }
    }
}
