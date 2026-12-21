<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\LetterBody;
use App\Services\LetterTemplates;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * One letter, said the same way everywhere.
 *
 * This file exists because of a failure it would have caught. The letter's
 * body was written into the Blade view as one fixed sequence of fire-safety
 * paragraphs, printed for every letter type: a notice ordering a premises
 * closed displayed on screen, and to its reviewer, as a request to put
 * things right within thirty days. The Word export meanwhile filled the
 * approved closure .docx and said something else entirely. An officer
 * approved one document and the premises received another, and nothing
 * objected, because nothing asserted that the letter on screen was the
 * letter being served.
 *
 * The rule these tests encode: a letter is not tested by checking that it
 * renders. It is tested by asking whether the words that belong to this
 * letter, and no other letter's words, reach every place it appears.
 */
class LetterTemplateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
    }

    /* ==============================================================
       Fixtures
       ============================================================== */

    private function inspector(): User
    {
        $user = User::factory()->create(['name' => 'UWIKUNDA Idesbald', 'is_active' => true]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function inspection(string $typeCode, ?User $inspector = null): Inspection
    {
        $inspector ??= $this->inspector();

        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'HARRINGTON GOLF RESIDENCES',
            'upi'       => '1/02/13/02/762',
            'owner'     => 'MURERWA ANNET',
            'telephone' => '0788123456',
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
        ]);

        return Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => $typeCode,
            'inspection_date' => '2026-09-20',
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'status'          => 'completed',
            'compliance'      => 54,
            'recommendations' => "Install two extinguishers on the first floor\nRenew the fire certificate",
        ])->fresh();
    }

    private function letter(string $letterType, string $typeCode = 'building'): Document
    {
        $inspection = $this->inspection($typeCode);

        return Document::create([
            'type'          => 'letter',
            'letter_type'   => $letterType,
            'inspection_id' => $inspection->id,
            'status'        => Document::DRAFT,
            'district_id'   => $inspection->district_id,
            'title'         => 'HARRINGTON GOLF RESIDENCES',
            'subject'       => 'Ibisabwa nyuma y\'ubugenzuzi bwakozwe',
            'salutation'    => 'company',
            'deadline_days' => 30,
            'created_by'    => $inspection->inspector_id,
        ])->fresh();
    }

    /* ==============================================================
       The body is the letter's own, not another letter's
       ============================================================== */

    public function test_a_closure_notice_says_the_premises_is_closed(): void
    {
        $body = LetterBody::for($this->letter('closure_permanent'));

        $joined = $body['text'];

        $this->assertStringContainsString('bihagaritswe', $joined,
            'a closure notice must state that activity is stopped');
    }

    public function test_a_closure_notice_does_not_ask_for_correction_within_a_deadline(): void
    {
        $body = LetterBody::for($this->letter('closure_permanent'));

        $this->assertStringNotContainsString(
            'Tubandikiye tubasaba gukosora',
            $body['text'],
            'the improvement wording must not appear on a closure notice'
        );
    }

    /**
     * Taken on wastewater, which has no approved form, because this is a
     * test of the standard clauses rather than of a form.
     *
     * It used to be taken on an occupied building, which had no form
     * either. The unit has since supplied one, so a building enforcement
     * notice now reads from that form - the right wording, but the form's
     * and not these clauses'. The clauses still have to say what they say,
     * for every type that has no form yet.
     */
    public function test_an_improvement_notice_asks_for_correction_within_a_deadline(): void
    {
        $body = LetterBody::for($this->letter('enforcement', 'waste_water'));

        $joined = $body['text'];

        $this->assertStringContainsString('Tubandikiye tubasaba gukosora', $joined);
        $this->assertStringContainsString('30', $joined, 'the deadline must be stated');
    }

    /**
     * And an occupied building reads from the form the unit supplied.
     *
     * The companion to the test above: where a form exists, the body is
     * the form's own wording, read out of the file rather than assembled
     * from the clauses - so the screen cannot drift from the print.
     */
    public function test_a_building_notice_reads_from_the_approved_building_form(): void
    {
        $letter = $this->letter('enforcement', 'building');

        $this->assertSame(LetterTemplates::READY,
            LetterTemplates::stateForLetter($letter));

        $text = LetterBody::for($letter)['text'];

        $this->assertStringContainsString('mugereka', $text,
            "the building form asks for what its annex sets out");

        $this->assertStringNotContainsString('rura', mb_strtolower($text),
            'an occupied building does not cite the regulation governing fuel stations');
    }

    public function test_an_improvement_notice_does_not_say_the_premises_is_closed(): void
    {
        $this->assertStringNotContainsString(
            'bihagaritswe',
            LetterBody::for($this->letter('enforcement'))['text']
        );
    }

    /** Each letter type produces a body distinct from the others'. */
    public function test_the_four_letters_do_not_all_read_the_same(): void
    {
        $bodies = collect(['enforcement', 'fine', 'closure_temporary', 'closure_permanent'])
            ->mapWithKeys(fn ($t) => [
                $t => LetterBody::for($this->letter($t))['text'],
            ]);

        $this->assertCount(4, $bodies->unique(),
            'two letter types rendered identical bodies');
    }

    /* ==============================================================
       A clause with nothing to say is left out, not printed with gaps
       ============================================================== */

    public function test_a_letter_answering_nothing_omits_the_prior_correspondence_clause(): void
    {
        $joined = LetterBody::for($this->letter('closure_permanent'))['text'];

        $this->assertStringNotContainsString('Ref No:  yo ku wa', $joined);
        $this->assertDoesNotMatchRegularExpression('/:prior_(ref|date)/', $joined,
            'an unfilled placeholder reached the letter');
    }

    public function test_no_placeholder_survives_into_any_letter(): void
    {
        foreach (LetterTemplates::requiredTypes() as $type) {
            $joined = LetterBody::for($this->letter($type))['text'];

            $this->assertDoesNotMatchRegularExpression('/:[a-z_]{3,}/', $joined,
                "an unfilled placeholder reached a {$type} letter");
        }
    }

    /**
     * Taken on the unit's own building fine notice, which is where the
     * paragraph imposing the fine now comes from.
     *
     * It used to be taken on the clause assembly, and named the dropped
     * clause 'fine'. The unit has since supplied a form, so the body is
     * the form's own paragraphs and they are numbered rather than named -
     * the omission is reported as body_5. What has to stay true is that
     * the paragraph is not printed with a hole in it, and that the officer
     * is told which fact it was waiting for.
     */
    public function test_a_fine_letter_with_no_fine_recorded_omits_the_fine_paragraph(): void
    {
        $body = LetterBody::for($this->letter('fine'));

        $this->assertStringNotContainsString(
            'amande angana',
            $body['text'],
            'a fine paragraph with a blank amount must not be printed'
        );

        $this->assertNotEmpty($body['omitted'],
            'the officer must be told why the fine paragraph is missing');

        $wants = collect($body['omitted'])->flatten()->all();

        /* By the fact's own name, not by the spelling the form used for it
           - the form asks for ${fineamount} and ${money_wordsi}. */
        $this->assertContains('fine_amount', $wants);
        $this->assertContains('fine_amount_words', $wants);

        /* And the letter refuses to print, rather than going out stating
           no amount at all. */
        $this->assertNotNull(LetterBody::incompleteReason($this->letter('fine')));
    }

    /* ==============================================================
       The draft caution is shown to the officer, never printed
       ============================================================== */

    /**
     * The marker that used to be inside the letter.
     *
     * "[UMWANDIKO NTIWEMEJWE — DRAFT PENDING CHIEF INSPECTOR REVIEW]" was
     * written into two clauses in config/letters.php. Nothing rendered
     * those clauses, so it was invisible - until the screen, the print
     * view and the Word export all began reading the same assembly, at
     * which point it would have been served on a signed letter to a
     * business over the City's name.
     */
    public function test_no_draft_marker_reaches_the_letter(): void
    {
        foreach (LetterTemplates::requiredTypes() as $type) {
            $body = LetterBody::for($this->letter($type));

            $this->assertStringNotContainsString(
                'NTIWEMEJWE',
                $body['text'],
                "a draft marker reached a {$type} letter"
            );
            $this->assertStringNotContainsString(
                'PENDING CHIEF INSPECTOR REVIEW',
                $body['text']
            );
        }
    }

    public function test_unapproved_wording_is_flagged_to_the_officer(): void
    {
        $body = LetterBody::for($this->letter('closure_temporary'));

        $this->assertContains('closure_temporary', $body['unapproved'],
            'the officer must be told this wording is not yet approved');
    }

    /**
     * Taken on a petrol station, which has an approved temporary-closure
     * form carrying the unapproved-wording note.
     *
     * It stood on an occupied building, which has no such form - so the
     * letter is now pending and no assembly is rendered for it at all,
     * cautions included. The caution still has to reach the screen and
     * still has to stay off the letter.
     */
    public function test_the_caution_is_on_the_screen_and_not_on_the_letter(): void
    {
        $inspector = $this->inspector();
        $letter    = $this->letter('closure_temporary', 'petrol');

        $letter->inspection->update(['inspector_id' => $inspector->id]);
        $letter->update(['created_by' => $inspector->id]);

        $this->actingAs($inspector)
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee('Wording not yet approved')
            ->assertDontSee('NTIWEMEJWE');
    }

    /* ==============================================================
       The citation follows the inspection, not the letter
       ============================================================== */

    public function test_a_petrol_station_letter_cites_the_rura_regulation(): void
    {
        $body = LetterBody::for($this->letter('enforcement', 'petrol'));

        $this->assertStringContainsString('rura', mb_strtolower($body['text']));
    }

    public function test_a_building_letter_does_not_cite_the_rura_regulation(): void
    {
        $body = LetterBody::for($this->letter('enforcement', 'building'));

        $this->assertStringNotContainsString('rura', mb_strtolower($body['text']));
    }

    /* ==============================================================
       Who signs
       ============================================================== */

    public function test_a_permanent_closure_is_signed_by_the_lord_mayor(): void
    {
        $this->assertSame('Lord Mayor', LetterBody::signingRole($this->letter('closure_permanent')));
    }

    public function test_a_temporary_closure_is_signed_by_the_vice_mayor(): void
    {
        $this->assertSame('Vice Mayor', LetterBody::signingRole($this->letter('closure_temporary')));
    }

    public function test_an_ordinary_letter_is_signed_by_the_chief_inspector(): void
    {
        foreach (['enforcement', 'fine'] as $type) {
            $this->assertSame('Chief Inspector', LetterBody::signingRole($this->letter($type)));
        }
    }

    /** The title printed under the signature is the one that signs it. */
    public function test_the_signature_block_names_the_signing_post(): void
    {
        $body = LetterBody::for($this->letter('closure_temporary'));

        $this->assertSame('Vice Mayor', $body['signatory']['title']);
    }

    /* ==============================================================
       The template register
       ============================================================== */

    public function test_a_template_is_chosen_by_inspection_type_as_well_as_letter_type(): void
    {
        $this->assertTrue(LetterTemplates::has('petrol', 'enforcement'));

        $this->assertFalse(LetterTemplates::has('waste_water', 'enforcement'),
            'wastewater has no approved form yet and must not borrow one');

        /* An occupied building now has an enforcement notice of its own.

           It previously had none and was pointed at the petrol station's
           four files, which cite the regulation governing fuel stations -
           so a building was served a letter resting on an instrument with
           nothing to do with it. The unit has since supplied its own form.
           What must stay true is that it is a different file: the point
           was never that a building has no form, but that it must not
           print the petrol station's. */
        $this->assertTrue(LetterTemplates::has('building', 'enforcement'),
            'an occupied building has its own enforcement notice');

        $this->assertNotSame(
            LetterTemplates::fileFor('petrol', 'enforcement'),
            LetterTemplates::fileFor('building', 'enforcement'),
            'an occupied building must not borrow the petrol station form'
        );

        $this->assertStringStartsWith('building/',
            (string) LetterTemplates::fileFor('building', 'enforcement'),
            "a building's form is kept with the other building forms");
    }

    public function test_every_inspection_type_is_held_to_the_four_letters(): void
    {
        $required = LetterTemplates::requiredTypes();

        $this->assertSame(
            ['enforcement', 'fine', 'closure_temporary', 'closure_permanent'],
            $required
        );

        foreach (LetterTemplates::coverage() as $row) {
            $this->assertSame($required, array_keys($row['letters']),
                $row['name'] . ' was not measured against all four letters');
        }
    }

    public function test_coverage_reports_the_types_still_awaiting_wording(): void
    {
        $gaps = LetterTemplates::inspectionTypesWithGaps();

        $this->assertContains('Wastewater Management Inspection', $gaps);
        $this->assertContains('Occupied Building', $gaps);
        $this->assertNotContains('Petrol Station', $gaps);
    }

    public function test_an_outstanding_letter_refuses_with_a_reason_naming_both_types(): void
    {
        $refusal = LetterTemplates::refusalFor($this->letter('enforcement', 'waste_water'));

        $this->assertNotNull($refusal);
        $this->assertStringContainsString('Wastewater Management Inspection', $refusal);
        $this->assertStringContainsString('Enforcement Notice', $refusal);
    }

    public function test_a_ready_letter_has_nothing_to_refuse(): void
    {
        $this->assertNull(LetterTemplates::refusalFor($this->letter('enforcement', 'petrol')));
    }

    /* ==============================================================
       The same letter, in every place it appears
       ============================================================== */

    /**
     * What is read is what is signed.
     *
     * The letter page, the reviewer's screen and the Word export are
     * asserted together: a paragraph belonging to this letter type must
     * reach all three, and a paragraph belonging to a different letter type
     * must reach none of them.
     */
    public function test_the_screen_the_review_and_the_word_export_agree(): void
    {
        $inspector = $this->inspector();

        /* A petrol station, which has the approved form. This stood on
           wastewater, which has none - so that letter is now pending and
           there is no assembly on any of the three screens to agree
           about. The property under test is unchanged: wherever a letter
           IS produced, the screen, the review and the export produce the
           same one. */
        $letter = $this->letter('closure_temporary', 'petrol');

        $letter->inspection->update(['inspector_id' => $inspector->id]);
        $letter->update(['created_by' => $inspector->id]);

        $own   = 'bihagaritswe';
        $other = 'Tubandikiye tubasaba gukosora';

        foreach ([route('letter.show', $letter), route('letter.review', $letter)] as $url) {
            $response = $this->actingAs($inspector)->get($url)->assertOk();

            $this->assertStringContainsString($own, $response->getContent(),
                "the closure wording is missing from {$url}");
            $this->assertStringNotContainsString($other, $response->getContent(),
                "the improvement wording appears on {$url}");
        }

        /* And the file, which for a letter on City stationery is served by
           the docx route rather than written out inline. */
        $file = $this->actingAs($inspector)
            ->get(route('letter.docx', $letter))->assertOk();

        $zip = new \ZipArchive();
        $zip->open($file->baseResponse->getFile()->getPathname());
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertStringContainsString($own, $xml,
            'the closure wording is missing from the exported file');
        $this->assertStringNotContainsString($other, $xml,
            'the improvement wording appears in the exported file');
    }

    /** With an approved form, the Word button serves that file. */
    public function test_the_word_export_serves_the_approved_docx_where_one_exists(): void
    {
        $inspector = $this->inspector();
        $letter    = $this->letter('enforcement', 'petrol');

        $letter->inspection->update(['inspector_id' => $inspector->id]);
        $letter->update(['created_by' => $inspector->id]);

        $this->actingAs($inspector)
            ->get(route('letter.word', $letter))
            ->assertRedirect(route('letter.docx', $letter));
    }

    /* ==============================================================
       An incomplete letter is not printed
       ============================================================== */

    /**
     * The one case where the screen and the approved .docx cannot agree.
     *
     * The screen leaves a paragraph out when the fact it states has not been
     * recorded. The .docx has no way to do that, so it would print the gap -
     * and the printed letter would stop matching the one that was read and
     * approved. So the export refuses, and says what is missing.
     */
    public function test_a_fine_letter_with_no_fine_recorded_cannot_be_exported(): void
    {
        $letter = $this->letter('fine', 'building');

        $reason = LetterBody::incompleteReason($letter);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('Notice of Fine', $reason);
        $this->assertStringContainsString('fine amount', $reason);
    }

    /**
     * And it says what will actually fix it.
     *
     * The refusal used to end "Record that against the inspection and the
     * letter can be printed", whatever the missing fact was. For a notice
     * of fine that is advice nobody can follow: no field anywhere takes a
     * fine amount. ProposedFine raises the fine from the faults' own
     * sanctions, and only once the Director has sealed the report.
     *
     * An officer reading the old message did the one thing it suggested -
     * filled in "the fine, in words" on the letter's own form, a different
     * field for a different purpose - and came back to the identical
     * refusal with nothing else to try. Letter 148 on this installation is
     * exactly that: faults priced at two million, report unsealed, no fine.
     */
    public function test_a_fine_letter_awaiting_the_seal_is_told_to_have_the_report_signed(): void
    {
        $letter = $this->letter('fine', 'building');

        $letter->inspection->faults()->create([
            'fault_id' => $this->fault()->id, 'amount' => 2000000,
            'action' => 'Fine as scheduled',
        ]);

        $this->assertFalse($letter->inspection->hasSealedReport(),
            'this case is about a report that has not been sealed');

        $reason = LetterBody::incompleteReason($letter->fresh());

        $this->assertStringContainsString('Director seals the report', $reason);

        /* And it no longer sends the officer looking for a field to type
           the amount into, which is what went wrong. */
        $this->assertStringNotContainsString('Record that against the inspection', $reason);
    }

    /**
     * A notice of fine on an inspection where nothing carries a penalty is
     * not awaiting a signature - it is the wrong kind of letter, and saying
     * "have the report signed" would send the officer to wait for something
     * that will not help.
     */
    public function test_a_fine_letter_with_no_priced_fault_is_told_so(): void
    {
        $letter = $this->letter('fine', 'building');

        $letter->inspection->faults()->create([
            'fault_id' => $this->fault()->id, 'amount' => 0,
            'action' => 'Correct within the deadline',
        ]);

        $reason = LetterBody::incompleteReason($letter->fresh());

        $this->assertStringContainsString('carries a fine', $reason);
        $this->assertStringNotContainsString('Director seals the report', $reason);
    }

    /** A fault to hang a sanction on. The schedule itself is not what these test. */
    private function fault(): \App\Models\Fault
    {
        return \App\Models\Fault::firstOrCreate(
            ['type_code' => 'building', 'code' => 'T1'],
            ['title' => 'A fault found at the inspection', 'is_active' => true]
        );
    }

    /**
     * A fact that really is recorded by hand keeps the original wording.
     * The fine is the exception, not the new rule.
     */
    public function test_a_missing_fact_that_is_recorded_by_hand_still_says_so(): void
    {
        $letter = $this->letter('extension', 'building');

        $reason = LetterBody::incompleteReason($letter);

        if ($reason === null) {
            $this->markTestSkipped('an extension letter is not incomplete on this configuration');
        }

        $this->assertStringContainsString('Record that against the inspection', $reason);
    }

    public function test_the_export_refuses_an_incomplete_letter(): void
    {
        $inspector = $this->inspector();
        $letter    = $this->letter('fine', 'building');

        $letter->inspection->update(['inspector_id' => $inspector->id]);
        $letter->update(['created_by' => $inspector->id]);

        $this->actingAs($inspector)
            ->get(route('letter.docx', $letter))
            ->assertStatus(422);
    }

    public function test_the_screen_says_an_incomplete_letter_cannot_be_printed(): void
    {
        $inspector = $this->inspector();
        $letter    = $this->letter('fine', 'building');

        $letter->inspection->update(['inspector_id' => $inspector->id]);
        $letter->update(['created_by' => $inspector->id]);

        $this->actingAs($inspector)
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee('Cannot be printed yet');
    }

    /** A letter that states everything it needs to is not held back. */
    public function test_a_complete_letter_is_not_called_incomplete(): void
    {
        $this->assertNull(LetterBody::incompleteReason($this->letter('enforcement', 'building')));
        $this->assertNull(LetterBody::incompleteReason($this->letter('closure_permanent', 'building')));
    }

    /* ==============================================================
       The templates page
       ============================================================== */

    public function test_the_templates_page_names_every_live_inspection_type(): void
    {
        $response = $this->actingAs($this->inspector())
            ->get(route('letter.templates'))
            ->assertOk();

        foreach (['Occupied Building', 'Petrol Station', 'Wastewater Management Inspection'] as $name) {
            $response->assertSee($name);
        }
    }

    public function test_the_templates_page_says_which_letters_are_outstanding(): void
    {
        $this->actingAs($this->inspector())
            ->get(route('letter.templates'))
            ->assertOk()
            ->assertSee('Awaiting approved wording')
            ->assertSee('Not provided');
    }

    public function test_the_templates_page_states_who_signs_a_closure(): void
    {
        $this->actingAs($this->inspector())
            ->get(route('letter.templates'))
            ->assertOk()
            ->assertSee('Lord Mayor')
            ->assertSee('Vice Mayor');
    }

    /* ==============================================================
       The drafting form
       ============================================================== */

    public function test_the_drafting_form_says_which_letters_have_no_form_yet(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection('waste_water', $inspector);

        $this->signedReport($inspection);

        $this->actingAs($inspector)
            ->get(route('letter.create', $inspection))
            ->assertOk()
            ->assertSee('Pending')
            ->assertSee('cannot be produced until the Inspection Unit supplies')
            ->assertSee('No approved form yet');
    }

    public function test_the_drafting_form_confirms_the_letters_that_are_ready(): void
    {
        $inspector  = $this->inspector();
        $inspection = $this->inspection('petrol', $inspector);

        $this->signedReport($inspection);

        $this->actingAs($inspector)
            ->get(route('letter.create', $inspection))
            ->assertOk()
            ->assertSee('Approved form ready')
            ->assertDontSee('Awaiting approved wording');
    }

    /**
     * The signed report a letter now rests on.
     *
     * The drafting form had never needed one: the inspection page required
     * a sealed report before it would offer the Draft Letter button, but
     * the route behind it asked only that the inspection be completed, and
     * these tests went through the route. One rule now, and it is the
     * stricter one - a letter states findings and the signed report is
     * what evidences them.
     */
    private function signedReport(Inspection $inspection): Document
    {
        return Document::create([
            'type'          => 'report',
            'inspection_id' => $inspection->id,
            'status'        => Document::APPROVED,
            'district_id'   => $inspection->district_id,
            'title'         => $inspection->entity->name,
            'created_by'    => $inspection->inspector_id,
            'sealed_at'     => now(),
        ]);
    }
}
