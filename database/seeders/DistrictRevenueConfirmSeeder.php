<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

/**
 * A district confirms its own collections.
 *
 * Confirming a payment an Assistant Recovery Officer recorded was the
 * Recovery Officer's alone, city-wide - which left every district's own
 * revenue officer watching money come in against fines they are the
 * ones chasing, and waiting on one desk at the City to make it count.
 *
 * The District Revenue Officer now confirms as well, for the district
 * the account is bound to and nowhere else. That narrowing is not in
 * this grant and cannot be: a permission has no area. It is
 * FinePayment::mayBeConfirmedBy(), which reads district_id off the
 * account the same way the register and the recovery dashboard already
 * do for this role.
 *
 * Correcting or removing a payment is deliberately NOT granted here.
 * Overwriting what another officer recorded stays with the Recovery
 * Officer, so there is still one office answering for a changed figure.
 *
 * Separate from RolePermissionSeeder - which states the same grant for
 * a fresh installation - because that seeder syncs each role's whole
 * list, and running it on a live platform to pick this up would drop
 * every grant the other additive seeders have made since.
 */
class DistrictRevenueConfirmSeeder extends Seeder
{
    private const GRANTS = [
        'fine.payment.confirm' => ['Recovery Officer', 'District Revenue Officer'],
    ];

    public function run(): void
    {
        foreach (self::GRANTS as $name => $roles) {
            $permission = Permission::firstOrCreate([
                'name'       => $name,
                'guard_name' => 'web',
            ]);

            $missing = [];

            foreach ($roles as $roleName) {
                $role = Role::where('name', $roleName)->where('guard_name', 'web')->first();

                if (! $role) { $missing[] = $roleName; continue; }

                $role->givePermissionTo($permission);
            }

            $this->command->info($name . ' → ' . $permission->roles()->pluck('name')->implode(', '));

            if ($missing) {
                $this->command->warn('  no such role: ' . implode(', ', $missing));
            }
        }

        app()['cache']->forget('spatie.permission.cache');
    }
}
