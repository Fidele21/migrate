<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * A desk review's report takes a third signature above the Director's own.
 *
 * Every other report still seals on the Director of Inspection's signature
 * alone (report.approve). A desk review's report now seals on the Senior
 * Inspector's instead: the Director's signature verifies it first, and
 * nothing is fixed until the Senior Inspector signs over it - the same
 * office that already verifies at the CoK office and already decides a
 * review sent back for one. See Document::isDeskReviewReport() and
 * ::sealingStages().
 *
 * Carried the same way as every other permission grant that followed a
 * role already in production - see 2026_12_06_090000_the_director_of_
 * inspection_decides_desk_reviews_too.php for the pattern this repeats:
 * the grant belongs in RolePermissionSeeder, but a deployment ships code
 * and never touches the permission tables, so a Senior Inspector already
 * on production would hold nothing until something here reached the
 * database directly.
 *
 * Additive, not syncPermissions(): a Senior Inspector keeps whatever else
 * an administrator has since granted them by hand.
 *
 * Idempotent. Safe to run again, and safe on an installation where the
 * seeder has since granted it already.
 */
return new class extends Migration
{
    private const PERMISSION = 'report.approve.senior';

    private const ROLE = 'Senior Inspector';

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $permission = Permission::firstOrCreate([
            'name'       => self::PERMISSION,
            'guard_name' => 'web',
        ]);

        $role = Role::where('name', self::ROLE)->where('guard_name', 'web')->first();

        if (! $role) {
            echo '  No ' . self::ROLE . " role on this installation - skipped.\n";

            return;
        }

        if ($role->hasPermissionTo($permission)) {
            echo '  ' . self::PERMISSION . ' was already held by ' . self::ROLE . ".\n";

            return;
        }

        $role->givePermissionTo($permission);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        echo '  ' . self::PERMISSION . ' granted to ' . self::ROLE . ".\n";
    }

    public function down(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $role = Role::where('name', self::ROLE)->where('guard_name', 'web')->first();

        if ($role?->hasPermissionTo(self::PERMISSION)) {
            $role->revokePermissionTo(self::PERMISSION);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
