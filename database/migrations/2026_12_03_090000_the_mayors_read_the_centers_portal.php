<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Lord Mayor and the Vice Mayor read the Center's portal.
 *
 * As the Chief Inspector and the Senior Inspector already do - see
 * 2026_12_02_090000_the_two_inspector_offices_read_the_centers_portal.php,
 * which this one otherwise repeats verbatim. Carried the same way, and for
 * the same reason: the grant belongs in RolePermissionSeeder, where every
 * role's rights are stated, but a deployment ships code and never touches
 * the permission tables, so the two offices already on production would
 * hold nothing until something here reached the database directly.
 *
 * Additive, not syncPermissions(): the two Mayors keep whatever else an
 * administrator has since granted them by hand.
 *
 * Reading and nothing else. osc.permit.load and osc.action.record stay
 * with the Center, exactly as for the two inspector offices - the Mayors
 * read the whole city from the executive dashboard and have no part in
 * loading a permit or answering for a refused file.
 *
 * Idempotent. Safe to run again, and safe on an installation where the
 * seeder has since granted it already.
 */
return new class extends Migration
{
    /** Reading the portal, and only that. */
    private const PERMISSION = 'osc.portal';

    /** The two city elected offices - see User::isCityMayor(). */
    private const ROLES = ['Lord Mayor', 'Vice Mayor'];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $permission = Permission::firstOrCreate([
            'name'       => self::PERMISSION,
            'guard_name' => 'web',
        ]);

        $granted = [];

        foreach (self::ROLES as $name) {
            $role = Role::where('name', $name)->where('guard_name', 'web')->first();

            if (! $role) {
                echo "  No {$name} role on this installation - skipped.\n";
                continue;
            }

            if ($role->hasPermissionTo($permission)) {
                continue;
            }

            $role->givePermissionTo($permission);
            $granted[] = $name;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        echo $granted
            ? '  ' . self::PERMISSION . ' granted to ' . implode(' and ', $granted) . ".\n"
            : '  ' . self::PERMISSION . " was already held by both offices.\n";
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        foreach (self::ROLES as $name) {
            $role = Role::where('name', $name)->where('guard_name', 'web')->first();

            if ($role?->hasPermissionTo(self::PERMISSION)) {
                $role->revokePermissionTo(self::PERMISSION);
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
