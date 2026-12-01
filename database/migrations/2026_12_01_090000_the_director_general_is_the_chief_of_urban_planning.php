<?php

use Illuminate\Database\Migrations\Migration;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * The One Stop Center's senior office is named for what it does.
 *
 * "Director General" was the working name the portal was built under and
 * it says nothing about the post: every directorate has one, and the
 * office this role actually describes is the Chief of Urban Planning.
 * Renamed rather than added beside, because the two are one post and a
 * platform carrying both would have an administrator guessing which to
 * assign.
 *
 * Carried in a migration rather than left to the seeders because a
 * seeder only ever adds. A rename has to happen on the server as well as
 * here, and it has to carry its holders with it - which renaming the row
 * does, since model_has_roles keys on the role's id and never on its
 * name.
 *
 * Idempotent in both directions, and careful about the case where both
 * names are already present: if some earlier run created the new role,
 * whoever holds the old one is moved onto it and the old row is removed,
 * so nobody is left holding a role that no longer appears in the
 * platform's own list.
 */
return new class extends Migration
{
    private const WAS = 'Director General';
    private const NOW = 'Chief of Urban Planning';

    public function up(): void
    {
        $this->rename(self::WAS, self::NOW);
    }

    public function down(): void
    {
        $this->rename(self::NOW, self::WAS);
    }

    private function rename(string $from, string $to): void
    {
        $registrar = app(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();

        $old = Role::where('name', $from)->where('guard_name', 'web')->first();

        if (! $old) {
            return;   // nothing to rename; a fresh install seeds the new name
        }

        $existing = Role::where('name', $to)->where('guard_name', 'web')->first();

        if (! $existing) {
            $old->update(['name' => $to]);
            $registrar->forgetCachedPermissions();

            echo "  Renamed the role '{$from}' to '{$to}'.\n";

            return;
        }

        /* Both names present. Move the holders onto the surviving role
           and take the old one away, rather than leaving accounts
           attached to a name nothing offers any more. */
        $moved = 0;

        foreach ($old->users as $user) {
            $user->assignRole($existing);
            $user->removeRole($old);
            $moved++;
        }

        $old->delete();
        $registrar->forgetCachedPermissions();

        echo "  Merged '{$from}' into '{$to}'"
           . ($moved ? ", moving {$moved} account" . ($moved === 1 ? '' : 's') : '')
           . ".\n";
    }
};
