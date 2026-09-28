<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\Fine;
use App\Models\FineImport;
use App\Models\Inspection;
use App\Models\User;
use App\Services\FineImporter;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Loading the paper fine register.
 *
 * Seventeen hundred rows of enforcement history against real businesses, so
 * the tests are about the things that would be expensive to get wrong: a
 * debt nobody can see, a business charged twice, and a figure quietly
 * changed from the one it was served with.
 */
class FineImportTest extends TestCase
{
    use RefreshDatabase;

    private FineImporter $importer;
    private string $faultTitle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        $fault = Fault::create(['code' => '5', 'title' => 'Occupation without permit']);
        $this->faultTitle = $fault->title;

        /* The schedule prices this fault by building category. */
        \DB::table('fault_sanctions')->insert([
            ['fault_id' => $fault->id, 'scope_kind' => 'building_category', 'scope' => 'Category 4',
             'liable' => 'Defaulter', 'amount' => 3000000, 'action' => 'Fine', 'created_at' => now(), 'updated_at' => now()],
            ['fault_id' => $fault->id, 'scope_kind' => 'building_category', 'scope' => 'Category 2',
             'liable' => 'Defaulter', 'amount' => 300000, 'action' => 'Fine', 'created_at' => now(), 'updated_at' => now()],
        ]);

        $this->importer = new FineImporter();
    }

    private function officer(): User
    {
        $user = User::factory()->create(['is_active' => true]);
        $user->assignRole('Administrator');

        return $user->fresh();
    }

    /** A CSV with the sheet's own headings. */
    private function csv(array $rows): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fi') . '.csv';
        $out  = fopen($path, 'w');

        fputcsv($out, ['Timestamp', 'District', 'Sector', 'Phone Number ', 'Name of Owner ', 'UPI',
                       'Building Category', 'Faults', 'Fines', 'Action Taken', 'Inspection date',
                       'Letter Ref. Number', 'Issued date']);

        foreach ($rows as $row) {
            fputcsv($out, $row);
        }

        fclose($out);

        return $path;
    }

    private function row(array $overrides = []): array
    {
        return array_values(array_replace([
            '2026-08-19 10:30:00', 'Kicukiro', 'Gahanga', '0780488578', 'MUKAMANA Claire',
            '1/03/03/03/000700', 'Category 4', $this->faultTitle, '3,000,000',
            'Fine and request for permit', '2026-08-19', '435/07.01.14/26', '',
        ], $overrides));
    }

    /* ==============================================================
       Reading, without writing
       ============================================================== */

    public function test_a_preview_writes_nothing(): void
    {
        $report = $this->importer->preview($this->csv([$this->row()]));

        $this->assertSame(1, $report['rows_read']);
        $this->assertSame(1, $report['fines_created']);
        $this->assertSame(0, Fine::count());
        $this->assertSame(0, Inspection::count());
    }

    public function test_thousands_separators_are_read_as_one_number(): void
    {
        $report = $this->importer->preview($this->csv([
            $this->row([8 => '3,000,000']),
            $this->row([5 => '1/03/03/03/000701', 8 => '300.000', 6 => 'Category 2']),
        ]));

        // 3,000,000 + 300,000 — not 3,000,000 + 300.
        $this->assertSame(3_300_000.0, $report['total_amount']);
    }

    /* ==============================================================
       What must not happen
       ============================================================== */

    /**
     * One letter to one premises is one decision, however many times the
     * register writes it down — and it writes a great many of them twice,
     * with only the serial number differing. Charging twice would be the
     * worst outcome of this whole exercise.
     */
    public function test_the_same_letter_to_the_same_premises_loads_once(): void
    {
        $report = $this->importer->preview($this->csv([
            $this->row(),
            /* Same letter, same premises, different serial, different action
               wording and a different figure — still one decision. */
            $this->row([0 => '2026-08-25 08:00:00', 8 => '1,000,000',
                        9 => 'Stop construction works']),
        ]));

        $this->assertSame(1, $report['fines_created']);
        $this->assertSame(1, $report['duplicates']);
    }

    /** The same letter to a different premises is a different fine. */
    public function test_one_letter_to_two_premises_loads_twice(): void
    {
        $report = $this->importer->preview($this->csv([
            $this->row(),
            $this->row([5 => '1/03/03/03/000888']),
        ]));

        $this->assertSame(2, $report['fines_created']);
        $this->assertSame(0, $report['duplicates']);
    }

    /** With no reference to group by, the visit and figure stand in. */
    public function test_unreferenced_rows_do_not_collapse_together(): void
    {
        $report = $this->importer->preview($this->csv([
            $this->row([11 => '']),
            $this->row([11 => '', 5 => '1/03/03/03/000777', 8 => '300,000', 6 => 'Category 2']),
        ]));

        $this->assertSame(2, $report['fines_created']);
    }

    /**
     * A row with no money owed is still enforcement, and often the most
     * serious kind: the building is ordered removed. It is loaded at nil so
     * the finding survives and the removal list can be drawn from it.
     */
    public function test_a_row_with_no_money_owed_is_still_imported(): void
    {
        foreach (['', '-', '0', 'NO fine'] as $value) {
            $report = $this->importer->preview($this->csv([$this->row([8 => $value])]));

            $this->assertSame(1, $report['fines_created'], "[{$value}] should still load");
            $this->assertSame(1, $report['no_amount'], "[{$value}] counts as no money owed");
            $this->assertSame([], $report['problems'], "[{$value}] is not a problem row");
        }
    }

    public function test_a_nil_fine_is_stored_at_zero(): void
    {
        $this->importer->import($this->csv([$this->row([8 => '-'])]), $this->officer());

        $fine = Fine::firstOrFail();

        $this->assertSame('0.00', $fine->amount);
        $this->assertSame(Fine::PROPOSED, $fine->status);
    }

    /** The demolition list has to be exact, so it is a column not a search. */
    public function test_an_order_to_remove_the_building_is_flagged(): void
    {
        $this->importer->import($this->csv([
            $this->row([8 => '-', 9 => 'Remove of building, Stop construction works']),
            $this->row([5 => '1/03/03/03/000999', 11 => '999/07.01.14/25',
                        9 => 'Request for Permit', 8 => '300,000', 6 => 'Category 2']),
        ]), $this->officer());

        $this->assertSame(1, Fine::where('removal_ordered', true)->count());
        $this->assertSame(1, Fine::where('removal_ordered', false)->count());
    }

    /** A figure that cannot be read must never be guessed at. */
    public function test_an_amount_with_a_letter_in_it_is_refused(): void
    {
        // The real register holds "2,000,0O0" — a letter O for a zero.
        $report = $this->importer->preview($this->csv([$this->row([8 => '2,000,0O0'])]));

        $this->assertSame(0, $report['fines_created']);
        $this->assertCount(1, $report['suspect_amounts']);
        $this->assertSame('2,000,0O0', $report['suspect_amounts'][0]['raw']);
        // Not mistaken for a deliberate nil.
        $this->assertSame(0, $report['no_amount']);
    }

    /** A totals line at the foot of the sheet is not a premises. */
    public function test_a_totals_row_is_skipped(): void
    {
        $report = $this->importer->preview($this->csv([
            $this->row(),
            $this->row([1 => 'TOTAL', 4 => 'TOTAL', 5 => '', 8 => '9,999,999']),
        ]));

        $this->assertSame(1, $report['fines_created']);
    }

    /** Workbooks store dates as a count of days, not as text. */
    public function test_an_excel_serial_date_is_read(): void
    {
        // 45839 days from 30 December 1899 is 1 July 2025.
        $this->importer->import($this->csv([$this->row([10 => '45839'])]), $this->officer());

        $this->assertSame('2025-07-01', Fine::first()->inspected_on->format('Y-m-d'));
    }

    /**
     * The register writes the day first, and so does everyone in Kigali.
     *
     * The risk is not that a date is unreadable but that it is readable two
     * ways: 07/01/2025 is 7 January here and 1 July to an American parser.
     * Day first is therefore the rule, overridden only where the numbers
     * make it impossible.
     */
    public function test_the_day_comes_before_the_month(): void
    {
        $this->importer->import($this->csv([$this->row([10 => '07/01/2025'])]), $this->officer());

        $this->assertSame('2025-01-07', Fine::first()->inspected_on->format('Y-m-d'));
    }

    /** Where day-first is arithmetically impossible, the other order wins. */
    public function test_a_month_above_twelve_is_read_as_the_day(): void
    {
        $this->importer->import($this->csv([$this->row([10 => '8/19/2026'])]), $this->officer());

        $this->assertSame('2026-08-19', Fine::first()->inspected_on->format('Y-m-d'));
    }

    /**
     * A date that is no date is refused, not rolled forward.
     *
     * DateTime turns the 19th month into the following July without a word.
     * A row loaded with a silently invented date is worse than a row
     * refused, because nobody can see that it happened.
     */
    public function test_an_impossible_date_is_refused_rather_than_shifted(): void
    {
        $report = $this->importer->preview($this->csv([$this->row([10 => '31/02/2026'])]));

        $this->assertSame(0, $report['fines_created']);
        $this->assertNotSame([], $report['problems']);
    }

    /**
     * One cell often lists several faults, and the fine rests on all of them.
     *
     * They are recognised - the preview reports them, and the schedule prices
     * the first - but they are recorded as the register's own wording on the
     * fine rather than as structured rows, because there is no inspection to
     * hang them from any more. The figure served must not be split across
     * them: the total owed has to stay exactly what the business was told.
     */
    public function test_several_faults_in_one_cell_are_recognised_and_kept(): void
    {
        $second = Fault::create(['code' => '6', 'title' => 'Change of building use without permit']);

        /* The schedule is read once when the importer is built, so it has to
           be built after the fault exists — as it is in a real run. */
        $this->importer = new FineImporter();

        $both = $this->faultTitle . ', ' . $second->title;

        $report = $this->importer->preview($this->csv([$this->row([7 => $both])]));
        $this->assertSame(1, $report['multi_fault']);

        $this->importer->import($this->csv([$this->row([7 => $both])]), $this->officer());

        $fine = Fine::firstOrFail();

        $this->assertSame('3000000.00', $fine->amount);
        $this->assertSame($both, $fine->reason);
    }

    public function test_a_row_that_identifies_no_premises_is_refused(): void
    {
        $report = $this->importer->preview($this->csv([$this->row([4 => '', 5 => ''])]));

        $this->assertSame(0, $report['fines_created']);
    }

    public function test_a_district_outside_the_city_is_refused(): void
    {
        $report = $this->importer->preview($this->csv([$this->row([1 => 'Huye'])]));

        $this->assertSame(0, $report['fines_created']);
        $this->assertStringContainsString('not one of the three', $report['problems'][0]['reason']);
    }

    /* ==============================================================
       Checking against the schedule
       ============================================================== */

    /** The point of the reconciliation: disagreements are surfaced. */
    public function test_a_figure_that_disagrees_with_the_schedule_is_reported(): void
    {
        $report = $this->importer->preview($this->csv([
            $this->row([8 => '5,000,000']),   // schedule says 3,000,000 for Category 4
        ]));

        $this->assertCount(1, $report['amount_disputes']);
        $this->assertSame(5_000_000.0, $report['amount_disputes'][0]['sheet']);
        $this->assertSame(3_000_000.0, $report['amount_disputes'][0]['schedule']);
    }

    public function test_a_figure_that_agrees_is_not_reported(): void
    {
        $report = $this->importer->preview($this->csv([$this->row()]));

        $this->assertSame([], $report['amount_disputes']);
    }

    /** The served figure stands; the import does not correct it. */
    public function test_the_sheet_figure_is_what_gets_loaded(): void
    {
        $this->importer->import($this->csv([$this->row([8 => '5,000,000'])]), $this->officer());

        $this->assertSame('5000000.00', Fine::first()->amount);
    }

    public function test_fault_text_the_schedule_does_not_know_is_reported(): void
    {
        $report = $this->importer->preview($this->csv([
            $this->row([7 => 'Something nobody has catalogued']),
        ]));

        $this->assertNotEmpty($report['unmatched_faults']);
        // The row still loads: the debt is real even if unclassified.
        $this->assertSame(1, $report['fines_created']);
    }

    /* ==============================================================
       Writing
       ============================================================== */

    /**
     * A register arrives as proposals.
     *
     * The register is paper: a figure in it may be a typo, and until somebody
     * has looked at the row nobody should be asked to pay it. A proposal is
     * owed by nobody, which is what makes it safe to load the whole file.
     */
    public function test_imported_fines_arrive_as_proposals(): void
    {
        $this->importer->import($this->csv([$this->row()]), $this->officer());

        $fine = Fine::firstOrFail();

        $this->assertSame(Fine::PROPOSED, $fine->status);
        $this->assertFalse($fine->isPayable());
        $this->assertNull($fine->confirmed_by);
    }

    /** A register known to be good can be loaded already confirmed. */
    public function test_a_batch_can_be_asked_to_arrive_confirmed(): void
    {
        $officer = $this->officer();

        $this->importer->import($this->csv([$this->row()]), $officer, [
            'status' => Fine::CONFIRMED,
        ]);

        $fine = Fine::firstOrFail();

        $this->assertSame(Fine::CONFIRMED, $fine->status);
        $this->assertTrue($fine->isPayable());
        $this->assertSame($officer->id, $fine->confirmed_by);
    }

    public function test_the_premises_is_created_and_matched_on_upi(): void
    {
        $path = $this->csv([
            $this->row(),
            /* Same parcel, a later visit under its own letter: one premises,
               two fines. */
            $this->row([0 => '2026-09-01 09:00:00', 10 => '2026-09-01', 8 => '300,000',
                        6 => 'Category 2', 11 => '500/07.01.14/26']),
        ]);

        $this->importer->import($path, $this->officer());

        $this->assertSame(2, Fine::count());
        $this->assertSame(1, Entity::where('upi', '1/03/03/03/000700')->count());
    }

    /** Without a due date the register cannot order or chase anything. */
    public function test_a_due_date_is_derived(): void
    {
        $this->importer->import($this->csv([$this->row()]), $this->officer());

        $fine = Fine::firstOrFail();

        $this->assertNotNull($fine->due_date);
        // 19 August plus the week allowed to pay a fine.
        $this->assertSame('2026-08-26', $fine->due_date->format('Y-m-d'));
    }

    /** A week to pay, not the month a letter ordering works would allow. */
    public function test_the_week_runs_from_the_day_the_letter_was_issued(): void
    {
        $this->importer->import(
            $this->csv([$this->row([12 => '01/09/2026'])]), $this->officer()
        );

        $fine = Fine::firstOrFail();

        $this->assertSame('2026-09-01', $fine->issued_on->format('Y-m-d'));
        $this->assertSame('2026-09-08', $fine->due_date->format('Y-m-d'));
    }

    /**
     * No inspection is invented for a paper fine.
     *
     * This is the whole point of loading the register as fines: an inspection
     * in this platform means somebody went and looked. Seventeen hundred stub
     * inspections made the dashboard count paper fines as buildings inspected,
     * which is a false figure in front of the people who rely on it.
     */
    public function test_no_inspection_is_created(): void
    {
        $this->importer->import($this->csv([$this->row()]), $this->officer());

        $this->assertSame(0, Inspection::count());
        $this->assertNull(Fine::first()->inspection_id);
    }

    /** The register's facts live on the fine instead. */
    public function test_the_fine_carries_the_category_and_the_dates(): void
    {
        $this->importer->import($this->csv([$this->row()]), $this->officer());

        $fine = Fine::firstOrFail();

        $this->assertSame('Category 4', $fine->building_category);
        $this->assertSame('2026-08-19', $fine->inspected_on->format('Y-m-d'));
        $this->assertSame('435/07.01.14/26', $fine->case_reference);
    }

    /** Every imported row must be traceable to its batch, and removable. */
    public function test_the_batch_is_recorded_on_everything_it_created(): void
    {
        $batch = $this->importer->import($this->csv([$this->row()]), $this->officer());

        $this->assertSame(1, $batch->fines_created);
        $this->assertSame($batch->id, Fine::first()->import_id);
        $this->assertSame(1, $batch->fines()->count());
    }

    public function test_the_same_file_is_recognised_if_loaded_again(): void
    {
        $path = $this->csv([$this->row()]);

        $this->importer->import($path, $this->officer());

        $this->assertNotNull(FineImport::alreadyLoaded($path));
    }

    /** Imported fines must be distinguishable from work raised in-platform. */
    public function test_imported_fines_can_be_told_apart(): void
    {
        $this->importer->import($this->csv([$this->row()]), $this->officer());

        $this->assertSame(1, Fine::whereNotNull('import_id')->count());
        $this->assertSame(0, Fine::whereNull('import_id')->count());
    }

    public function test_a_file_with_the_wrong_headings_is_refused(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fi') . '.csv';
        file_put_contents($path, "Something,Else,Entirely\n1,2,3\n");

        $this->expectException(\RuntimeException::class);
        $this->importer->preview($path);
    }
}
