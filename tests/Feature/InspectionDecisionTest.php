<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * What the inspection team decided, asked directly rather than read
 * off the score.
 *
 * Compliance was judged by percentage alone until now, banded into
 * four outcomes. The team may now say which of five applies - the
 * fifth because a score alone cannot say whether an improvement
 * notice carries a fine or not - and where they have, that decision
 * is the one every other reader of the inspection agrees with: the
 * register, the report, the letter screen. Where they have not, the
 * score still decides, exactly as it always has. See
 * Inspection::band().
 */
class InspectionDecisionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function officer(): User
    {
        $user = User::factory()->create([
            'is_active' => true, 'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        /* The work is theirs: a field officer may only start the
           categories dispatched to them. See TestCase. */
        $this->dispatchEveryActivityTo($user);

        return $user->fresh();
    }

    private function entity(): Entity
    {
        return Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PREMISES ' . fake()->unique()->numberBetween(1000, 99999),
            'district'  => 'Gasabo',
            'sector'    => 'Remera',
        ]);
    }

    private function inspection(array $overrides = []): Inspection
    {
        $officer = $this->officer();

        return Inspection::create(array_merge([
            'entity_id'       => $this->entity()->id,
            'type_code'       => 'building',
            'inspection_date' => now()->toDateString(),
            'inspector_id'    => $officer->id,
            'inspector_name'  => $officer->name,
            'district_id'     => $officer->district_id,
            'status'          => 'completed',
            'compliance'      => 80,
        ], $overrides));
    }

    /* ==============================================================
       The decision, once made, is the one answer
       ============================================================== */

    public function test_a_recorded_decision_overrides_the_score(): void
    {
        $inspection = $this->inspection([
            'compliance' => 95, // would otherwise band as "Improvement notice and fine"
            'decision'   => [Inspection::DECISION_PERMANENT_CLOSURE],
        ]);

        $band = $inspection->band();

        $this->assertSame('Permanent closure', $band['label']);
        $this->assertSame('permanent_closure', $band['key']);
        $this->assertSame('poor', $band['tone']);
    }

    /**
     * More than one decision may now be chosen for the same inspection.
     * band() still owes every other reader one answer, so it is the
     * most severe of them - but decisions() still names them all, for
     * the report and the register entry that want the whole picture.
     */
    public function test_more_than_one_decision_may_be_chosen_together(): void
    {
        $inspection = $this->inspection([
            'compliance' => 50,
            'decision'   => [Inspection::DECISION_FINE, Inspection::DECISION_REMOVAL],
        ]);

        $band = $inspection->band();

        $this->assertSame('removal', $band['key'], 'removal is the more severe of the two');
        $this->assertSame(['fine', 'removal'], $inspection->decisions());
        $this->assertTrue($inspection->hasDecision(Inspection::DECISION_FINE));
        $this->assertTrue($inspection->hasDecision(Inspection::DECISION_REMOVAL));
        $this->assertFalse($inspection->isCompliant());
    }

    /** Compliant means nothing else applies, so it never reads as true merely for being present. */
    public function test_compliant_is_not_true_when_combined_with_another_decision(): void
    {
        $inspection = $this->inspection([
            'compliance' => 99,
            'decision'   => [Inspection::DECISION_COMPLIANT, Inspection::DECISION_FINE],
        ]);

        $this->assertFalse($inspection->isCompliant());
    }

    /** With no decision recorded, the score still decides - nothing has changed for it. */
    public function test_with_no_decision_the_score_still_decides(): void
    {
        $inspection = $this->inspection(['compliance' => 99]);

        $this->assertSame('Compliant', $inspection->band()['label']);
    }

    /**
     * A score of 95% would read "Improvement notice and fine" under the
     * old four bands - the one thing a mark alone could never say is
     * which of the two actually follows. The team's own fifth choice
     * answers that.
     */
    public function test_improvement_letter_and_fine_are_told_apart(): void
    {
        $letterOnly = $this->inspection(['compliance' => 95, 'decision' => [Inspection::DECISION_IMPROVEMENT_LETTER]]);
        $withFine   = $this->inspection(['compliance' => 95, 'decision' => [Inspection::DECISION_FINE]]);

        $this->assertSame('Improvement letter', $letterOnly->band()['label']);
        $this->assertSame('Fine', $withFine->band()['label']);
        $this->assertNotSame($letterOnly->band()['label'], $withFine->band()['label']);
    }

    /** The decision wins even over a petrol siting violation - "instead of", not "alongside". */
    public function test_the_decision_overrides_a_siting_violation_too(): void
    {
        $officer = $this->officer();
        $entity  = Entity::create([
            'type_code' => 'PETROL', 'name' => 'A STATION', 'district' => 'Gasabo', 'zoning' => 'W2',
        ]);

        $inspection = Inspection::create([
            'entity_id' => $entity->id, 'type_code' => 'petrol',
            'inspection_date' => now()->toDateString(), 'inspector_id' => $officer->id,
            'inspector_name' => $officer->name, 'district_id' => $officer->district_id,
            'status' => 'completed', 'compliance' => 90,
            'decision' => [Inspection::DECISION_COMPLIANT],
        ]);

        // A wetland zoning code alone would otherwise force a siting violation.
        $this->assertTrue($inspection->hasSitingViolation());
        $this->assertSame('Compliant', $inspection->band()['label']);
        $this->assertTrue($inspection->isCompliant());
    }

    public function test_is_compliant_agrees_with_the_decision(): void
    {
        $compliant = $this->inspection(['compliance' => 40, 'decision' => [Inspection::DECISION_COMPLIANT]]);
        $notCompliant = $this->inspection(['compliance' => 99, 'decision' => [Inspection::DECISION_TEMPORARY_CLOSURE]]);

        $this->assertTrue($compliant->isCompliant());
        $this->assertFalse($notCompliant->isCompliant());
    }

    /* ==============================================================
       Recording it
       ============================================================== */

    public function test_the_form_offers_all_six_decisions(): void
    {
        $this->checklist('building', null);

        $this->actingAs($this->officer())->get(route('inspection.create', 'building'))
            ->assertOk()
            ->assertSee('Compliant')
            ->assertSee('Improvement letter')
            ->assertSee('Fine')
            ->assertSee('Removal')
            ->assertSee('Temporary closure')
            ->assertSee('Permanent closure');
    }

    public function test_saving_a_decision_persists_it(): void
    {
        $this->checklist('building', null);
        $officer = $this->officer();

        $this->actingAs($officer)->post(route('inspection.store', 'building'), [
            'action'          => 'draft',
            'visit_type'      => 'routine',
            'name'            => 'HARRINGTON GOLF RESIDENCES',
            'inspection_date' => '2026-09-20',
            'owner'           => 'MURERWA ANNET',
            'telephone'       => '0788123456',
            'zonings'          => ['R1'],
            'use_type'        => 'Residential',
            'district'        => 'Gasabo',
            'sector'          => 'Remera',
            'cell'            => 'Rukiri I',
            'upis'            => ['1/02/13/02/762'],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'            => [['user_id' => $officer->id]],
            'decision'        => [Inspection::DECISION_FINE, Inspection::DECISION_REMOVAL],
        ])->assertSessionHasNoErrors();

        $inspection = Inspection::where('type_code', 'building')->firstOrFail();

        $this->assertSame(
            [Inspection::DECISION_FINE, Inspection::DECISION_REMOVAL],
            $inspection->decisions()
        );
    }

    /** Compliant cannot be submitted alongside anything else. */
    public function test_compliant_combined_with_another_decision_is_refused(): void
    {
        $this->checklist('building', null);
        $officer = $this->officer();

        $this->actingAs($officer)->post(route('inspection.store', 'building'), [
            'action'          => 'draft',
            'visit_type'      => 'routine',
            'name'            => 'HARRINGTON GOLF RESIDENCES',
            'inspection_date' => '2026-09-20',
            'owner'           => 'MURERWA ANNET',
            'telephone'       => '0788123456',
            'zonings'          => ['R1'],
            'use_type'        => 'Residential',
            'district'        => 'Gasabo',
            'sector'          => 'Remera',
            'cell'            => 'Rukiri I',
            'upis'            => ['1/02/13/02/762'],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'            => [['user_id' => $officer->id]],
            'decision'        => [Inspection::DECISION_COMPLIANT, Inspection::DECISION_FINE],
        ])->assertSessionHasErrors('decision');
    }

    public function test_leaving_the_decision_blank_saves_with_no_decision(): void
    {
        $this->checklist('building', null);
        $officer = $this->officer();

        $this->actingAs($officer)->post(route('inspection.store', 'building'), [
            'action'          => 'draft',
            'visit_type'      => 'routine',
            'name'            => 'HARRINGTON GOLF RESIDENCES',
            'inspection_date' => '2026-09-20',
            'owner'           => 'MURERWA ANNET',
            'telephone'       => '0788123456',
            'zonings'          => ['R1'],
            'use_type'        => 'Residential',
            'district'        => 'Gasabo',
            'sector'          => 'Remera',
            'cell'            => 'Rukiri I',
            'upis'            => ['1/02/13/02/762'],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'            => [['user_id' => $officer->id]],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('inspections', [
            'type_code' => 'building',
            'decision'  => null,
        ]);
    }

    public function test_an_invented_decision_is_refused(): void
    {
        $this->checklist('building', null);
        $officer = $this->officer();

        $this->actingAs($officer)->post(route('inspection.store', 'building'), [
            'action'          => 'draft',
            'visit_type'      => 'routine',
            'name'            => 'HARRINGTON GOLF RESIDENCES',
            'inspection_date' => '2026-09-20',
            'owner'           => 'MURERWA ANNET',
            'telephone'       => '0788123456',
            'zonings'          => ['R1'],
            'use_type'        => 'Residential',
            'district'        => 'Gasabo',
            'sector'          => 'Remera',
            'cell'            => 'Rukiri I',
            'upis'            => ['1/02/13/02/762'],
            /* Where the premises stands. Required to complete an
               inspection: on a parcel carrying several buildings it
               is the one fact that says which building was seen. A
               draft still saves without it. */
            'latitude'        => '-1.9441',
            'longitude'       => '30.0619',
            'team'            => [['user_id' => $officer->id]],
            'decision'        => 'shrug',
        ])->assertSessionHasErrors('decision');
    }

    /** A published checklist with one section and two items, for the drafting form. */
    private function checklist(string $typeCode, ?string $stage): void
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

        for ($i = 1; $i <= 2; $i++) {
            DB::table('checklist_items')->insert([
                'section_id'     => $sectionId,
                'item_code'      => '1.' . $i,
                'label'          => 'Requirement ' . $i,
                'max_score'      => 10,
                'sort_order'     => $i,
                'allows_na'      => true,
                'is_prohibition' => false,
                'created_at'     => now(),
                'updated_at'     => now(),
            ]);
        }
    }
}
