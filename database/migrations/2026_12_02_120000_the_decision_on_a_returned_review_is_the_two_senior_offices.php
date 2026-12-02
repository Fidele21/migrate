<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Deciding a returned desk review belongs to the two senior offices.
 *
 * A desk review comes back for a decision two ways: it was sealed with
 * no finding recorded, or the One Stop Center answered a refused file
 * and the question is now whether the submission complies after all.
 * Either way somebody in the Unit has to say.
 *
 * That screen opened on inspection.create, which every officer who
 * records an inspection holds - so every field inspector could re-decide
 * a sealed finding, including one they had read themselves and one the
 * Center had already acted on. It is a great deal of authority to have
 * arrived by default, and the office asked for it to be the Chief
 * Inspector's and the Senior Inspector's alone.
 *
 * review.decide is that grant. It is declared in RolePermissionSeeder
 * with the rest, and made here as well for the same reason the portal's
 * own grant had to be: a deployment ships code and does not touch the
 * permission tables, and re-running that seeder would apply every role's
 * list with syncPermissions() and silently drop anything an
 * administrator had granted by hand since.
 *
 * Additive, and idempotent: run it twice and the second run changes
 * nothing.
 *
 * What it does NOT do is take the old permission away from anybody,
 * because there is nothing to take - inspection.create goes on meaning
 * what it always meant, and it is the controller that stopped reading it
 * for this screen. An installation that skips this migration therefore
 * shows the queue to nobody rather than to the wrong people, which is
 * the safe way round.
 */
return new class extends Migration
{
    private const PERMISSION = 'review.decide';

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

        /* Spatie caches the whole permission map and nothing reads the
           tables again until it is told to, so without this the grant is
           in the database and invisible to the application. */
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
