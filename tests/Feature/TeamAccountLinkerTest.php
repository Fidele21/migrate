<?php

namespace Tests\Feature;

use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\TeamAccountLinker;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Connecting typed team names to the accounts they belong to.
 *
 * Officers are enrolled after inspections they attended, so a team row can
 * name somebody the platform could not identify at the time. Until it is
 * linked, that officer is invisible to the count of who still owes a
 * signature - and a report can be approved while somebody named on it has
 * not signed.
 *
 * The matching is narrow on purpose. An unlinked row is an inconvenience; a
 * row linked to the wrong account lets somebody sign for work they never did.
 * These tests are mostly about the cases where it must refuse.
 */
class TeamAccountLinkerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function account(string $name, bool $active = true): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => $active]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    /* An instance property, not a static: a static would survive into the
       next test while RefreshDatabase wipes the row it points at. */
    private ?Inspection $inspection = null;

    /** A team row naming somebody, with no account attached. */
    private function teamRow(string $name): int
    {
        $this->inspection ??= Inspection::create([
            'entity_id' => Entity::create([
                'type_code' => 'BUILDING', 'name' => 'Premises', 'district' => 'Gasabo',
            ])->id,
            'type_code'       => 'building',
            'inspection_date' => '2026-09-01',
            'inspector_id'    => $this->account('Lead Officer')->id,
            'inspector_name'  => 'Lead Officer',
            'status'          => 'completed',
            'compliance'      => 0,
        ]);

        return DB::table('inspection_team')->insertGetId([
            'inspection_id' => $this->inspection->id,
            'user_id'       => null,
            'name'          => $name,
            'is_lead'       => false,
            'created_at'    => now(),
            'updated_at'    => now(),
        ]);
    }

    private function linker(): TeamAccountLinker
    {
        return app(TeamAccountLinker::class);
    }

    /* ==============================================================
       What it links
       ============================================================== */

    public function test_a_name_matching_one_account_is_linked(): void
    {
        $officer = $this->account('UWIKUNDA Idesbald');
        $row     = $this->teamRow('UWIKUNDA Idesbald');

        $report = $this->linker()->preview();
        $this->assertCount(1, $report['link']);

        $this->linker()->apply($report['link']);

        $this->assertSame($officer->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /** Typed in a hurry: different case and spacing are the same name. */
    public function test_case_and_spacing_do_not_prevent_a_match(): void
    {
        $officer = $this->account('UWIKUNDA Idesbald');
        $row     = $this->teamRow('  uwikunda   IDESBALD ');

        $this->linker()->apply($this->linker()->preview()['link']);

        $this->assertSame($officer->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /** Rwandan names are written either way round, and both mean one person. */
    public function test_the_same_words_in_another_order_are_matched(): void
    {
        $officer = $this->account('NSABIMANA Emmanuel');
        $row     = $this->teamRow('Emmanuel NSABIMANA');

        $report = $this->linker()->preview();

        $this->assertCount(1, $report['link']);
        $this->assertSame('name, reordered', $report['link']->first()['how']);

        $this->linker()->apply($report['link']);

        $this->assertSame($officer->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /**
     * A title written before a name is not part of the name.
     *
     * On the live platform "Eng. IGIHOZO Honorine" and "Eng.IGIHOZO Honorine"
     * were 47 rows of one officer that would not link, while plain
     * "IGIHOZO Honorine" linked perfectly well.
     */
    public function test_a_title_before_the_name_does_not_prevent_a_match(): void
    {
        $officer = $this->account('IGIHOZO Honorine');

        $spaced  = $this->teamRow('Eng. IGIHOZO Honorine');
        $tight   = $this->teamRow('Eng.IGIHOZO Honorine');
        $ranked  = $this->teamRow('SGT IGIHOZO Honorine');

        $this->linker()->apply($this->linker()->preview()['link']);

        foreach ([$spaced, $tight, $ranked] as $row) {
            $this->assertSame($officer->id,
                DB::table('inspection_team')->where('id', $row)->value('user_id'));
        }
    }

    /**
     * An accent is not a different person.
     *
     * "MUKAMARIZA AIMÉE" and "MUKAMARIZA Aimee" are one officer, and that one
     * character accounted for 15 unlinked rows.
     */
    public function test_an_accent_does_not_prevent_a_match(): void
    {
        $officer = $this->account('MUKAMARIZA Aimee');
        $row     = $this->teamRow('MUKAMARIZA AIMÉE');

        $this->linker()->apply($this->linker()->preview()['link']);

        $this->assertSame($officer->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /**
     * A name that merely begins with a title's letters keeps them.
     *
     * Stripping "eng" from "Engelbert" would leave "elbert" and could link
     * two unrelated people, so a title only counts when a dot or a space
     * follows it.
     */
    public function test_a_name_beginning_with_a_titles_letters_is_untouched(): void
    {
        $engelbert = $this->account('Engelbert MUKAMA');
        $row       = $this->teamRow('Engelbert MUKAMA');

        $this->linker()->apply($this->linker()->preview()['link']);

        $this->assertSame($engelbert->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'),
            'The name should still match itself, not a clipped version of it.');
    }

    /* ==============================================================
       What it refuses
       ============================================================== */

    /**
     * Two accounts of the same name: neither is chosen.
     *
     * Guessing would let one officer sign for the other's work, which is
     * exactly what an account link exists to prevent.
     */
    public function test_a_name_shared_by_two_accounts_is_left_alone(): void
    {
        $this->account('ITANGISHAKA Fidele');
        $this->account('ITANGISHAKA Fidele');

        $row = $this->teamRow('ITANGISHAKA Fidele');

        $report = $this->linker()->preview();

        $this->assertCount(0, $report['link']);
        $this->assertCount(1, $report['ambiguous']);
        $this->assertSame(2, $report['ambiguous']->first()['accounts']->count());

        $this->assertNull(DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /** Somebody from outside the City is named, not linked. */
    public function test_a_name_with_no_account_is_reported_not_linked(): void
    {
        $row = $this->teamRow('Insp. KAMANZI, Rwanda National Police');

        $report = $this->linker()->preview();

        $this->assertCount(0, $report['link']);
        $this->assertCount(1, $report['unknown']);

        $this->assertNull(DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /** An inactive account still identifies the person who attended. */
    public function test_an_inactive_account_still_matches(): void
    {
        $officer = $this->account('RETIRED Officer', active: false);
        $row     = $this->teamRow('RETIRED Officer');

        $this->linker()->apply($this->linker()->preview()['link']);

        $this->assertSame($officer->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /* ==============================================================
       Safe to run again
       ============================================================== */

    public function test_preview_changes_nothing(): void
    {
        $this->account('UWIKUNDA Idesbald');
        $row = $this->teamRow('UWIKUNDA Idesbald');

        $this->linker()->preview();

        $this->assertNull(DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    public function test_running_it_twice_changes_nothing_the_second_time(): void
    {
        $this->account('UWIKUNDA Idesbald');
        $this->teamRow('UWIKUNDA Idesbald');

        $this->assertSame(1, $this->linker()->apply($this->linker()->preview()['link']));
        $this->assertSame(0, $this->linker()->apply($this->linker()->preview()['link']));
    }

    /** A row somebody has already corrected by hand is not overwritten. */
    public function test_an_existing_link_is_never_replaced(): void
    {
        $right = $this->account('UWIKUNDA Idesbald');
        $wrong = $this->account('Somebody Else');

        $row = $this->teamRow('UWIKUNDA Idesbald');
        DB::table('inspection_team')->where('id', $row)->update(['user_id' => $wrong->id]);

        $this->linker()->apply($this->linker()->preview()['link']);

        $this->assertSame($wrong->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'),
            'Only rows with no account at all should be touched.');
    }

    /* ==============================================================
       Through the command
       ============================================================== */

    public function test_the_command_reports_without_writing(): void
    {
        $this->account('UWIKUNDA Idesbald');
        $row = $this->teamRow('UWIKUNDA Idesbald');

        $this->artisan('team:link-accounts')
            ->expectsOutputToContain('Nothing was written')
            ->assertSuccessful();

        $this->assertNull(DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    public function test_the_command_writes_when_confirmed(): void
    {
        $officer = $this->account('UWIKUNDA Idesbald');
        $row     = $this->teamRow('UWIKUNDA Idesbald');

        $this->artisan('team:link-accounts --commit')
            ->expectsConfirmation('Link 1 rows?', 'yes')
            ->assertSuccessful();

        $this->assertSame($officer->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    public function test_the_command_stops_when_declined(): void
    {
        $this->account('UWIKUNDA Idesbald');
        $row = $this->teamRow('UWIKUNDA Idesbald');

        $this->artisan('team:link-accounts --commit')
            ->expectsConfirmation('Link 1 rows?', 'no')
            ->assertFailed();

        $this->assertNull(DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /* ==============================================================
       Linking a misspelled name, on somebody's say-so
       ============================================================== */

    /**
     * A name spelled differently is never matched automatically.
     *
     * "BIMENYIMANA Erneste" and "BIMENYIMANA Ernest" are one officer, but a
     * rule that accepted them would accept any two names a letter apart, and
     * two Rwandan surnames can be a letter apart and belong to two people.
     */
    public function test_a_misspelled_name_is_not_matched_automatically(): void
    {
        $this->account('BIMENYIMANA Ernest');
        $row = $this->teamRow('BIMENYIMANA Erneste');

        $this->linker()->apply($this->linker()->preview()['link']);

        $this->assertNull(DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    public function test_a_misspelled_name_can_be_linked_deliberately(): void
    {
        $officer = $this->account('BIMENYIMANA Ernest');
        $row     = $this->teamRow('BIMENYIMANA Erneste');

        $this->artisan('team:link-name "BIMENYIMANA Erneste" ' . $officer->email . ' --commit')
            ->expectsConfirmation('Link 1 rows to BIMENYIMANA Ernest?', 'yes')
            ->assertSuccessful();

        $this->assertSame($officer->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /** One instruction covers the same misspelling however it was written. */
    public function test_linking_a_name_covers_its_spacing_and_case(): void
    {
        $officer = $this->account('BIMENYIMANA Ernest');

        $a = $this->teamRow('BIMENYIMANA Erneste');
        $b = $this->teamRow('bimenyimana  ERNESTE');

        $this->artisan('team:link-name "BIMENYIMANA Erneste" ' . $officer->email . ' --commit')
            ->expectsConfirmation('Link 2 rows to BIMENYIMANA Ernest?', 'yes')
            ->assertSuccessful();

        foreach ([$a, $b] as $row) {
            $this->assertSame($officer->id,
                DB::table('inspection_team')->where('id', $row)->value('user_id'));
        }
    }

    public function test_linking_a_name_reports_before_writing(): void
    {
        $officer = $this->account('BIMENYIMANA Ernest');
        $row     = $this->teamRow('BIMENYIMANA Erneste');

        $this->artisan('team:link-name "BIMENYIMANA Erneste" ' . $officer->email)
            ->expectsOutputToContain('Nothing was written')
            ->assertSuccessful();

        $this->assertNull(DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    public function test_linking_a_name_refuses_an_unknown_account(): void
    {
        $this->teamRow('BIMENYIMANA Erneste');

        $this->artisan('team:link-name "BIMENYIMANA Erneste" nobody@example.com --commit')
            ->assertFailed();
    }

    /** An already-linked row is not re-pointed at somebody else. */
    public function test_linking_a_name_leaves_linked_rows_alone(): void
    {
        $right = $this->account('BIMENYIMANA Ernest');
        $other = $this->account('Somebody Else');

        $row = $this->teamRow('BIMENYIMANA Erneste');
        DB::table('inspection_team')->where('id', $row)->update(['user_id' => $other->id]);

        $this->artisan('team:link-name "BIMENYIMANA Erneste" ' . $right->email . ' --commit')
            ->assertSuccessful();

        $this->assertSame($other->id,
            DB::table('inspection_team')->where('id', $row)->value('user_id'));
    }

    /* ==============================================================
       What it is for
       ============================================================== */

    /**
     * Linking makes the officer count as owing a signature.
     *
     * This is the whole point: until the row carries an account, the report
     * cannot see that a named officer has not signed, and can be approved
     * without them.
     */
    public function test_a_linked_officer_becomes_one_the_report_waits_for(): void
    {
        $officer = $this->account('UWIKUNDA Idesbald');
        $this->teamRow('UWIKUNDA Idesbald');

        $inspection = Inspection::firstOrFail();

        $report = \App\Models\Document::create([
            'type'            => 'report',
            'inspection_id'   => $inspection->id,
            'district_id'     => $inspection->district_id,
            'title'           => 'Inspection report',
            'created_by'      => $officer->id,
            'status'          => \App\Models\Document::PENDING_DIRECTOR,
            'signature_stage' => 'pending_signatures',
        ]);

        $this->assertSame(0, $report->signatureProgress()['awaiting'],
            'Before linking, the report cannot see the officer at all.');

        $this->linker()->apply($this->linker()->preview()['link']);

        $this->assertSame(1, $report->fresh()->signatureProgress()['awaiting'],
            'After linking, the report waits for them.');
    }
}
