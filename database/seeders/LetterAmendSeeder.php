<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * The Secretary may correct a registry entry already standing.
 *
 * letter.amend is in RolePermissionSeeder's definition of the role, so a
 * fresh installation has it. That seeder syncs every role's permissions
 * to its definition, though, which is not a thing to run against a
 * database in use merely to add one grant - so this adds just the one,
 * the way FineSecretarySeeder adds fine.confirm.
 *
 * What the permission opens is the two correction routes and the panel
 * that reaches them: a mistyped reference, and a signed copy that turns
 * out to be the wrong page. Both take a written reason and both are kept
 * in letter_amendments. See SecretaryController::amendReference().
 */
class LetterAmendSeeder extends Seeder
{
    public function run(): void
    {
        $permission = Permission::firstOrCreate([
            'name'       => 'letter.amend',
            'guard_name' => 'web',
        ]);

        $role = Role::where('name', 'Secretary')->where('guard_name', 'web')->first();

        if (! $role) {
            $this->command->warn('No Secretary role. Roles on record: '
                . Role::pluck('name')->implode(', '));

            return;
        }

        $role->givePermissionTo($permission);
        app()['cache']->forget('spatie.permission.cache');

        $this->command->info('letter.amend now held by: '
            . $permission->roles()->pluck('name')->implode(', '));
    }
}
