<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Document;
use App\Models\DocumentSignature;
use App\Models\Entity;
use App\Models\Fault;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\FaultScheduleSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Whether an incompliant premises owes a letter is the team's to say.
 *
 * It used to follow from the finding alone: anything short of compliant
 * owed a letter, so a report could not be sealed until one had been
 * written, submitted and put in front of the Director. There was no way
 * to record that the premises did not need one - the fault was put right
 * while the officers stood there, or it was already covered by a letter
 * served the month before - and the team drafted a letter nobody needed
 * in order to get the report moving.
 *
 * So the question is put to them, and their answer settles where the
 * report goes once they have all signed it:
 *
 *   a letter follows - the report stays with the inspection team until
 *   every officer has signed and the letter has been drafted and
 *   submitted, and the two reach the Director of Inspection together.
 *   This is LetterAccompaniesReportTest's subject and is unchanged
 *
 *   no letter is needed - the report goes to the Director of Inspection
 *   on the officers' signatures alone, and no letter is drafted at all
 *
 * The question is bounded. It is open for a plain Incompliant finding
 * and for nothing else: a compliant finding owes no letter, so there is
 * nothing to waive; a desk review and a substructure visit are never
 * answered by a letter whatever they decided, and are left exactly as
 * they were; and a finding that names a sanction - a fine, a closure, a
 * removal order, an improvement letter - is served by the letter, so
 * naming one has already answered the question.
 *
 * See Inspection::letterIsOptional(), Inspection::letterWaived() and
 * InspectionController::letterAnswer().
 */
class TheTeamDecidesWhetherALetterFollowsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /* ==============================================================
       Scaffolding
       ============================================================== */

    private function officer(string $role = 'Inspector'): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'position'    => $role,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole($role);
        $this->dispatchEveryActivityTo($user);

        return $user->fresh();
    }

    /**
     * @param  array<int, User>  $team
     * @param  array<int, string>|null  $decision
     */
    private function inspection(
        array $team,
        ?array $decision = null,
        ?bool $letterRequired = null,
        string $typeCode = 'building',
        ?string $stage = null,
        float $compliance = 64,
    ): Inspection {
        $entity = Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Gasabo', 'sector' => 'Remera',
        ]);

        $lead = $team[0];

        $inspection = Inspection::create([
            'entity_id'       => $entity->id,
            'type_code'       => $typeCode,
            'stage'           => $stage,
            'inspection_date' => now()->subDay()->toDateString(),
            'inspector_id'    => $lead->id,
            'inspector_name'  => $lead->name,
            'district_id'     => $lead->district_id,
            'status'          => 'completed',
            'compliance'      => $compliance,
            'decision'        => $decision,
            'letter_required' => $letterRequired,
        ]);

        foreach ($team as $i => $member) {
            DB::table('inspection_team')->insert([
                'inspection_id' => $inspection->id,
                'user_id'       => $member->id,
                'name'          => $member->name,
                'is_lead'       => $i === 0,
                'created_at'    => now(),
                'updated_at'    => now(),
            ]);
        }

        return $inspection->fresh();
    }

    private function report(Inspection $inspection): Document
    {
        return Document::create([
            'type'            => 'report',
            'inspection_id'   => $inspection->id,
            'district_id'     => $inspection->district_id,
            'title'           => 'Inspection report',
            'body_html'       => '<p>Findings</p>',
            'created_by'      => $inspection->inspector_id,
            'status'          => Document::DRAFT,
            'signature_stage' => 'pending_signatures',
        ])->fresh();
    }

    /**
     * The team's own signatures, written straight in.
     *
     * The act of signing - certificates, passwords, the order the stages
     * are owed in - is SignatureFlowTest's subject. What matters here is
     * only that the signatures exist.
     */
    private function signedBy(Document $report, User ...$officers): void
    {
        foreach ($officers as $officer) {
            DocumentSignature::create([
                'document_id'  => $report->id,
                'signer_id'    => $officer->id,
                'signer_name'  => $officer->name,
                'signer_role'  => $officer->position,
                'stage'        => Document::STAGE_INSPECTOR,
                'content_hash' => $report->computeHash(),
                'signed_at'    => now(),
            ]);
        }
    }

    /** A published checklist with one item, and that item's id. */
    private function checklist(string $typeCode, ?string $stage = null): int
    {
        $templateId = DB::table('checklist_templates')->insertGetId([
            'type_code'    => $typeCode,
            'stage'        => $stage,
            'name'         => trim(ucfirst($typeCode) . ' ' . $stage) . ' checklist',
            'version'      => 1,
            'published_at' => now(),
            'created_at'   => now(),
            'updated_at'   => now(),
        ]);

        $sectionId = DB::table('checklist_sections')->insertGetId([
            'template_id'    => $templateId,
            'section_number' => 1,
            'title'          => 'Statutory Compliance',
            'sort_order'     => 1,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);

        return DB::table('checklist_items')->insertGetId([
            'section_id'     => $sectionId,
            'item_code'      => '1.1',
            'label'          => 'Requirement 1',
            'max_score'      => 10,
            'sort_order'     => 1,
            'allows_na'      => true,
            'is_prohibition' => false,
            'created_at'     => now(),
            'updated_at'     => now(),
        ]);
    }

    /** @return array<string, mixed> */
    private function payload(User $officer): array
    {
        return [
            'action'            => 'draft',
            'visit_type'        => 'routine',
            'name'              => 'HARRINGTON GOLF RESIDENCES',
            'inspection_date'   => '2026-09-20',
            'owner'             => 'MURERWA ANNET',
            'telephone'         => '0788123456',
            'zonings'           => ['R1'],
            'use_type'          => 'Residential',
            'district'          => 'Gasabo',
            'sector'            => 'Remera',
            'cell'              => 'Rukiri I',
            'upis'              => ['1/02/13/02/762'],
            'latitude'          => '-1.9441',
            'longitude'         => '30.0619',
            'team'              => [['user_id' => $officer->id]],
            'building_category' => 'Category 3',
        ];
    }

    /* ==============================================================
       When the question is open at all
       ============================================================== */

    public function test_a_plain_incompliant_finding_leaves_the_letter_to_the_team(): void
    {
        $inspection = $this->inspection([$this->officer()], [Inspection::DECISION_INCOMPLIANT]);

        $this->assertTrue($inspection->letterIsOptional());
    }

    /** A compliant finding requires nothing of anybody, so there is nothing to waive. */
    public function test_a_compliant_finding_is_not_a_question(): void
    {
        $inspection = $this->inspection(
            [$this->officer()], [Inspection::DECISION_COMPLIANT], null, 'building', null, 99
        );

        $this->assertFalse($inspection->letterIsOptional());
        $this->assertFalse($inspection->letterIsRequired());
    }

    /**
     * A named sanction has already answered it.
     *
     * The letter is how the sanction is served: it states what is
     * required, the Secretary confirms the fine against it, and the
     * payment is collected on its reference. A team choosing one of
     * these is not asked twice.
     */
    public function test_a_named_sanction_is_not_a_question(): void
    {
        foreach ([
            Inspection::DECISION_IMPROVEMENT_LETTER,
            Inspection::DECISION_FINE,
            Inspection::DECISION_REMOVAL,
            Inspection::DECISION_TEMPORARY_CLOSURE,
            Inspection::DECISION_PERMANENT_CLOSURE,
        ] as $sanction) {
            $inspection = $this->inspection(
                [$this->officer()], [Inspection::DECISION_INCOMPLIANT, $sanction]
            );

            $this->assertFalse($inspection->letterIsOptional(),
                $sanction . ' is served by the letter, so it cannot waive one');
            $this->assertTrue($inspection->letterIsRequired(),
                $sanction . ' owes a letter whatever is stored against the question');
        }
    }

    /** And a waiver stored under one is ignored rather than honoured. */
    public function test_a_waiver_stored_under_a_sanction_is_ignored(): void
    {
        $inspection = $this->inspection(
            [$this->officer()],
            [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_FINE],
            false
        );

        $this->assertFalse($inspection->letterWaived());
        $this->assertTrue($inspection->letterIsRequired());
        $this->assertTrue($inspection->mayBeFined());
    }

    /* ==============================================================
       The two categories left exactly as they were
       ============================================================== */

    /**
     * A desk review is answered by its report, whatever it decided.
     *
     * There is no premises to serve and no corrective action to demand
     * of anybody on a site nobody visited, so there is no letter and so
     * no question - and a waiver recorded against one changes nothing,
     * because nothing was ever waited for.
     */
    public function test_a_desk_review_is_untouched(): void
    {
        foreach ([null, true, false] as $answer) {
            $inspection = $this->inspection(
                [$this->officer()], [Inspection::DECISION_INCOMPLIANT], $answer, 'desk_review', 'ncp'
            );

            $this->assertFalse($inspection->isCompliant());
            $this->assertTrue($inspection->letterNeverApplies());
            $this->assertFalse($inspection->letterIsOptional());
            $this->assertFalse($inspection->letterIsRequired());
            $this->assertFalse($inspection->letterWaived());
            $this->assertFalse($inspection->mayBeFined());
            $this->assertNull($inspection->sealRefusal(),
                'the report seals on its own signatures, as it always has');
        }
    }

    /** And so is a substructure-stage construction visit, on the same footing. */
    public function test_a_substructure_visit_is_untouched(): void
    {
        foreach ([null, true, false] as $answer) {
            $inspection = $this->inspection(
                [$this->officer()], [Inspection::DECISION_INCOMPLIANT], $answer, 'construction', 'substructure'
            );

            $this->assertTrue($inspection->letterNeverApplies());
            $this->assertFalse($inspection->letterIsOptional());
            $this->assertFalse($inspection->letterIsRequired());
            $this->assertFalse($inspection->letterWaived());
            $this->assertFalse($inspection->mayBeFined());
            $this->assertNull($inspection->sealRefusal());
        }
    }

    /** A superstructure visit is a premises like any other, and does ask. */
    public function test_a_superstructure_visit_does_ask(): void
    {
        $inspection = $this->inspection(
            [$this->officer()], [Inspection::DECISION_INCOMPLIANT], null, 'construction', 'superstructure'
        );

        $this->assertFalse($inspection->letterNeverApplies());
        $this->assertTrue($inspection->letterIsOptional());
    }

    /* ==============================================================
       Null is not "no"
       ============================================================== */

    /**
     * Every inspection already on the record owes a letter exactly as it
     * did before the question existed.
     *
     * Null means the team was never asked, which is not the same as
     * their having answered no - and reading it as no would silently
     * waive the letter on every incompliant inspection in the register.
     */
    public function test_an_unanswered_question_still_owes_a_letter(): void
    {
        $inspection = $this->inspection([$this->officer()], [Inspection::DECISION_INCOMPLIANT], null);

        $this->assertTrue($inspection->letterIsOptional(), 'the question is open');
        $this->assertNull($inspection->letter_required, 'and unanswered');
        $this->assertTrue($inspection->letterIsRequired());
        $this->assertFalse($inspection->letterWaived());
        $this->assertNotNull($inspection->sealRefusal());
    }

    /** An inspection with no decision at all - the oldest records - likewise. */
    public function test_an_inspection_with_no_decision_still_owes_a_letter(): void
    {
        $inspection = $this->inspection([$this->officer()], null);

        $this->assertFalse($inspection->letterIsOptional());
        $this->assertTrue($inspection->letterIsRequired());
    }

    /* ==============================================================
       A letter follows: the report stays with the team
       ============================================================== */

    public function test_a_letter_answered_yes_keeps_the_report_with_the_team(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one], [Inspection::DECISION_INCOMPLIANT], true);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $this->assertTrue($inspection->fresh()->letterIsRequired());
        $this->assertNotNull($inspection->fresh()->sealRefusal(),
            'the team has signed, but the letter has not been written');

        $this->actingAs($director)
            ->post(route('report.sign', $report), ['password' => 'irrelevant'])
            ->assertStatus(422);

        $this->assertNull($report->fresh()->sealed_at);

        /* And the letter is theirs to write, which is what holds it. */
        $this->assertTrue($inspection->fresh()->letterMayBeDraftedBy($one));
    }

    /* ==============================================================
       No letter: the report lands on the Director's desk
       ============================================================== */

    public function test_a_waived_letter_sends_the_report_to_the_director(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one], [Inspection::DECISION_INCOMPLIANT], false);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $inspection = $inspection->fresh();

        $this->assertTrue($inspection->letterWaived());
        $this->assertFalse($inspection->letterIsRequired());
        $this->assertTrue($report->fresh()->teamHasSigned());
        $this->assertNull($inspection->sealRefusal(),
            'nothing is waited for: the report is now the Director of Inspection to seal');

        /* And it is on their desk, not merely unblocked: the seal is the
           signature they are owed, and the signing screen offers it
           rather than refusing after the certificate password - which is
           what sealRefusal() standing would have done. */
        $this->assertSame(Document::STAGE_DIRECTOR, $report->fresh()->signatureOwedBy($director));
        $this->assertContains(
            Document::STAGE_DIRECTOR, $report->fresh()->sealingStages(),
            'and that signature seals it'
        );
    }

    /** And no letter may be raised against it, because the team said none follows. */
    public function test_no_letter_may_be_drafted_on_a_waived_inspection(): void
    {
        $one      = $this->officer();
        $director = $this->officer('Director of Inspection');

        $inspection = $this->inspection([$one], [Inspection::DECISION_INCOMPLIANT], false);
        $report     = $this->report($inspection);
        $this->signedBy($report, $one);

        $this->assertFalse($inspection->fresh()->letterMayBeDraftedBy($one));
        $this->assertFalse($inspection->fresh()->letterMayBeDraftedBy($director));
    }

    /**
     * And no money either.
     *
     * A fine is confirmed against the letter that served it and
     * collected on that letter's reference, so a figure raised where no
     * letter follows could never be confirmed or collected. The symmetry
     * is the whole point of Inspection::mayBeFined(): wherever there is
     * no letter there is no money.
     */
    public function test_a_waived_letter_carries_no_fine(): void
    {
        $inspection = $this->inspection([$this->officer()], [Inspection::DECISION_INCOMPLIANT], false);

        $this->assertFalse($inspection->mayBeFined());
    }

    /* ==============================================================
       The form asks it
       ============================================================== */

    /**
     * The question is on the form, for the script to show.
     *
     * Rendered for every category it can apply to and shown or hidden by
     * the decision as it is chosen, because the decision is made on this
     * same form - there is nothing to ask at render time. What is
     * asserted here is that it is there to be shown.
     */
    public function test_the_form_carries_the_question(): void
    {
        $this->checklist('building');

        $body = $this->actingAs($this->officer())
            ->get(route('inspection.create', 'building'))
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('letter-question', $body);
        $this->assertStringContainsString('name="letter_required"', $body);
    }

    /**
     * And it starts open where the decision standing already opens it.
     *
     * Worked out server-side rather than left to the script, so an
     * officer editing a saved inspection does not watch the question
     * flash in on load - and one with scripting off is not asked for an
     * answer the page gives them no way to enter.
     */
    public function test_the_question_starts_open_on_an_incompliant_inspection(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspection([$officer], [Inspection::DECISION_INCOMPLIANT], false);

        $body = $this->actingAs($officer)
            ->get(route('inspection.edit', $inspection))
            ->assertOk()
            ->getContent();

        /* The block is rendered without the inline hide, and the answer
           already given is the one pressed. */
        $this->assertMatchesRegularExpression(
            '/id="letter-question"(?![^>]*display:none)/', $body
        );
        $this->assertMatchesRegularExpression(
            '/name="letter_required" value="0"[^>]*checked/', $body
        );
    }

    /** And closed where the decision names a sanction the letter serves. */
    public function test_the_question_starts_closed_on_a_sanction(): void
    {
        $officer    = $this->officer();
        $inspection = $this->inspection(
            [$officer], [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_FINE]
        );

        $body = $this->actingAs($officer)
            ->get(route('inspection.edit', $inspection))
            ->assertOk()
            ->getContent();

        $this->assertMatchesRegularExpression(
            '/id="letter-question"[^>]*display:none/', $body
        );
    }

    /** And a desk review's form does not carry it at all - it owes no letter to waive. */
    public function test_a_desk_review_form_does_not_ask(): void
    {
        $this->checklist('desk_review', 'ncp');

        $body = $this->actingAs($this->officer())
            ->get(route('inspection.create', 'desk_review'))
            ->assertOk()
            ->getContent();

        $this->assertStringNotContainsString('name="letter_required"', $body);
    }

    /* ==============================================================
       The form and the model answer alike
       ============================================================== */

    /**
     * The validator and the model asked over the same input.
     *
     * Inspection::letterIsOptional() reads a saved record;
     * InspectionController::letterIsOptionalFor() reads the form, which
     * is the only place the question can be asked while the record is
     * still being written. Two definitions of one rule drift, and the
     * drift would be silent: a form that stopped asking would waive
     * every letter by omission, and one that asked where the model says
     * no would refuse an inspection that is perfectly in order.
     *
     * So each shape is put through the form once with no answer and
     * once with one, and what the form did is checked against what the
     * model says of the record it produced.
     *
     * @return array<string, array{0: string, 1: array<int, string>, 2: ?string, 3: bool}>
     */
    public static function letterQuestionShapes(): array
    {
        return [
            'a plain incompliant building' => [
                'building', [Inspection::DECISION_INCOMPLIANT], null, true,
            ],
            'a compliant building' => [
                'building', [Inspection::DECISION_COMPLIANT], null, false,
            ],
            'incompliant with a fine' => [
                'building', [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_FINE], null, false,
            ],
            'a removal order' => [
                'building', [Inspection::DECISION_REMOVAL], null, false,
            ],
            'an incompliant desk review' => [
                'desk_review', [Inspection::DECISION_INCOMPLIANT], 'ncp', false,
            ],
            'an incompliant substructure visit' => [
                'construction', [Inspection::DECISION_INCOMPLIANT], 'substructure', false,
            ],
            'an incompliant superstructure visit' => [
                'construction', [Inspection::DECISION_INCOMPLIANT], 'superstructure', true,
            ],
        ];
    }

    /**
     * @param  array<int, string>  $decision
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('letterQuestionShapes')]
    public function test_the_form_asks_exactly_where_the_model_says_it_is_open(
        string $code, array $decision, ?string $stage, bool $open
    ): void {
        $officer = $this->officer();
        $item    = $this->checklist($code, $stage);

        /* The stage is named in building_status on a construction form
           and in stage everywhere else - the one reason
           letterIsOptionalFor() reads the request rather than a model.
           And a desk review cannot be completed without saying what the
           applicant must do, since no letter follows one to say it. */
        $form = array_merge(
            $this->payload($officer),
            [
                'action'   => 'complete',
                'decision' => $decision,
                'answers'  => [$item => ['status' => 'no']],
            ],
            $code === 'construction'
                ? ['building_status' => ucfirst((string) $stage)]
                : ($stage ? ['stage' => $stage] : []),
            $code === 'desk_review'
                ? ['recommendations' => 'The application must be resubmitted with a site plan.']
                : [],
        );

        /* Asked with no answer. Open means refused; closed means the
           question was never put, so nothing is missing. */
        $response = $this->actingAs($officer)
            ->post(route('inspection.store', $code), $form);

        if ($open) {
            $response->assertSessionHasErrors('letter_required');
        } else {
            $response->assertSessionHasNoErrors();
        }

        /* And now with one, which a closed question must refuse. */
        $withAnswer = $this->actingAs($this->officer())
            ->post(route('inspection.store', $code), array_merge($form, [
                'letter_required' => '1',
            ]));

        if ($open) {
            $withAnswer->assertSessionHasNoErrors();
        } else {
            $withAnswer->assertSessionHasErrors('letter_required');
        }

        /* The record the form produced, asked the same question. */
        $saved = Inspection::where('type_code', $code)->latest('id')->firstOrFail();

        $this->assertSame($open, $saved->letterIsOptional(),
            'the model and the form must answer alike for ' . $code);
    }

    /* ==============================================================
       The form holds the officer to the same rule
       ============================================================== */

    public function test_completing_a_plain_incompliant_inspection_demands_an_answer(): void
    {
        $officer = $this->officer();
        $item    = $this->checklist('building');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'), array_merge($this->payload($officer), [
                'action'   => 'complete',
                'decision' => [Inspection::DECISION_INCOMPLIANT],
                'answers'  => [$item => ['status' => 'no']],
            ]))
            ->assertSessionHasErrors('letter_required');

        $this->assertNull(Inspection::where('type_code', 'building')->first());
    }

    /** A draft is still a draft: an officer part-way through has not decided yet. */
    public function test_a_draft_saves_without_an_answer(): void
    {
        $officer = $this->officer();
        $this->checklist('building');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'), array_merge($this->payload($officer), [
                'decision' => [Inspection::DECISION_INCOMPLIANT],
            ]))
            ->assertSessionHasNoErrors();

        $this->assertNull(
            Inspection::where('type_code', 'building')->firstOrFail()->letter_required
        );
    }

    public function test_the_answer_is_recorded(): void
    {
        foreach (['1' => true, '0' => false] as $posted => $expected) {
            $officer = $this->officer();
            $item    = $this->checklist('building');

            $this->actingAs($officer)
                ->post(route('inspection.store', 'building'), array_merge($this->payload($officer), [
                    'action'          => 'complete',
                    'name'            => 'PREMISES ' . $posted,
                    'decision'        => [Inspection::DECISION_INCOMPLIANT],
                    'letter_required' => $posted,
                    'answers'         => [$item => ['status' => 'no']],
                ]))
                ->assertSessionHasNoErrors();

            $inspection = Inspection::where('inspector_id', $officer->id)->firstOrFail();

            $this->assertSame($expected, $inspection->letter_required);
            $this->assertSame($expected, $inspection->letterIsRequired());
        }
    }

    /**
     * An answer where the question is closed is refused, not dropped.
     *
     * A form that quietly discarded it would let a team believe they had
     * waived the letter on a fine.
     */
    public function test_an_answer_on_a_closed_question_is_refused(): void
    {
        $officer = $this->officer();
        $item    = $this->checklist('building');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'), array_merge($this->payload($officer), [
                'action'          => 'complete',
                'decision'        => [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_FINE],
                'letter_required' => '0',
                'answers'         => [$item => ['status' => 'no']],
            ]))
            ->assertSessionHasErrors('letter_required');
    }

    /** A desk review is not asked, so it cannot answer. */
    public function test_a_desk_review_cannot_waive_a_letter_it_never_owed(): void
    {
        $officer = $this->officer();
        $item    = $this->checklist('desk_review', 'ncp');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'desk_review'), array_merge($this->payload($officer), [
                'action'          => 'complete',
                'stage'           => 'ncp',
                'recommendations' => 'The application must be resubmitted with a site plan.',
                'decision'        => [Inspection::DECISION_INCOMPLIANT],
                'letter_required' => '0',
                'answers'         => [$item => ['status' => 'no']],
            ]))
            ->assertSessionHasErrors('letter_required');
    }

    /**
     * Nor may a letter be waived while the faults carry money.
     *
     * The fine is proposed on the sealed report and confirmed by the
     * Secretary against the letter that served it, so a waiver here
     * would strand the figure: raised, and never confirmable. The
     * officer is told which faults to take off the record.
     */
    public function test_a_waiver_is_refused_while_priced_faults_are_recorded(): void
    {
        $this->seed(FaultScheduleSeeder::class);

        $fault = Fault::with('sanctions')->get()
            ->first(fn ($f) => $f->sanctions->where('amount', '>', 0)->isNotEmpty());

        $this->assertNotNull($fault, 'the schedule should hold a priced sanction');

        $sanction = $fault->sanctions->where('amount', '>', 0)->first();

        $officer = $this->officer();
        $item    = $this->checklist('building');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'), array_merge($this->payload($officer), [
                'action'            => 'complete',
                'building_category' => $sanction->scope,
                'decision'          => [Inspection::DECISION_INCOMPLIANT],
                'letter_required'   => '0',
                'faults'            => [$fault->id => ['selected' => '1', 'scope' => $sanction->scope]],
                'answers'           => [$item => ['status' => 'no']],
            ]))
            ->assertSessionHasErrors('letter_required');
    }

    /** The same faults with a letter following are accepted. */
    public function test_priced_faults_are_accepted_where_a_letter_follows(): void
    {
        $this->seed(FaultScheduleSeeder::class);

        $fault = Fault::with('sanctions')->get()
            ->first(fn ($f) => $f->sanctions->where('amount', '>', 0)->isNotEmpty());

        $sanction = $fault->sanctions->where('amount', '>', 0)->first();

        $officer = $this->officer();
        $item    = $this->checklist('building');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'), array_merge($this->payload($officer), [
                'action'            => 'complete',
                'building_category' => $sanction->scope,
                'decision'          => [Inspection::DECISION_INCOMPLIANT],
                'letter_required'   => '1',
                'faults'            => [$fault->id => ['selected' => '1', 'scope' => $sanction->scope]],
                'answers'           => [$item => ['status' => 'no']],
            ]))
            ->assertSessionHasNoErrors();

        $inspection = Inspection::where('inspector_id', $officer->id)->firstOrFail();

        $this->assertTrue($inspection->letter_required);
        $this->assertTrue($inspection->mayBeFined());
    }

    /**
     * An edit that closes the question clears the answer under it.
     *
     * A team that waived the letter and then added a fine must not be
     * left with a stored waiver beneath a sanction the letter serves.
     */
    public function test_adding_a_sanction_clears_a_standing_waiver(): void
    {
        $officer = $this->officer();
        $item    = $this->checklist('building');

        $this->actingAs($officer)
            ->post(route('inspection.store', 'building'), array_merge($this->payload($officer), [
                'action'          => 'complete',
                'decision'        => [Inspection::DECISION_INCOMPLIANT],
                'letter_required' => '0',
                'answers'         => [$item => ['status' => 'no']],
            ]))
            ->assertSessionHasNoErrors();

        $inspection = Inspection::where('inspector_id', $officer->id)->firstOrFail();
        $this->assertFalse($inspection->letter_required);

        $this->actingAs($officer)
            ->put(route('inspection.update', $inspection), array_merge($this->payload($officer), [
                'action'   => 'complete',
                'decision' => [Inspection::DECISION_INCOMPLIANT, Inspection::DECISION_FINE],
                'answers'  => [$item => ['status' => 'no']],
            ]))
            ->assertSessionHasNoErrors();

        $inspection = $inspection->fresh();

        $this->assertNull($inspection->letter_required,
            'the question is closed, so the answer under it goes');
        $this->assertTrue($inspection->letterIsRequired());
        $this->assertFalse($inspection->letterWaived());
    }
}
