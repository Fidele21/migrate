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
 * Transcribed from the unit's own Ongoing.docx, which carries the wording
 * but not the markers a TemplateProcessor fills: its placeholders are
 * {plain} braces, so filling that file would have served a letter reading
 * "{Owner}" to a developer. The wording is held as clauses and rendered,
 * which is also what makes the letter on screen the letter that prints -
 * one assembly, not two kept in step by hand.
 *
 * It is a different document from the fine letter for an occupied building.
 * It cites the building permit the works are carried out under, names every
 * fault found rather than a fixed three, asks for payment within seven days
 * through the RRA portal, and sets the inspector's own list out in the body
 * instead of an annex.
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

    public function test_the_platform_sets_this_letter_out_itself(): void
    {
        $this->assertSame(
            LetterTemplates::RENDERED,
            LetterTemplates::stateFor('construction', 'fine')
        );

        $this->assertTrue(LetterTemplates::producible('construction', 'fine'));
    }

    /**
     * And is not held to have an approved .docx.
     *
     * The unit's Ongoing.docx has no fillable markers, so registering it
     * would serve a letter reading "{Owner}". hasFor() stays the question
     * "is there a file to fill", which decides how the Word export is
     * produced - not whether the letter may be written.
     */
    public function test_it_carries_no_approved_docx(): void
    {
        $this->assertFalse(LetterTemplates::has('construction', 'fine'));
        $this->assertNull(LetterTemplates::refusalFor($this->letter()));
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

    public function test_it_locates_the_works_down_to_the_village(): void
    {
        $text = LetterBody::for($this->letter())['text'];

        foreach (['1/02/13/02/762', 'Gasabo', 'Remera', 'Rukiri I', 'Amajyambere'] as $where) {
            $this->assertStringContainsString($where, $text, "the letter must say {$where}");
        }
    }

    /**
     * Every fault found, by number and in Kinyarwanda.
     *
     * The unit's template names three; a letter names what was found. And
     * it names them in Kinyarwanda, because the letter is in Kinyarwanda -
     * which is what the title_rw column is for.
     */
    public function test_it_names_every_fault_found_in_kinyarwanda(): void
    {
        $text = LetterBody::for($this->letter(['9', '14', '20']))['text'];

        foreach (['9', '14', '20'] as $code) {
            $fault = Fault::where('code', $code)->firstOrFail();

            $this->assertStringContainsString($code . ': ' . $fault->title_rw, $text,
                "fault {$code} must be named by its number and its Kinyarwanda name");

            $this->assertStringNotContainsString($fault->title, $text,
                'the English name does not belong on a Kinyarwanda letter');
        }
    }

    public function test_it_names_only_the_faults_found(): void
    {
        $text = LetterBody::for($this->letter(['20']))['text'];

        $this->assertStringContainsString(
            Fault::where('code', '20')->value('title_rw'), $text
        );

        $this->assertStringNotContainsString(
            Fault::where('code', '9')->value('title_rw'), $text,
            'a fault that was not recorded must not be cited'
        );
    }

    public function test_it_asks_for_payment_within_seven_days_through_the_portal(): void
    {
        $text = LetterBody::for($this->letter())['text'];

        $this->assertStringContainsString('https://localgov.rra.gov.rw/', $text);
        $this->assertStringContainsString('iminsi irindwi (7)', $text);
    }

    /** The figure is the sum of the sanctions recorded. */
    public function test_it_cites_the_amount_the_schedule_sets(): void
    {
        /* Fault 9 charges 5,000,000 in Category 4 as in Category 5, which
           is what the table the unit published sets against it. */
        $text = LetterBody::for($this->letter(['9', '14', '20']))['text'];

        $this->assertStringContainsString('7,050,000', $text,
            '5,000,000 + 2,000,000 + 50,000');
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
     * And a fine letter with no fine is refused.
     *
     * 'requires' named the clause the general fine letter uses, which this
     * body does not contain - so without its own entry a construction fine
     * letter would have printed with no payment paragraph and exported
     * regardless.
     */
    public function test_a_fine_letter_with_no_fine_recorded_is_refused(): void
    {
        $letter = $this->letter(['9'], withFine: false);

        $body = LetterBody::for($letter);

        $this->assertContains('fine_payment', $body['incomplete'],
            'the paragraph asking for payment is what makes this a fine letter');

        $this->assertNotNull(LetterBody::incompleteReason($letter));
    }

    /** And one with no fault recorded, likewise. */
    public function test_a_fine_letter_with_no_fault_recorded_is_refused(): void
    {
        $body = LetterBody::for($this->letter([], withFine: false));

        $this->assertContains('faults_found', $body['incomplete']);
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

        foreach ([
            route('letter.show', $letter),
            route('letter.review', $letter),
            route('letter.word', $letter),
        ] as $url) {
            $content = $this->actingAs($officer)->get($url)->assertOk()->getContent();

            $this->assertStringContainsString($own, $content,
                "the permit citation is missing from {$url}");

            $this->assertStringNotContainsString($other, $content,
                "the general fine letter's wording appears on {$url}");
        }
    }

    /** And the Word export is the rendered letter, not a redirect to a file. */
    public function test_the_word_export_is_the_rendered_letter(): void
    {
        $letter  = $this->letter();
        $officer = User::find($letter->created_by);

        $this->actingAs($officer)
            ->get(route('letter.word', $letter))
            ->assertOk()
            ->assertHeader('Content-Type', 'application/msword; charset=UTF-8');
    }

    /** Every fault named on screen is named in the export. */
    public function test_the_export_names_the_same_faults_as_the_screen(): void
    {
        $letter  = $this->letter(['9', '14']);
        $officer = User::find($letter->created_by);

        $screen = $this->actingAs($officer)->get(route('letter.show', $letter))
            ->assertOk()->getContent();

        $export = $this->actingAs($officer)->get(route('letter.word', $letter))
            ->assertOk()->getContent();

        foreach (['9', '14'] as $code) {
            $named = Fault::where('code', $code)->value('title_rw');

            $this->assertStringContainsString($named, $screen);
            $this->assertStringContainsString($named, $export);
        }
    }
}
