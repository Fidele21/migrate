<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Senior Inspector corrects a confirmed fine.
 *
 * One office, deliberately. fine.confirm is held by the Secretary and
 * the Chief Inspector as well, and fine.adjust by six roles - neither
 * could carry this, because what it allows is not checking a figure or
 * reducing one: it is the paid amount, the status, the premises name,
 * sending a confirmed fine back to being a proposal, and deleting it.
 * That belongs to the office the unit named for it and to no other, so
 * it is its own permission rather than a widening of an existing one.
 *
 * Every use of it writes a reason to fine_amendments - see the migration
 * beside this one, and FineOverrideController.
 *
 * The grant belongs in RolePermissionSeeder, where every role's rights
 * are stated, and is carried here too for the same reason
 * 2026_12_03_090000_the_mayors_read_the_centers_portal.php is: a
 * deployment ships code and never touches the permission tables, so the
 * office already on production would hold nothing until something here
 * reached the database directly.
 *
 * Additive, not syncPermissions(): the role keeps everything else it has
 * been granted. Idempotent, and safe on an installation where the seeder
 * has since granted it already.
 */
return new class extends Migration
{
    private const PERMISSION = 'fine.override';

    /** This office alone. See the note above before adding to this list. */
    private const ROLES = ['Senior Inspector'];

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
        $found   = 0;

        foreach (self::ROLES as $name) {
            $role = Role::where('name', $name)->where('guard_name', 'web')->first();

            if (! $role) {
                echo "  No {$name} role on this installation - skipped.\n";
                continue;
            }

            $found++;

            if ($role->hasPermissionTo($permission)) {
                continue;
            }

            $role->givePermissionTo($permission);
            $granted[] = $name;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        if ($granted) {
            echo '  ' . self::PERMISSION . ' granted to ' . implode(' and ', $granted) . ".\n";
        } elseif ($found) {
            echo '  ' . self::PERMISSION . " was already held.\n";
        } else {
            /* A fresh installation, migrating before RolePermissionSeeder
               has created any role at all. The seeder's own grant is what
               carries it there; this migration is for the installation
               that has already been seeded. */
            echo '  ' . self::PERMISSION . " created; no role to grant it to yet.\n";
        }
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
