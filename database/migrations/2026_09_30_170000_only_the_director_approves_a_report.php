<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Approving an inspection report belongs to the District Inspection Director.
 *
 * The report's approval stage was decided by document.verify.district, which
 * six roles hold - Chief Inspector, Senior Inspector, DEA, the two Mayors and
 * the Director. So once the inspectors had signed, a report appeared in the
 * inbox of all six asking them to sign, and any of them could approve and seal
 * it. A Senior Inspector was being asked to sign reports on work they had no
 * part in.
 *
 * That permission is about reviewing documents in a district generally, which
 * is a wider thing. Who closes an inspection report is narrower and is a rule
 * about authority: the inspectors who did the work sign it, and the District
 * Inspection Director approves it. Letters are the Chief Inspector's, and stay
 * so - this changes nothing about them.
 *
 * Granted here rather than by re-running the seeder, because RolePermissionSeeder
 * uses syncPermissions and would strip permissions granted on the live platform
 * by other means.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permission = Permission::findOrCreate('report.approve', 'web');

        $director = Role::where('name', 'Director of Inspection')->where('guard_name', 'web')->first();

        if ($director && ! $director->hasPermissionTo($permission)) {
            $director->givePermissionTo($permission);
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        Permission::where('name', 'report.approve')->where('guard_name', 'web')->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
