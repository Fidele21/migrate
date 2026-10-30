<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\ActivityFilter;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Hygiene Inspection on the dashboard's Activity filter.
 *
 * The filter offered one entry per inspection type, which stopped
 * working when Hygiene Inspection arrived carrying the six chapters of
 * the City of Kigali hygiene instructions: six more buttons crowded out
 * the four choices already on the row.
 *
 * So the group gets one entry standing for all six at once, and the
 * chapters are offered underneath it for anyone who wants just one. The
 * group's token is not a type_code and is never stored on an inspection
 * — it travels in the URL and expands to the real codes for the query,
 * the same arrangement Main Corridor already uses.
 *
 * What this covers:
 *
 *  - Choosing the group narrows the page to every chapter and to
 *    nothing else. Counting only one chapter, or the whole city, are
 *    both wrong and both look plausible on screen.
 *  - The group's own button is lit, and so is its parent's when the
 *    page stands on a single chapter.
 *  - A stale link naming a retired group widens the page rather than
 *    emptying it.
 *  - Every other activity is untouched: still its own entry, still
 *    filtering on itself alone.
 */
class HygieneActivityFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /**
     * What the Hygiene entry stands for: every chapter of the
     * instructions, and wastewater management beside them.
     *
     * Wastewater is in the hygiene group in the sidebar and an officer
     * asking how hygiene stands means it too, but it is not a chapter —
     * it predates them and carries its own engineering checklist. So it
     * is a member of the group without being in config('hygiene.chapters').
     */
    private function members(): array
    {
        return array_merge(array_keys(config('hygiene.chapters')), ['waste_water']);
    }

    private function mayor(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Lord Mayor');

        return $user->fresh();
    }

    private function inspector(): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'position'    => 'Inspector',
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    /** One completed inspection of the given type, against its own premises. */
    private function inspection(string $typeCode, ?User $officer = null): Inspection
    {
        $officer ??= $this->inspector();

        $entity = Entity::create([
            'type_code' => $typeCode,
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
            'latitude'  => -1.9540,
            'longitude' => 30.1030,
        ]);

        return Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => $typeCode,
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'status'          => 'completed',
            'compliance'      => 80,
        ]);
    }

    private function dashboard(User $user, array $query = []): string
    {
        return $this->actingAs($user)->get(route('dashboard', $query))
            ->assertOk()->getContent();
    }

    /**
     * The inside of one <nav> on the filter, by its aria-label.
     *
     * Asserting against the whole page cannot tell the filter row from
     * the rest of it: the by-activity chart links every chapter on its
     * own (correctly — it breaks the city down per type), and the page's
     * style block names every class it defines. Both matched a plain
     * substring search and made these tests pass and fail for the wrong
     * reasons. Empty string where the nav is not drawn at all.
     */
    private function nav(string $html, string $ariaLabel): string
    {
        $pattern = '/<nav[^>]*aria-label="' . preg_quote($ariaLabel, '/') . '"[^>]*>(.*?)<\/nav>/s';

        return preg_match($pattern, $html, $m) ? $m[1] : '';
    }

    private function activityRow(string $html): string
    {
        return $this->nav($html, 'Activity');
    }

    private function chapterRow(string $html): string
    {
        return $this->nav($html, 'Hygiene Inspection');
    }

    /* ==============================================================
       The resolver
       ============================================================== */

    public function test_the_group_stands_for_every_hygiene_activity(): void
    {
        $this->assertTrue(ActivityFilter::isGroup('hygiene'));
        $this->assertSame('Hygiene Inspection', ActivityFilter::label('hygiene'));

        $this->assertSame(
            $this->members(),
            ActivityFilter::expand('hygiene'),
            'the chapters are read from config/hygiene.php, so a new one joins on its own'
        );
    }

    /**
     * Wastewater is in the group without being a chapter.
     *
     * Stated on its own because the two lists are deliberately not the
     * same: config('hygiene.chapters') is the instructions, and the
     * group is what an officer means by "hygiene".
     */
    public function test_wastewater_is_in_the_group_but_is_not_a_chapter(): void
    {
        $this->assertContains('waste_water', ActivityFilter::expand('hygiene'));
        $this->assertArrayNotHasKey('waste_water', config('hygiene.chapters'));
        $this->assertSame('hygiene', ActivityFilter::groupOf('waste_water'));
    }

    /** A type code is not a group token, and neither is nonsense. */
    public function test_a_plain_type_is_not_a_group(): void
    {
        $this->assertFalse(ActivityFilter::isGroup('petrol'));
        $this->assertFalse(ActivityFilter::isGroup('hyg_public_places'));
        $this->assertFalse(ActivityFilter::isGroup(null));
        $this->assertSame([], ActivityFilter::expand('nonsense'));
    }

    /** A chapter knows which group it belongs to; nothing else does. */
    public function test_a_chapter_reports_its_group(): void
    {
        $this->assertSame('hygiene', ActivityFilter::groupOf('hyg_food_plant'));
        $this->assertNull(ActivityFilter::groupOf('construction'));
        $this->assertNull(ActivityFilter::groupOf(null));
    }

    /**
     * The plain entries are every live type less the grouped ones, so no
     * activity is offered twice and none is dropped.
     */
    public function test_the_grouped_chapters_leave_the_plain_entries(): void
    {
        $live = [];

        foreach (config('inspection_types.groups') as $group) {
            foreach ($group['types'] as $code => $type) {
                if ($type['live']) {
                    $live[$code] = $type['name'];
                }
            }
        }

        $plain = ActivityFilter::ungrouped($live);

        foreach ($this->members() as $member) {
            $this->assertArrayNotHasKey($member, $plain,
                "[$member] is in the group and should not also be a plain entry");
        }

        /* Everything else survives untouched. */
        foreach (['building', 'petrol', 'construction', 'desk_review'] as $code) {
            $this->assertArrayHasKey($code, $plain, "[$code] was dropped from the filter");
        }

        $this->assertCount(count($live) - count($this->members()), $plain);
    }

    /* ==============================================================
       The executive filter row
       ============================================================== */

    public function test_the_row_offers_one_hygiene_entry(): void
    {
        $row = $this->activityRow($this->dashboard($this->mayor()));

        $this->assertNotSame('', $row, 'the Activity row was not drawn at all');
        $this->assertStringContainsString('type=hygiene', $row);

        /* No member is on the top row: that is the whole point of
           grouping them. Wastewater included - it used to have its own
           button and now sits inside the group. */
        foreach ($this->members() as $member) {
            $this->assertStringNotContainsString('type=' . $member, $row,
                "[$member] is on the row the group was meant to replace");
        }
    }

    /** And every other activity still has its own entry. */
    public function test_the_other_activities_are_untouched(): void
    {
        $row = $this->activityRow($this->dashboard($this->mayor()));

        foreach (['building', 'petrol', 'construction', 'desk_review'] as $code) {
            $this->assertStringContainsString('type=' . $code, $row, "[$code] lost its own entry");
        }

        $this->assertStringContainsString('Main Corridor', $row);
    }

    /**
     * The chapters appear on their own row once the group is in use, and
     * not before — a reader who has not asked about hygiene is not shown
     * six chapters of it.
     */
    public function test_the_members_appear_once_the_group_is_chosen(): void
    {
        $this->assertSame('', $this->chapterRow($this->dashboard($this->mayor())),
            'the chapter row should not be drawn before the group is chosen');

        $row = $this->chapterRow($this->dashboard($this->mayor(), ['type' => 'hygiene']));

        $this->assertNotSame('', $row, 'the chapter row was not drawn');

        foreach ($this->members() as $member) {
            $this->assertStringContainsString('type=' . $member, $row,
                "[$member] is not offered under its group");
        }

        /* Wastewater is reachable by name, not only by code. */
        $this->assertStringContainsString('Wastewater', $row);

        /* And the way back to all of them together. */
        $this->assertStringContainsString('>All</a>', $row);
    }

    /**
     * Wastewater keeps its own way in, now from inside the group.
     *
     * It had a button of its own before this, so the one thing that
     * must not happen is it becoming unreachable.
     */
    public function test_wastewater_can_still_be_chosen_on_its_own(): void
    {
        $html = $this->dashboard($this->mayor(), ['type' => 'waste_water']);
        $row  = $this->chapterRow($html);

        $this->assertNotSame('', $row, 'choosing wastewater should open its group row');
        $this->assertMatchesRegularExpression('/<a class="on"[^>]*type=waste_water/', $row);

        /* And its group's button is the one lit above. */
        $this->assertMatchesRegularExpression(
            '/<a class="on"[^>]*type=hygiene"/',
            $this->activityRow($html)
        );
    }

    /** Standing on one chapter still lights its group and keeps the row. */
    public function test_one_chapter_keeps_its_group_row(): void
    {
        $html = $this->dashboard($this->mayor(), ['type' => 'hyg_public_places']);
        $row  = $this->chapterRow($html);

        $this->assertNotSame('', $row, 'one chapter should keep its group row');

        /* The chapter in use is lit, and the others are reachable
           beside it. */
        $this->assertMatchesRegularExpression(
            '/<a class="on"[^>]*type=hyg_public_places/',
            $row
        );
        $this->assertStringContainsString('type=hyg_food_plant', $row);
    }

    /* ==============================================================
       What the group actually counts
       ============================================================== */

    /**
     * The group counts every chapter and nothing else.
     *
     * Three premises: two hygiene chapters and a petrol station. The
     * group must see the two and not the third, which is the failure a
     * single where() on a group token would produce — it matches no
     * type_code at all and would report an empty city.
     */
    public function test_the_group_counts_every_member_and_nothing_else(): void
    {
        $this->inspection('hyg_public_places');
        $this->inspection('hyg_food_plant');
        $this->inspection('waste_water');
        $this->inspection('petrol');

        $stats = app(\App\Services\InspectionStats::class);

        $grouped = $stats->latestPerPremises(['type' => ActivityFilter::expand('hygiene')]);
        $this->assertCount(3, $grouped,
            'the group should see both chapters and the wastewater inspection');

        $one = $stats->latestPerPremises(['type' => 'hyg_public_places']);
        $this->assertCount(1, $one, 'a single chapter should see only itself');

        $ww = $stats->latestPerPremises(['type' => 'waste_water']);
        $this->assertCount(1, $ww, 'wastewater on its own should see only itself');

        $all = $stats->latestPerPremises([]);
        $this->assertCount(4, $all, 'unfiltered should still see the petrol station');
    }

    /** The page says so too, rather than only the query behind it. */
    public function test_the_page_narrows_to_the_group(): void
    {
        $this->inspection('hyg_public_places');
        $this->inspection('hyg_food_plant');
        $this->inspection('petrol');

        $html = $this->dashboard($this->mayor(), ['type' => 'hygiene']);

        /* Named as the group, not looked up among the type codes - where
           a group token would have found nothing. */
        $this->assertStringContainsString('Hygiene Inspection', $html);
    }

    /**
     * A stale link naming a retired group widens the page rather than
     * emptying it, the same rule a retired type code already follows.
     */
    public function test_an_unknown_token_widens_the_page(): void
    {
        $this->inspection('hyg_public_places');
        $this->inspection('petrol');

        $html = $this->dashboard($this->mayor(), ['type' => 'not_a_group']);

        $this->assertSame('', $this->chapterRow($html),
            'an unknown token should not open a chapter row');

        /* Nothing is lit on the Activity row but "All". */
        $row = $this->activityRow($html);
        $this->assertStringContainsString('Main Corridor', $row);
        $this->assertSame(1, preg_match_all('/class="on"/', $row),
            'an unknown token should leave only All lit');
    }

    /* ==============================================================
       The inspector's own filter
       ============================================================== */

    /** The same grouping in the type dropdown an Inspector filters by. */
    public function test_the_inspector_filter_groups_the_chapters(): void
    {
        $officer = $this->inspector();

        $html = $this->actingAs($officer)->get(route('dashboard'))
            ->assertOk()->getContent();

        $this->assertStringContainsString('<optgroup label="Hygiene Inspection">', $html);
        $this->assertStringContainsString('All hygiene inspections', $html);
        $this->assertStringContainsString('value="hygiene"', $html);
    }

    /** And choosing the group narrows that officer's own work to it. */
    public function test_the_inspector_filter_narrows_to_the_group(): void
    {
        $officer = $this->inspector();

        $chapter = $this->inspection('hyg_public_places', $officer);
        $ww      = $this->inspection('waste_water', $officer);
        $petrol  = $this->inspection('petrol', $officer);

        $html = $this->actingAs($officer)
            ->get(route('dashboard', ['type' => 'hygiene']))
            ->assertOk()->getContent();

        $this->assertStringContainsString($chapter->entity->name, $html);
        $this->assertStringContainsString($ww->entity->name, $html,
            'wastewater is in the group, so the group must include its work');
        $this->assertStringNotContainsString($petrol->entity->name, $html);
    }

    /** And wastewater sits inside the group in that dropdown too. */
    public function test_the_inspector_filter_puts_wastewater_in_the_group(): void
    {
        $html = $this->actingAs($this->inspector())->get(route('dashboard'))
            ->assertOk()->getContent();

        preg_match('/<optgroup label="Hygiene Inspection">(.*?)<\/optgroup>/s', $html, $m);

        $this->assertNotEmpty($m, 'the hygiene optgroup was not drawn');
        $this->assertStringContainsString('value="waste_water"', $m[1]);
    }
}
