<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\Inspection;
use App\Models\User;
use App\Services\LetterBody;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\FaultScheduleSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * How a letter reads, as the unit asked for it.
 *
 * Three corrections, each a thing the platform was adding that nobody had
 * asked it to add:
 *
 *   the inspector's own lines were wrapped in a numbered list, and the
 *   inspector numbers them too - so a letter went out reading
 *   "1. 1. TO STOP ACTIVITIES"
 *
 *   the salutation carried its own semicolon, which read correctly on the
 *   line above the body and nowhere else. The address block uses the same
 *   word, so an envelope line came out "Bwana/Madamu; MURERWA ANNET"
 *
 *   and the faults were named in Kinyarwanda. A fault is a legal
 *   classification out of the Building Code and the unit cites it by the
 *   name the Code gives it
 */
class LetterPresentationTest extends TestCase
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

    /* ==============================================================
       The inspector numbers their own lines
       ============================================================== */

    /**
     * Nothing numbers the recommendations but the inspector.
     *
     * They were rendered in an <ol>, which numbers them - over lines the
     * inspector had already numbered. The markup carries no numbering of
     * its own now, whatever the inspector chose to write.
     */
    public function test_the_platform_adds_no_numbering_to_the_recommendations(): void
    {
        $letter = $this->letter("1. TO STOP ACTIVITIES\n2. TO SEARCH FOR PERMIT");

        $html = $this->actingAs($this->officerFor($letter))
            ->get(route('letter.show', $letter))->assertOk()->getContent();

        $this->assertStringNotContainsString('<ol class="l-reqs"', $html,
            'an ordered list numbers lines the inspector has already numbered');

        /* The inspector's own numbering is untouched. */
        $this->assertStringContainsString('1. TO STOP ACTIVITIES', $html);
        $this->assertStringContainsString('2. TO SEARCH FOR PERMIT', $html);
    }

    /** And the lines reach the letter exactly as they were written. */
    public function test_the_recommendation_lines_are_carried_verbatim(): void
    {
        $letter = $this->letter("a) Guhagarika imirimo\nb) Gushaka uruhushya");

        $lines = LetterBody::for($letter)['annex']['lines'] ?? [];

        $this->assertSame(['a) Guhagarika imirimo', 'b) Gushaka uruhushya'], $lines,
            'the inspector may number however they like, or not at all');
    }

    /* ==============================================================
       The salutation is a word
       ============================================================== */

    /** It carries no punctuation of its own. */
    public function test_the_salutation_has_no_semicolon(): void
    {
        foreach (['male' => 'Bwana', 'female' => 'Madamu', 'company' => 'Bwana/Madamu'] as $choice => $word) {
            $letter = $this->letter('Shyira icyapa.', $choice);

            $this->assertSame($word, LetterBody::for($letter)['salutation']);
        }
    }

    /**
     * And the address block greets the person the officer chose.
     *
     * This read "Bwana/Madamu" on every letter however the drafting form
     * was answered, so a notice addressed to a named woman was headed to
     * "Bwana/Madamu" on screen while the filled .docx beside it - which
     * does fill the marker - said "Madamu".
     */
    public function test_the_addressee_uses_the_chosen_salutation(): void
    {
        $letter = $this->letter('Shyira icyapa.', 'female');

        $addressee = LetterBody::for($letter)['addressee'][0] ?? '';

        $this->assertSame('Madamu MURERWA ANNET', $addressee);
        $this->assertStringNotContainsString(';', $addressee,
            'an envelope line does not carry a semicolon');
    }

    /* ==============================================================
       A fault is cited by the name the Code gives it, English first
       ============================================================== */

    /** English first - the Code's own term - with Kinyarwanda in brackets where the schedule has one. */
    public function test_a_fault_is_named_in_english_with_kinyarwanda_in_brackets(): void
    {
        $letter = $this->letter('Shyira icyapa.', 'company', withFault: true);

        $fields = \App\Http\Controllers\LetterTemplateController::fields($letter);
        $fault  = Fault::query()->firstOrFail();

        $this->assertStringStartsWith($fault->title, $fields['fault_name'],
            'the unit cites a fault by the name the Building Code gives it first');

        if (filled($fault->title_rw) && $fault->title_rw !== $fault->title) {
            $this->assertSame($fault->title . ' (' . $fault->title_rw . ')', $fields['fault_name']);
        } else {
            $this->assertSame($fault->title, $fields['fault_name']);
        }
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officerFor(Document $letter): User
    {
        return User::find($letter->created_by);
    }

    private function letter(
        string $recommendations,
        string $salutation = 'company',
        bool $withFault = false,
    ): Document {
        $officer = User::factory()->create([
            'name'        => 'UWIKUNDA Idesbald ' . fake()->unique()->numberBetween(1, 9999),
            'is_active'   => true,
            'position'    => 'Inspector',
            'district_id' => District::where('code', 'KICUKIRO')->value('id'),
        ]);
        $officer->assignRole('Inspector');
        $officer = $officer->fresh();

        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'upi'       => '1/03/03/03/' . fake()->unique()->numerify('######'),
            'owner'     => 'MURERWA ANNET',
            'telephone' => '0788123456',
            'district'  => 'Kicukiro',
            'sector'    => 'Gahanga',
        ]);

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'district_id'     => $officer->district_id,
            'status'          => 'completed',
            'compliance'      => 61,
            'recommendations' => $recommendations,
        ]);

        $inspection->team()->create([
            'user_id' => $officer->id,
            'name'    => $officer->name,
            'is_lead' => true,
        ]);

        if ($withFault) {
            $inspection->faults()->create([
                'fault_id'    => Fault::query()->firstOrFail()->id,
                'amount'      => 500000,
                'recorded_by' => $officer->id,
            ]);
        }

        return Document::create([
            'type'          => 'letter',
            'letter_type'   => 'enforcement',
            'inspection_id' => $inspection->id,
            'status'        => Document::DRAFT,
            'district_id'   => $inspection->district_id,
            'title'         => $entity->name,
            'subject'       => 'Ibisabwa',
            'salutation'    => $salutation,
            'deadline_days' => 30,
            'created_by'    => $officer->id,
        ])->fresh();
    }
}
