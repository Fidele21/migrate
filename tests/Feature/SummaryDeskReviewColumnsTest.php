<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\Entity;
use App\Models\Inspection;
use App\Models\OscAction;
use App\Models\User;
use App\Services\TypeSummary;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The Summary's desk review table carries what the One Stop Center did.
 *
 * Every other column in the Summary is a fact the Unit recorded on the
 * inspection — a verdict, a fault from the sanctions schedule, a
 * checklist question answered no. These three are not. A desk review is
 * read at the Unit's desk and then acted on at the Center's counter days
 * later, and nothing on the inspection row says whether the permit was
 * cancelled or amended.
 *
 * So the three are asked of OscRegister, with the very queries the
 * Center's own review list counts with — which is the whole point of
 * them being here at all. An executive reading the Summary and an
 * officer reading the Center's register must not be able to come away
 * with two different numbers for the same week.
 *
 * What is pinned down here:
 *
 *   THE COLUMNS EXIST     and are headed in the register's own words.
 *
 *   REVIEWED IS THE       the register's own gate: sealed, completed and
 *   REGISTER'S GATE       carrying a finding. A draft is in the table's
 *                         total and not in this column.
 *
 *   REVOKED AND MODIFIED  count the Center's two decisions, and only
 *                         where the action was marked as settling the
 *                         matter.
 *
 *   EVERY FIGURE OPENS    its own rows, which is true of every figure in
 *   WHAT IT COUNTED       this panel and must stay true of these.
 *
 * See App\Services\TypeSummary's 'osc' source, and OscRegister.
 */
class SummaryDeskReviewColumnsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    /* ==============================================================
       Fixtures
       ============================================================== */

    private function mayor(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Lord Mayor');

        return $user->fresh();
    }

    private function inspector(): User
    {
        $user = User::factory()->create([
            'is_active'   => true,
            'district_id' => District::where('code', 'GASABO')->value('id'),
        ]);
        $user->assignRole('Inspector');

        return $user->fresh();
    }

    private function premises(string $district = 'Gasabo'): Entity
    {
        return Entity::create([
            'type_code' => 'BUILDING',
            'name'      => 'PARCEL ' . fake()->unique()->numberBetween(1000, 99999),
            'owner'     => 'MUKAMANA Alice',
            'upi'       => '1/' . fake()->unique()->numberBetween(10, 99) . '/02/03/'
                         . fake()->unique()->numberBetween(1000, 9999),
            'district'  => $district,
            'sector'    => 'Remera',
            'cell'      => 'Rukiri I',
            'latitude'  => -1.9536,
            'longitude' => 30.1044,
        ])->recordPrimaryParcel();
    }

    /**
     * A desk review.
     *
     * Sealed, completed and decided by default, which is the whole of
     * what OscRegister::presentable() admits. $sealed false leaves the
     * report open, which is how a draft is made: still a desk review
     * inspection, and so still in the table's total, but nothing the
     * Center may act on.
     */
    private function review(
        string $decision = Inspection::DECISION_INCOMPLIANT,
        bool $sealed = true,
        string $district = 'Gasabo',
    ): Inspection {
        $inspector = $this->inspector();

        $review = Inspection::create([
            'entity_id'       => $this->premises($district)->id,
            'type_code'       => 'desk_review',
            'stage'           => 'ncp',
            'inspection_date' => now()->subDays(10)->toDateString(),
            'reviewed_on'     => now()->subDays(10)->toDateString(),
            'inspector_id'    => $inspector->id,
            'inspector_name'  => $inspector->name,
            'district_id'     => District::where('name', $district)->value('id'),
            'status'          => Inspection::COMPLETED,
            'decision'        => [$decision],
        ]);

        $review->documents()->create([
            'type'        => 'report',
            'status'      => $sealed ? 'approved' : 'draft',
            'district_id' => $review->district_id,
            'title'       => 'Desk review report',
            'created_by'  => $inspector->id,
            'sealed_at'   => $sealed ? now() : null,
        ]);

        return $review;
    }

    /** What the Center decided, recorded as the Center records it. */
    private function acted(Inspection $review, string $action, bool $resolved = true): OscAction
    {
        return OscAction::create([
            'inspection_id' => $review->id,
            'upi'           => $review->entity->upi,
            'action'        => $action,
            'detail'        => 'Recorded at the counter.',
            'acted_on'      => now()->toDateString(),
            'resolved'      => $resolved,
            'actor_id'      => $this->inspector()->id,
            'actor_role'    => 'OSC Team Leader',
        ]);
    }

    private function table(array $filters = []): array
    {
        return app(TypeSummary::class)->table($filters, 'desk_review');
    }

    private function figure(array $table, string $column, ?string $place = null): int
    {
        $row = collect($table['rows'])->firstWhere('place', $place);

        return collect($row['figures'])->firstWhere('name', $column)['count'];
    }

    /* ==============================================================
       The columns
       ============================================================== */

    /** Headed in the register's own words, so the two plainly agree. */
    public function test_the_desk_review_table_carries_the_centers_three_columns(): void
    {
        $this->review();

        $labels = collect($this->table()['columns'])->pluck('label')->all();

        foreach (['Total Inspection', 'Comply', 'Non Comply',
                  'Reviewed', 'Revoked Permit', 'Modification'] as $label) {
            $this->assertContains($label, $labels);
        }
    }

    /** And the panel draws them. */
    public function test_the_panel_draws_the_centers_three_columns(): void
    {
        $this->review();

        $html = $this->actingAs($this->mayor())
            ->get(route('dashboard.list', ['pane' => 'summary-panel']))
            ->assertOk()->getContent();

        foreach (['Reviewed', 'Revoked Permit', 'Modification'] as $label) {
            $this->assertStringContainsString($label, $html);
        }
    }

    /* ==============================================================
       Reviewed
       ============================================================== */

    /**
     * "Reviewed" is the register's gate and not the table's total.
     *
     * A review whose report is still open is a desk review inspection
     * and is counted in Total Inspection, because that column counts
     * what the Unit did. It is not something the Center may act on, so
     * it is not counted here. The two columns differing is the finding,
     * not a fault.
     */
    public function test_reviewed_counts_only_what_the_center_may_act_on(): void
    {
        $this->review(Inspection::DECISION_INCOMPLIANT, sealed: true);
        $this->review(Inspection::DECISION_COMPLIANT,   sealed: true);
        $this->review(Inspection::DECISION_INCOMPLIANT, sealed: false);

        $table = $this->table();

        $this->assertSame(3, $this->figure($table, 'total'));
        $this->assertSame(2, $this->figure($table, 'reviewed'));
    }

    /* ==============================================================
       Revoked and modified
       ============================================================== */

    public function test_revoked_and_modification_count_the_centers_two_decisions(): void
    {
        $revoked = $this->review();
        $this->acted($revoked, OscAction::PERMIT_REVOKED);

        $modified = $this->review();
        $this->acted($modified, OscAction::PERMIT_MODIFICATION);

        /* Incompliant and nothing recorded that settles it - the
           Center's "Pending". It belongs to neither column. */
        $this->review();

        /* And one the Center noted progress on without settling it,
           which is the case answeredSinceDecision() exists for. */
        $noted = $this->review();
        $this->acted($noted, OscAction::PERMIT_REVOKED, resolved: false);

        $table = $this->table();

        $this->assertSame(4, $this->figure($table, 'total'));
        $this->assertSame(4, $this->figure($table, 'reviewed'));
        $this->assertSame(1, $this->figure($table, 'revoked'));
        $this->assertSame(1, $this->figure($table, 'modified'));
    }

    /**
     * A compliant review is in neither, however the Center noted it.
     *
     * The two states are carved out of the incompliant reviews and
     * nowhere else - see OscRegister::standingQuery() - and this panel
     * reads that query rather than restating the rule.
     */
    public function test_a_compliant_review_is_in_neither_decision_column(): void
    {
        $complied = $this->review(Inspection::DECISION_COMPLIANT);
        $this->acted($complied, OscAction::PERMIT_MODIFICATION);

        $table = $this->table();

        $this->assertSame(1, $this->figure($table, 'comply'));
        $this->assertSame(1, $this->figure($table, 'reviewed'));
        $this->assertSame(0, $this->figure($table, 'revoked'));
        $this->assertSame(0, $this->figure($table, 'modified'));
    }

    /* ==============================================================
       Narrowing, and the rows behind a figure
       ============================================================== */

    /** The three answer the scope, the same as every other column. */
    public function test_the_centers_columns_answer_to_the_place_filter(): void
    {
        $gasabo = $this->review(district: 'Gasabo');
        $this->acted($gasabo, OscAction::PERMIT_REVOKED);

        $kicukiro = $this->review(district: 'Kicukiro');
        $this->acted($kicukiro, OscAction::PERMIT_REVOKED);

        $this->assertSame(2, $this->figure($this->table(), 'revoked'));
        $this->assertSame(1, $this->figure($this->table(['district' => 'Gasabo']), 'revoked'));

        /* And by place within the scope: city-wide the rows are
           districts, and each district's own row counts its own. */
        $this->assertSame(1, $this->figure($this->table(), 'revoked', 'Gasabo'));
        $this->assertSame(1, $this->figure($this->table(), 'revoked', 'Kicukiro'));
    }

    /**
     * Every figure opens exactly the rows it counted.
     *
     * The one promise this whole panel makes. A column answered by a
     * different service than the rest of the table is the column most
     * likely to break it, which is why it is asserted here rather than
     * assumed from the existing coverage.
     */
    public function test_each_center_figure_opens_the_reviews_it_counted(): void
    {
        $revoked = $this->review();
        $this->acted($revoked, OscAction::PERMIT_REVOKED);

        $modified = $this->review();
        $this->acted($modified, OscAction::PERMIT_MODIFICATION);

        $this->review();

        foreach (['reviewed' => 3, 'revoked' => 1, 'modified' => 1] as $column => $expected) {
            $rows = app(TypeSummary::class)->rows([], 'desk_review', $column);

            $this->assertSame(
                $expected,
                $rows['total'],
                "The $column column and the rows behind it disagree."
            );
        }

        /* And they are the right reviews, not merely the right count. */
        $this->assertSame(
            [$revoked->id],
            collect(app(TypeSummary::class)->rows([], 'desk_review', 'revoked')['rows'])
                ->pluck('id')->all()
        );
    }
}
