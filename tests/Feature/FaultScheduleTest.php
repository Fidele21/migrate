<?php

namespace Tests\Feature;

use App\Models\Fault;
use Database\Seeders\FaultScheduleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The schedule, against the schedule the unit published.
 *
 * This file exists because of two faults that were transcribed wrongly from
 * the unit's own document, "LIST OF FAULTS AND FINE".
 *
 *   Fault 8, construction without a certified architect or engineer, lost
 *   its Category 4 and Category 5 rows. Neither attracted a fine at all,
 *   where the schedule sets a million and two million. A real inspection
 *   recorded it against a Category 4 premises and the amount came out
 *   empty.
 *
 *   Fault 9, construction without a contractor and supervisor, had its two
 *   amounts collapsed into one row labelled "Category 4 and 5" carrying the
 *   higher. A Category 4 premises was charged five million where the
 *   schedule sets two.
 *
 * And a defect that followed from the second: a label naming two categories
 * cannot be matched against one category without guessing. The guess asked
 * whether the chosen category appeared inside the label, which found
 * "Category 4" in "Category 4 and 5" and never found "Category 5" there at
 * all - so five faults silently carried no sanction for a Category 5
 * premises.
 *
 * The rule these tests encode: one row per category, matched by name, and
 * the figure the officer is shown is the figure the record keeps.
 */
class FaultScheduleTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(FaultScheduleSeeder::class);
    }

    private function fault(string $code): Fault
    {
        return Fault::with('sanctions')->where('type_code', 'construction')
            ->where('code', $code)->firstOrFail();
    }

    /* ==============================================================
       The two faults that were wrong
       ============================================================== */

    /**
     * Fault 8 is a Category 3 fault and nothing else.
     *
     * It had been read as rising through three categories, from an earlier
     * draft of the schedule. The table the unit published sets one figure
     * against it, in one category, and a figure the schedule does not set
     * is not ours to invent.
     */
    public function test_fault_8_is_priced_in_category_3_alone(): void
    {
        $f = $this->fault('8');

        $this->assertSame(300000.0, (float) $f->sanctionFor('Category 3')?->amount);

        foreach (['Category 1', 'Category 2', 'Category 4', 'Category 5'] as $scope) {
            $this->assertNull($f->sanctionFor($scope),
                "the schedule sets nothing against fault 8 in a {$scope} premises");
        }
    }

    /** Fault 9 charges five million in both the categories it names. */
    public function test_fault_9_charges_five_million_in_categories_4_and_5(): void
    {
        $f = $this->fault('9');

        $this->assertSame(5000000.0, (float) $f->sanctionFor('Category 4')?->amount);
        $this->assertSame(5000000.0, (float) $f->sanctionFor('Category 5')?->amount);

        $this->assertNull($f->sanctionFor('Category 3'),
            'building without a contractor is a fault of the larger categories');
    }

    /* ==============================================================
       Category 5 is reachable everywhere the schedule names it
       ============================================================== */

    /**
     * The five faults the compound label hid.
     *
     * @dataProvider categoryFiveFaults
     */
    public function test_category_5_resolves_on(string $code, float $expected): void
    {
        $this->assertSame(
            $expected,
            (float) $this->fault($code)->sanctionFor('Category 5')?->amount,
            "fault {$code} must price a Category 5 premises"
        );
    }

    public static function categoryFiveFaults(): array
    {
        return [
            'fault 9 — no contractor or supervisor'   => ['9', 5000000.0],
            'fault 14 — fire safety equipment'        => ['14', 2000000.0],
            'fault 15 — security equipment'           => ['15', 2000000.0],
            'fault 16 — construction uninsured'       => ['16', 2000000.0],
            'fault 17 — operating uninsured'          => ['17', 2000000.0],
        ];
    }

    /**
     * And no row names more than one category.
     *
     * The guarantee behind it: a label like "Category 4 and 5" can only be
     * matched by guessing, and the guess was wrong half the time.
     */
    public function test_no_sanction_names_more_than_one_category(): void
    {
        foreach (Fault::with('sanctions')->get() as $f) {
            foreach ($f->sanctions as $s) {
                if ($s->scope_kind !== 'building_category') {
                    continue;
                }

                $this->assertSame(
                    1,
                    preg_match_all('/\d/', $s->scope),
                    "fault {$f->code} scope \"{$s->scope}\" names more than one category"
                );
            }
        }
    }

    /** And the public-use restriction the document does not state is gone. */
    public function test_no_sanction_is_restricted_to_public_use_buildings(): void
    {
        foreach (Fault::with('sanctions')->get() as $f) {
            foreach ($f->sanctions as $s) {
                $this->assertStringNotContainsStringIgnoringCase(
                    'public use', $s->scope,
                    'the unit\'s schedule states no public-use restriction'
                );
            }
        }
    }

    /* ==============================================================
       A blank category resolves nothing
       ============================================================== */

    /**
     * There used to be a fallback: where a fault had exactly one
     * category-scoped sanction, a blank category returned it regardless. So
     * leaving the category unset on a Category 1 house would have recorded
     * fault 8's Category 3 penalty against it.
     */
    public function test_a_blank_category_resolves_no_category_scoped_sanction(): void
    {
        foreach (['8', '9', '14', '15', '17'] as $code) {
            $this->assertNull(
                $this->fault($code)->sanctionFor(null),
                "fault {$code} must not price a premises whose category is unknown"
            );
        }
    }

    /** A sanction that applies whatever the category still applies. */
    public function test_an_unscoped_sanction_applies_with_no_category(): void
    {
        foreach (['2', '11', '12', '19', '20'] as $code) {
            $this->assertNotNull(
                $this->fault($code)->sanctionFor(null),
                "fault {$code} is scoped to every category and must resolve"
            );
        }
    }

    /* ==============================================================
       Case and spacing cannot divide a match
       ============================================================== */

    public function test_a_category_matches_whatever_its_case_and_spacing(): void
    {
        $f = $this->fault('14');

        foreach (['Category 4', 'category 4', 'CATEGORY 4', '  Category   4  '] as $spelling) {
            $this->assertSame(2000000.0, (float) $f->sanctionFor($spelling)?->amount,
                "\"{$spelling}\" should resolve");
        }
    }

    /* ==============================================================
       The screen and the record cannot disagree
       ============================================================== */

    /**
     * The panel used to carry the matching rule a second time, in
     * JavaScript, and the two disagreed on a blank category: the screen
     * said no sanction while the save kept FRW 2,000,000. It now looks up a
     * map the server resolved, so this asserts the map and sanctionFor()
     * give the same answer for every fault and every scope.
     */
    public function test_the_panel_is_given_the_same_answer_the_record_keeps(): void
    {
        $scopes = array_merge(
            [null],
            config('construction.categories'),
            DB::table('fault_sanctions')->whereIn('scope_kind', ['road_class', 'sensitive_area'])
                ->pluck('scope')->all()
        );

        $key = fn (?string $s) => mb_strtolower(trim(preg_replace('/\s+/', ' ', (string) $s) ?? ''));

        foreach (Fault::with('sanctions')->get() as $f) {
            $panel = $f->scheduleForPanel();

            foreach ($scopes as $scope) {
                /* What the panel's lookup would find. */
                $shown = $panel['any']
                    ?? ($scope === null ? null : ($panel['by'][$key($scope)] ?? null));

                $kept = $f->sanctionFor($scope);

                $this->assertSame(
                    $shown === null ? null : $shown['amount'],
                    $kept?->amount === null ? null : (float) $kept->amount,
                    sprintf('fault %s, scope %s: the screen and the record differ',
                        $f->code, $scope ?? '(blank)')
                );
            }
        }
    }

    /* ==============================================================
       The whole schedule, as published
       ============================================================== */

    public function test_the_schedule_holds_twenty_two_faults(): void
    {
        $this->assertSame(22, Fault::where('type_code', 'construction')->count());
        $this->assertSame(57, DB::table('fault_sanctions')->count());
    }

    public function test_every_fault_carries_at_least_one_sanction(): void
    {
        foreach (Fault::with('sanctions')->get() as $f) {
            $this->assertNotEmpty($f->sanctions, "fault {$f->code} carries no sanction");
        }
    }

    public function test_every_sanction_says_what_happens(): void
    {
        foreach (Fault::with('sanctions')->get() as $f) {
            foreach ($f->sanctions as $s) {
                $this->assertNotEmpty(trim((string) $s->action),
                    "fault {$f->code}, {$s->scope}: no action recorded");
            }
        }
    }

    /** Three faults are an action and not a payment. */
    public function test_three_faults_carry_no_fine(): void
    {
        $unpriced = Fault::with('sanctions')->get()
            ->filter(fn ($f) => $f->sanctions->every(fn ($s) => $s->amount === null))
            ->pluck('code')->sort()->values()->all();

        $this->assertSame(['2', '11', '12'], $unpriced,
            'unauthorised non-complying development, a permit against the '
            . 'planning documents, and construction threatening stability');
    }

    /* ==============================================================
       The Kinyarwanda name
       ============================================================== */

    /**
     * The letters that impose these fines are written in Kinyarwanda, and
     * the unit's schedule carries both names. The fault reached those
     * letters in English, because English was the only name held.
     */
    public function test_every_fault_has_a_kinyarwanda_name(): void
    {
        foreach (Fault::all() as $f) {
            $this->assertNotEmpty($f->title_rw, "fault {$f->code} has no Kinyarwanda name");
            $this->assertNotSame($f->title, $f->title_rw);
        }
    }

    public function test_the_kinyarwanda_name_is_used_where_there_is_one(): void
    {
        $f = $this->fault('14');

        $this->assertSame($f->title_rw, $f->nameInKinyarwanda());
    }

    public function test_the_english_name_stands_in_where_there_is_none(): void
    {
        $f = $this->fault('14');
        $f->update(['title_rw' => null]);

        $this->assertSame($f->title, $f->fresh()->nameInKinyarwanda());
    }

    /** title_rw must be fillable, or the seeder's value is silently dropped. */
    public function test_the_kinyarwanda_name_can_be_written(): void
    {
        $f = $this->fault('14');
        $f->update(['title_rw' => 'Ikizamini']);

        $this->assertSame('Ikizamini', $f->fresh()->title_rw);
    }

    /* ==============================================================
       Re-seeding does not destroy what was recorded
       ============================================================== */

    /**
     * The seeder deleted every sanction and wrote them again, which worked
     * only while no inspection referenced one. Nine did, and
     * inspection_faults.fault_sanction_id is a foreign key: re-running it
     * failed outright.
     */
    public function test_the_seeder_can_be_run_again(): void
    {
        $before = DB::table('fault_sanctions')->count();

        $this->seed(FaultScheduleSeeder::class);

        $this->assertSame($before, DB::table('fault_sanctions')->count());
    }

    /** And a row still in the schedule keeps its id, so references survive. */
    public function test_re_seeding_keeps_the_identity_of_a_sanction(): void
    {
        $was = $this->fault('8')->sanctionFor('Category 3')->id;

        $this->seed(FaultScheduleSeeder::class);

        $this->assertSame($was, $this->fault('8')->sanctionFor('Category 3')->id);
    }
}
