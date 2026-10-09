<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\Fine;
use App\Models\Inspection;
use App\Models\User;
use App\Services\LetterBody;
use App\Services\LetterFile;
use App\Services\LetterTemplates;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\FaultScheduleSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PhpOffice\PhpWord\IOFactory;
use PhpOffice\PhpWord\PhpWord;
use Tests\TestCase;

/**
 * The letter has a file, and the file is kept.
 *
 * A letter used to be data alone. The Word file was built from the body
 * and the facts on every download, served, and deleted - which is enough
 * to print with and no use for anything else. There was nothing on disk
 * to open, and no way at all to accept a letter the unit had written in
 * Word for a case the approved forms do not cover.
 *
 * So a letter now has a file, under storage/app/private/letters/{id}/, and
 * it comes into being one of three ways: filled from the approved form,
 * written out from the clauses where no form exists, or imported.
 *
 * The rules these tests hold to:
 *
 *   a derived file is rebuilt the moment anything it derives from changes,
 *   so a held file is never a stale copy of a letter since edited - the
 *   one fault that keeping a file could introduce
 *
 *   an imported file is never rebuilt and never overwritten, because it is
 *   not derived from anything. That is the point of it
 *
 *   an imported letter reads on screen as the file reads, not as the
 *   clauses would have read. A reviewer approves the letter that will be
 *   served, which is the rule this whole codebase is built on
 *
 *   an import does not shorten the approval chain, and the reviewers are
 *   told whose wording they are reading and why
 */
class LetterFileTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);

        /* The fault schedule, so a notice of fine can record the fault it
           penalises. Without one the fault paragraph is dropped and the
           letter is incomplete for a reason that has nothing to do with
           what these tests are about. */
        $this->seed(FaultScheduleSeeder::class);

        Storage::fake('public');

        /* The letters' own files are written to the local disk. Faked so a
           test run leaves nothing behind in storage/app/private. The
           approved forms are read from storage/app/templates by path and
           are untouched by this. */
        Storage::fake('local');
    }

    /* ==============================================================
       The file is kept
       ============================================================== */

    /** A letter with an approved form is held as a filled .docx. */
    public function test_a_letter_with_an_approved_form_is_held_as_a_docx(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        LetterFile::ensure($letter);

        $letter->refresh();

        $this->assertSame(LetterFile::TEMPLATE, $letter->letter_origin);
        $this->assertSame('letters/' . $letter->id . '/letter.docx', $letter->letter_file_path);
        $this->assertSame('petrol/letter_no_fine.docx', $letter->letter_source_template);

        Storage::disk('local')->assertExists($letter->letter_file_path);

        $this->assertNotNull(LetterFile::path($letter));
        $this->assertSame(
            hash('sha256', (string) file_get_contents(LetterFile::path($letter))),
            $letter->letter_file_hash,
            'the digest recorded must be the digest of the file held'
        );
    }

    /**
     * A reference carries slashes - "435/07.01.14/26" is the registry's
     * own format - and a download's filename cannot: Symfony refuses any
     * filename holding a "/" or a "\", so a letter once referenced could
     * not be downloaded at all. See LetterFile::downloadName().
     */
    public function test_a_reference_with_slashes_does_not_break_the_download(): void
    {
        $letter = $this->letter('enforcement', 'petrol');
        $letter->forceFill(['reference_number' => '435/07.01.14/26'])->save();

        $name = LetterFile::downloadName($letter);

        $this->assertStringNotContainsString('/', $name);
        $this->assertStringNotContainsString('\\', $name);

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.docx', $letter))
            ->assertOk();
    }

    /** A letter with no approved form is held as the platform's own Word. */
    public function test_a_letter_with_no_approved_form_is_held_too(): void
    {
        $letter = $this->letter('enforcement', 'waste_water');

        LetterFile::ensure($letter);

        $letter->refresh();

        $this->assertSame(LetterFile::RENDERED, $letter->letter_origin);
        $this->assertSame('letters/' . $letter->id . '/letter.doc', $letter->letter_file_path);
        $this->assertNull($letter->letter_source_template);

        Storage::disk('local')->assertExists($letter->letter_file_path);
    }

    /** The download serves the held file rather than building a new one. */
    public function test_the_download_serves_the_held_file(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $first = $this->download($letter);

        $letter->refresh();
        $digest = $letter->letter_file_hash;

        /* The direct claim. Comparing write times would not settle it:
           two downloads a moment apart write the same stamp and the same
           bytes whether the file was reused or rebuilt. */
        $this->assertFalse(LetterFile::isStale($letter),
            'an unchanged letter must not have its file written again');

        $second = $this->download($letter);

        $letter->refresh();

        $this->assertSame($digest, $letter->letter_file_hash);
        $this->assertSame($first, $second, 'the same bytes must be served both times');
    }

    /* ==============================================================
       A derived file follows the letter
       ============================================================== */

    /**
     * The fault that keeping a file could introduce, and does not.
     *
     * An officer edits the wording and downloads. If the held file were
     * served as it stood, the premises would receive the wording from
     * before the edit - a letter nobody read and nobody approved.
     */
    public function test_editing_the_letter_rewrites_the_held_file(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $before = $this->download($letter);

        $this->edit($letter, 'Igika cyanjye bwite kuri (${premises}).');

        $letter->refresh();

        $this->assertTrue(LetterFile::isStale($letter),
            'an edited letter must not go on being served from the old file');

        $after = $this->download($letter);

        $this->assertNotSame($before, $after, 'the file must carry the edited wording');
        $this->assertStringContainsString('Igika cyanjye bwite', $this->textOf($letter));
    }

    /**
     * And a replaced approved form does the same.
     *
     * An administrator who replaces a form changes every letter not yet
     * issued that was filled from it. No timestamp on the letter could
     * notice that, which is why staleness is asked of the content.
     */
    public function test_replacing_the_approved_form_rewrites_the_held_file(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $this->download($letter);
        $letter->refresh();

        $this->assertFalse(LetterFile::isStale($letter));

        /* As though the file on disk were a different one. */
        $letter->forceFill(['letter_source_hash' => str_repeat('0', 64)])->saveQuietly();

        $this->assertTrue(LetterFile::isStale($letter->fresh()));
    }

    /** An edit in the same second as the last write is still an edit. */
    public function test_staleness_does_not_depend_on_the_clock(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        LetterFile::ensure($letter);
        $letter->refresh();

        /* Both stamps identical - the case a timestamp comparison gets
           wrong in one direction or the other. */
        $letter->forceFill([
            'letter_file_at' => $letter->updated_at,
            'letter_body'    => 'Umwandiko mushya wanjye.',
        ])->saveQuietly();

        $this->assertTrue(LetterFile::isStale($letter->fresh()),
            'the edit must be noticed even though no time has passed');
    }

    /* ==============================================================
       The unit's own forms, as they were written
       ============================================================== */

    /**
     * The building fine notice fills, markers and all.
     *
     * This form was unusable and a building fine notice was written from
     * the clauses instead - a different letter from the one the unit
     * approved. Three defects in the file, all repaired as it is read and
     * none of them written back to it:
     *
     *   its salutation was typed out - "Madam/Bwana," - rather than
     *   marked, so the body could not be found at all
     *
     *   two of its markers are in plain braces, {ownername} and
     *   {Buildingcategory}, which fill nothing
     *
     *   its marker names are its own: ${inspectiondate}, ${faultnumber},
     *   ${fineamount}, ${money_wordsi}
     */
    public function test_the_building_fine_notice_fills_from_the_unit_s_own_form(): void
    {
        $letter = $this->fineLetter();

        $this->assertSame('building/letter_fine.docx',
            LetterTemplates::fileForLetter($letter));

        $text = $this->textOf($letter, LetterFile::ensure($letter));

        /* Nothing left showing. The plain braces are included, because
           those are the ones that used to print as "{ownername}". */
        $this->assertDoesNotMatchRegularExpression('/\$\{[^}]{0,40}\}/', $text,
            'a marker reached the letter');
        $this->assertStringNotContainsString('{ownername}', $text);
        $this->assertStringNotContainsString('{Buildingcategory}', $text);

        /* The facts the form asks for, under its own spellings. */
        $this->assertStringContainsString('MURERWA ANNET', $text, 'the owner');
        $this->assertStringContainsString('20/09/2026', $text, 'the inspection date');
        $this->assertStringContainsString('500,000', $text, 'the fine in figures');
        $this->assertStringContainsString('ibihumbi magana atanu', $text, 'the fine in words');

        /* And the paragraph that makes it a notice of fine at all. */
        $this->assertStringContainsString('https://localgov.rra.gov.rw/', $text);
        $this->assertStringContainsString('iminsi irindwi (7)', $text);
    }

    /**
     * The salutation is a word, and carries no punctuation of its own.
     *
     * It used to be configured as "Bwana/Madamu;" - correct on the line
     * above the body and wrong everywhere else. The forms also use
     * ${salutation} in the address block, so an envelope line came out as
     * "Bwana/Madamu; MURERWA ANNET", and a form writing "${salutation};"
     * printed the semicolon twice. The unit asked for it gone.
     */
    public function test_the_salutation_carries_no_punctuation(): void
    {
        $text = $this->textOf(
            $letter = $this->fineLetter(),
            LetterFile::ensure($letter)
        );

        $this->assertStringContainsString('Bwana/Madamu', $text);
        $this->assertStringNotContainsString('Bwana/Madamu;', $text,
            'the salutation must print without a semicolon');
    }

    /**
     * The inspector's list breaks as lines, not as visible XML.
     *
     * Where a form sets the list out in the body rather than in an annex,
     * the lines were escaped twice over and the letter printed
     * "TO STOP ACTIVITIES&lt;/w:t&gt;&lt;w:br/&gt;" to the premises.
     */
    public function test_the_inspector_s_list_does_not_print_as_markup(): void
    {
        $letter = $this->fineLetter();

        $path = LetterFile::ensure($letter);

        $zip = new \ZipArchive();
        $zip->open($path);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        $this->assertStringNotContainsString('&lt;/w:t&gt;', $xml,
            'a run break was escaped into visible text');
        $this->assertStringNotContainsString('&lt;w:br/&gt;', $xml);
    }

    /**
     * The construction fine notice is the unit's file, and the gap in it
     * is said out loud.
     *
     * The unit asked for this form to be used. It has nowhere to print the
     * fine: no amount, no payment through the RRA portal, no seven-day
     * deadline. Nothing is dropped and nothing refuses - the one failure
     * 'requires_markers' cannot see, because it catches a paragraph
     * dropped for want of a fact and not a fact the form never mentions.
     *
     * So the officer and every reviewer are told, on the screen they sign
     * from, that this notice of fine does not state a fine.
     */
    public function test_the_construction_fine_notice_says_it_does_not_state_the_fine(): void
    {
        $this->assertSame('construction/letter_fine.docx',
            LetterTemplates::fileFor('construction', 'fine'),
            'the unit asked for their own form to be used');

        $letter = $this->fineLetter('construction');

        $body = LetterBody::for($letter);

        /* The amount is known - it is recorded against the inspection. */
        $this->assertNotSame('', $body['text']);
        $this->assertNull(LetterBody::incompleteReason($letter),
            'nothing is dropped, which is exactly why this needs saying');

        /* And it is nowhere in the letter. */
        $this->assertContains('fine_amount', $body['unstated']);
        $this->assertStringNotContainsString('500,000', $body['text']);

        /* Said on the letter page and on the review page both. */
        foreach ([route('letter.show', $letter), route('letter.review', $letter)] as $url) {
            $this->actingAs($this->officerFor($letter))
                ->get($url)
                ->assertOk()
                ->assertSee('Write the fine into this letter')
                ->assertSee('Put it in the recommendations');
        }
    }

    /**
     * And a form that does state the fine is not accused of hiding it.
     *
     * The petrol-station and building fine notices both print the amount,
     * so neither may raise the caution - otherwise it becomes noise and
     * stops being read, which is the usual way a warning like this dies.
     */
    public function test_a_form_that_states_the_fine_raises_no_such_caution(): void
    {
        foreach (['petrol', 'building'] as $typeCode) {
            $body = LetterBody::for($this->fineLetter($typeCode));

            $this->assertSame([], $body['unstated'],
                "{$typeCode} prints the fine and must not be said to omit it");
        }
    }

    /* ==============================================================
       What is read is what is exported, for every form there is
       ============================================================== */

    /**
     * Every approved form, swept: the screen and the file say the same.
     *
     * Not one form but all of them, found from the register rather than
     * listed here, so a form added tomorrow is held to this without anyone
     * remembering to add it. The forms differ in ways that have each broken
     * this at least once - one puts the inspector's list in the body and the
     * rest in an annex, one opens its body with a blank line, one types its
     * salutation out, two spell their markers differently - and the one
     * thing they must all do is print the letter that was read.
     *
     * @dataProvider approvedForms
     */
    public function test_the_screen_and_the_file_agree_on_every_approved_form(
        string $typeCode, string $letterType
    ): void {
        $letter = $this->letterFor($typeCode, $letterType);

        $screen = $this->screenBody($letter);

        $this->assertNotEmpty($screen,
            "{$typeCode}/{$letterType} produced an empty letter");

        $this->assertSame($screen, $this->exportedBody($letter),
            "{$typeCode}/{$letterType}: the letter read on screen is not the letter that prints");
    }

    /**
     * And an edit reaches both, on every form.
     *
     * The officer's wording is the letter from the moment it is saved. The
     * screen must show it, the file must carry it, and the two must still
     * be the same - which is the whole reason the body is one thing rather
     * than a form's copy and a screen's copy kept in step by hand.
     *
     * @dataProvider approvedForms
     */
    public function test_an_edit_reaches_the_screen_and_the_file_on_every_approved_form(
        string $typeCode, string $letterType
    ): void {
        $letter = $this->letterFor($typeCode, $letterType);

        $own = 'Umwandiko wacu bwite kuri ${premises}, igika cya mbere.';

        $this->edit($letter, $own . "\n\nIgika cya kabiri.");

        $letter = $letter->fresh();

        $expected = [
            'Umwandiko wacu bwite kuri ' . $letter->inspection->entity->name . ', igika cya mbere.',
            'Igika cya kabiri.',
        ];

        $this->assertSame($expected, $this->screenBody($letter),
            "{$typeCode}/{$letterType}: the edit is not what the screen shows");

        $this->assertSame($expected, $this->exportedBody($letter),
            "{$typeCode}/{$letterType}: the edit is not what the file carries");
    }

    /**
     * Every (inspection type, letter type) the register names a form for.
     *
     * Read from the config file directly rather than through config(): a
     * data provider runs before the application is booted, so there is no
     * container to resolve the helper against.
     */
    public static function approvedForms(): array
    {
        $cfg = require dirname(__DIR__, 2) . '/config/letters.php';

        $out = [];

        foreach ($cfg['templates'] ?? [] as $typeCode => $letters) {
            foreach ($letters as $letterType => $file) {
                if ($file !== null && $file !== '') {
                    $out["{$typeCode}/{$letterType}"] = [$typeCode, $letterType];
                }
            }
        }

        return $out;
    }

    /* ==============================================================
       How the exported letter is laid out
       ============================================================== */

    /**
     * The body no longer runs together, and is one size throughout.
     *
     * The forms space their paragraphs with empty paragraphs between them.
     * Those sit inside the body slot, so they are removed with the rest of
     * it and the clones that replace them carried no spacing - every
     * paragraph of an exported letter ran straight into the next.
     *
     * @dataProvider approvedForms
     */
    public function test_the_exported_letter_is_spaced_and_sized_as_configured(
        string $typeCode, string $letterType
    ): void {
        $letter = $this->letterFor($typeCode, $letterType);

        $xp = $this->exportedXml($letter);

        $after = (int) round(config('letters.word.space_after') * 20);
        $line  = (int) round(config('letters.word.line_spacing') * 240);
        $half  = (int) round(config('letters.word.font_size') * 2);

        $spaced = 0;

        foreach ($xp->query('/w:document/w:body/w:p') as $p) {
            $spacing = $xp->query('./w:pPr/w:spacing', $p)->item(0);

            if ($spacing === null || $spacing->getAttribute('w:after') !== (string) $after) {
                continue;
            }

            $spaced++;

            $this->assertSame((string) $line, $spacing->getAttribute('w:line'),
                "{$typeCode}/{$letterType}: body paragraphs must carry the configured line spacing");
        }

        $this->assertGreaterThan(0, $spaced,
            "{$typeCode}/{$letterType}: no body paragraph carries any spacing");

        /* And nothing is left at another size. */
        foreach ($xp->query('//w:sz | //w:szCs') as $sz) {
            $this->assertSame((string) $half, $sz->getAttribute('w:val'),
                "{$typeCode}/{$letterType}: a run is not at the configured size");
        }
    }

    /**
     * And the inspector's list is set left while the prose stays justified.
     *
     * Taken on the ongoing-construction notice, the one form that sets the
     * list out in the body rather than in an annex - so it is the only one
     * where the two alignments appear in the same body.
     */
    public function test_the_inspector_s_list_is_set_left_and_the_prose_justified(): void
    {
        $letter = $this->letterFor('construction', 'fine');

        $xp = $this->exportedXml($letter);

        $alignments = [];

        foreach ($xp->query('/w:document/w:body/w:p') as $p) {
            $spacing = $xp->query('./w:pPr/w:spacing', $p)->item(0);
            $jc      = $xp->query('./w:pPr/w:jc', $p)->item(0);

            /* The paragraphs the platform wrote carry the spacing it set;
               the stationery around them does not. */
            if ($spacing === null || $jc === null) {
                continue;
            }

            $list = $xp->query('.//w:br', $p)->length > 0;

            $alignments[$list ? 'list' : 'prose'][] = $jc->getAttribute('w:val');
        }

        $this->assertNotEmpty($alignments['list'] ?? [], 'the list paragraph was not found');
        $this->assertNotEmpty($alignments['prose'] ?? [], 'no prose paragraph was found');

        $this->assertSame(
            [config('letters.word.list_alignment')],
            array_unique($alignments['list']),
            'the inspector\'s list must be set left'
        );

        $this->assertSame(
            [config('letters.word.text_alignment')],
            array_unique($alignments['prose']),
            'the prose must stay justified'
        );
    }

    /** The HTML-Word export follows the same size. */
    public function test_the_rendered_export_follows_the_configured_size(): void
    {
        $letter = $this->letter('enforcement', 'waste_water');

        $this->importInto($letter, ['Igika cyanjye.']);
        LetterFile::discard($letter->fresh());

        /* A type with no form renders rather than filling, and that path
           reads the same configured size. */
        $html = view('letter.word', [
            'letter' => $letter->fresh(),
            'body'   => LetterBody::for($letter->fresh()),
        ])->render();

        $this->assertStringContainsString(
            'font-size: ' . config('letters.word.font_size') . 'pt',
            $html
        );

        $this->assertStringContainsString('text-align: left', $html,
            "the inspector's list is set left here too");
    }

    /* ==============================================================
       Importing
       ============================================================== */

    /** An imported file becomes the letter. */
    public function test_an_imported_file_becomes_the_letter(): void
    {
        $letter = $this->letter('enforcement', 'waste_water');

        $this->importInto($letter, ['Igika cya mbere.', 'Igika cya kabiri.'])
            ->assertRedirect(route('letter.show', $letter));

        $letter->refresh();

        $this->assertSame(LetterFile::IMPORTED, $letter->letter_origin);
        $this->assertTrue(LetterFile::isImported($letter));
        $this->assertSame('ibaruwa-yacu.docx', $letter->letter_import_name);
        $this->assertSame('The approved forms do not cover this case.',
            $letter->letter_import_reason);
        $this->assertSame($letter->inspection->inspector_id, $letter->letter_imported_by);

        Storage::disk('local')->assertExists($letter->letter_file_path);
    }

    /** It is served as it stands, and it is what downloads. */
    public function test_the_download_serves_the_imported_file(): void
    {
        $letter = $this->letter('enforcement', 'waste_water');

        $this->importInto($letter, ['Igika cya mbere.']);

        $letter->refresh();

        $served = $this->download($letter);

        $this->assertSame(
            (string) Storage::disk('local')->get($letter->letter_file_path),
            $served,
            'what downloads must be the file that was imported'
        );
    }

    /**
     * A letter on City stationery and an imported letter both have a file,
     * so the Word button sends an officer to it either way.
     */
    public function test_the_word_route_sends_an_imported_letter_to_its_file(): void
    {
        $letter = $this->letter('enforcement', 'waste_water');

        /* Unimported, this type has no approved wording at all, so there
           is no letter to download: it is pending and the route refuses. */
        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.word', $letter))
            ->assertStatus(422);

        $this->importInto($letter, ['Igika cya mbere.']);

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.word', $letter))
            ->assertRedirect(route('letter.docx', $letter));
    }

    /** Nothing rebuilds it. That is the point of importing. */
    public function test_an_imported_letter_is_never_regenerated(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $this->importInto($letter, ['Igika cyanjye.']);

        $letter->refresh();
        $held = (string) Storage::disk('local')->get($letter->letter_file_path);

        $this->assertFalse(LetterFile::isStale($letter));

        /* An edit to the body, and the approved form still sitting there:
           neither may touch the imported file. */
        $this->edit($letter, 'Umwandiko utandukanye rwose.');

        $letter->refresh();

        $this->assertFalse(LetterFile::isStale($letter));
        $this->assertSame(LetterFile::IMPORTED, $letter->letter_origin);
        $this->assertSame($held, (string) Storage::disk('local')->get($letter->letter_file_path));
    }

    /** Giving it up returns the letter to the wording the platform writes. */
    public function test_an_import_can_be_given_up(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $this->importInto($letter, ['Igika cyanjye.']);

        $letter->refresh();
        $path = $letter->letter_file_path;

        $this->actingAs($this->officerFor($letter))
            ->delete(route('letter.import.discard', $letter))
            ->assertRedirect(route('letter.show', $letter));

        $letter->refresh();

        Storage::disk('local')->assertMissing($path);

        $this->assertNull($letter->letter_origin);
        $this->assertNull($letter->letter_file_path);
        $this->assertNull($letter->letter_import_name);
        $this->assertNull($letter->letter_import_reason);
        $this->assertFalse(LetterFile::isImported($letter));

        /* And it is the approved form's letter again. */
        LetterFile::ensure($letter);

        $this->assertSame(LetterFile::TEMPLATE, $letter->fresh()->letter_origin);
    }

    /**
     * An import whose file has gone is said so, in words.
     *
     * There is nothing to rebuild it from - that is what importing means -
     * so the officer has to import it again, and the refusal says that
     * rather than failing on a path of null.
     */
    public function test_an_import_whose_file_has_gone_refuses_with_a_reason(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $this->importInto($letter, ['Igika cyanjye.']);

        $letter->refresh();

        Storage::disk('local')->delete($letter->letter_file_path);

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.docx', $letter))
            ->assertStatus(422)
            ->assertSee('import it again', false);
    }

    /**
     * A letter that moves onto City stationery leaves nothing behind.
     *
     * A type with no approved form is held as the platform's own .doc. The
     * day the unit supplies a form, the same letter is held as a filled
     * .docx - and the .doc it came from must go, or there are two letters
     * on disk under one id and no saying which is the letter.
     */
    public function test_a_letter_that_gains_a_form_drops_the_file_it_had(): void
    {
        $letter = $this->letter('enforcement', 'waste_water');

        LetterFile::ensure($letter);
        $letter->refresh();

        $was = $letter->letter_file_path;
        $this->assertSame(LetterFile::RENDERED, $letter->letter_origin);

        /* As though the unit had just supplied the form. */
        config(['letters.templates.waste_water.enforcement' => 'petrol/letter_no_fine.docx']);

        $this->assertTrue(LetterFile::isStale($letter));

        LetterFile::ensure($letter);
        $letter->refresh();

        $this->assertSame(LetterFile::TEMPLATE, $letter->letter_origin);
        $this->assertNotSame($was, $letter->letter_file_path);

        Storage::disk('local')->assertMissing($was);
        Storage::disk('local')->assertExists($letter->letter_file_path);
    }

    /* ==============================================================
       An imported letter reads as the file reads
       ============================================================== */

    /**
     * The test this feature most needed.
     *
     * The screen assembles a letter from the clauses. An imported letter
     * was not assembled from anything, so showing that assembly would put
     * one letter on the screen and send another to the premises - which is
     * the exact fault this codebase removed from the closure notices, and
     * the one an import is most likely to bring back.
     */
    public function test_the_screen_shows_an_imported_letter_as_the_file_reads(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        /* Wording that could not have come from any clause. */
        $own = 'Ibi ni umwandiko wacu bwite utari mu mabwiriza.';

        $this->importInto($letter, [$own]);

        $letter->refresh();

        /* What the platform would have written instead, had it assembled
           this letter - and must therefore not show. */
        $assembled = LetterBody::for($letter)['text'];
        $this->assertStringContainsString('Dushingiye', $assembled,
            'the clause assembly is the thing that must not be shown');

        foreach ([route('letter.show', $letter), route('letter.review', $letter)] as $url) {
            $screen = $this->actingAs($this->officerFor($letter))
                ->get($url)->assertOk()->getContent();

            $this->assertStringContainsString($own, $screen,
                "the imported wording is missing from {$url}");

            $this->assertStringNotContainsString('Dushingiye ku Iteka rya Minisitiri', $screen,
                "the clause wording is shown instead of the imported letter on {$url}");
        }
    }

    /** And the reviewers are told whose wording it is, and why. */
    public function test_the_reviewer_is_told_the_letter_was_imported(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $this->importInto($letter, ['Igika cyanjye.']);

        $screen = $this->actingAs($this->officerFor($letter))
            ->get(route('letter.review', $letter))->assertOk()->getContent();

        $this->assertStringContainsString('Imported', $screen);
        $this->assertStringContainsString(
            'The approved forms do not cover this case.', $screen,
            'the reason the officer gave must reach the reviewer'
        );
    }

    /**
     * And the cautions about the assembly are not shown for it.
     *
     * A notice of fine with no fine recorded cannot be printed - of a
     * letter the platform fills. An imported fine letter states its own
     * amount in its own wording, and telling the reviewer it is missing
     * one would be a caution about a different document.
     */
    public function test_the_assembly_cautions_are_not_shown_for_an_imported_letter(): void
    {
        $letter = $this->letter('fine', 'petrol');

        /* Unimported, this letter cannot be printed: no fine is recorded. */
        $this->assertNotNull(LetterBody::incompleteReason($letter));

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee('Cannot be printed yet');

        $this->importInto($letter, ['Ihazabu ni amafaranga 500,000 RWF.']);

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertDontSee('Cannot be printed yet')
            ->assertSee('Imported');
    }

    /** An imported fine letter is not refused for a fact it states itself. */
    public function test_an_imported_letter_is_not_refused_by_the_export(): void
    {
        $letter = $this->letter('fine', 'petrol');

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.docx', $letter))
            ->assertStatus(422);

        $this->importInto($letter, ['Ihazabu ni amafaranga 500,000 RWF.']);

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.docx', $letter))
            ->assertOk();
    }

    /* ==============================================================
       Who may import, and what
       ============================================================== */

    /** Only an officer who conducted the inspection. */
    public function test_another_officer_may_not_import(): void
    {
        $letter   = $this->letter('enforcement', 'petrol');
        $stranger = $this->officer('MUKAMANA Claire', 'Inspector');

        $this->actingAs($stranger)
            ->post(route('letter.import', $letter), [
                'letter_file'   => $this->wordFile(['Igika cyanjye.']),
                'import_reason' => 'The approved forms do not cover this case.',
            ])
            ->assertForbidden();

        $this->assertNull($letter->fresh()->letter_origin);
    }

    /** And not once the letter has left the officer's hands. */
    public function test_a_letter_in_review_cannot_be_imported_into(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $letter->forceFill(['status' => Document::PENDING_CHIEF])->save();

        $this->actingAs($this->officerFor($letter))
            ->post(route('letter.import', $letter), [
                'letter_file'   => $this->wordFile(['Igika cyanjye.']),
                'import_reason' => 'The approved forms do not cover this case.',
            ])
            ->assertStatus(422);

        $this->assertNull($letter->fresh()->letter_origin);
    }

    /** A reason is required: the reviewers read it. */
    public function test_an_import_without_a_reason_is_refused(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $this->actingAs($this->officerFor($letter))
            ->post(route('letter.import', $letter), [
                'letter_file' => $this->wordFile(['Igika cyanjye.']),
            ])
            ->assertSessionHasErrors('import_reason');

        $this->assertNull($letter->fresh()->letter_origin);
    }

    /** A letter is a Word document, not whatever happened to be to hand. */
    public function test_a_file_that_is_not_word_is_refused(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $this->actingAs($this->officerFor($letter))
            ->post(route('letter.import', $letter), [
                'letter_file'   => UploadedFile::fake()->create('scan.pdf', 12, 'application/pdf'),
                'import_reason' => 'The approved forms do not cover this case.',
            ])
            ->assertSessionHasErrors('letter_file');

        $this->assertNull($letter->fresh()->letter_origin);
    }

    /* ==============================================================
       Who may read it
       ============================================================== */

    /**
     * The download had no check of its own.
     *
     * Every other route onto a letter asks the policy; this one did not,
     * so any signed-in user could fetch any letter - another district's,
     * another officer's - by walking the ids.
     */
    public function test_the_download_refuses_someone_who_may_not_read_the_letter(): void
    {
        $letter = $this->letter('enforcement', 'petrol');

        $outsider = User::factory()->create([
            'is_active'   => true,
            'position'    => 'Inspector',
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $outsider->assignRole('Inspector');

        $this->actingAs($outsider->fresh())
            ->get(route('letter.docx', $letter))
            ->assertForbidden();
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    /** The held file's bytes, through the route an officer uses. */
    private function download(Document $letter): string
    {
        $response = $this->actingAs($this->officerFor($letter))
            ->get(route('letter.docx', $letter))
            ->assertOk();

        return (string) file_get_contents(
            $response->baseResponse->getFile()->getPathname()
        );
    }

    /**
     * The text of the held .docx as Word would show it.
     *
     * Read through the DOM rather than by stripping tags, so an escaped
     * entity stays an entity and a test asking whether markup reached the
     * page gets a straight answer.
     */
    private function textOf(Document $letter, ?string $path = null): string
    {
        $path ??= LetterFile::path($letter->fresh());

        $zip = new \ZipArchive();
        $zip->open($path);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $text = '';

        foreach ($xp->query('//w:t | //w:br') as $n) {
            $text .= $n->localName === 't' ? $n->textContent : "\n";
        }

        return $text;
    }

    /** The exported file's document.xml, ready to query. */
    private function exportedXml(Document $letter): \DOMXPath
    {
        $zip = new \ZipArchive();
        $zip->open(LetterFile::ensure($letter));
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        return $xp;
    }

    /**
     * The body as the screen shows it, paragraph by paragraph.
     *
     * A paragraph that is the inspector's own list is joined with spaces,
     * which is how the exported file reads it back: the lines sit in one
     * paragraph separated by run breaks, and a break reads as a space.
     */
    private function screenBody(Document $letter): array
    {
        return collect(LetterBody::for($letter)['paragraphs'])
            ->map(fn ($p) => $p['text'] ?? implode(' ', $p['list']))
            ->all();
    }

    /**
     * The body as the exported file carries it.
     *
     * Found between the salutation and the closing, by their filled values
     * rather than by their markers - the markers are gone by the time the
     * file exists, which is the point of it.
     */
    private function exportedBody(Document $letter): array
    {
        $path = LetterFile::ensure($letter);

        $zip = new \ZipArchive();
        $zip->open($path);
        $xml = (string) $zip->getFromName('word/document.xml');
        $zip->close();

        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $paragraphs = [];

        foreach ($xp->query('/w:document/w:body//w:p') as $p) {
            $text = '';

            foreach ($xp->query('.//w:t | .//w:br | .//w:tab', $p) as $n) {
                $text .= $n->localName === 't' ? $n->textContent : ' ';
            }

            $paragraphs[] = trim(preg_replace('/\s+/', ' ', $text) ?? '');
        }

        $body    = LetterBody::for($letter);
        $closing = trim((string) config('letters.closing'));

        $from = array_search(trim($body['salutation']), $paragraphs, true);
        $to   = array_search($closing, $paragraphs, true);

        $this->assertNotFalse($from, 'the file must carry the salutation on a line of its own');
        $this->assertNotFalse($to, 'the file must carry the closing');

        /* Blank lines are the form's own spacing, not paragraphs of the
           letter, and the screen does not show them either. */
        return array_values(array_filter(
            array_slice($paragraphs, $from + 1, $to - $from - 1),
            fn ($p) => $p !== ''
        ));
    }

    /**
     * A letter of this kind, carrying whatever that kind needs in order to
     * say what it has to say.
     *
     * A notice of fine needs a fine recorded, a fault found, a building
     * category and the amount in words, or its operative paragraphs are
     * dropped for want of a fact and the sweep would be comparing two
     * copies of an empty letter.
     */
    private function letterFor(string $typeCode, string $letterType): Document
    {
        $letter = $letterType === 'fine'
            ? $this->fineLetter($typeCode)
            : $this->letter($letterType, $typeCode);

        return $letter->fresh();
    }

    /**
     * A notice of fine, with everything it needs: a fine recorded, a fault
     * found, a building category and the amount written out in words.
     */
    private function fineLetter(string $typeCode = 'building'): Document
    {
        $letter     = $this->letter('fine', $typeCode);
        $inspection = $letter->inspection;

        $inspection->entity->update([
            'owner'   => 'MURERWA ANNET',
            'village' => 'Amajyambere',
        ]);

        $inspection->update([
            'inspection_date'   => '2026-09-20',
            'building_category' => '4',

            /* The ongoing-construction notice cites the permit the works
               are carried out under; without it that paragraph is dropped
               and the sweep compares less of the letter. */
            'permit_number'     => 'BP/2026/01144',
            'permit_issued_on'  => '2026-03-02',
        ]);

        $inspection->fines()->create([
            'entity_id'   => $inspection->entity_id,
            'district_id' => $inspection->district_id,
            'status'      => Fine::PROPOSED,
            'amount'      => 500000,
            'reason'      => 'Faults found',
            'legal_basis' => 'Umugereka wa IV',
            'due_date'    => '2026-11-01',
            'proposed_by' => $inspection->inspector_id,
        ]);

        $inspection->faults()->create([
            'fault_id'    => Fault::query()->firstOrFail()->id,
            'amount'      => 500000,
            'recorded_by' => $inspection->inspector_id,
        ]);

        $letter->forceFill(['fine_amount_words' => 'ibihumbi magana atanu'])->save();

        return $letter->fresh();
    }

    /** A real .docx carrying the paragraphs given. */
    private function wordFile(array $paragraphs, string $name = 'ibaruwa-yacu.docx'): UploadedFile
    {
        $word    = new PhpWord();
        $section = $word->addSection();

        foreach ($paragraphs as $text) {
            $section->addText($text);
        }

        $path = tempnam(sys_get_temp_dir(), 'letter_') . '.docx';

        IOFactory::createWriter($word, 'Word2007')->save($path);

        return new UploadedFile($path, $name, null, null, true);
    }

    /** Import one, as an officer does. */
    private function importInto(Document $letter, array $paragraphs)
    {
        return $this->actingAs($this->officerFor($letter))
            ->post(route('letter.import', $letter), [
                'letter_file'   => $this->wordFile($paragraphs),
                'import_reason' => 'The approved forms do not cover this case.',
            ]);
    }

    /** Submit the letter's own form, as an officer does. */
    private function edit(Document $letter, string $body): void
    {
        $this->actingAs($this->officerFor($letter))
            ->put(route('letter.update', $letter), [
                'letter_type'   => $letter->letter_type,
                'subject'       => $letter->subject,
                'salutation'    => $letter->salutation,
                'deadline_days' => $letter->deadline_days,
                'letter_body'   => $body,
            ])
            ->assertRedirect(route('letter.show', $letter));
    }

    private function officer(string $name, string $role): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function officerFor(Document $letter): User
    {
        return User::find($letter->inspection->inspector_id);
    }

    private function letter(string $letterType, string $typeCode = 'petrol'): Document
    {
        $inspector = $this->officer('UWIKUNDA Idesbald', 'Inspector');

        $entity = Entity::create([
            'type_code' => strtoupper($typeCode),
            'name'      => $typeCode === 'petrol' ? 'CoK_SP' : 'HARRINGTON GOLF RESIDENCES',
            'upi'       => '1/03/03/03/000712012',
            'owner'     => 'MURERWA ANNET',
            'telephone' => '0788123456',
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
            'cell'      => 'Karembure',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => $typeCode,
            'inspection_date' => '2026-09-11',
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => $inspector->district_id,
            'status'          => 'completed',
            'compliance'      => 61,
            'recommendations' => "Shyira ahagaragara icyapa.\nKugira ubwishingizi.",
        ]);

        return Document::create([
            'type'          => 'letter',
            'letter_type'   => $letterType,
            'inspection_id' => $inspection->id,
            'status'        => Document::DRAFT,
            'district_id'   => $inspection->district_id,
            'title'         => $entity->name,
            'subject'       => 'Ibisabwa nyuma y\'ubugenzuzi bwakozwe',
            'salutation'    => 'company',
            'deadline_days' => 30,
            'created_by'    => $inspector->id,
        ])->fresh();
    }
}
