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

    public function test_completed_inspections_are_broken_down_by_type_with_mean_compliance(): void
    {
        $inspector = $this->inspector();
        $this->inspection($inspector, 'petrol', 80);
        $this->inspection($inspector, 'petrol', 60);
        $this->inspection($inspector, 'building', 90);

        $html = $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('By inspection type')
            ->assertSee('Petrol Station')
            ->assertSee('Occupied Building')
            ->getContent();

        // Petrol: (80+60)/2 = 70.0, Building: 90.0
        $this->assertStringContainsString('70%', $html);
        $this->assertStringContainsString('90%', $html);
        $this->assertStringContainsString(route('dashboard', ['type' => 'petrol']), $html);
    }

    public function test_letters_are_counted_by_stage(): void
    {
        $inspector = $this->inspector();
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::DRAFT);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::PENDING_DIRECTOR);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::RETURNED);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::ISSUED);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Letters')
            ->assertSee('<b>1</b><span>Draft</span>', false)
            ->assertSee('<b>1</b><span>Review</span>', false)
            ->assertSee('<b>1</b><span>Returned</span>', false)
            ->assertSee('<b>1</b><span>Issued</span>', false);
    }

    public function test_reports_are_counted_separately_from_letters(): void
    {
        $inspector = $this->inspector();
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'report', Document::DRAFT);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'report', Document::DRAFT);
        $this->document($this->inspection($inspector, 'building', 70), $inspector, 'letter', Document::DRAFT);

        $this->actingAs($inspector)->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Reports')
            ->assertSee('Sealed')
            ->assertSee('<b>2</b><span>Draft</span>', false)
            ->assertSee('<b>1</b><span>Draft</span>', false);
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
            ->assertSee('<b>1</b><span>Draft</span>', false);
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
