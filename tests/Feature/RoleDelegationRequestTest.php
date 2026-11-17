<?php

namespace Tests\Feature;

use App\Mail\DelegationNotice;
use App\Models\District;
use App\Models\RoleDelegation;
use App\Models\User;
use App\Support\Kigali;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Asking a colleague to stand in, and their answer.
 *
 * The authority itself is held in RoleDelegationTest. This is about how
 * a handover comes to exist: who may ask, who may be asked, who may
 * answer, and the collisions that must not be allowed to happen - two
 * stand-ins for one office, or one officer standing in twice, either of
 * which would put the chain back where it started with two people
 * holding a stage meant for one.
 */
class RoleDelegationRequestTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
        RoleDelegation::forgetOffices();
        Mail::fake();
    }

    private function officer(string $name, string $role, ?string $district = 'GASABO'): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'position'    => $role,
            'district_id' => $district ? District::where('code', $district)->value('id') : null,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    private function ask(User $from, User $to, array $overrides = []): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($from)->post(route('delegation.store'), array_merge([
            'delegate_id' => $to->id,
            'starts_on'   => Kigali::today()->toDateString(),
            'ends_on'     => Kigali::today()->addDays(7)->toDateString(),
            'reason'      => 'Annual leave',
        ], $overrides));
    }

    /* ==============================================================
       Who may hand an office over
       ============================================================== */

    public function test_only_the_three_single_holder_offices_may_hand_over(): void
    {
        $inspector = $this->officer('EUGENE', 'Inspector');

        $this->actingAs($inspector)->get(route('delegation.create'))->assertForbidden();

        $this->assertNull($inspector->officeToDelegate());
        $this->assertSame('Director of Inspection',
            $this->officer('DIRECTOR', 'Director of Inspection')->officeToDelegate());
        $this->assertSame('Chief Inspector',
            $this->officer('CHIEF', 'Chief Inspector', null)->officeToDelegate());
    }

    /**
     * Oversight cannot cover the chain it oversees.
     *
     * The Mayors and the DEA are city-wide and hold almost everything the
     * Chief Inspector holds, so they look like candidates. They are not:
     * document.approve is withheld from them on purpose, and an office
     * they cannot exercise is not one they can cover.
     */
    public function test_oversight_roles_neither_hand_over_nor_stand_in(): void
    {
        $mayor = $this->officer('LORD MAYOR', 'Lord Mayor', null);
        $chief = $this->officer('CHIEF', 'Chief Inspector', null);

        $this->assertNull($mayor->officeToDelegate());

        $this->ask($chief, $mayor)->assertSessionHasErrors('delegate_id');
        $this->assertSame(0, RoleDelegation::count());
    }

    public function test_a_director_may_only_ask_an_inspector_of_their_own_district(): void
    {
        $director  = $this->officer('DIRECTOR GASABO', 'Director of Inspection', 'GASABO');
        $elsewhere = $this->officer('THIERRY', 'Inspector', 'KICUKIRO');

        $this->ask($director, $elsewhere)->assertSessionHasErrors('delegate_id');
        $this->assertSame(0, RoleDelegation::count());

        $own = $this->officer('EUGENE', 'Inspector', 'GASABO');

        $this->assertTrue($director->standInCandidates()->contains('id', $own->id));
        $this->assertFalse($director->standInCandidates()->contains('id', $elsewhere->id));
    }

    public function test_the_two_city_offices_cover_each_other(): void
    {
        $senior = $this->officer('SENIOR', 'Senior Inspector', null);
        $chief  = $this->officer('CHIEF', 'Chief Inspector', null);

        $this->assertTrue($senior->standInCandidates()->contains('id', $chief->id));
        $this->assertTrue($chief->standInCandidates()->contains('id', $senior->id));

        $this->ask($senior, $chief)->assertRedirect(route('delegation.index'));

        $this->assertSame(RoleDelegation::REQUESTED,
            RoleDelegation::first()->status);
    }

    public function test_an_officer_cannot_hand_their_office_to_themselves(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');

        $this->ask($director, $director)->assertSessionHasErrors('delegate_id');
    }

    public function test_a_borrowed_office_cannot_be_handed_on_again(): void
    {
        $chief  = $this->officer('CHIEF', 'Chief Inspector', null);
        $senior = $this->officer('SENIOR', 'Senior Inspector', null);

        /* The Senior Inspector is covering for the Chief. They may not
           now pass an office on: authority would arrive somewhere by a
           route nobody agreed to, and the officer who handed it over
           would not know who was holding it. */
        RoleDelegation::create([
            'delegator_id' => $chief->id, 'delegate_id' => $senior->id,
            'office' => 'Chief Inspector', 'district_id' => null,
            'starts_on' => Kigali::today(), 'ends_on' => Kigali::today()->addDays(5),
            'status' => RoleDelegation::ACCEPTED, 'requested_at' => now(), 'responded_at' => now(),
        ]);

        $this->ask($senior->fresh(), $chief)->assertSessionHasErrors('delegate_id');
    }

    /* ==============================================================
       Dates
       ============================================================== */

    public function test_a_handover_cannot_begin_in_the_past(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->ask($director, $standIn, [
            'starts_on' => Kigali::today()->subDay()->toDateString(),
        ])->assertSessionHasErrors('starts_on');
    }

    public function test_the_last_day_cannot_fall_before_the_first(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->ask($director, $standIn, [
            'starts_on' => Kigali::today()->addDays(5)->toDateString(),
            'ends_on'   => Kigali::today()->addDays(2)->toDateString(),
        ])->assertSessionHasErrors('ends_on');
    }

    public function test_a_handover_may_begin_today(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        /* Leave is not always planned in advance. */
        $this->ask($director, $standIn, [
            'starts_on' => Kigali::today()->toDateString(),
        ])->assertRedirect(route('delegation.index'));
    }

    /* ==============================================================
       Answering
       ============================================================== */

    public function test_the_colleague_asked_is_the_only_one_who_may_answer(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');
        $other    = $this->officer('THIERRY', 'Inspector');

        $this->ask($director, $standIn);
        $delegation = RoleDelegation::first();

        $this->actingAs($other)
            ->post(route('delegation.respond', $delegation), ['answer' => 'accept'])
            ->assertForbidden();

        $this->actingAs($director)
            ->post(route('delegation.respond', $delegation), ['answer' => 'accept'])
            ->assertForbidden();

        $this->assertSame(RoleDelegation::REQUESTED, $delegation->fresh()->status,
            'Consent is the point. The asker cannot supply it on the other\'s behalf.');
    }

    public function test_agreeing_puts_the_office_in_the_colleague_s_hands(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->ask($director, $standIn);
        $delegation = RoleDelegation::first();

        $this->actingAs($standIn)
            ->post(route('delegation.respond', $delegation), ['answer' => 'accept'])
            ->assertRedirect(route('delegation.index'));

        $this->assertSame(RoleDelegation::ACCEPTED, $delegation->fresh()->status);
        $this->assertTrue($delegation->fresh()->isActive());
        $this->assertTrue($standIn->fresh()->can('report.approve'));
    }

    public function test_declining_leaves_the_office_where_it_was(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->ask($director, $standIn);
        $delegation = RoleDelegation::first();

        $this->actingAs($standIn)->post(route('delegation.respond', $delegation), [
            'answer' => 'decline', 'decline_reason' => 'I am away those days too.',
        ])->assertRedirect();

        $this->assertSame(RoleDelegation::DECLINED, $delegation->fresh()->status);
        $this->assertFalse($standIn->fresh()->can('report.approve'));
        $this->assertSame('I am away those days too.', $delegation->fresh()->decline_reason);
    }

    public function test_a_request_cannot_be_answered_twice(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->ask($director, $standIn);
        $delegation = RoleDelegation::first();

        $this->actingAs($standIn)->post(route('delegation.respond', $delegation), ['answer' => 'accept']);

        $this->actingAs($standIn->fresh())
            ->post(route('delegation.respond', $delegation), ['answer' => 'decline'])
            ->assertStatus(422);
    }

    /* ==============================================================
       Collisions
       ============================================================== */

    public function test_one_office_cannot_have_two_stand_ins_over_the_same_days(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $first    = $this->officer('EUGENE', 'Inspector');
        $second   = $this->officer('THIERRY', 'Inspector');

        $this->ask($director, $first);
        $this->actingAs($first)->post(route('delegation.respond', RoleDelegation::first()), ['answer' => 'accept']);

        $this->ask($director->fresh(), $second)->assertSessionHasErrors('starts_on');

        $this->assertSame(1, RoleDelegation::where('status', RoleDelegation::ACCEPTED)->count(),
            'Two holders of one stage is the problem the chain was narrowed to avoid.');
    }

    public function test_a_second_colleague_may_be_asked_while_the_first_has_not_answered(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $first    = $this->officer('EUGENE', 'Inspector');
        $second   = $this->officer('THIERRY', 'Inspector');

        $this->ask($director, $first)->assertRedirect(route('delegation.index'));

        /* An unanswered request is not yet anything. Having to chase a
           decline before asking somebody else would leave the office
           uncovered for as long as the first colleague stayed silent. */
        $this->ask($director->fresh(), $second)->assertRedirect(route('delegation.index'));

        $this->assertSame(2, RoleDelegation::count());
    }

    public function test_a_clash_arising_after_the_asking_is_caught_on_acceptance(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $first    = $this->officer('EUGENE', 'Inspector');
        $second   = $this->officer('THIERRY', 'Inspector');

        $this->ask($director, $first);
        $this->ask($director->fresh(), $second);

        [$toFirst, $toSecond] = RoleDelegation::orderBy('id')->get()->all();

        $this->actingAs($first)
            ->post(route('delegation.respond', $toFirst), ['answer' => 'accept'])
            ->assertRedirect();

        /* Both were asked, and the first said yes. The second cannot now
           also say yes - the clash is re-asked on acceptance precisely
           because days pass between the asking and the answer. */
        $this->actingAs($second)
            ->post(route('delegation.respond', $toSecond), ['answer' => 'accept'])
            ->assertSessionHasErrors();

        $this->assertSame(RoleDelegation::REQUESTED, $toSecond->fresh()->status);
    }

    /**
     * One officer is never standing in twice over the same days.
     *
     * Two rules reach this, and which one answers depends on the case.
     * Here both Chief Inspectors are handing over the same office, so the
     * office clash answers first; where the offices differed it would be
     * the officer clash. The pools make the second unreachable through
     * the form - there are only two city offices, and a district's
     * inspectors can cover only their own Director - so what is asserted
     * is the outcome rather than which of the two refused it.
     */
    public function test_one_officer_cannot_stand_in_twice_over_the_same_days(): void
    {
        $senior = $this->officer('SENIOR', 'Senior Inspector', null);
        $chief  = $this->officer('CHIEF', 'Chief Inspector', null);

        $this->ask($chief, $senior);
        $this->actingAs($senior)->post(route('delegation.respond', RoleDelegation::first()), ['answer' => 'accept']);

        $otherChief = $this->officer('SECOND CHIEF', 'Chief Inspector', null);

        $this->ask($otherChief, $senior->fresh())->assertSessionHasErrors();

        $this->assertSame(1, RoleDelegation::where('status', RoleDelegation::ACCEPTED)->count());
    }

    /* ==============================================================
       Ending it
       ============================================================== */

    public function test_either_party_may_end_a_handover_early(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->ask($director, $standIn);
        $delegation = RoleDelegation::first();
        $this->actingAs($standIn)->post(route('delegation.respond', $delegation), ['answer' => 'accept']);

        $this->assertTrue($standIn->fresh()->can('report.approve'));

        $this->actingAs($director->fresh())
            ->delete(route('delegation.revoke', $delegation))
            ->assertRedirect(route('delegation.index'));

        $this->assertSame(RoleDelegation::REVOKED, $delegation->fresh()->status);
        $this->assertFalse($standIn->fresh()->can('report.approve'));
    }

    public function test_an_outsider_cannot_end_a_handover(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');
        $other    = $this->officer('THIERRY', 'Inspector');

        $this->ask($director, $standIn);
        $delegation = RoleDelegation::first();
        $this->actingAs($standIn)->post(route('delegation.respond', $delegation), ['answer' => 'accept']);

        $this->actingAs($other)
            ->delete(route('delegation.revoke', $delegation))
            ->assertForbidden();
    }

    public function test_an_unanswered_request_may_be_withdrawn(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->ask($director, $standIn);
        $delegation = RoleDelegation::first();

        $this->actingAs($director->fresh())
            ->delete(route('delegation.revoke', $delegation))
            ->assertRedirect();

        $this->assertSame(RoleDelegation::REVOKED, $delegation->fresh()->status,
            'A request sent to the wrong colleague must not be a row nobody can clear.');
    }

    /* ==============================================================
       Who gets told
       ============================================================== */

    public function test_the_colleague_is_asked_by_email(): void
    {
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->ask($director, $standIn);

        Mail::assertSent(DelegationNotice::class, fn ($mail) => $mail->hasTo($standIn->email)
            && $mail->kind === DelegationNotice::REQUESTED);
    }

    public function test_the_rank_above_is_told_once_a_handover_is_agreed(): void
    {
        $senior   = $this->officer('SENIOR', 'Senior Inspector', null);
        $director = $this->officer('DIRECTOR GASABO', 'Director of Inspection');
        $standIn  = $this->officer('EUGENE', 'Inspector');

        $this->ask($director, $standIn);
        $this->actingAs($standIn)->post(route('delegation.respond', RoleDelegation::first()), ['answer' => 'accept']);

        /* Told, not asked. The handover already sits in the leave letter
           their supervisor approved, and requiring a third signature here
           would leave the stage blocked until a third person logged in -
           which is the problem this exists to solve. */
        Mail::assertSent(DelegationNotice::class, fn ($mail) => $mail->hasTo($senior->email)
            && $mail->kind === DelegationNotice::NOTED);

        Mail::assertSent(DelegationNotice::class, fn ($mail) => $mail->hasTo($director->email)
            && $mail->kind === DelegationNotice::ANSWERED);
    }
}
