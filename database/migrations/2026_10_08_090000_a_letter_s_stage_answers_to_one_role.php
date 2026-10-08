<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Verifying a letter at the Director's or the Senior Inspector's stage
 * belongs to the Director or the Senior Inspector alone.
 *
 * document.verify.district is that stage's own action - the Director of
 * Inspection's - but was also held by the Senior Inspector, the Chief
 * Inspector, the DEA and both Mayors. document.verify.city is the Senior
 * Inspector's own action, also held by the Chief Inspector, the DEA and
 * both Mayors. Document::reviewerMayAct() and DocumentPolicy::transition()
 * ask only "does this user hold the permission the next step requires", so
 * whoever held it could verify a letter still sitting on somebody else's
 * desk - a Chief Inspector could verify-and-advance a letter still waiting
 * on the Director, the Director's own review skipped entirely. The same
 * sharing let a Senior or Chief Inspector open the inline editor on a
 * letter that was not yet theirs to correct.
 *
 * Each permission is narrowed to the one role whose stage it actually is.
 * document.return is left exactly as it was: any reviewer may still send a
 * letter back, at whichever stage holds it, which is a check this migration
 * does not touch.
 *
 * Granted and revoked here rather than by re-running the seeder, because
 * RolePermissionSeeder uses syncPermissions and would strip permissions
 * granted on the live platform by other means.
 */
return new class extends Migration
{
    private const NARROWED = [
        'document.verify.district' => 'Director of Inspection',
        'document.verify.city'     => 'Senior Inspector',
    ];

    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (self::NARROWED as $permissionName => $keepRole) {
            $permission = Permission::where('name', $permissionName)->where('guard_name', 'web')->first();

            if (! $permission) {
                continue;
            }

            foreach ($permission->roles as $role) {
                if ($role->name !== $keepRole) {
                    $role->revokePermissionTo($permission);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $restore = [
            'document.verify.district' => ['Senior Inspector', 'Chief Inspector', 'DEA', 'Lord Mayor', 'Vice Mayor'],
            'document.verify.city'     => ['Chief Inspector', 'DEA', 'Lord Mayor', 'Vice Mayor'],
        ];

        foreach ($restore as $permissionName => $roleNames) {
            $permission = Permission::where('name', $permissionName)->where('guard_name', 'web')->first();

            if (! $permission) {
                continue;
            }

            foreach ($roleNames as $roleName) {
                $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();

                if ($role && ! $role->hasPermissionTo($permission)) {
                    $role->givePermissionTo($permission);
                }
            }
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
