<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * The One Stop Center's four offices, added to a platform in use.
 *
 * All of this is in RolePermissionSeeder's own definition, so a fresh
 * installation has it. That seeder syncs every role's permissions to its
 * definition, though, which is not a thing to run against a database in
 * use merely to add an office - it would overwrite any grant made since
 * by hand. So this adds only what is new, the way LetterAmendSeeder and
 * FineSecretarySeeder do.
 *
 * What it adds: three permissions, and four roles holding the same three.
 *
 *   Chief of Urban Planning
 *   Director of OSC
 *   OSC Team Leader
 *   OSC Officer
 *
 * They hold identical rights because that is what the office asked for
 * to start with - see the note beside $oneStopCenter in
 * RolePermissionSeeder for where the hierarchy goes when it is wanted.
 *
 * Nothing here touches an existing role. The Inspection Unit holds no
 * osc.* permission and these four hold no inspection, document, letter
 * or fine permission, so neither office can reach the other's work.
 *
 * Idempotent: run it twice and the second run changes nothing.
 */
class OscPortalSeeder extends Seeder
{
    /** What an OSC office may do. The same list for all four. */
    public const PERMISSIONS = [
        'osc.portal',
        'osc.permit.load',
        'osc.action.record',
        /* Every list in the portal is something the Center is asked for
           in a meeting. */
        'export.excel',
        'export.pdf',
    ];

    public const ROLES = [
        'Chief of Urban Planning',
        'Director of OSC',
        'OSC Team Leader',
        'OSC Officer',
    ];

    public function run(): void
    {
        $permissions = collect(self::PERMISSIONS)->map(
            fn (string $name) => Permission::firstOrCreate(['name' => $name, 'guard_name' => 'web'])
        );

        foreach (self::ROLES as $name) {
            $role = Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);

            /* givePermissionTo rather than syncPermissions: additive, so
               a grant somebody has made to one of these offices since
               is not quietly taken away by running this again. */
            $role->givePermissionTo($permissions);
        }

        app()['cache']->forget('spatie.permission.cache');

        $this->command->info('The One Stop Center portal is open to: '
            . Permission::where('name', 'osc.portal')->first()?->roles()->pluck('name')->implode(', '));
    }
}
