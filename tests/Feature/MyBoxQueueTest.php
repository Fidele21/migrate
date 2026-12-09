<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\EntityZoning;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * My Box's signature queue, and the file it is taken away as.
 *
 * The queue says what the place is and what the team decided - the
 * plot's zoning, the building's category, the deliberation - and the
 * filter bar narrows by all three, because a Director clearing a
 * backlog works through one kind of finding at a time.
 *
 * The file matters as much as the screen: a spreadsheet that disagrees
 * with the table it was downloaded from is worse than no spreadsheet,
 * which is why both are built from App\Services\MyBoxTable and why
 * these tests read the file rather than trusting that they are.
 */
class MyBoxQueueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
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
     * A premises with an inspection of its own waiting on a signature.
     *
     * @param  array<string, mixed>  $inspection
     */
    private function waitingOnSignature(User $officer, string $zoning, array $inspection = []): Inspection
    {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Kicukiro',
            'zoning'    => $zoning,
        ]);
        EntityZoning::create(['entity_id' => $entity->id, 'code' => $zoning, 'is_primary' => true]);

        $record = Inspection::create(array_merge([
            'entity_id'         => $entity->id,
            'type_code'         => 'building',
            'inspection_date'   => now()->subDays(10)->toDateString(),
            'inspector_id'      => $officer->id,
            'inspector_name'    => $officer->name,
            'district_id'       => $officer->district_id,
            'status'            => 'completed',
            'compliance'        => 70,
            'building_category' => 'Category 2',
        ], $inspection));

        $record->team()->create([
            'user_id' => $officer->id, 'name' => $officer->name, 'is_lead' => true,
        ]);

        $record->documents()->create([
            'type'             => 'report',
            'status'           => 'draft',
            'signature_stage'  => 'pending_signatures',
            'district_id'      => $officer->district_id,
            'title'            => 'Report',
            'created_by'       => $officer->id,
        ]);

        return $record->fresh();
    }

    public function test_the_queue_states_the_zoning_the_category_and_the_decision(): void
    {
        $officer = $this->inspector();

        $this->waitingOnSignature($officer, 'R1', [
            'decision'          => ['fine'],
            'building_category' => 'Category 3',
        ]);

        $html = $this->actingAs($officer)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('<th>Zoning</th>', $html);
        $this->assertStringContainsString('<th>Category</th>', $html);
        $this->assertStringContainsString('<th>Decision</th>', $html);

        /* The plot, the building and what the team decided, each in its
           own cell. "Fine" is the short form the pill carries; the
           sentence behind it is on the cell. */
        $this->assertStringContainsString('>R1</td>', $html);
        $this->assertStringContainsString('>Category 3</td>', $html);
        $this->assertStringContainsString('>Fine</span>', $html);

        /* The score has no column here. It is a proportion that means
           nothing on a desk review, it is already folded into the
           verdict, and the queue is read to decide what to do next. */
        $this->assertStringNotContainsString('<th class="num">Score</th>', $html);
    }

    public function test_a_verdict_nobody_reached_is_marked_as_inferred(): void
    {
        $officer = $this->inspector();

        /* No decision recorded, so the score's band stands in - and the
           row must say that it is standing in rather than presenting
           arithmetic as the team's finding. */
        $this->waitingOnSignature($officer, 'R1', ['decision' => null, 'compliance' => 70]);

        $html = $this->actingAs($officer)->get(route('mybox'))->assertOk()->getContent();

        $this->assertStringContainsString('inferred', $html);
        $this->assertStringContainsString('from the score', $html);
    }

    public function test_the_filter_narrows_by_zoning_category_and_decision(): void
    {
        $officer = $this->inspector();

        $wetland = $this->waitingOnSignature($officer, 'W1', [
            'decision' => ['permanent_closure'], 'building_category' => 'Category 1',
        ]);
        $ordinary = $this->waitingOnSignature($officer, 'R1', [
            'decision' => ['fine'], 'building_category' => 'Category 4',
        ]);

        $name = fn (Inspection $i) => $i->entity->name;

        foreach ([
            ['zoning'   => 'W1'],
            ['category' => 'Category 1'],
            ['decision' => 'permanent_closure'],
        ] as $query) {
            $html = $this->actingAs($officer)
                ->get(route('mybox', $query))->assertOk()->getContent();

            $this->assertStringContainsString($name($wetland), $html,
                'Narrowed by ' . key($query) . ', the matching premises should still be listed.');
            $this->assertStringNotContainsString($name($ordinary), $html,
                'Narrowed by ' . key($query) . ', the other premises should be gone.');
        }
    }

    public function test_not_yet_decided_is_its_own_choice_and_means_the_team_has_not_answered(): void
    {
        $officer = $this->inspector();

        $undecided = $this->waitingOnSignature($officer, 'R1', ['decision' => null]);
        $decided   = $this->waitingOnSignature($officer, 'R1', ['decision' => ['fine']]);

        $html = $this->actingAs($officer)
            ->get(route('mybox', ['decision' => 'none']))->assertOk()->getContent();

        $this->assertStringContainsString($undecided->entity->name, $html);
        $this->assertStringNotContainsString($decided->entity->name, $html);
    }

    public function test_the_desk_downloads_as_a_spreadsheet_a_pdf_and_a_word_document(): void
    {
        $officer = $this->inspector();

        $inspection = $this->waitingOnSignature($officer, 'R1', [
            'decision' => ['fine'], 'building_category' => 'Category 3',
        ]);

        /* A spreadsheet is read, so its contents are checked. The other
           two are binary formats and are checked for being what they
           claim to be - a PDF that is not a PDF is the failure that
           actually happens. */
        $csv = $this->actingAs($officer)
            ->get(route('mybox.export', ['format' => 'excel']))
            ->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=utf-8')
            ->getContent();

        $this->assertStringContainsString($inspection->entity->name, $csv);
        $this->assertStringContainsString('R1', $csv);
        $this->assertStringContainsString('Category 3', $csv);
        $this->assertStringContainsString('Fine', $csv);
        /* The file has no hover, so it carries the sentence the screen
           keeps on the cell. */
        $this->assertStringContainsString('Zoning', $csv);

        $pdf = $this->actingAs($officer)
            ->get(route('mybox.export', ['format' => 'pdf']))->assertOk()->getContent();
        $this->assertStringStartsWith('%PDF-', $pdf);

        $word = $this->actingAs($officer)
            ->get(route('mybox.export', ['format' => 'word']))->assertOk()->getContent();
        $this->assertStringStartsWith("PK\x03\x04", $word);
    }

    public function test_the_downloaded_file_is_narrowed_the_way_the_screen_was(): void
    {
        $officer = $this->inspector();

        $wanted = $this->waitingOnSignature($officer, 'W1', ['building_category' => 'Category 1']);
        $other  = $this->waitingOnSignature($officer, 'R1', ['building_category' => 'Category 4']);

        $csv = $this->actingAs($officer)
            ->get(route('mybox.export', ['format' => 'excel', 'zoning' => 'W1']))
            ->assertOk()->getContent();

        $this->assertStringContainsString($wanted->entity->name, $csv);
        $this->assertStringNotContainsString($other->entity->name, $csv);
    }

    public function test_an_unknown_format_is_not_a_file(): void
    {
        $officer = $this->inspector();

        $this->actingAs($officer)
            ->get('/my-box/export/powerpoint')
            ->assertNotFound();
    }
}
