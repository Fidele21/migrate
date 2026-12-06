<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Director of Inspection may now decide a desk review sent back for
 * one, as the Chief Inspector and the Senior Inspector already could.
 *
 * Carried the same way as the two inspector offices' own grant of this
 * permission - see 2026_12_02_090000_the_two_inspector_offices_read_the_
 * centers_portal.php for the pattern this repeats: the grant belongs in
 * RolePermissionSeeder, where every role's rights are stated, but a
 * deployment ships code and never touches the permission tables, so a
 * Director already on production would hold nothing until something
 * here reached the database directly.
 *
 * Nothing scopes which files a Director reaches beyond the permission
 * itself - DeskReviewDecisions::visibleTo() already keeps anyone without
 * inspection.view.all to their own district, which a Director holds by
 * inspection.view.district. The grant here is the only change needed.
 *
 * Additive, not syncPermissions(): a Director keeps whatever else an
 * administrator has since granted them by hand.
 *
 * Idempotent. Safe to run again, and safe on an installation where the
 * seeder has since granted it already.
 */
return new class extends Migration
{
    private const PERMISSION = 'review.decide';

    private const ROLE = 'Director of Inspection';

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
