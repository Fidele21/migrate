<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\MyWork;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The dashboard figures, and the lists they open.
 *
 * The property worth protecting is that the two agree. A tile reading 2 that
 * opens a list of 3 destroys confidence in every other figure on the page, and
 * it is the easiest bug in the world to introduce by writing the query twice -
 * so every test here counts through the dashboard and then reads the listing,
 * rather than trusting either on its own.
 */
class MyWorkTest extends TestCase
{
    use RefreshDatabase;

    private MyWork $work;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->work = app(MyWork::class);
    }

    private function inspector(string $name = 'UWIKUNDA Idesbald'): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function inspection(User $inspector, string $status, ?string $date = null): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'Premises ' . fake()->unique()->numberBetween(1, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'district'  => 'Kicukiro',
        ]);

        return Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'BUILDING',
            'inspection_date' => $date ?? now()->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'status'          => $status,
            'compliance'      => $status === 'completed' ? 61.5 : 0,
        ]);
    }

    private function document(User $author, string $status): Document
    {
        $inspection = $this->inspection($author, 'completed');

        return Document::create([
            'type'          => 'letter',
            'inspection_id' => $inspection->id,
            'title'         => 'Enforcement letter',
            'created_by'    => $author->id,
            'status'        => $status,
        ]);
    }

    /* ==============================================================
       Every tile opens
       ============================================================== */

    public function test_each_set_opens(): void
    {
        $inspector = $this->inspector();

        foreach (array_keys(MyWork::SETS) as $set) {
            $this->actingAs($inspector)
                ->get(route('mywork', $set))
                ->assertOk()
                ->assertSee(MyWork::SETS[$set]['label']);
        }
    }

    public function test_an_invented_set_is_not_found(): void
    {
        $this->actingAs($this->inspector())
            ->get(route('mywork', 'everything'))
            ->assertNotFound();
    }

    public function test_signing_in_is_required(): void
    {
        $this->get(route('mywork', 'drafts'))->assertRedirect(route('login'));
    }

    /* ==============================================================
       Each set holds what its name says
       ============================================================== */

    public function test_drafts_holds_only_unfinished_inspections(): void
    {
        $inspector = $this->inspector();
        $draft     = $this->inspection($inspector, 'draft');
        $done      = $this->inspection($inspector, 'completed');

        $this->assertSame(1, $this->work->count('drafts', $inspector));

        $this->actingAs($inspector)->get(route('mywork', 'drafts'))
            ->assertSee($draft->entity->name)
            ->assertDontSee($done->entity->name);
    }

    public function test_completed_holds_only_finished_inspections(): void
    {
        $inspector = $this->inspector();
        $draft     = $this->inspection($inspector, 'draft');
        $done      = $this->inspection($inspector, 'completed');

        $this->assertSame(1, $this->work->count('completed', $inspector));

        $this->actingAs($inspector)->get(route('mywork', 'completed'))
            ->assertSee($done->entity->name)
            ->assertDontSee($draft->entity->name);
    }

    /** "This month" means this month, not the last thirty days. */
    public function test_this_month_excludes_earlier_months(): void
    {
        $inspector = $this->inspector();

        $thisMonth = $this->inspection($inspector, 'completed', now()->startOfMonth()->toDateString());
        $lastMonth = $this->inspection($inspector, 'completed',
            now()->subMonthNoOverflow()->startOfMonth()->toDateString());

        $this->assertSame(1, $this->work->count('month', $inspector));

        $this->actingAs($inspector)->get(route('mywork', 'month'))
            ->assertSee($thisMonth->entity->name)
            ->assertDontSee($lastMonth->entity->name);
    }

    public function test_returned_holds_only_what_a_reviewer_sent_back(): void
    {
        $inspector = $this->inspector();
        $this->document($inspector, Document::RETURNED);
        $this->document($inspector, Document::PENDING_SENIOR);

        $this->assertSame(1, $this->work->count('returned', $inspector));
    }

    public function test_with_reviewers_holds_every_stage_still_awaiting_review(): void
    {
        $inspector = $this->inspector();

        foreach ([Document::PENDING_DIRECTOR, Document::PENDING_SENIOR, Document::PENDING_CHIEF] as $s) {
            $this->document($inspector, $s);
        }

        $this->document($inspector, Document::RETURNED);

        $this->assertSame(3, $this->work->count('reviewers', $inspector));
    }

    /* ==============================================================
       It is personal work, and only the officer's own
       ============================================================== */

    public function test_another_officers_work_is_not_counted(): void
    {
        $mine   = $this->inspector('UWIKUNDA Idesbald');
        $theirs = $this->inspector('MUGABO Serge');

        $this->inspection($mine, 'draft');
        $other = $this->inspection($theirs, 'draft');

        $this->assertSame(1, $this->work->count('drafts', $mine));

        $this->actingAs($mine)->get(route('mywork', 'drafts'))
            ->assertDontSee($other->entity->name);
    }

    public function test_another_officers_documents_are_not_counted(): void
    {
        $mine   = $this->inspector('UWIKUNDA Idesbald');
        $theirs = $this->inspector('MUGABO Serge');

        $this->document($theirs, Document::RETURNED);

        $this->assertSame(0, $this->work->count('returned', $mine));
    }

    /* ==============================================================
       The figure and the list must agree
       ============================================================== */

    /**
     * The whole point of one shared definition.
     *
     * Counted as the dashboard counts it, then listed as the page lists it,
     * for every set at once - because the way this breaks is that one of them
     * quietly grows a condition the other does not have.
     */
    public function test_every_dashboard_figure_matches_its_listing(): void
    {
        $inspector = $this->inspector();

        $this->inspection($inspector, 'draft');
        $this->inspection($inspector, 'draft');
        $this->inspection($inspector, 'completed');
        $this->inspection($inspector, 'completed', now()->subMonths(3)->toDateString());
        $this->document($inspector, Document::RETURNED);
        $this->document($inspector, Document::PENDING_CHIEF);

        foreach (array_keys(MyWork::SETS) as $set) {
            $this->assertSame(
                $this->work->count($set, $inspector),
                $this->work->listing($set, $inspector)->count(),
                "The count and the listing disagree for [{$set}]."
            );
        }
    }

    public function test_the_dashboard_tiles_link_to_the_listings(): void
    {
        $inspector = $this->inspector();
        $this->inspection($inspector, 'draft');

        $response = $this->actingAs($inspector)->get(route('dashboard'))->assertOk();

        foreach (array_keys(MyWork::SETS) as $set) {
            $response->assertSee(route('mywork', $set), false);
        }
    }

    /** An empty pile says so rather than showing an empty table. */
    public function test_an_empty_set_explains_itself(): void
    {
        $this->actingAs($this->inspector())
            ->get(route('mywork', 'drafts'))
            ->assertOk()
            ->assertSee('no inspections in progress');
    }
}
