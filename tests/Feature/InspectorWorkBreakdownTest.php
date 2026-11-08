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
 * The Inspector dashboard answers "what have I done" by the two
 * things a visit turns into - the inspection itself, split by type,
 * and the letter and the report that follow it, credited to every
 * officer who was actually on the visit rather than only whoever
 * happened to click "draft". See DashboardController::inspector().
 */
class InspectorWorkBreakdownTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function inspector(string $district = 'KICUKIRO'): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', $district)->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function inspection(User $inspector, string $typeCode, float $compliance): Inspection
    {
        $entity = Entity::create([
            'type_code' => strtoupper($typeCode),
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Kicukiro',
        ]);

        return Inspection::create([
            'entity_id' => $entity->id, 'type_code' => $typeCode,
            'inspection_date' => now()->toDateString(), 'inspector_id' => $inspector->id,
            'inspector_name' => $inspector->name, 'district_id' => $inspector->district_id,
            'status' => 'completed', 'compliance' => $compliance,
        ]);
    }

    private function document(Inspection $inspection, User $drafter, string $type, string $status): Document
    {
        return Document::create([
            'type' => $type, 'status' => $status, 'created_by' => $drafter->id,
            'inspection_id' => $inspection->id, 'district_id' => $drafter->district_id,
            'title' => ucfirst($type) . ' ' . fake()->unique()->numerify('###'),
        ]);
    }

    /**
     * The dashboard reports one mean, not one per activity.
     *
     * The per-activity breakdown used to live here, and a mean across
     * activities that score on completely different things was the
     * reason it did. It has been taken off this screen: the page has
     * to fit one window, and the Activity filter is how an officer
     * narrows to the work they mean. What the board keeps is the one
     * figure a reader can act on without a breakdown - the mean across
     * their own completed visits, beside the count of premises it was
     * taken over.
     */
    public function test_the_board_reports_the_officers_own_mean_compliance(): void
    {
        $inspector = $this->inspector();
        $this->inspection($inspector, 'petrol', 80);
        $this->inspection($inspector, 'petrol', 60);
        $this->inspection($inspector, 'building', 90);

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Premises covered')
            ->getContent();

        /* (80 + 60 + 90) / 3 = 76.7, over three premises. */
        $this->assertStringContainsString('mean 76.7%', $html);
        $this->assertMatchesRegularExpression('/<span>Premises covered<\/span>\s*<b>3<\/b>/s', $html);

        /* The breakdown itself is gone, and so is the row that used to
           narrow the page by clicking an activity - the filter does
           that now. */
        $this->assertStringNotContainsString('By inspection type', $html);

        /* Activity is still a choice, as an option on the filter. */
        $this->assertStringContainsString('<option value="petrol"', $html);
    }

    /**
     * Letters, counted where they are finished and where they are not.
     *
     * The per-stage card these four figures used to sit in has been
     * taken off the dashboard - it was eight small numbers competing
     * with the map for a screen that now has to fit one. What is left
     * is the pair that an officer actually acts on: how many letters
     * are issued, and how many are still in their hands. Returned work
     * keeps a figure of its own, because it is the one that needs
     * doing today.
     */
    public function test_letters_are_counted_as_issued_and_as_still_in_hand(): void
    {
        $inspector = $this->inspector();
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::DRAFT);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::PENDING_DIRECTOR);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::RETURNED);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::ISSUED);

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Letters issued')
            ->getContent();

        /* One issued, and the draft plus the one with a reviewer still
           in hand. */
        $this->assertMatchesRegularExpression('/<span>Letters issued<\/span>\s*<b>1<\/b>/s', $html);
        $this->assertStringContainsString('2 in hand', $html);

        /* And the one sent back, which is its own card beside the
           trend. */
        $this->assertMatchesRegularExpression('/>Returned<\/span>\s*<b>1<\/b>/s', $html);
    }

    /** Reports are finished when sealed, and counted apart from letters. */
    public function test_reports_are_counted_separately_from_letters(): void
    {
        $inspector = $this->inspector();
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'report', Document::DRAFT);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'report', Document::DRAFT);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::DRAFT);

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Reports sealed')
            ->assertSee('Letters issued')
            ->getContent();

        /* Nothing sealed and nothing issued yet. */
        $this->assertMatchesRegularExpression('/<span>Reports sealed<\/span>\s*<b>0<\/b>/s', $html);
        $this->assertMatchesRegularExpression('/<span>Letters issued<\/span>\s*<b>0<\/b>/s', $html);

        /* Two reports in hand and one letter - counted apart, which is
           the whole point of the assertion. */
        $this->assertStringContainsString('2 in hand', $html);
        $this->assertStringContainsString('1 in hand', $html);
    }

    /**
     * A letter a teammate drafted still counts here - it came out of a
     * visit this officer was actually on, and the old created_by-only
     * count credited only whoever clicked "draft", leaving everyone
     * else on the team looking like they had written nothing.
     */
    public function test_a_document_a_teammate_drafted_still_counts_for_every_officer_on_the_visit(): void
    {
        $inspector = $this->inspector();
        $teammate  = $this->inspector();

        $inspection = $this->inspection($inspector, 'building', 75);
        $inspection->team()->create(['user_id' => $inspector->id, 'name' => $inspector->name, 'is_lead' => true]);
        $inspection->team()->create(['user_id' => $teammate->id, 'name' => $teammate->name, 'is_lead' => false]);

        // The teammate drafted it, not this inspector.
        $this->document($inspection, $teammate, 'letter', Document::DRAFT);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Letters issued')
            ->assertSee('1 in hand');
    }

    /** The donut chart that answered no particular question is gone. */
    public function test_the_district_compliance_chart_is_gone(): void
    {
        $inspector = $this->inspector();

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('id="cDist"', $html);
        $this->assertStringNotContainsString('Compliance in', $html);
    }

    /**
     * One overall mean told an officer nothing a per-activity figure
     * could not say better - it now lives only in "By inspection type".
     */
    public function test_the_standalone_mean_compliance_tile_is_gone(): void
    {
        $inspector = $this->inspector();
        $this->inspection($inspector, 'petrol', 82);

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Mean compliance found', $html);
    }

    /** Not restyled this time - gone entirely, per the explicit request. */
    public function test_most_frequently_failed_is_gone(): void
    {
        $inspector = $this->inspector();

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('Most frequently failed', $html);
    }

    /** The From/To fields are now one compact date field, not two. */
    public function test_the_date_filter_is_a_single_field(): void
    {
        $inspector = $this->inspector();

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="date-btn"', false)
            ->assertSee('id="date-pop"', false)
            ->getContent();

        $this->assertSame(1, substr_count($html, 'name="from"'));
        $this->assertSame(1, substr_count($html, 'name="to"'));
    }

    /**
     * Inspect is the only button the page itself adds - My Box already
     * sits in the topbar on every page (that one is not this page's
     * to remove) and Assign in the sidebar, so neither needed its own
     * second door here too.
     */
    public function test_inspect_is_the_only_button_the_page_itself_adds(): void
    {
        $inspector = $this->inspector();

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('id="inspect-btn"', false)
            ->getContent();

        $this->assertStringNotContainsString('My tasks', $html);
        $this->assertStringNotContainsString('head-links', $html);
    }
}
