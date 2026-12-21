<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Sending the inspection Summary out of the platform.
 *
 * The Summary panel grew a Transmit button beside its Export: the same
 * sheet, as a PDF, emailed to the offices config/reports.php names — the
 * City Manager, with the Vice Mayor and the Director of Inspection copied
 * in. Everything else on the executive dashboard answers a reader who
 * asked for it; this puts a document under the City's name into an inbox
 * that did not, and the figures in it get quoted.
 *
 * So it is its own permission rather than the dashboard's own reading
 * list. Six offices read those figures; the Unit asked for two of them to
 * be able to send them, and reading a report and posting it to the City
 * Manager are not the same act.
 *
 * Held by the Chief Inspector and the Senior Inspector. Deliberately not
 * by the offices the report is addressed to, and not by the Director of
 * Inspection, who is copied on what it sends: an office does not transmit
 * a report to itself. And not by the DEA or either Mayor, who read the
 * same dashboard — $oversight in RolePermissionSeeder is carved out of
 * the Chief Inspector's list, so this grant is stated on the two roles
 * themselves rather than added to that list, where it would have reached
 * all three by inheritance.
 *
 * The weekly send holds nothing at all, because nobody presses it: it
 * runs as reports:weekly-summary, from the scheduler, under no account.
 * A permission answers "may this person", and there is no person.
 *
 * Carried as a migration as well as in the seeder for the usual reason —
 * see 2026_12_03_090000_the_mayors_read_the_centers_portal.php: a
 * deployment ships code and never touches the permission tables, so the
 * two offices on production would hold nothing, the button would be drawn
 * for nobody, and the feature would exist in the definition alone.
 *
 * Additive, not syncPermissions(): both offices keep whatever else an
 * administrator has since granted them by hand.
 *
 * Idempotent. Safe to run again, and safe where the seeder has since
 * granted it already.
 */
return new class extends Migration
{
    private const PERMISSION = 'report.summary.transmit';

    /** The two offices the Unit asked for. */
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
