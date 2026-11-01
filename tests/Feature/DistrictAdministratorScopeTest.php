<?php

namespace Tests\Feature;

use App\Models\District;
use App\Models\User;
use Database\Seeders\DistrictSeeder;
use Database\Seeders\RolePermissionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A District Administrator manages accounts the way an Administrator
 * does, over one district alone.
 *
 * The two share user.manage, which names a capability and cannot carry
 * an area, so every narrowing lives in UserController - and so every
 * one of them is worth a test. What is checked here is not only that
 * the forms offer the right choices, but that posting past them is
 * refused: an administrator confined to a district is only confined if
 * the server says so.
 */
class DistrictAdministratorScopeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DistrictSeeder::class);
        $this->seed(RolePermissionSeeder::class);
    }

    private function districtId(string $code): int
    {
        return District::where('code', $code)->value('id');
    }

    private function districtAdmin(string $code = 'GASABO'): User
    {
        $user = User::factory()->create([
            'name'        => 'GASABO ADMIN',
            'is_active'   => true,
            'district_id' => $this->districtId($code),
        ]);
        $user->assignRole('District Administrator');

        return $user->fresh();
    }

    private function cityAdmin(): User
    {
        $user = User::factory()->create(['is_active' => true, 'district_id' => null]);
        $user->assignRole('Administrator');

        return $user->fresh();
    }

    private function userWith(string $name, string $role, ?string $code = null): User
    {
        $user = User::factory()->create([
            'name'        => $name,
            'is_active'   => true,
            'district_id' => $code ? $this->districtId($code) : null,
        ]);
        $user->assignRole($role);

        return $user->fresh();
    }

    /* ---------------- What the list shows ---------------- */

    public function test_the_list_shows_only_accounts_in_their_own_district(): void
    {
        $this->userWith('KEEP GASABO INSPECTOR', 'Inspector', 'GASABO');
        $this->userWith('DROP KICUKIRO INSPECTOR', 'Inspector', 'KICUKIRO');

        $this->actingAs($this->districtAdmin())
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee('KEEP GASABO INSPECTOR')
            ->assertDontSee('DROP KICUKIRO INSPECTOR');
    }

    /**
     * City-wide accounts have no district, so they are outside every
     * district rather than inside all of them. The Administrators are
     * among them, which is the case that matters most.
     */
    public function test_the_list_hides_city_wide_accounts(): void
    {
        $this->userWith('DROP CITY ADMIN', 'Administrator');
        $this->userWith('DROP CHIEF INSPECTOR', 'Chief Inspector');
        $this->userWith('DROP RECOVERY OFFICER', 'Recovery Officer');

        $this->actingAs($this->districtAdmin())
            ->get(route('users.index'))
            ->assertOk()
            ->assertDontSee('DROP CITY ADMIN')
            ->assertDontSee('DROP CHIEF INSPECTOR')
            ->assertDontSee('DROP RECOVERY OFFICER');
    }

    /** The district filter is pinned, so it cannot be used to look elsewhere. */
    public function test_asking_the_list_for_another_district_still_returns_their_own(): void
    {
        $this->userWith('KEEP GASABO INSPECTOR', 'Inspector', 'GASABO');
        $this->userWith('DROP KICUKIRO INSPECTOR', 'Inspector', 'KICUKIRO');

        $this->actingAs($this->districtAdmin())
            ->get(route('users.index', ['district_id' => $this->districtId('KICUKIRO')]))
            ->assertOk()
            ->assertSee('KEEP GASABO INSPECTOR')
            ->assertDontSee('DROP KICUKIRO INSPECTOR');
    }

    /** 'none' names the city-wide accounts - it must not open them either. */
    public function test_asking_the_list_for_city_wide_accounts_still_returns_their_own(): void
    {
        $this->userWith('KEEP GASABO INSPECTOR', 'Inspector', 'GASABO');
        $this->userWith('DROP CITY ADMIN', 'Administrator');

        $this->actingAs($this->districtAdmin())
            ->get(route('users.index', ['district_id' => 'none']))
            ->assertOk()
            ->assertSee('KEEP GASABO INSPECTOR')
            ->assertDontSee('DROP CITY ADMIN');
    }

    /* ---------------- Reaching one account ---------------- */

    public function test_they_may_edit_an_account_in_their_district(): void
    {
        $target = $this->userWith('GASABO INSPECTOR', 'Inspector', 'GASABO');

        $this->actingAs($this->districtAdmin())
            ->get(route('users.edit', $target))
            ->assertOk();
    }

    public function test_they_may_not_edit_an_account_in_another_district(): void
    {
        $target = $this->userWith('KICUKIRO INSPECTOR', 'Inspector', 'KICUKIRO');

        $this->actingAs($this->districtAdmin())
            ->get(route('users.edit', $target))
            ->assertForbidden();
    }

    public function test_they_may_not_edit_a_city_wide_account(): void
    {
        $target = $this->userWith('CHIEF INSPECTOR', 'Chief Inspector');

        $this->actingAs($this->districtAdmin())
            ->get(route('users.edit', $target))
            ->assertForbidden();
    }

    public function test_they_may_not_update_an_account_in_another_district(): void
    {
        $target = $this->userWith('KICUKIRO INSPECTOR', 'Inspector', 'KICUKIRO');

        $this->actingAs($this->districtAdmin())
            ->put(route('users.update', $target), [
                'name'        => 'RENAMED',
                'email'       => $target->email,
                'role'        => 'Inspector',
                'district_id' => $this->districtId('KICUKIRO'),
            ])
            ->assertForbidden();

        $this->assertSame('KICUKIRO INSPECTOR', $target->fresh()->name);
    }

    public function test_they_may_not_reset_the_password_of_an_account_elsewhere(): void
    {
        $target  = $this->userWith('KICUKIRO INSPECTOR', 'Inspector', 'KICUKIRO');
        $before  = $target->password;

        $this->actingAs($this->districtAdmin())
            ->post(route('users.reset', $target))
            ->assertForbidden();

        $this->assertSame($before, $target->fresh()->password);
    }

    public function test_they_may_not_deactivate_an_account_elsewhere(): void
    {
        $target = $this->userWith('KICUKIRO INSPECTOR', 'Inspector', 'KICUKIRO');

        $this->actingAs($this->districtAdmin())
            ->post(route('users.toggle', $target))
            ->assertForbidden();

        $this->assertTrue($target->fresh()->is_active);
    }

    /* ---------------- Creating accounts ---------------- */

    /**
     * The form offers their own district and nothing else, and no role
     * that would reach past it. Checked on the rendered page, because
     * the server-side refusals below are the second line - a form that
     * offers a choice it will then reject is still a broken form.
     */
    public function test_the_create_form_offers_only_their_district_and_bound_roles(): void
    {
        $response = $this->actingAs($this->districtAdmin())
            ->get(route('users.create'))
            ->assertOk()
            ->assertSee('Gasabo')
            ->assertSee('Inspector');

        /* Asserted on the option's value, not the district's name: the
           layout ships the city's whole sector map to every page as a
           script constant, so every district name appears somewhere on
           any page. What matters is that only one is offered here. */
        $response->assertSee('<option value="' . $this->districtId('GASABO') . '"', false);

        foreach (['KICUKIRO', 'NYARUGENGE'] as $elsewhere) {
            $response->assertDontSee('<option value="' . $this->districtId($elsewhere) . '"', false);
        }

        foreach (['Chief Inspector', 'Lord Mayor', 'Recovery Officer'] as $cityWide) {
            $response->assertDontSee('>' . $cityWide . '</option>', false);
        }

        /* The one that would be an escape route out of the district. */
        $response->assertDontSee('>Administrator</option>', false);
    }

    public function test_an_account_they_create_lands_in_their_own_district(): void
    {
        $this->actingAs($this->districtAdmin())
            ->post(route('users.store'), [
                'name'  => 'NEW INSPECTOR',
                'email' => 'new.inspector@example.test',
                'role'  => 'Inspector',
                /* Another district's id, posted past the form. */
                'district_id' => $this->districtId('KICUKIRO'),
            ])
            ->assertRedirect(route('users.index'));

        $created = User::where('email', 'new.inspector@example.test')->firstOrFail();

        $this->assertSame($this->districtId('GASABO'), $created->district_id);
    }

    public function test_they_may_not_create_a_city_wide_role(): void
    {
        $this->actingAs($this->districtAdmin())
            ->post(route('users.store'), [
                'name'  => 'WOULD BE CHIEF',
                'email' => 'chief@example.test',
                'role'  => 'Chief Inspector',
            ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'chief@example.test']);
    }

    /**
     * The escalation that matters: an Administrator is city-wide, so
     * being able to mint one would be a way straight out of the
     * district.
     */
    public function test_they_may_not_create_an_administrator(): void
    {
        $this->actingAs($this->districtAdmin())
            ->post(route('users.store'), [
                'name'  => 'WOULD BE ADMIN',
                'email' => 'admin@example.test',
                'role'  => 'Administrator',
            ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'admin@example.test']);
    }

    /** The role does not reproduce - a second one is the city's to create. */
    public function test_they_may_not_create_another_district_administrator(): void
    {
        $this->actingAs($this->districtAdmin())
            ->post(route('users.store'), [
                'name'        => 'WOULD BE PEER',
                'email'       => 'peer@example.test',
                'role'        => 'District Administrator',
                'district_id' => $this->districtId('GASABO'),
            ])
            ->assertSessionHasErrors('role');

        $this->assertDatabaseMissing('users', ['email' => 'peer@example.test']);
    }

    /**
     * Secretary, Recovery Officer and Assistant Recovery Officer are not
     * bound to a district, so granting one would create an account
     * acting across the city.
     */
    public function test_they_may_not_create_an_unbound_support_role(): void
    {
        foreach (['Secretary', 'Recovery Officer', 'Assistant Recovery Officer'] as $role) {
            $this->actingAs($this->districtAdmin())
                ->post(route('users.store'), [
                    'name'  => 'WOULD BE ' . $role,
                    'email' => str_replace(' ', '.', strtolower($role)) . '@example.test',
                    'role'  => $role,
                ])
                ->assertSessionHasErrors('role');
        }
    }

    public function test_they_may_create_a_district_bound_role(): void
    {
        $this->actingAs($this->districtAdmin())
            ->post(route('users.store'), [
                'name'        => 'NEW DIRECTOR',
                'email'       => 'director@example.test',
                'role'        => 'Director of Inspection',
                'district_id' => $this->districtId('GASABO'),
            ])
            ->assertRedirect(route('users.index'));

        $created = User::where('email', 'director@example.test')->firstOrFail();

        $this->assertTrue($created->hasRole('Director of Inspection'));
        $this->assertSame($this->districtId('GASABO'), $created->district_id);
    }

    /**
     * The create form locks the district select, and a disabled select
     * posts nothing - so a sector-bound role arrives with no
     * district_id at all. applyScopeRules() has to supply the
     * administrator's own district before the sector is checked
     * against it, or every sector in the district would be refused as
     * not belonging to one.
     */
    public function test_they_may_create_a_sector_bound_role_without_posting_a_district(): void
    {
        $sector = array_key_first(config('kigali')['Gasabo']);

        $this->actingAs($this->districtAdmin())
            ->post(route('users.store'), [
                'name'   => 'NEW SECTOR OFFICER',
                'email'  => 'sector.officer@example.test',
                'role'   => 'Sector Revenue Officer',
                'sector' => $sector,
                /* district_id deliberately absent, as the form sends it. */
            ])
            ->assertRedirect(route('users.index'));

        $created = User::where('email', 'sector.officer@example.test')->firstOrFail();

        $this->assertSame($this->districtId('GASABO'), $created->district_id);
        $this->assertSame($sector, $created->sector);
    }

    /** A sector in someone else's district is still refused. */
    public function test_a_sector_outside_their_district_is_refused(): void
    {
        $elsewhere = array_key_first(config('kigali')['Kicukiro']);

        $this->actingAs($this->districtAdmin())
            ->post(route('users.store'), [
                'name'   => 'WRONG SECTOR',
                'email'  => 'wrong.sector@example.test',
                'role'   => 'Sector Revenue Officer',
                'sector' => $elsewhere,
            ])
            ->assertSessionHasErrors('sector');

        $this->assertDatabaseMissing('users', ['email' => 'wrong.sector@example.test']);
    }

    /* ---------------- Peer administrators ---------------- */

    /**
     * A peer shares the district, so it passes the district test - but
     * resetting their password would be a way to sign in as them, and
     * saving the edit form would demote them, because the role they
     * hold is not one this administrator may assign.
     */
    public function test_they_may_not_manage_a_peer_district_administrator(): void
    {
        $peer = $this->userWith('GASABO PEER ADMIN', 'District Administrator', 'GASABO');

        $actor = $this->districtAdmin();

        $this->actingAs($actor)->get(route('users.edit', $peer))->assertForbidden();
        $this->actingAs($actor)->post(route('users.reset', $peer))->assertForbidden();
        $this->actingAs($actor)->post(route('users.toggle', $peer))->assertForbidden();
    }

    /** Their own account is still theirs to correct. */
    public function test_they_may_open_their_own_account(): void
    {
        $actor = $this->districtAdmin();

        $this->actingAs($actor)
            ->get(route('users.edit', $actor))
            ->assertOk();
    }

    /**
     * The edit form must offer the role the account already holds, or
     * saving an unchanged form would silently change what that person
     * may do.
     */
    public function test_the_edit_form_keeps_the_role_the_account_already_holds(): void
    {
        $actor = $this->districtAdmin();

        $this->actingAs($actor)
            ->get(route('users.edit', $actor))
            ->assertOk()
            ->assertSee('District Administrator');
    }

    /* ---------------- The city Administrator is unaffected ---------------- */

    public function test_a_city_administrator_still_sees_every_account(): void
    {
        $this->userWith('GASABO INSPECTOR', 'Inspector', 'GASABO');
        $this->userWith('KICUKIRO INSPECTOR', 'Inspector', 'KICUKIRO');
        $this->userWith('CITY SECRETARY', 'Secretary');

        $this->actingAs($this->cityAdmin())
            ->get(route('users.index'))
            ->assertOk()
            ->assertSee('GASABO INSPECTOR')
            ->assertSee('KICUKIRO INSPECTOR')
            ->assertSee('CITY SECRETARY');
    }

    public function test_a_city_administrator_may_still_create_a_district_administrator(): void
    {
        $this->actingAs($this->cityAdmin())
            ->post(route('users.store'), [
                'name'        => 'NEW DISTRICT ADMIN',
                'email'       => 'district.admin@example.test',
                'role'        => 'District Administrator',
                'district_id' => $this->districtId('KICUKIRO'),
            ])
            ->assertRedirect(route('users.index'));

        $created = User::where('email', 'district.admin@example.test')->firstOrFail();

        $this->assertTrue($created->hasRole('District Administrator'));
        $this->assertSame($this->districtId('KICUKIRO'), $created->district_id);
    }

    /**
     * District Administrator is in DISTRICT_BOUND, so it cannot be left
     * without one - a district-bound administrator with no district
     * would otherwise be refused by its own scope at sign-in.
     */
    public function test_a_district_administrator_must_be_given_a_district(): void
    {
        $this->actingAs($this->cityAdmin())
            ->post(route('users.store'), [
                'name'  => 'NO DISTRICT',
                'email' => 'no.district@example.test',
                'role'  => 'District Administrator',
            ])
            ->assertSessionHasErrors('district_id');

        $this->assertDatabaseMissing('users', ['email' => 'no.district@example.test']);
    }

    /* ---------------- The role itself ---------------- */

    public function test_the_role_manages_accounts_but_signs_nothing(): void
    {
        $actor = $this->districtAdmin();

        $this->assertTrue($actor->can('user.manage'));
        $this->assertTrue($actor->administersOwnDistrictOnly());

        /* Configuring the city is not a district's to do. */
        $this->assertFalse($actor->can('district.manage'));
        $this->assertFalse($actor->can('checklist.publish'));

        /* Same separation the Administrator has. */
        $this->assertFalse($actor->can('document.sign.inspector'));
        $this->assertFalse($actor->can('document.approve'));
        $this->assertFalse($actor->can('inspection.create'));

        /* District scope rather than the city-wide view. */
        $this->assertFalse($actor->can('inspection.view.all'));
        $this->assertFalse($actor->can('audit.view.all'));
    }

    public function test_the_dashboard_is_the_administration_screen_not_an_inspectors(): void
    {
        $this->actingAs($this->districtAdmin())
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('District Administrator');
    }
}
