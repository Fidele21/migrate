<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Chief Inspector and the Senior Inspector read the Center's portal.
 *
 * The grant itself was made in RolePermissionSeeder, which is where every
 * role's rights are stated - and that is why it did not arrive. A
 * deployment ships code; it does not touch the permission tables, so on
 * production both offices went on holding exactly what they held before
 * and the cross-link under Enforcement had nothing to appear on.
 *
 * Re-running that seeder would have fixed it and cost something. It
 * applies each role's list with syncPermissions(), which replaces the
 * whole set rather than adding to it: any permission an administrator
 * has granted a role by hand since the last run would be taken away
 * without a word. So the grant is made here instead, additively, for
 * these two roles and this one permission - the same reasoning
 * OscPortalSeeder states for using givePermissionTo() rather than
 * syncPermissions() on the Center's own four offices.
 *
 * Reading and nothing else. osc.permit.load and osc.action.record stay
 * with the Center: loading a permit and answering for a refused file are
 * the Center's acts, not the Unit's.
 *
 * Idempotent. Run it twice and the second run changes nothing, which
 * also means it is safe on an installation where the seeder has since
 * been run and the grant is already in place.
 */
return new class extends Migration
{
    /** Reading the portal, and only that. */
    private const PERMISSION = 'osc.portal';

    /** The two offices that work the files the Center's permits are about. */
    private const ROLES = ['Chief Inspector', 'Senior Inspector'];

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
            /* The role as it stands, never created here. An installation
               that does not have one of these offices should not have one
               invented for it by a permission change. */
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

        /* Spatie caches the whole permission map, and nothing reads the
           tables again until it is told to. Without this the grant is in
           the database and invisible to the application until the cache
           happens to expire. */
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
