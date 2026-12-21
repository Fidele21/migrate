<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\DocumentTransition;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use App\Services\LetterBody;
use App\Services\LetterDocx;
use App\Services\LetterTemplates;
use App\Services\LetterText;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * One letter, not two.
 *
 * A letter had no body of its own. The screen assembled one from the
 * clauses in config/letters.php; the Word export filled the approved
 * .docx, which carried its own wording. Both claimed to be the letter and
 * they did not agree:
 *
 *   a permanent closure read on screen as "bihagaritswe kugeza igihe
 *   ibyasabwe byose bizaba byubahirijwe" - suspended until the
 *   requirements are met - and printed as "bihagaritswe burundu",
 *   suspended for good. The reviewers approved one legal act and the
 *   premises received another
 *
 *   an enforcement notice asked on screen for everything found to be
 *   corrected in thirty days, and printed asking for what the annex sets
 *   out. The screen said "iminsi 30 (30 days)", in English, inside a
 *   Kinyarwanda letter
 *
 *   the fine notice and the temporary closure were being served with
 *   "[UMWANDIKO NTIWEMEJWE - DRAFT PENDING CHIEF INSPECTOR REVIEW]"
 *   inside the operative paragraph, because that note had been typed into
 *   the approved file
 *
 *   all four forms carry a person's name above the signature, so a
 *   permanent closure - the Lord Mayor's signature - went out over the
 *   Chief Inspector's name, printed twice and with no post at all
 *
 * The rule these tests hold to: the body is one thing, the screen shows
 * it, the reviewer reads it, the file prints it, and an officer who
 * changes it changes all of them at once.
 */
class LetterOneBodyTest extends TestCase
{
    use RefreshDatabase;

    /** The letters the City has approved forms for. */
    private const FORMED = ['enforcement', 'closure_temporary', 'closure_permanent'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        Storage::fake('public');
    }

    /* ==============================================================
       The screen and the file say the same thing
       ============================================================== */

    /**
     * The test this file exists for.
     *
     * @dataProvider formedLetters
     */
    public function test_the_exported_file_carries_exactly_what_the_screen_shows(string $type): void
    {
        $letter = $this->letter($type);

        $screen = collect(LetterBody::for($letter)['paragraphs'])
            ->map(fn ($p) => $p['text'] ?? '(list)')->all();

        $this->assertSame($screen, $this->exportedBody($letter),
            'the letter read on screen must be the letter that prints');
    }

    public static function formedLetters(): array
    {
        return array_combine(
            self::FORMED,
            array_map(fn ($t) => [$t], self::FORMED)
        );
    }

    /** A permanent closure closes the premises for good, on both. */
    public function test_a_permanent_closure_is_permanent_on_the_screen_too(): void
    {
        $letter = $this->letter('closure_permanent');

        $screen = LetterBody::for($letter)['text'];

        $this->assertStringContainsString('burundu', $screen,
            'a closure for good must not read as a suspension until requirements are met');

        $this->assertStringNotContainsString('kugeza igihe', $screen);

        $this->assertStringContainsString('burundu', implode(' ', $this->exportedBody($letter)));
    }

    /** And a temporary closure remains conditional, on both. */
    public function test_a_temporary_closure_stays_conditional(): void
    {
        $letter = $this->letter('closure_temporary');

        foreach ([LetterBody::for($letter)['text'], implode(' ', $this->exportedBody($letter))] as $text) {
            $this->assertStringContainsString("by'agateganyo", $text);
            $this->assertStringNotContainsString('burundu', $text);
        }
    }

    /* ==============================================================
       Wording awaiting approval
       ============================================================== */

    /**
     * The unit's own note is not a sentence addressed to the owner.
     *
     * It was being printed on served letters. It is taken out of the
     * wording and said to the officer instead.
     */
    public function test_the_pending_note_is_shown_to_the_officer_and_not_to_the_owner(): void
    {
        $letter = $this->letter('closure_temporary');

        $body = LetterBody::for($letter);

        $this->assertStringNotContainsString('NTIWEMEJWE', $body['text']);
        $this->assertStringNotContainsString('DRAFT PENDING', $body['text']);

        $this->assertSame([LetterText::UNAPPROVED], $body['unapproved'],
            'the officer must still be told the wording is not approved');

        $this->assertStringNotContainsString(
            'NTIWEMEJWE', implode(' ', $this->exportedBody($letter)),
            'and it must not reach the file either'
        );
    }

    public function test_the_letter_page_shows_the_caution_and_not_the_bracket(): void
    {
        $letter = $this->letter('closure_temporary');

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee('Wording not yet approved')
            ->assertDontSee('NTIWEMEJWE');
    }

    /* ==============================================================
       Editing
       ============================================================== */

    public function test_the_edit_screen_offers_the_wording_from_the_approved_form(): void
    {
        $letter = $this->letter('closure_permanent');

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.edit', $letter))
            ->assertOk()
            ->assertSee('The letter itself')
            ->assertSee('From the approved form')
            ->assertSee('bihagaritswe burundu', false)
            ->assertSee('Markers you can use');
    }

    public function test_an_edit_is_kept_and_shown(): void
    {
        $letter = $this->letter('closure_permanent');

        $this->edit($letter, 'Igika cya mbere, nanditse njyewe.'
            . "\n\n" . 'Igika cya kabiri kuri (${premises}).');

        $letter->refresh();

        $this->assertSame(LetterText::STORED, LetterText::sourceOf($letter));

        $body = LetterBody::for($letter);

        $this->assertSame(
            ['Igika cya mbere, nanditse njyewe.', 'Igika cya kabiri kuri (CoK_SP).'],
            collect($body['paragraphs'])->pluck('text')->all()
        );

        $this->assertStringNotContainsString('burundu', $body['text'],
            'the approved wording no longer applies once it has been replaced');
    }

    /** And the export carries it, which is the whole point. */
    public function test_an_edit_reaches_the_word_export(): void
    {
        $letter = $this->letter('closure_permanent');

        $this->edit($letter, 'Igika cya mbere, nanditse njyewe.'
            . "\n\n" . 'Igika cya kabiri kuri (${premises}).');

        $this->assertSame(
            ['Igika cya mbere, nanditse njyewe.', 'Igika cya kabiri kuri (CoK_SP).'],
            $this->exportedBody($letter->fresh())
        );
    }

    /**
     * And every screen that shows the letter shows the edit.
     *
     * The letter page, the review screen a reviewer approves from, and the
     * plain Word rendering. A reviewer reading the approved wording while
     * the premises receives the officer's is the same failure this whole
     * arrangement exists to end.
     */
    public function test_the_edit_appears_wherever_the_letter_is_shown(): void
    {
        $letter = $this->letter('closure_permanent');

        $this->edit($letter, 'Igika nanditse njyewe, kuri (${premises}).');

        $officer = $this->officerFor($letter);

        foreach ([
            route('letter.show', $letter),
            route('letter.review', $letter),
        ] as $url) {
            $content = $this->actingAs($officer)->get($url)->assertOk()->getContent();

            $this->assertStringContainsString('Igika nanditse njyewe, kuri (CoK_SP).', $content,
                "the officer's own wording is missing from {$url}");

            $this->assertStringNotContainsString('bihagaritswe burundu', self::theLetterOn($content),
                "the approved wording it replaced is still on {$url}");
        }
    }

    /**
     * The page with the reviewer's diff taken off it.
     *
     * The review screen now quotes the approved wording on purpose, struck
     * through, in its own pane, so a reviewer can see what the officer
     * changed - which is the point of partials/letter-wording-diff and the
     * one thing that screen never showed them.
     *
     * So the guard above is stated as what it has always been protecting:
     * the letter - the thing that prints and is served - must not carry the
     * wording the officer replaced. "The string appears nowhere on the
     * page" was the same assertion only while nothing on the page had any
     * business quoting it. The diff pane is not the letter, says so, and
     * never prints; test_the_reviewers_diff_is_never_printed holds it to
     * that.
     */
    private static function theLetterOn(string $content): string
    {
        $start = strpos($content, 'id="pane-changes"');

        if ($start === false) {
            return $content;
        }

        $end = strpos($content, '<section', $start + 1);

        return substr($content, 0, $start)
             . ($end === false ? '' : substr($content, $end));
    }

    /**
     * The diff a reviewer reads must never reach paper.
     *
     * It quotes wording the letter does not say. On screen that is the
     * whole point and it is labelled as such; printed onto City stationery
     * over the Chief Inspector's name it would be the exact fault this
     * class exists to prevent, with the struck paragraph reading as part
     * of the letter.
     */
    public function test_the_reviewers_diff_is_never_printed(): void
    {
        $letter = $this->letter('closure_permanent');

        $this->edit($letter, 'Igika nanditse njyewe, kuri (${premises}).');

        $content = $this->actingAs($this->officerFor($letter))
            ->get(route('letter.review', $letter))->assertOk()->getContent();

        $pane = strstr(substr($content, (int) strpos($content, 'id="pane-changes"')), '</section>', true);

        $this->assertIsString($pane, 'the review screen is not showing the diff at all');

        $this->assertStringContainsString('bihagaritswe burundu', $pane,
            'the diff is not showing the reviewer the wording that was replaced');

        $this->assertStringContainsString('no-print', $pane,
            'the diff is printable, and would be served as part of the letter');
    }

    /**
     * More paragraphs than the form had.
     *
     * The form is stationery, not a fixed number of slots: a letter that
     * needs five paragraphs where the form held two must print five.
     */
    public function test_the_file_takes_as_many_paragraphs_as_the_letter_has(): void
    {
        $letter = $this->letter('closure_permanent');

        $this->assertCount(2, LetterText::rawFor($letter), 'the form holds two');

        $this->edit($letter, implode("\n\n", [
            'Igika 1.', 'Igika 2.', 'Igika 3.', 'Igika 4.', 'Igika 5.',
        ]));

        $this->assertSame(
            ['Igika 1.', 'Igika 2.', 'Igika 3.', 'Igika 4.', 'Igika 5.'],
            $this->exportedBody($letter->fresh())
        );
    }

    /**
     * Saving the form without touching the wording leaves it following the
     * approved form.
     *
     * An officer who only corrected the deadline should still receive the
     * unit's revised wording when the unit revises it. Freezing every
     * letter on its first save would quietly cut them all loose.
     */
    public function test_saving_without_changing_the_wording_keeps_it_following_the_form(): void
    {
        $letter = $this->letter('closure_permanent');

        $this->edit($letter, LetterText::startingDraft($letter));

        $this->assertNull($letter->fresh()->letter_body);
        $this->assertSame(LetterText::FORM, LetterText::sourceOf($letter->fresh()));
    }

    public function test_the_approved_wording_can_be_restored(): void
    {
        $letter = $this->letter('closure_permanent');

        $this->edit($letter, 'Andika ibindi.');
        $this->assertSame(LetterText::STORED, LetterText::sourceOf($letter->fresh()));

        $this->edit($letter, 'Andika ibindi.', restore: true);

        $letter->refresh();

        $this->assertNull($letter->letter_body);
        $this->assertStringContainsString('burundu', LetterBody::for($letter)['text']);
    }

    /**
     * A letter type with no approved form is editable too.
     *
     * Its wording starts as the unit's standard clauses, and once edited it
     * is the letter in exactly the same way.
     */
    public function test_a_letter_with_no_approved_form_is_editable_from_its_clauses(): void
    {
        /* Wastewater, which has no approved form. This stood on an
           occupied building until the unit supplied a building enforcement
           notice; a building now reads from that form, so it no longer
           exercises the clause path this test is about. */
        $letter = $this->letter('enforcement', 'waste_water');

        $this->assertSame(LetterText::CLAUSE, LetterText::sourceOf($letter));

        $draft = LetterText::startingDraft($letter);

        $this->assertStringContainsString('Dushingiye', $draft);
        $this->assertStringNotContainsString('rura', mb_strtolower($draft),
            'a wastewater inspection does not cite the regulation governing fuel stations');

        $this->edit($letter, "Igika cyanjye kuri (:premises).");

        $this->assertSame(
            ['Igika cyanjye kuri (HARRINGTON GOLF RESIDENCES).'],
            collect(LetterBody::for($letter->fresh())['paragraphs'])->pluck('text')->all()
        );
    }

    /* ==============================================================
       A fact the letter does not carry
       ============================================================== */

    /**
     * A paragraph is left out rather than printed with a hole in it.
     *
     * And the file no longer has to print it regardless: the body is built
     * before the form is filled, so the file leaves it out as well.
     */
    public function test_a_paragraph_whose_fact_is_missing_is_left_out_of_both(): void
    {
        $letter = $this->letter('enforcement');

        $this->edit($letter, implode("\n\n", [
            'Igika gifite ibyo bikenewe byose kuri (${premises}).',
            'Igika gishingiye ku mafaranga ${fine_amount}.',
        ]));

        $letter->refresh();

        $body = LetterBody::for($letter);

        $this->assertSame(
            ['Igika gifite ibyo bikenewe byose kuri (CoK_SP).'],
            collect($body['paragraphs'])->pluck('text')->all()
        );

        $this->assertSame(['fine_amount'], $body['omitted']['body_2'] ?? []);

        $this->assertSame(
            ['Igika gifite ibyo bikenewe byose kuri (CoK_SP).'],
            $this->exportedBody($letter),
            'the file leaves it out too, rather than printing the gap'
        );
    }

    /** The caution names the paragraph by its number. */
    public function test_the_caution_names_the_paragraph_it_left_out(): void
    {
        $letter = $this->letter('enforcement');

        $this->edit($letter, 'Igika cya mbere.' . "\n\n" . 'Igika gishingiye ku ${fine_amount}.');

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.show', $letter->fresh()))
            ->assertOk()
            ->assertSee('Paragraph 2');
    }

    /** A notice of fine with no fine is not a notice of fine. */
    public function test_a_fine_notice_with_no_fine_is_refused_by_the_export(): void
    {
        $letter = $this->letter('fine', 'petrol');

        $reason = LetterBody::incompleteReason($letter);

        $this->assertNotNull($reason);
        $this->assertStringContainsString('fine amount', $reason);

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.docx', $letter))
            ->assertStatus(422);
    }

    /* ==============================================================
       Who signs it
       ============================================================== */

    /**
     * The post prints, and the person holding it prints above it.
     *
     * The forms have "BAGAMBIKI Hubert" typed above ${signatory}, and
     * ${signatory} was filled with a name as well - so a permanent closure
     * went out over the Chief Inspector's name, twice, with the Lord Mayor
     * nowhere on it.
     */
    public function test_the_file_names_the_post_that_signs_and_whoever_holds_it(): void
    {
        $mayor = $this->officer('UWIMANA Josephine', 'Lord Mayor');

        $letter = $this->letter('closure_permanent');

        $body = LetterBody::for($letter);

        $this->assertSame('Lord Mayor', $body['signatory']['title']);
        $this->assertSame($mayor->name, $body['signatory']['name']);

        $file = $this->exported($letter);
        $at   = array_search('Mugire amahoro.', $file, true);

        $this->assertSame(
            [$mayor->name, 'Lord Mayor'],
            array_slice($file, $at + 1, 2),
            'the file must name the person and then the post, as the screen does'
        );
    }

    /** With nobody in post and nothing signed, the line is left blank. */
    public function test_an_unsigned_letter_leaves_the_name_blank_rather_than_repeating_the_post(): void
    {
        $body = LetterBody::for($this->letter('closure_permanent'));

        $this->assertSame('', $body['signatory']['name']);
        $this->assertSame('Lord Mayor', $body['signatory']['title']);
    }

    /**
     * Approving a letter no longer asks for a signature of any kind, so
     * the name it prints has to come from somewhere else: the transition
     * that moved it to APPROVED, which every move already writes to.
     *
     * Proven by removing the officer from the post after recording the
     * approval - if the code fell back to whoever holds it today it
     * would find nobody and print a blank line instead of their name.
     */
    public function test_the_file_names_whoever_approved_it_even_after_they_leave_the_post(): void
    {
        $chief = $this->officer('KAYITESI Chief', 'Chief Inspector');

        $letter = $this->letter('enforcement');
        $letter->forceFill(['status' => Document::APPROVED, 'approved_at' => now()])->save();

        DocumentTransition::create([
            'document_id' => $letter->id,
            'from_status' => Document::PENDING_CHIEF,
            'to_status'   => Document::APPROVED,
            'actor_id'    => $chief->id,
            'actor_role'  => 'Chief Inspector',
        ]);

        $chief->removeRole('Chief Inspector');

        $body = LetterBody::for($letter->fresh());

        $this->assertSame('KAYITESI Chief', $body['signatory']['name']);
        $this->assertSame('Chief Inspector', $body['signatory']['title']);
        $this->assertNull($body['signatory']['signature_path']);
    }

    /* ==============================================================
       Opening it in Word
       ============================================================== */

    public function test_the_letter_page_offers_to_open_the_file_in_word(): void
    {
        $letter = $this->letter('enforcement');

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee('Open in Word')
            ->assertSee('ms-word:ofe|u|' . route('letter.docx', $letter), false);
    }

    /**
     * A type with no approved form has no letter at all, and says so.
     *
     * This used to offer a plain Word download, written out from the
     * standard clauses so an officer was never left with nothing. The
     * clauses are a fire-safety enforcement notice, so standing them in
     * for a letter the unit has not written served wording on City
     * stationery that nobody had approved. Such a letter is pending now:
     * nothing to open, nothing to download, and the reason on the screen.
     */
    public function test_a_letter_with_no_form_says_it_is_pending(): void
    {
        /* Wastewater rather than an occupied building: the unit has since
           supplied a building enforcement notice, so a building does have
           a file to open. */
        $letter = $this->letter('enforcement', 'waste_water');

        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.show', $letter))
            ->assertOk()
            ->assertSee('Pending')
            ->assertSee('has not supplied an approved form')
            ->assertDontSee('Open in Word')
            ->assertDontSee('Download Word');

        /* And the export refuses rather than writing one anyway. */
        $this->actingAs($this->officerFor($letter))
            ->get(route('letter.word', $letter))
            ->assertStatus(422);
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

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

    /** The officer who conducted the inspection this letter arises from. */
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

    /** Submit the letter's own form, as an officer does. */
    private function edit(Document $letter, string $body, bool $restore = false): void
    {
        $payload = [
            'letter_type'   => $letter->letter_type,
            'subject'       => $letter->subject,
            'salutation'    => $letter->salutation,
            'deadline_days' => $letter->deadline_days,
            'letter_body'   => $body,
        ];

        if ($restore) {
            $payload['body_action'] = 'restore';
        }

        $this->actingAs($this->officerFor($letter))
            ->put(route('letter.update', $letter), $payload)
            ->assertSessionHasNoErrors()
            ->assertRedirect(route('letter.show', $letter));
    }

    /**
     * Every paragraph of the exported .docx, in order.
     *
     * Through the route an officer actually uses, so the whole path is
     * covered rather than the filling alone.
     *
     * @return array<int, string>
     */
    private function exported(Document $letter): array
    {
        $response = $this->actingAs($this->officerFor($letter))
            ->get(route('letter.docx', $letter))
            ->assertOk();

        $path = $response->baseResponse->getFile()->getPathname();

        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($path) === true, 'the export must be a readable .docx');
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        $doc = new \DOMDocument();
        $doc->loadXML($xml);

        $xp = new \DOMXPath($doc);
        $xp->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        $out = [];

        foreach ($xp->query('/w:document/w:body/w:p') as $p) {
            $text = '';

            foreach ($xp->query('.//w:t | .//w:br', $p) as $n) {
                $text .= $n->localName === 't' ? $n->textContent : ' ';
            }

            $text = trim(preg_replace('/\s+/', ' ', $text) ?? '');

            if ($text !== '') {
                $out[] = $text;
            }
        }

        return $out;
    }

    /**
     * Just the body: what lies between the salutation and the closing.
     *
     * @return array<int, string>
     */
    private function exportedBody(Document $letter): array
    {
        $all     = $this->exported($letter);
        $closing = (string) config('letters.closing');

        $body = LetterBody::for($letter);

        $from = array_search(trim($body['salutation']), $all, true);
        $to   = array_search($closing, $all, true);

        $this->assertNotFalse($from, 'the file must carry the salutation on a line of its own');
        $this->assertNotFalse($to, 'the file must carry the closing');

        return array_values(array_slice($all, $from + 1, $to - $from - 1));
    }
}
