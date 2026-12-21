<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The City Manager.
 *
 * The office the inspection Summary is addressed to — see
 * config/reports.php, which names the role rather than an address, so the
 * report follows the office through whoever holds it. Until this ran
 * there was no such role, and a report addressed to it would have gone
 * nowhere: App\Services\SummaryReport refuses to send where the addressed
 * office has nobody in it.
 *
 * The Mayors' reach, without the signature that is theirs.
 *
 * That is the whole of what this role is, and it is stated that way round
 * rather than as "read-only oversight", because $oversight in
 * RolePermissionSeeder is not a reading-only list and never has been: it
 * is the Chief Inspector's list with three things taken off, and what
 * remains includes inspection.create, review.decide, fine.adjust and
 * road.manage. The DEA and both Mayors hold all four. A City Manager
 * quietly holding less than the Mayors do would be a narrowing nobody
 * decided, so this grants exactly what they have.
 *
 * Four things are withheld, and each for its own reason:
 *
 *   document.approve            the Chief Inspector's signature, and
 *                               giving it away would leave the approval
 *                               step with no single owner
 *
 *   the two closure signatures  a notice that shuts a premises is an
 *                               elected office's act: permanent is the
 *                               Lord Mayor's and temporary the Vice
 *                               Mayor's, and neither is shared out
 *
 *   osc.portal                  withheld for the same reason it is
 *                               withheld from the DEA - nobody has asked
 *                               for it. Both Mayors were granted it
 *                               since, by a migration of their own; add
 *                               it here the day the question is put,
 *                               rather than letting it arrive by
 *                               inheritance
 *
 * And one thing that is not withheld but simply is not this office's:
 * report.summary.transmit. The City Manager is sent the Summary; the
 * Chief Inspector and the Senior Inspector send it. An office is not
 * given the right to mail a report to itself. See the
 * two_offices_transmit_the_summary migration beside this one.
 *
 * Carried as a migration as well as in the seeder for the usual reason —
 * see 2026_12_03_090000_the_mayors_read_the_centers_portal.php: a
 * deployment ships code and never touches the permission tables, so the
 * role would exist in the definition and nowhere an administrator could
 * assign it from, and the weekly report would have no addressee.
 *
 * No account is created here. Who the City Manager is belongs to the
 * Administrator, on the accounts screen — the role is city-wide there and
 * is never pinned to a district; see UserController::CITY_WIDE.
 *
 * Idempotent, and additive to a role an installation already has.
 */
return new class extends Migration
{
    private const ROLE = 'City Manager';

    /**
     * What every oversight office holds.
     *
     * Stated in full rather than derived from the Chief Inspector's row
     * the way RolePermissionSeeder derives $oversight from $chief. A
     * migration reads the database as it stands, and deriving from a role
     * an administrator may have adjusted by hand would make what this
     * grants depend on what somebody did to another role last year. The
     * seeder stays the single definition; this is a snapshot of it for
     * the installations the seeder will not reach again.
     *
     * Which means it can fall behind. OversightRoleTest asserts that all
     * four oversight roles hold the same list, so a permission added to
     * $oversight and not to this one is caught there rather than on a
     * production installation six months later.
     */
    private const PERMISSIONS = [
        /* Reading the record, at both reaches - city-wide is what this
           office works at, and the district one rides along exactly as
           it does for the Mayors, so a screen asking the narrower
           question still answers for them. */
        'inspection.view.all', 'inspection.view.district', 'inspection.view.own',
        'inspection.archive',

        /* Documents, up to but not including any signature that closes
           one. document.return is shared by every reviewer and is not an
           approval. */
        'document.draft', 'document.edit', 'document.upload',
        'document.sign.inspector',
        'document.return', 'document.issue',

        /* The same field rights every oversight office carries. They
           read oddly on an office that oversees rather than inspects,
           and they are stated here because that is what $oversight
           actually is - it is the Chief Inspector's list with three
           things taken off, not a reading-only list - and a role that
           quietly held less than the Mayors do would be a difference
           nobody decided. */
        'inspection.create', 'inspection.followup', 'inspection.edit.own',
        'review.decide',

        /* The registry and the register. fine.adjust rides along
           because every oversight office holds it - see FineAdjustSeeder,
           where the other three are named - and a City Manager is not
           meant to be the one oversight office that cannot waive. */
        'fine.view', 'fine.confirm', 'fine.suggest', 'fine.adjust',
        'fine.appeal.record',

        /* The road register, for the same reason: every oversight office
           maintains it. See RoadPermissionSeeder. */
        'road.manage',

        'checklist.view', 'checklist.publish',
        'entity.search',
        'audit.view.all',

        /* Every list on the executive dashboard is something this office
           is asked for in a meeting. */
        'export.excel', 'export.pdf',
    ];

    public function up(): void
    {
        if (! Schema::hasTable('permissions') || ! Schema::hasTable('roles')) {
            return;
        }

        $role  = Role::firstOrCreate(['name' => self::ROLE, 'guard_name' => 'web']);
        $fresh = $role->wasRecentlyCreated;

        $granted = [];

        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web']);

            if ($role->hasPermissionTo($permission)) {
                continue;
            }

            $role->givePermissionTo($permission);
            $granted[] = $name;
        }

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        echo $fresh
            ? '  ' . self::ROLE . ' created with ' . count($granted) . " permissions.\n"
            : ($granted
                ? '  ' . self::ROLE . ' gained ' . implode(', ', $granted) . ".\n"
                : '  ' . self::ROLE . " already held its permissions.\n");
    }

    /**
     * The role goes, its accounts do not.
     *
     * Deleting a role an account still holds would leave that account
     * with no role at all and no way back to one but an administrator
     * noticing. Rolled back where somebody has already been appointed,
     * the role is left standing and says so.
     */
    public function down(): void
    {
        if (! Schema::hasTable('roles')) {
            return;
        }

        $role = Role::where('name', self::ROLE)->where('guard_name', 'web')->first();

        if (! $role) {
            return;
        }

        if ($role->users()->exists()) {
            echo '  ' . self::ROLE . " is held by accounts - left in place.\n";

            return;
        }

        $role->delete();

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }
};
