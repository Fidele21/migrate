<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The Senior Inspector and the Chief Inspector invite a premises owner.
 *
 * Inviting a business to answer an inspection is an act the City takes in
 * its own name: an email leaves the building under the City's address,
 * carrying a working key to what was found at a named premises. That is
 * not a field officer's decision, so owner.invite sits with the two
 * offices that already verify and seal at the CoK office, and with the
 * Director of Inspection, who answers for a district's record.
 *
 * Reviewing what comes back is deliberately not this permission. An
 * officer who conducted the inspection may read and decide the responses
 * to it whether or not they could have issued the invitation - they are
 * the person who stood in front of the premises, and a review queue that
 * excluded them would have the two senior offices deciding clarifications
 * about faults they did not record. See OwnerResponseReviewController.
 *
 * Carried the same way as every other permission grant that followed a
 * role already in production - see the_two_inspector_offices_read_the_
 * centers_portal for the pattern this repeats: the grant belongs in
 * RolePermissionSeeder, which is where it also is, but a deployment ships
 * code and never touches the permission tables, so an office already on
 * production would hold nothing until something here reached the database
 * directly.
 *
 * Additive, not syncPermissions(): a role keeps whatever else an
 * administrator has since granted it by hand.
 *
 * Idempotent. Safe to run again, and safe on an installation where the
 * seeder has since granted it already.
 */
return new class extends Migration
{
    private const PERMISSION = 'owner.invite';

    /** The offices that may put the City's name to an invitation. */
    private const ROLES = ['Chief Inspector', 'Senior Inspector', 'Director of Inspection'];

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
            ? '  ' . self::PERMISSION . ' granted to ' . implode(', ', $granted) . ".\n"
            : '  ' . self::PERMISSION . " was already held by every office named.\n";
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
