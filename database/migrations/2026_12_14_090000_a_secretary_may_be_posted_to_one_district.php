<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * A secretary posted to one district.
 *
 * The register the City loads on paper is confirmed row by row, and a
 * letter is attached to each fine as it is confirmed - work that several
 * secretaries now share. Every one of them held the Secretary role, and
 * that role sees all three districts, so each of them was working
 * through the whole city's register to find their own district's rows in
 * it. This is the same desk, bound to one district.
 *
 * The role is the city Secretary's own permission list with one line
 * changed: inspection.view.district in place of inspection.view.all.
 * That single swap is the whole of the narrowing, because the area an
 * account covers is held on the account as district_id and a permission
 * cannot name one - FineImportController::scoped() and FineController
 * both already fall back to district_id for anybody without
 * inspection.view.all, and the registry desk narrows through
 * User::coversDistrict(). See RolePermissionSeeder, where both roles are
 * stated in full.
 *
 * Carried as a migration as well as in the seeder for the usual reason -
 * see 2026_12_03_090000_the_mayors_read_the_centers_portal.php: a
 * deployment ships code and never touches the permission tables, so the
 * role would exist in the definition and nowhere an administrator could
 * assign it from.
 *
 * No account is moved here. Which secretary keeps which district is the
 * Administrator's to say, account by account, on the accounts screen -
 * and a Secretary left as they are goes on seeing the whole city, which
 * is correct for the office that loads the register.
 *
 * Idempotent, and additive to a role an installation already has.
 */
return new class extends Migration
{
    private const ROLE = 'District Secretary';

    /** The city Secretary's desk, read one district wide. */
    private const PERMISSIONS = [
        'inspection.view.district',
        'entity.search', 'checklist.view',
        'letter.reference', 'letter.print', 'letter.upload_scan', 'letter.dispatch',
        'letter.amend',
        'fine.suggest', 'fine.view', 'fine.confirm',
        'fine.appeal.record',
        'export.excel', 'export.pdf',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $role  = Role::firstOrCreate(['name' => self::ROLE, 'guard_name' => 'web']);
        $fresh = $role->wasRecentlyCreated;

        $granted = [];

        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);

            if ($role->hasPermissionTo($permission)) {
                continue;
            }

            $role->givePermissionTo($permission);
            $granted[] = $name;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        echo $fresh
            ? '  ' . self::ROLE . ' created with ' . count($granted) . " permissions.\n"
            : ($granted
                ? '  ' . self::ROLE . ' gained ' . implode(', ', $granted) . ".\n"
                : '  ' . self::ROLE . " already held its permissions.\n");
    }

    /**
     * The role goes, its accounts do not.
     *
     * Deleting a role an account still holds would leave that account
     * with no role at all and no way back to one but an administrator
     * noticing. Rolled back on an installation where somebody has
     * already been posted to a district, the role is left standing and
     * says so.
     */
    public function down(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        $role = Role::where('name', self::ROLE)->where('guard_name', 'web')->first();

        if (! $role) {
            return;
        }

        if ($role->users()->exists()) {
            echo '  ' . self::ROLE . " is held by accounts - left in place.\n";

            return;
        }

        $role->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
