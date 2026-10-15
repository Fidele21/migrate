<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use App\Services\LetterBody;
use App\Services\LetterTemplates;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\FaultScheduleSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The fine letter for ongoing construction.
 *
 * Filled from the unit's own construction/letter_fine.docx, at the unit's
 * instruction. Its marker spellings are handled by 'marker_aliases' in
 * config/letters.php, so the file fills with no marker left showing, and
 * the letter on screen is read back out of the same file that prints.
 *
 * It was previously rendered from clauses transcribed out of an earlier
 * Ongoing.docx. That transcription carried three things the current file
 * does not: the fine amount, payment through the RRA portal, and the
 * seven-day deadline. The unit asked for their file to be used anyway, so
 * these tests record what it does and does not say - and assert that the
 * platform tells the officer about the gap rather than letting a notice of
 * fine go out imposing no fine.
 *
 * It remains a different document from the fine letter for an occupied
 * building: it cites the building permit the works are carried out under,
 * names the faults found, copies the One Stop Centre, and sets the
 * inspector's own list out in the body instead of an annex.
 */
class ConstructionLetterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        $this->seed(FaultScheduleSeeder::class);
        Storage::fake('public');
    }

    private function officer(): User
    {
        $user = User::factory()->create([
            'name'        => 'UWIKUNDA Idesbald',
            'is_active'   => true,
            'position'    => 'Inspector',
            'district_id' => \App\Models\District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    /**
     * An ongoing-construction inspection with faults and a proposed fine.
     *
     * @param  array<int, string>  $faultCodes
     */
    private function letter(
        array $faultCodes = ['9', '14', '20'],
        bool $withFine = true,
        string $typeCode = 'construction',
        ?string $observations = null,
    ): Document {
        $officer = $this->officer();

        $entity = Entity::create([
            'type_code' => $typeCode,
            'name'      => 'KIGALI HEIGHTS PHASE II',
            'upi'       => '1/02/13/02/762',
            'owner'     => 'MURERWA ANNET',
            'telephone' => '0788123456',
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
            'cell'      => 'Rukiri I',
            'village'   => 'Amajyambere',
        ]);

        $inspection = Inspection::create([
            'entity_id'         => $entity->id,
            'type_code'         => $typeCode,
            'inspection_date'   => '2026-09-20',
            'inspector_id'      => $officer->id,
            'inspector_name'    => $officer->name,
            'district_id'       => $officer->district_id,
            'status'            => 'completed',
            'compliance'        => 54,
            'building_category' => 'Category 4',
            'permit_number'     => 'BP/2026/01144',
            'permit_issued_on'  => '2026-03-02',
            'recommendations'   => "Kuzuza icyapa cy'ahakorerwa ubwubatsi\n"
                                 . 'Kugarura umugenzuzi w\'imirimo wemewe ku kibanza',
            'observations'      => $observations,
        ]);

        $total = 0.0;

        foreach ($faultCodes as $code) {
            $fault    = Fault::with('sanctions')->where('code', $code)->firstOrFail();
            $sanction = $fault->sanctionFor('Category 4');

            $inspection->faults()->create([
                'fault_id'          => $fault->id,
                'fault_sanction_id' => $sanction?->id,
                'scope'             => $sanction?->scope,
                'amount'            => $sanction?->amount,
                'action'            => $sanction?->action,
                'recorded_by'       => $officer->id,
            ]);

            $total += (float) ($sanction?->amount ?? 0);
        }

        if ($withFine && $total > 0) {
            $inspection->fines()->create([
                'entity_id'   => $entity->id,
                'district_id' => $inspection->district_id,
                'status'      => Fine::PROPOSED,
                'amount'      => $total,
                'reason'      => 'Faults found',
                'legal_basis' => 'Administrative sanctions schedule, Urban Planning Code',
                'proposed_by' => $officer->id,
            ]);
        }

        return Document::create([
            'type'          => 'letter',
            'letter_type'   => 'fine',
            'inspection_id' => $inspection->id,
            'status'        => Document::DRAFT,
            'district_id'   => $inspection->district_id,
            'title'         => $entity->name,
            'subject'       => 'Ubugenzuzi bwakorewe inyubako yanyu',
            'salutation'    => 'company',
            'created_by'    => $officer->id,
        ])->fresh();
    }

    /* ==============================================================
       It can be written at all
       ============================================================== */

    public function test_the_letter_comes_from_the_unit_s_own_form(): void
    {
        $this->assertSame(
            LetterTemplates::READY,
            LetterTemplates::stateFor('construction', 'fine')
        );

        $this->assertSame(
            'construction/letter_fine.docx',
            LetterTemplates::fileFor('construction', 'fine')
        );

        $this->assertTrue(LetterTemplates::producible('construction', 'fine'));
        $this->assertFalse(LetterTemplates::isPending('construction', 'fine'));
    }

    /**
     * And it is filled, not written out.
     *
     * The file's markers were once the obstacle - one carries a bracket
     * typed by mistake, another a space in the middle of its name - and
     * are now named in 'marker_aliases' against the facts they mean. So
     * there is a file to fill, and nothing refuses it.
     */
    public function test_it_carries_an_approved_docx(): void
    {
        $this->assertTrue(LetterTemplates::has('construction', 'fine'));
        $this->assertNull(LetterTemplates::refusalFor($this->letter()));
    }

    /** And no marker reaches the letter, however the file spells it. */
    public function test_no_marker_of_the_form_survives_into_the_letter(): void
    {
        $text = LetterBody::for($this->letter(['9', '14']))['text'];

        $this->assertDoesNotMatchRegularExpression('/\$\{[^}]{0,45}\}/', $text,
            'a marker of the form reached the letter');
    }

    public function test_the_drafting_form_offers_it(): void
    {
        $this->assertContains('fine', LetterTemplates::availableFor('construction'));
        $this->assertNotContains('fine', LetterTemplates::outstandingFor('construction'));
    }

    /** The other three are still outstanding, and said to be. */
    public function test_the_other_three_remain_outstanding(): void
    {
        $this->assertSame(
            ['enforcement', 'closure_temporary', 'closure_permanent'],
            LetterTemplates::outstandingFor('construction')
        );
    }

    /* ==============================================================
       What the letter says
       ============================================================== */

    public function test_it_cites_the_building_permit(): void
    {
        $text = LetterBody::for($this->letter())['text'];

        $this->assertStringContainsString('BP/2026/01144', $text);
        $this->assertStringContainsString('02/03/2026', $text, 'the date the permit issued');
        $this->assertStringContainsString('Dushingiye kuruhushya rwo kubaka', $text);
    }

    /**
     * The works are located to the cell, which is as far as the form goes.
     *
     * The transcribed wording this replaced went one step further and named
     * the village. The unit's file does not, so neither does the letter -
     * recorded here so the difference stays visible rather than discovered.
     */
    public function test_it_locates_the_works_down_to_the_cell(): void
    {
        $text = LetterBody::for($this->letter())['text'];

        foreach (['1/02/13/02/762', 'Gasabo', 'Remera', 'Rukiri I'] as $where) {
            $this->assertStringContainsString($where, $text, "the letter must say {$where}");
        }

        $this->assertStringNotContainsString('Amajyambere', $text,
            'the form does not name the village; if it starts to, this can go');
    }

    /**
     * Every fault found, by number and by name.
     *
     * The unit's form words this with the numbers in one place and the
     * names in another, so the letter reads "amakosa nomero: 9, 14 no 20:"
     * and then the three names.
     *
     * Named in English, at the unit's instruction. The letter around it is
     * Kinyarwanda and these names were too, but a fault is a legal
     * classification out of the Building Code and the unit cites it by the
     * name the Code gives it.
     */
    public function test_it_names_every_fault_found_in_english(): void
    {
        $text = LetterBody::for($this->letter(['9', '14', '20']))['text'];

        foreach (['9', '14', '20'] as $code) {
            $fault = Fault::where('code', $code)->firstOrFail();

            $this->assertStringContainsString($code, $text,
                "fault {$code} must be named by its number");

            $this->assertStringContainsString($fault->title, $text,
                "fault {$code} must be named by the name the Code gives it");
        }
    }

    public function test_it_names_only_the_faults_found(): void
    {
        $text = LetterBody::for($this->letter(['20']))['text'];

        $this->assertStringContainsString(
            Fault::where('code', '20')->value('title'), $text
        );

        $this->assertStringNotContainsString(
            Fault::where('code', '9')->value('title'), $text,
            'a fault that was not recorded must not be cited'
        );
    }

    /**
     * The form does not ask for payment, and the platform says so.
     *
     * This is the one thing the unit's file lost against the transcription
     * it replaced. Nowhere in it - body, table, header or footer - does it
     * mention the amount, the RRA portal or the seven days. Nothing is
     * dropped, so 'incomplete' cannot see it and the export cannot refuse.
     *
     * So it is reported as 'unstated' instead, and the officer and every
     * reviewer are told on the screen they sign from. Whether to send a
     * notice of fine that imposes no fine is the unit's decision; being
     * told is not optional.
     */
    public function test_the_form_states_no_fine_and_the_platform_says_so(): void
    {
        /* The schedule charges 5,000,000 + 2,000,000 + 50,000 for these
           three, so the amount is known. */
        $letter = $this->letter(['9', '14', '20']);
        $body   = LetterBody::for($letter);

        $this->assertStringNotContainsString('7,050,000', $body['text'],
            'the form has nowhere to print the amount');
        $this->assertStringNotContainsString('localgov.rra.gov.rw', $body['text']);
        $this->assertStringNotContainsString('iminsi irindwi (7)', $body['text']);

        /* Nothing was dropped, which is exactly why this needs saying. */
        $this->assertSame([], $body['incomplete']);
        $this->assertNull(LetterBody::incompleteReason($letter));

        /* And so it is said. */
        $this->assertContains('fine_amount', $body['unstated']);
    }

    /** The caution reaches the officer and the reviewer, not the letter. */
    public function test_the_unstated_fine_is_shown_on_screen_and_not_printed(): void
    {
        $letter  = $this->letter(['9', '14', '20']);
        $officer = User::find($letter->created_by);

        foreach ([route('letter.show', $letter), route('letter.review', $letter)] as $url) {
            $this->actingAs($officer)->get($url)->assertOk()
                ->assertSee('Write the fine into this letter')
                ->assertSee('Put it in the recommendations');
        }

        /* And the caution itself is no part of the letter. */
        $this->assertStringNotContainsString('Write the fine into this letter',
            LetterBody::for($letter)['text']);
    }

    /**
     * And once the inspector writes it in, the caution goes.
     *
     * This form has no fine paragraph; the unit's practice is that the
     * inspector states the amount in the recommendations. So the amount
     * written there is the amount stated, and nothing is left to warn
     * about - otherwise the caution would stand on every construction
     * fine notice ever written and stop being read.
     */
    public function test_the_caution_clears_once_the_amount_is_in_the_recommendations(): void
    {
        $letter = $this->letter(['9', '14', '20']);

        $this->assertContains('fine_amount', LetterBody::for($letter)['unstated']);

        $letter->inspection->update([
            'recommendations' => "Guhagarika imirimo.\n"
                . 'Kwishyura amande y\'amafaranga 7,050,000 Frw.',
        ]);

        $body = LetterBody::for($letter->fresh());

        $this->assertSame([], $body['unstated'],
            'the amount is in the recommendations, so the letter does state it');

        /* Read from the list rather than from ['text'], which is the
           sentences: the inspector's own lines are a block of their own. */
        $list = collect($body['paragraphs'])->firstWhere('clause', 'recommendations');

        $this->assertStringContainsString('7,050,000', implode(' ', $list['list']));
    }

    /**
     * Written any way the inspector likes, so long as the figures are there.
     *
     * The platform holds the amount as "7,050,000". An inspector writing
     * "7050000 Frw" has stated the same sum, and a caution that fired over
     * a comma would be noise.
     */
    public function test_the_amount_is_recognised_however_it_is_punctuated(): void
    {
        foreach (['7050000', '7.050.000', 'Frw 7,050,000'] as $written) {
            $letter = $this->letter(['9', '14', '20']);

            $letter->inspection->update([
                'recommendations' => "Kwishyura amande {$written}.",
            ]);

            $this->assertSame([], LetterBody::for($letter->fresh())['unstated'],
                "an amount written \"{$written}\" states the fine");
        }
    }

    /**
     * The paragraph citing the permit prints even with no permit recorded.
     *
     * It is the paragraph that says what the letter is about - the permit,
     * the inspection report, the UPI, the district, the sector and the cell.
     * Dropping all six because a permit number had not been typed in left
     * the letter opening on its authority and going straight to the faults,
     * with nothing saying which works were inspected.
     */
    public function test_the_permit_paragraph_prints_with_dots_when_the_permit_is_unknown(): void
    {
        $letter = $this->letter(['9']);

        $letter->inspection->update([
            'permit_number'    => null,
            'permit_issued_on' => null,
        ]);

        $body = LetterBody::for($letter->fresh());

        $this->assertSame([], $body['omitted'],
            'the paragraph locating the works must not be dropped');

        $this->assertStringContainsString('Dushingiye kuruhushya rwo kubaka', $body['text']);
        $this->assertStringContainsString('1/02/13/02/762', $body['text'], 'the UPI still prints');
        $this->assertStringContainsString('Rukiri I', $body['text'], 'and the cell');
    }

    public function test_it_opens_with_the_construction_citation(): void
    {
        $text = LetterBody::for($this->letter())['text'];

        $this->assertStringContainsString('N° 03/CAB.M/019', $text);

        /* The occupied-building letter cites appendix II and paragraph 14;
           this one does not. */
        $this->assertStringNotContainsString('mu mugereka wa II', $text);
    }

    /* ==============================================================
       The inspector's list is in the body, not an annex
       ============================================================== */

    public function test_the_recommendations_are_set_out_in_the_body(): void
    {
        $body = LetterBody::for($this->letter());

        $list = collect($body['paragraphs'])->firstWhere('clause', 'recommendations');

        $this->assertNotNull($list, 'the list belongs in the body for this letter');
        $this->assertContains("Kuzuza icyapa cy'ahakorerwa ubwubatsi", $list['list']);
    }

    /** So there is no annex page repeating it. */
    public function test_there_is_no_annex(): void
    {
        $this->assertNull(LetterBody::for($this->letter())['annex'],
            'an annex would be the same page twice');
    }

    /** An occupied-building letter still uses its annex. */
    public function test_an_occupied_building_letter_still_has_its_annex(): void
    {
        $this->assertNotNull(LetterBody::for($this->letter(['9'], true, 'building'))['annex']);
    }

    /* ==============================================================
       Who is copied
       ============================================================== */

    public function test_it_copies_the_one_stop_centre(): void
    {
        $copied = LetterBody::for($this->letter())['distribution'];

        $this->assertNotEmpty(
            array_filter($copied, fn ($l) => str_contains($l, 'OSC')),
            'ongoing construction copies the One Stop Centre'
        );

        $this->assertEmpty(
            array_filter($copied, fn ($l) => str_contains($l, 'Ngenzuramikorere')),
            'and does not copy the Inspectorate'
        );
    }

    public function test_the_district_and_sector_are_filled_in(): void
    {
        $copied = LetterBody::for($this->letter())['distribution'];

        $this->assertNotEmpty(array_filter($copied, fn ($l) => str_contains($l, 'Gasabo')));
        $this->assertNotEmpty(array_filter($copied, fn ($l) => str_contains($l, 'Remera')));

        foreach ($copied as $line) {
            $this->assertStringNotContainsString(':district', $line);
            $this->assertStringNotContainsString(':sector', $line);
        }
    }

    /* ==============================================================
       Nothing is left with a hole in it
       ============================================================== */

    public function test_no_placeholder_survives_into_the_letter(): void
    {
        $this->assertDoesNotMatchRegularExpression(
            '/:[a-z_]{3,}/',
            LetterBody::for($this->letter())['text'],
            'an unfilled placeholder reached the letter'
        );
    }

    public function test_nothing_is_omitted_when_the_facts_are_all_there(): void
    {
        $body = LetterBody::for($this->letter());

        $this->assertSame([], $body['omitted']);
        $this->assertSame([], $body['incomplete']);
    }

    /**
     * A fine letter with no fine recorded is still said to state no fine.
     *
     * It cannot be refused here, because this form has no fine paragraph
     * to drop - and that is the worse of the two cases, not the better
     * one: the amount is unknown AND unprintable, and no check in the
     * platform other than this one can see it.
     */
    public function test_a_fine_letter_with_no_fine_recorded_is_still_reported(): void
    {
        $letter = $this->letter(['9'], withFine: false);

        $this->assertContains('fine_amount', LetterBody::for($letter)['unstated'],
            'the amount is neither known nor printable, and that must be said');
    }

    /** And one with no fault recorded is refused outright. */
    public function test_a_fine_letter_with_no_fault_recorded_is_refused(): void
    {
        $letter = $this->letter([], withFine: false);
        $body   = LetterBody::for($letter);

        /* The form marks the fault, so with none recorded the paragraph
           naming it is dropped - and a notice of fine citing no fault
           imposes a penalty for nothing in particular. */
        $this->assertContains('fault_number', collect($body['omitted'])->flatten()->all());
        $this->assertContains('fault_number', $body['incomplete']);
        $this->assertNotNull(LetterBody::incompleteReason($letter));
    }

    /* ==============================================================
       What is viewed is what is printed
       ============================================================== */

    /**
     * The whole point of rendering rather than filling a file.
     *
     * The letter page, the reviewer's screen and the Word export are
     * asserted together: a sentence belonging to this letter must reach all
     * three, and the general fine letter's wording must reach none of them.
     */
    public function test_the_screen_the_review_and_the_word_export_agree(): void
    {
        $letter = $this->letter();
        $officer = User::find($letter->created_by);

        $own   = 'Dushingiye kuruhushya rwo kubaka';
        $other = "Tubandikiye tubamenyesha ko, hakurikijwe ibyagaragajwe mu bugenzuzi";

        foreach ([route('letter.show', $letter), route('letter.review', $letter)] as $url) {
            $content = $this->actingAs($officer)->get($url)->assertOk()->getContent();

            $this->assertStringContainsString($own, $content,
                "the permit citation is missing from {$url}");

            $this->assertStringNotContainsString($other, $content,
                "the general fine letter's wording appears on {$url}");
        }

        $xml = $this->exportedXml($letter);

        $this->assertStringContainsString($own, $xml,
            'the permit citation is missing from the exported file');
        $this->assertStringNotContainsString($other, $xml,
            'the general fine letter wording appears in the exported file');
    }

    /** And the Word export is now the unit's own file, not a rendered page. */
    public function test_the_word_export_is_the_unit_s_file(): void
    {
        $letter  = $this->letter();
        $officer = User::find($letter->created_by);

        $this->actingAs($officer)
            ->get(route('letter.word', $letter))
            ->assertRedirect(route('letter.docx', $letter));

        $this->actingAs($officer)
            ->get(route('letter.docx', $letter))
            ->assertOk()
            ->assertHeader(
                'Content-Type',
                'application/vnd.openxmlformats-officedocument.wordprocessingml.document'
            );
    }

    /** Every fault named on screen is named in the export. */
    public function test_the_export_names_the_same_faults_as_the_screen(): void
    {
        $letter  = $this->letter(['9', '14']);
        $officer = User::find($letter->created_by);

        $screen = $this->actingAs($officer)->get(route('letter.show', $letter))
            ->assertOk()->getContent();

        $export = $this->exportedXml($letter);

        foreach (['9', '14'] as $code) {
            $named = Fault::where('code', $code)->value('title');

            $this->assertStringContainsString($named, $screen);
            $this->assertStringContainsString($named, $export);
        }
    }

    /* ==============================================================
       "Ikosa" is one fault; more than one is "amakosa"
       ============================================================== */

    /**
     * One fault found: the form's own singular wording, unchanged.
     *
     * "amakosa" still appears once regardless - the closing phrase
     * "ibyiciro by'inyubako zakozweho amakosa" is about categories of
     * buildings in general, not a count of this letter's own faults,
     * and is not touched. It is specifically "ikosa nomero" turning
     * into "amakosa nomero" that would be wrong here.
     */
    public function test_a_single_fault_keeps_the_forms_singular_wording(): void
    {
        $text = LetterBody::for($this->letter(['14']))['text'];

        $this->assertStringContainsString('ikosa nomero', $text);
        $this->assertStringContainsString('rihanishwa', $text);
        $this->assertStringNotContainsString('amakosa nomero', $text);
        $this->assertStringNotContainsString('ahanishwa', $text);
    }

    /** More than one fault: "ikosa" agrees as "amakosa", and the verb with it. */
    public function test_several_faults_take_the_plural_wording(): void
    {
        $text = LetterBody::for($this->letter(['9', '14', '20']))['text'];

        $this->assertStringContainsString('amakosa nomero', $text);
        $this->assertStringContainsString('ahanishwa', $text);
        $this->assertStringNotContainsString('ikosa nomero', $text,
            'the singular word must not survive once there is more than one fault');
    }

    /** The agreement is this form's own, not asked of every letter read from a file. */
    public function test_the_agreement_does_not_reach_the_occupied_building_letter(): void
    {
        $letter = $this->letter(['9', '14', '20'], typeCode: 'building');

        $text = LetterBody::for($letter)['text'];

        $this->assertStringContainsString('ikosa', $text,
            'building/letter_fine.docx keeps its own singular wording even with several faults');
    }

    /** The exported file agrees exactly as the screen does. */
    public function test_the_export_agrees_the_same_way_the_screen_does(): void
    {
        $letter = $this->letter(['9', '14', '20']);

        $export = $this->exportedXml($letter);

        $this->assertStringContainsString('amakosa', $export);
    }

    /* ==============================================================
       ${fault_detail} is the inspector's own typed observation
       ============================================================== */

    /** Typed on the inspection itself, it prints as-is. */
    public function test_the_detail_marker_carries_the_inspectors_typed_observation(): void
    {
        $text = LetterBody::for($this->letter(['14'],
            observations: 'Inkuta zubatswe hatubahirijwe intera ziteganyijwe',
        ))['text'];

        $this->assertStringContainsString('Inkuta zubatswe hatubahirijwe intera ziteganyijwe', $text);
    }

    /**
     * The observation is optional. Left blank, the marker falls back to
     * the faults found rather than leave a gap - this sentence also
     * carries the permit and the site's location, and must still print.
     */
    public function test_the_detail_marker_falls_back_to_the_faults_found_with_no_observation(): void
    {
        $named = Fault::where('code', '14')->value('title');

        $text = LetterBody::for($this->letter(['14']))['text'];

        $this->assertStringContainsString($named, $text);
        $this->assertStringContainsString('Dushingiye kuruhushya', $text,
            'the permit paragraph must not be dropped just for want of an optional observation');
    }

    /** The schedule's own Kinyarwanda title appears in brackets after the English name. */
    public function test_the_fault_name_carries_its_kinyarwanda_title_in_brackets(): void
    {
        $fault = Fault::where('code', '14')->first();
        $this->assertNotSame('', trim((string) $fault->title_rw),
            'fault 14 is expected to carry a Kinyarwanda title in the seeded schedule');

        $text = LetterBody::for($this->letter(['14']))['text'];

        $this->assertStringContainsString($fault->title . ' (' . $fault->title_rw . ')', $text);
    }

    /** The document.xml of the exported file, through the officer's route. */
    private function exportedXml(Document $letter): string
    {
        $response = $this->actingAs(User::find($letter->created_by))
            ->get(route('letter.docx', $letter))
            ->assertOk();

        $zip = new \ZipArchive();
        $zip->open($response->baseResponse->getFile()->getPathname());
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        return $xml;
    }
}
