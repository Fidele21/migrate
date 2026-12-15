<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use App\Services\FineImporter;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The Recovery Officer's desk: the letter behind a fine, who decided it,
 * and how a fine reaches the register at all.
 *
 * Three changes, asked for together because they are all about what a
 * fine shows and how it gets there.
 *
 * The letter that served a fine was reachable only through its
 * inspection, and only once an officer had thought to look there. A fine
 * now names it directly - Fine::letter() - wherever it can be found: the
 * Secretary's own document once a reference is assigned, or the
 * inspection's letter before that.
 *
 * The officer who proposed a fine, the officer who confirmed it, and the
 * two dates, no longer appear. The schedule sets the figure; a decision
 * note is kept where there is one, because that is the substance of a
 * decision - the name and the timestamp behind it are not shown.
 *
 * And a fine can be recorded by typing one premises, not only by
 * uploading a register that holds one row. It goes through the same
 * checks a sheet gets - the sanction schedule, the three districts - and
 * is held as a batch of one so it can be traced the same way.
 */
class FineRecoveryTest extends TestCase
{
    use RefreshDatabase;

    /** The one fault the schedule knows about, for the manual-entry tests. */
    private Fault $fault;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('local');

        $this->fault = Fault::create([
            'code' => '5', 'title' => 'Occupation without permit', 'is_active' => true,
        ]);

        DB::table('fault_sanctions')->insert([
            'fault_id'   => $this->fault->id,
            'scope_kind' => 'building_category',
            'scope'      => 'Category 4',
            'liable'     => 'Defaulter',
            'amount'     => 3000000,
            'action'     => 'Fine',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /* ==============================================================
       Fine::letter() - finding the letter, wherever it is
       ============================================================== */

    /** Once the Secretary has assigned a reference, the fine's own document. */
    public function test_letter_is_the_fine_s_own_document_once_set(): void
    {
        $entity  = $this->entity();
        $letter  = $this->letterDocument($entity);
        $fine    = $this->fine($entity, ['document_id' => $letter->id]);

        $this->assertTrue($fine->letter()?->is($letter));
    }

    /** Before that, the letter is found through the inspection instead. */
    public function test_letter_is_found_through_the_inspection_before_a_reference_is_assigned(): void
    {
        $entity     = $this->entity();
        $inspection = $this->inspection($entity);
        $letter     = $this->letterDocument($entity, $inspection);

        $fine = $this->fine($entity, ['inspection_id' => $inspection->id]);

        $this->assertTrue($fine->letter()?->is($letter));
    }

    /** A paper-imported fine, with neither, has no letter to show. */
    public function test_letter_is_null_for_a_fine_with_neither(): void
    {
        $fine = $this->fine($this->entity());

        $this->assertNull($fine->letter());
    }

    /** The newest letter wins, where an inspection carries more than one. */
    public function test_letter_prefers_the_latest_when_several_exist(): void
    {
        $entity     = $this->entity();
        $inspection = $this->inspection($entity);

        $this->letterDocument($entity, $inspection);
        $latest = $this->letterDocument($entity, $inspection);

        $fine = $this->fine($entity, ['inspection_id' => $inspection->id]);

        $this->assertTrue($fine->letter()?->is($latest));
    }

    /* ==============================================================
       The fine page no longer names an officer or a date
       ============================================================== */

    public function test_the_fine_page_does_not_name_who_proposed_or_confirmed_it(): void
    {
        $entity   = $this->entity();
        $proposer = $this->user('UWIKUNDA Idesbald');
        $decider  = $this->user('MUKAMANA Claire');

        $fine = $this->fine($entity, [
            'proposed_by'  => $proposer->id,
            'confirmed_by' => $decider->id,
            'confirmed_at' => now(),
            /* An auto-generated note of exactly the kind that used to leak
               an officer's name back onto the page - "Loaded from Typed
               by [name]" - through the one field nobody thought to check
               for it. Its raw text is not shown at all any more; the
               reference it names is, as the link that opens the letter. */
            'confirm_note'   => 'Served on paper. Loaded from Typed entry, letter 435/07.01.14/26. '
                               . 'Confirmed with the batch.',
            'case_reference' => '435/07.01.14/26',
            'evidence_path'  => 'fine-evidence/letter.pdf',
        ]);

        $html = $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))->assertOk()->getContent();

        $this->assertStringNotContainsString($proposer->name, $html,
            'the fine page must not name who proposed it');
        $this->assertStringNotContainsString($decider->name, $html,
            'the fine page must not name who confirmed it');
        $this->assertStringNotContainsString('Proposed by', $html);
        $this->assertStringNotContainsString('Decided by', $html);

        /* Nor the raw note at all, auto-generated or not - it is replaced
           outright by the reference, shown as the link that actually
           opens the letter. */
        $this->assertStringNotContainsString('Loaded from', $html);
        $this->assertStringNotContainsString('Confirmed with the batch', $html);
        $this->assertStringContainsString('435/07.01.14/26', $html);
    }

    /**
     * With no note and no reference, the Letter row still appears - it
     * no longer depends on confirm_note existing at all - and nothing
     * stands in the officer's place regardless.
     */
    public function test_the_letter_row_shows_a_dash_with_neither_note_nor_reference(): void
    {
        $fine = $this->fine($this->entity(), ['confirm_note' => null, 'case_reference' => null]);

        $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertDontSee('Proposed by')
            ->assertDontSee('Decided by')
            ->assertSee('Letter')
            ->assertSee('—');
    }

    /* ==============================================================
       The fine page links to the letter, where one can be found
       ============================================================== */

    public function test_the_fine_page_offers_the_letter_when_one_exists(): void
    {
        $entity = $this->entity();
        $letter = $this->letterDocument($entity);
        $fine   = $this->fine($entity, ['document_id' => $letter->id]);

        $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertSee(route('letter.show', $letter), false);
    }

    /** And offers nothing where there is none to open. */
    public function test_the_fine_page_offers_no_letter_link_with_none(): void
    {
        $fine = $this->fine($this->entity());

        $html = $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))->assertOk()->getContent();

        /* The "Letter" label in the penalty table is shown whatever the
           fine carries; only the head-action button is conditional on a
           link actually existing, and only it ever closes ">Letter</a>" -
           the table row's anchor, when there is one, wraps the reference
           text instead. */
        $this->assertStringNotContainsString('>Letter</a>', $html);
        $this->assertStringContainsString('—', $html);
    }

    /**
     * A fine loaded from paper or typed in has no Document - its letter
     * is the scan attached to it, and the page links there instead.
     */
    public function test_the_fine_page_links_to_the_scan_when_there_is_no_document(): void
    {
        $fine = $this->fine($this->entity(), ['evidence_path' => 'fine-evidence/letter.pdf']);

        $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertSee(route('fine.import.fine.evidence', $fine), false);
    }

    /**
     * And the Recovery Officer, who reaches a fine only through this
     * page, can see that link too.
     *
     * Before this there was no way at all for them to open a scanned
     * letter: the import review screen that shows it is gated by
     * fine.confirm, which they do not hold, and this page offered no
     * link of its own for a fine with no Document.
     */
    public function test_the_recovery_officer_can_see_the_scan_link(): void
    {
        $fine = $this->fine($this->entity(), [
            'status'         => Fine::CONFIRMED,
            'confirmed_at'   => now(),
            'evidence_path'  => 'fine-evidence/letter.pdf',
        ]);

        $this->actingAs($this->recoveryOfficer())
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertSee(route('fine.import.fine.evidence', $fine), false);
    }

    /** Where both exist, the Document is the one linked - it is the
        letter actually reviewed and signed, not a copy of it. */
    public function test_the_document_link_is_preferred_over_the_scan(): void
    {
        $entity = $this->entity();
        $letter = $this->letterDocument($entity);
        $fine   = $this->fine($entity, [
            'document_id'   => $letter->id,
            'evidence_path' => 'fine-evidence/letter.pdf',
        ]);

        $html = $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))->assertOk()->getContent();

        $this->assertStringContainsString(route('letter.show', $letter), $html);
        $this->assertStringNotContainsString(route('fine.import.fine.evidence', $fine), $html);
    }

    /**
     * The Letter row shows the reference as written on the letter - not
     * the platform's own internal tracking number - and it is the link
     * that actually opens the letter.
     */
    public function test_the_letter_row_shows_the_letter_s_own_reference_as_a_link(): void
    {
        $fine = $this->fine($this->entity(), [
            'reference'      => 'PF/1/abc123def0',
            'case_reference' => '435/07.01.14/26',
            'evidence_path'  => 'fine-evidence/letter.pdf',
        ]);

        /* Not the platform's own number - the letter's, as it is written
           on the letter. The page header carries the platform's own
           number too, in a context this was not asked to change, so the
           claim is checked directly against what the link offers rather
           than against the page as a whole. */
        $link = $fine->letterLink($this->secretary());

        $this->assertSame('435/07.01.14/26', $link['reference']);
        $this->assertSame(route('fine.import.fine.evidence', $fine), $link['url']);

        $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertSee(route('fine.import.fine.evidence', $fine), false)
            ->assertSee('435/07.01.14/26');
    }

    /** The register's Reference column links the same way, for the same reason. */
    public function test_the_register_shows_only_the_letter_reference_as_a_link(): void
    {
        $fine = $this->fine($this->entity(), [
            'status'         => Fine::CONFIRMED,
            'confirmed_at'   => now(),
            'reference'      => 'PF/1/abc123def0',
            'case_reference' => '435/07.01.14/26',
            'evidence_path'  => 'fine-evidence/letter.pdf',
        ]);

        $html = $this->actingAs($this->secretary())
            ->get(route('fine.index'))->assertOk()->getContent();

        $this->assertStringContainsString(route('fine.import.fine.evidence', $fine), $html);
        $this->assertStringContainsString('435/07.01.14/26', $html);
        $this->assertStringNotContainsString('PF/1/abc123def0', $html);
    }

    /** With no letter to open, the register falls back to plain text. */
    public function test_the_register_falls_back_to_plain_text_with_no_letter(): void
    {
        $fine = $this->fine($this->entity(), [
            'status'         => Fine::CONFIRMED,
            'confirmed_at'   => now(),
            'case_reference' => '435/07.01.14/26',
        ]);

        $this->actingAs($this->secretary())
            ->get(route('fine.index'))
            ->assertOk()
            ->assertSee('435/07.01.14/26')
            ->assertDontSee(route('fine.import.fine.evidence', $fine));
    }

    /**
     * Every role that may view fines at all sees the reference link the
     * same way - the Recovery Officer included.
     */
    public function test_every_viewer_of_the_register_sees_the_reference_link(): void
    {
        $fine = $this->fine($this->entity(), [
            'status'         => Fine::CONFIRMED,
            'confirmed_at'   => now(),
            'case_reference' => '435/07.01.14/26',
            'evidence_path'  => 'fine-evidence/letter.pdf',
        ]);

        $this->actingAs($this->recoveryOfficer())
            ->get(route('fine.index'))
            ->assertOk()
            ->assertSee(route('fine.import.fine.evidence', $fine), false);
    }

    /* ==============================================================
       Nothing is confirmed without a letter, typed or otherwise
       ============================================================== */

    /**
     * The general "Confirm this fine" action refuses a proposal with
     * neither a Document nor a scan.
     *
     * The import review screen has refused this since a typed fine
     * could first be confirmed; this is the same rule, closing the one
     * route that bypassed it - confirming straight from the fine page,
     * which works on any proposed fine regardless of where it came from.
     */
    public function test_confirming_is_refused_with_no_letter_at_all(): void
    {
        $fine = $this->fine($this->entity());

        $this->actingAs($this->secretary())
            ->post(route('fine.confirm', $fine))
            ->assertSessionHasErrors('decision');

        $this->assertSame(Fine::PROPOSED, $fine->fresh()->status);
    }

    /** The officer is told before trying, not only after a failed submit. */
    public function test_the_fine_page_warns_before_confirming_with_no_letter(): void
    {
        $fine = $this->fine($this->entity());

        $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertSee('No letter yet');
    }

    /** And says nothing of the kind once a letter exists. */
    public function test_the_fine_page_does_not_warn_once_a_letter_exists(): void
    {
        $fine = $this->fine($this->entity(), ['evidence_path' => 'fine-evidence/letter.pdf']);

        $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertDontSee('No letter yet');
    }

    /** With a scan attached - the typed or paper-register path - it may be confirmed. */
    public function test_confirming_succeeds_with_a_scanned_letter(): void
    {
        $fine = $this->fine($this->entity(), ['evidence_path' => 'fine-evidence/letter.pdf']);

        $this->actingAs($this->secretary())
            ->post(route('fine.confirm', $fine))
            ->assertRedirect(route('fine.show', $fine));

        $this->assertSame(Fine::CONFIRMED, $fine->fresh()->status);
    }

    /** With a Document letter drafted from the inspection, likewise. */
    public function test_confirming_succeeds_with_a_document_letter(): void
    {
        $entity     = $this->entity();
        $inspection = $this->inspection($entity);
        $this->letterDocument($entity, $inspection);

        $fine = $this->fine($entity, ['inspection_id' => $inspection->id]);

        $this->actingAs($this->secretary())
            ->post(route('fine.confirm', $fine))
            ->assertRedirect(route('fine.show', $fine));

        $this->assertSame(Fine::CONFIRMED, $fine->fresh()->status);
    }

    /* ==============================================================
       Attaching the letter to a fine that has none - confirmed or not
       ============================================================== */

    /**
     * A confirmed fine with no letter can still have one attached.
     *
     * Some of the register's own rows arrived confirmed with nothing
     * scanned. Before this there was no route at all back to fixing one:
     * updateFine() refuses outright once a fine is confirmed.
     */
    public function test_a_letter_can_be_attached_to_an_already_confirmed_fine(): void
    {
        $fine = $this->fine($this->entity(), [
            'status'       => Fine::CONFIRMED,
            'confirmed_at' => now(),
        ]);

        $this->assertFalse($fine->hasLetter());

        $file = \Illuminate\Http\UploadedFile::fake()->create('letter.pdf', 50, 'application/pdf');

        $this->actingAs($this->secretary())
            ->post(route('fine.import.fine.attach', $fine), ['evidence' => $file])
            ->assertRedirect();

        $this->assertTrue($fine->fresh()->hasLetter());
        $this->assertSame(Fine::CONFIRMED, $fine->fresh()->status,
            'attaching a letter is not a decision - the status does not move');
    }

    /** And to one still proposed, the same way. */
    public function test_a_letter_can_be_attached_to_a_proposed_fine(): void
    {
        $fine = $this->fine($this->entity());
        $file = \Illuminate\Http\UploadedFile::fake()->create('letter.pdf', 50, 'application/pdf');

        $this->actingAs($this->secretary())
            ->post(route('fine.import.fine.attach', $fine), ['evidence' => $file])
            ->assertRedirect();

        $this->assertTrue($fine->fresh()->hasLetter());
    }

    /** Only someone who may confirm fines may attach their letters. */
    public function test_the_recovery_officer_may_not_attach_a_letter(): void
    {
        $fine = $this->fine($this->entity());
        $file = \Illuminate\Http\UploadedFile::fake()->create('letter.pdf', 50, 'application/pdf');

        $this->actingAs($this->recoveryOfficer())
            ->post(route('fine.import.fine.attach', $fine), ['evidence' => $file])
            ->assertForbidden();

        $this->assertFalse($fine->fresh()->hasLetter());
    }

    /** Nothing but a file is accepted. */
    public function test_attaching_a_letter_requires_a_file(): void
    {
        $fine = $this->fine($this->entity());

        $this->actingAs($this->secretary())
            ->post(route('fine.import.fine.attach', $fine), [])
            ->assertSessionHasErrors('evidence');

        $this->assertFalse($fine->fresh()->hasLetter());
    }

    /**
     * The attach form appears on the fine page for a confirmed fine too,
     * not only while it is still proposed.
     */
    public function test_the_attach_form_appears_for_a_confirmed_fine_with_no_letter(): void
    {
        $fine = $this->fine($this->entity(), [
            'status'       => Fine::CONFIRMED,
            'confirmed_at' => now(),
        ]);

        $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertSee('No letter yet')
            ->assertSee(route('fine.import.fine.attach', $fine), false);
    }

    /* ==============================================================
       Recording a fine by typing one premises
       ============================================================== */

    /* ==============================================================
       The register's own figures and the fine page's own buttons
       ============================================================== */

    /**
     * A proposal is not a debt, and the Recovery Officer only ever
     * collects what is owed - a proposed fine is excluded from their
     * view of the register entirely, see
     * FineController::collectorOnly(), so the card above it would read
     * zero on every visit. Dropped rather than shown permanently
     * empty.
     */
    public function test_the_proposed_card_is_hidden_from_the_recovery_officer(): void
    {
        $this->fine($this->entity(), ['evidence_path' => 'fine-evidence/letter.pdf']);

        $this->actingAs($this->recoveryOfficer())
            ->get(route('fine.index'))
            ->assertOk()
            ->assertDontSee('ready to confirm');
    }

    /** Whoever actually confirms fines still sees what is waiting on them. */
    public function test_the_proposed_card_is_shown_to_whoever_confirms_fines(): void
    {
        $this->fine($this->entity(), ['evidence_path' => 'fine-evidence/letter.pdf']);

        $this->actingAs($this->secretary())
            ->get(route('fine.index'))
            ->assertOk()
            ->assertSee('ready to confirm');
    }

    /* ==============================================================
       Proposals split by whether their letter is attached
       ============================================================== */

    /**
     * A proposal with no letter cannot be confirmed by anybody, so it is
     * not counted among the ones that can be. Counted together, the
     * "Proposed" figure never moved: a register of seventeen hundred
     * rows with no scan between them sat under a heading that promised
     * work which could not in fact be done.
     */
    public function test_a_proposal_with_no_letter_is_counted_apart_from_one_ready_to_confirm(): void
    {
        $entity = $this->entity();

        $this->fine($entity, [
            'amount'        => 1000000,
            'evidence_path' => 'fine-evidence/letter.pdf',
        ]);
        $this->fine($entity, ['amount' => 4000000]);

        $view = $this->actingAs($this->secretary())
            ->get(route('fine.index'))
            ->assertOk();

        $figures = $view->viewData('figures');
        $counts  = $view->viewData('counts');

        $this->assertSame(1000000.0, $figures['proposed'],
            'only the proposal whose letter is attached can be confirmed');
        $this->assertSame(1, $counts['proposed']);

        $this->assertSame(4000000.0, $figures['awaiting'],
            'the one with no letter is held up, and named as held up');
        $this->assertSame(1, $counts['awaiting']);
    }

    /**
     * Confirming one moves the money out of "Proposed", which is the
     * whole point of separating the two.
     */
    public function test_confirming_a_proposal_drops_it_out_of_the_proposed_figure(): void
    {
        $fine = $this->fine($this->entity(), [
            'amount'        => 1000000,
            'evidence_path' => 'fine-evidence/letter.pdf',
        ]);

        $secretary = $this->secretary();

        $this->actingAs($secretary)
            ->post(route('fine.confirm', $fine), ['note' => 'Matches the letter served.'])
            ->assertRedirect();

        $figures = $this->actingAs($secretary)
            ->get(route('fine.index'))
            ->assertOk()
            ->viewData('figures');

        $this->assertSame(0.0, $figures['proposed'], 'it is no longer a proposal');
        $this->assertSame(1000000.0, $figures['approved'], 'it is now levied against the letter');
    }

    /** The card opens the rows it counted, and only those. */
    public function test_the_awaiting_letter_scope_lists_only_proposals_with_no_letter(): void
    {
        $entity = $this->entity();

        $withLetter = $this->fine($entity, [
            'case_reference' => '111/07.01.14/26',
            'evidence_path'  => 'fine-evidence/letter.pdf',
        ]);
        $without = $this->fine($entity, ['case_reference' => '222/07.01.14/26']);

        $this->actingAs($this->secretary())
            ->get(route('fine.index', ['scope' => 'awaiting']))
            ->assertOk()
            ->assertSee('222/07.01.14/26')
            ->assertDontSee('111/07.01.14/26');
    }

    /** And the other half of the split opens the other half of the rows. */
    public function test_the_ready_scope_lists_only_proposals_whose_letter_is_attached(): void
    {
        $entity = $this->entity();

        $this->fine($entity, [
            'case_reference' => '111/07.01.14/26',
            'evidence_path'  => 'fine-evidence/letter.pdf',
        ]);
        $this->fine($entity, ['case_reference' => '222/07.01.14/26']);

        $this->actingAs($this->secretary())
            ->get(route('fine.index', ['scope' => 'ready']))
            ->assertOk()
            ->assertSee('111/07.01.14/26')
            ->assertDontSee('222/07.01.14/26');
    }

    /**
     * Paying a fine off does not unapprove it.
     *
     * "Approved" answers how much the City has levied against a letter.
     * A settled fine was still levied, so it stays in that figure -
     * dropping it on the day the money arrived made the total fall
     * every time a debt was collected, which is the one event that
     * should never reduce it. What is left to collect is the
     * outstanding card, which is where a paid fine does drop out.
     */
    public function test_a_paid_fine_still_counts_as_approved(): void
    {
        $entity = $this->entity();

        $this->fine($entity, [
            'status'       => Fine::PAID,
            'amount'       => 4000000,
            'amount_paid'  => 4000000,
            'confirmed_at' => now(),
        ]);
        $this->fine($entity, [
            'status'       => Fine::CONFIRMED,
            'amount'       => 1000000,
            'confirmed_at' => now(),
        ]);

        $figures = $this->actingAs($this->secretary())
            ->get(route('fine.index'))
            ->assertOk()
            ->viewData('figures');

        $this->assertSame(5000000.0, $figures['approved'],
            'both fines were confirmed against a letter, and settling one did not undo that');
        $this->assertSame(1000000.0, $figures['pending'] + $figures['overdue'],
            'only the unsettled one is still owed');
    }

    /**
     * A letter drafted from the inspection counts, not only a scan.
     *
     * The figures ask the database this question now, because a
     * register of thousands cannot be loaded into PHP to be asked row
     * by row. Fine::scopeWithLetter() therefore has to reach the same
     * three places hasLetter() reads, this one - a Document hanging off
     * the inspection, with no document_id on the fine yet - being the
     * one a plain column test would miss.
     */
    public function test_a_letter_drafted_from_the_inspection_counts_as_ready(): void
    {
        $entity     = $this->entity();
        $inspection = $this->inspection($entity);
        $this->letterDocument($entity, $inspection);

        $fine = $this->fine($entity, [
            'inspection_id' => $inspection->id,
            'amount'        => 2000000,
        ]);

        $this->assertTrue($fine->fresh()->hasLetter(), 'the fine itself says it has a letter');

        $figures = $this->actingAs($this->secretary())
            ->get(route('fine.index'))
            ->assertOk()
            ->viewData('figures');

        $this->assertSame(2000000.0, $figures['proposed'],
            'the register agrees with the fine about where its letter is');
        $this->assertSame(0.0, $figures['awaiting']);
    }

    /**
     * The register is read a page at a time, and the figures still
     * describe all of it.
     *
     * Printed whole it was a page nobody could read, and - with every
     * row's relations loaded to print it, twice over because the
     * figures were added up in PHP from a second copy - more memory
     * than PHP is given: production answered /fines with a 500 at 128
     * MB. The figures are counted by the database now, so they must
     * not shrink to what one page happens to show.
     */
    public function test_the_register_is_read_a_page_at_a_time(): void
    {
        $entity = $this->entity();

        foreach (range(1, 55) as $n) {
            $this->fine($entity, [
                'status'        => Fine::CONFIRMED,
                'amount'        => 1000000,
                'confirmed_at'  => now(),
                'due_date'      => now()->addDays(30),
                'evidence_path' => 'fine-evidence/letter.pdf',
            ]);
        }

        $view = $this->actingAs($this->secretary())
            ->get(route('fine.index'))
            ->assertOk();

        $fines = $view->viewData('fines');

        $this->assertSame(50, $fines->count(), 'one page of the register, not all of it');
        $this->assertSame(55, $fines->total());

        $this->assertSame(55000000.0, $view->viewData('figures')['approved'],
            'the figures describe the whole register, not the page being shown');
        $this->assertSame(55, $view->viewData('counts')['approved']);
    }

    /** The fine page no longer offers a button to the inspection behind it. */
    public function test_the_fine_page_has_no_inspection_button(): void
    {
        $entity     = $this->entity();
        $inspection = $this->inspection($entity);
        $fine       = $this->fine($entity, ['inspection_id' => $inspection->id]);

        $this->actingAs($this->secretary())
            ->get(route('fine.show', $fine))
            ->assertOk()
            ->assertDontSee('href="' . route('inspection.show', $inspection) . '"', false);
    }

    private function manualPayload(array $overrides = []): array
    {
        return array_merge([
            'district'          => 'Kicukiro',
            'sector'            => 'Gahanga',
            'cell'              => 'Karembure',
            'upi'               => '1/03/03/03/000700',
            'owner'             => 'MUKAMANA Claire',
            'telephone'         => '0780488578',
            'building_category' => 'Category 4',
            'faults'            => [$this->fault->id],
            'amount'            => '3,000,000',
            'action'            => 'Request for Permit',
            'inspection_date'   => '2026-08-19',
            'letter_reference'  => '435/07.01.14/26',
        ], $overrides);
    }

    public function test_typing_one_premises_creates_a_proposed_fine(): void
    {
        $this->actingAs($this->secretary())
            ->post(route('fine.import.manual'), $this->manualPayload())
            ->assertRedirect();

        $fine = Fine::firstOrFail();

        $this->assertSame(Fine::PROPOSED, $fine->status);
        $this->assertSame('3000000.00', $fine->amount);
        $this->assertSame('435/07.01.14/26', $fine->case_reference);
        $this->assertSame('Category 4', $fine->building_category);
        $this->assertNotNull($fine->import_id,
            'a typed fine is still held as a batch, so it can be traced the same way');
        $this->assertSame('MUKAMANA Claire', $fine->entity->owner);
    }

    /** A proposal is owed by nobody, the same rule as an uploaded row. */
    public function test_a_typed_fine_is_not_yet_payable(): void
    {
        $this->actingAs($this->secretary())->post(route('fine.import.manual'), $this->manualPayload());

        $this->assertFalse(Fine::firstOrFail()->isPayable());
    }

    /** Neither a UPI nor an owner means nobody can be identified. */
    public function test_typing_neither_upi_nor_owner_is_refused(): void
    {
        $this->actingAs($this->secretary())
            ->post(route('fine.import.manual'), $this->manualPayload(['upi' => '', 'owner' => '']))
            ->assertSessionHasErrors([], null, 'manual');

        $this->assertSame(0, Fine::count());
    }

    /** Only a role that may confirm a fine may type one in. */
    public function test_a_recovery_officer_may_not_record_one_by_typing(): void
    {
        $officer = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $officer->assignRole('Recovery Officer');

        $this->actingAs($officer->fresh())
            ->post(route('fine.import.manual'), $this->manualPayload())
            ->assertForbidden();

        $this->assertSame(0, Fine::count());
    }

    /** An amount that disagrees with the schedule is kept, and flagged. */
    public function test_an_amount_that_disagrees_with_the_schedule_is_recorded_with_a_warning(): void
    {
        $response = $this->actingAs($this->secretary())
            ->post(route('fine.import.manual'), $this->manualPayload(['amount' => '500,000']));

        $response->assertRedirect();

        $fine = Fine::firstOrFail();
        $this->assertSame('500000.00', $fine->amount,
            'the figure typed is the figure recorded - the schedule is offered, not imposed');

        $warning = session('status');
        $this->assertStringContainsString('3,000,000', $warning);
    }

    /**
     * A fault is picked from the schedule, not typed - so there is no
     * such thing as an unmatched one through this form any more.
     *
     * An id that does not name a row in the schedule is refused by
     * validation outright, before FineImporter is ever reached.
     */
    public function test_a_fault_id_that_does_not_exist_is_refused(): void
    {
        $this->actingAs($this->secretary())
            ->post(route('fine.import.manual'), $this->manualPayload(['faults' => [999999]]))
            ->assertSessionHasErrors([], null, 'manual');

        $this->assertSame(0, Fine::count());
    }

    /** At least one fault must be picked. */
    public function test_no_fault_selected_is_refused(): void
    {
        $this->actingAs($this->secretary())
            ->post(route('fine.import.manual'), $this->manualPayload(['faults' => []]))
            ->assertSessionHasErrors([], null, 'manual');

        $this->assertSame(0, Fine::count());
    }

    /** The cell typed in reaches the premises record. */
    public function test_the_cell_is_recorded_on_the_entity(): void
    {
        $this->actingAs($this->secretary())
            ->post(route('fine.import.manual'), $this->manualPayload())
            ->assertRedirect();

        $this->assertSame('Karembure', Fine::firstOrFail()->entity->cell);
    }

    /** The letter can be attached in the same submission as typing the fine. */
    public function test_a_letter_can_be_attached_while_typing(): void
    {
        $file = \Illuminate\Http\UploadedFile::fake()->create('letter.pdf', 50, 'application/pdf');

        $this->actingAs($this->secretary())
            ->post(route('fine.import.manual'), $this->manualPayload(['evidence' => $file]))
            ->assertRedirect();

        $fine = Fine::firstOrFail();
        $this->assertTrue($fine->hasEvidence());
        $this->assertTrue($fine->hasLetter());
    }

    /** And typing without it is still allowed - only confirming requires it. */
    public function test_typing_without_a_letter_is_still_allowed(): void
    {
        $this->actingAs($this->secretary())
            ->post(route('fine.import.manual'), $this->manualPayload())
            ->assertRedirect();

        $this->assertFalse(Fine::firstOrFail()->hasLetter());
    }

    /**
     * Typing a fine in does not put the officer's name anywhere a fine
     * later reads from.
     *
     * The batch's filename used to be "Typed by [name]" - a stand-in for
     * "no real file" that no one meant as an identity field - and
     * writeRow() then copies "Loaded from [filename]" into confirm_note,
     * which the fine page used to show outright. One screen hid the
     * officer's name and another printed it a sentence later.
     */
    public function test_typing_a_fine_does_not_record_the_officer_s_name_anywhere_shown(): void
    {
        $officer = $this->secretary();
        $officer->forceFill(['name' => 'ITANGISHAKA Fidele'])->save();

        $this->actingAs($officer)
            ->post(route('fine.import.manual'), $this->manualPayload())
            ->assertRedirect();

        $fine  = Fine::firstOrFail();
        $batch = \App\Models\FineImport::findOrFail($fine->import_id);

        $this->assertStringNotContainsString($officer->name, (string) $batch->filename);
        $this->assertStringNotContainsString($officer->name, (string) $fine->confirm_note);
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function secretary(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Secretary');

        return $user->fresh();
    }

    private function recoveryOfficer(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Recovery Officer');

        return $user->fresh();
    }

    private function user(string $name): User
    {
        return User::factory()->create(['name' => $name, 'is_active' => true]);
    }

    /** Whoever recorded the inspection or proposed the fine - not the
        point of these tests, so one stand-in officer does for all of them. */
    private ?User $defaultOfficer = null;

    private function defaultOfficer(): User
    {
        return $this->defaultOfficer ??= $this->user('UWIKUNDA Idesbald');
    }

    private function entity(): Entity
    {
        return Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'owner'     => 'MURERWA ANNET',
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
        ]);
    }

    private function inspection(Entity $entity): Inspection
    {
        $officer = $this->defaultOfficer();

        return Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'status'          => 'completed',
            'compliance'      => 54,
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
        ]);
    }

    private function letterDocument(Entity $entity, ?Inspection $inspection = null): Document
    {
        $inspection ??= $this->inspection($entity);

        return Document::create([
            'type'          => 'letter',
            'letter_type'   => 'fine',
            'inspection_id' => $inspection->id,
            'status'        => Document::DRAFT,
            'title'         => $entity->name,
            'subject'       => 'Ihazabu',
            'salutation'    => 'company',
            'deadline_days' => 30,
            'created_by'    => $this->defaultOfficer()->id,
        ])->fresh();
    }

    private function fine(Entity $entity, array $overrides = []): Fine
    {
        return Fine::create(array_merge([
            'entity_id'    => $entity->id,
            'status'       => Fine::PROPOSED,
            'amount'       => 3000000,
            'amount_paid'  => 0,
            'currency'     => 'RWF',
            'reason'       => 'Occupation without permit',
            'proposed_by'  => $this->defaultOfficer()->id,
            'proposed_at'  => now(),
        ], $overrides))->fresh();
    }
}
