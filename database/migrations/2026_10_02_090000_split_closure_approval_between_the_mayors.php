<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * A permanent closure is the Lord Mayor's signature; a temporary one the
 * Vice Mayor's.
 *
 * Both Mayors held document.approve.closure, so either could sign either
 * letter. Shutting a business for a season and shutting it for good are not
 * the same decision, and the letters that order them should not share an
 * approval.
 *
 * Granted by migration rather than by re-running the seeder, which uses
 * syncPermissions and would strip permissions granted on the live platform
 * by other means.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permanent = Permission::findOrCreate('document.approve.closure.permanent', 'web');
        $temporary = Permission::findOrCreate('document.approve.closure.temporary', 'web');

        $this->grant('Lord Mayor', $permanent);
        $this->grant('Vice Mayor', $temporary);

        /* The old permission is removed rather than left lying about: while
           it exists, somebody reading the roles would reasonably believe it
           still governs something. */
        Permission::where('name', 'document.approve.closure')->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $old = Permission::findOrCreate('document.approve.closure', 'web');

        foreach (['Lord Mayor', 'Vice Mayor'] as $name) {
            $this->grant($name, $old);
        }

        Permission::whereIn('name', [
            'document.approve.closure.permanent',
            'document.approve.closure.temporary',
        ])->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function grant(string $roleName, Permission $permission): void
    {
        $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();

        if ($role && ! $role->hasPermissionTo($permission)) {
            $role->givePermissionTo($permission);
        }
    }
};
