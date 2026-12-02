<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/**
 * Why an account cannot see the One Stop Center portal.
 *
 * Written because the question was asked three times and answered by
 * guessing each time. A permission reaching a screen depends on five
 * separate things being true at once, and "I pulled and migrated" only
 * settles the first two of them:
 *
 *   the migration ran
 *   the permission row exists
 *   the role holds it
 *   the account holds the role
 *   and nothing is serving a cached copy of the answer, or of the
 *     template that reads it
 *
 * The last is the one that bites on a production host and on no
 * developer's machine: a deployment that runs `view:cache` compiles
 * every Blade template, and a sidebar changed in a pull goes on
 * rendering from the old compile until that cache is cleared. Spatie
 * caches the permission map for twenty-four hours on top of it.
 *
 * Read-only. It changes nothing and is safe to run on a live host; pass
 * --fix to clear the caches it finds standing in the way.
 */
class CheckPortalAccess extends Command
{
    protected $signature = 'osc:check-access
                            {email? : The account to test, by email}
                            {--fix : Clear the caches that would hide a granted permission}';

    protected $description = 'Report why an account can or cannot see the One Stop Center portal';

    /** What the portal and the review queue turn on. */
    private const PERMISSIONS = ['osc.portal', 'review.decide'];

    /** The offices those two were granted to outside the Center itself. */
    private const ROLES = ['Chief Inspector', 'Senior Inspector'];

    /** The migrations that carry those grants to a deployed host. */
    private const MIGRATIONS = [
        '2026_12_01_140000_a_desk_review_goes_back_to_its_reviewer_for_a_decision',
        '2026_12_02_090000_the_two_inspector_offices_read_the_centers_portal',
        '2026_12_02_120000_the_decision_on_a_returned_review_is_the_two_senior_offices',
    ];

    public function handle(): int
    {
        $this->newLine();
        $this->line('<options=bold>1. The migrations</>');

        $ran = Schema::hasTable('migrations')
            ? DB::table('migrations')->pluck('migration')->all()
            : [];

        $missing = [];

        foreach (self::MIGRATIONS as $migration) {
            $done = in_array($migration, $ran, true);
            $this->line(sprintf('   %s  %s', $done ? '<info>ran</info>' : '<error>NOT RUN</error>', $migration));

            if (! $done) {
                $missing[] = $migration;
            }
        }

        /* The column the review queue reads. A migration recorded as run
           with the column absent means somebody has rolled back without
           rolling the record back with it. */
        $this->line(sprintf('   %s  inspections.decided_at',
            Schema::hasColumn('inspections', 'decided_at') ? '<info>present</info>' : '<error>MISSING</error>'));

        $this->newLine();
        $this->line('<options=bold>2. The permissions, and who holds them</>');

        foreach (self::PERMISSIONS as $name) {
            $permission = Permission::where('name', $name)->where('guard_name', 'web')->first();

            if (! $permission) {
                $this->line("   <error>no permission row</error>  {$name}");
                continue;
            }

            $holders = $permission->roles->pluck('name')->sort()->values();

            $this->line("   <info>exists</info>  {$name}");
            $this->line('           held by: ' . ($holders->isEmpty()
                ? '<error>nobody</error>'
                : $holders->join(', ')));

            foreach (self::ROLES as $role) {
                if (! $holders->contains($role)) {
                    $this->line("           <error>{$role} does NOT hold it</error>");
                }
            }
        }

        $this->newLine();
        $this->line('<options=bold>3. The caches</>');

        /* Compiled Blade. This is the one that hides a sidebar change on
           a host that caches views and on no developer's machine. */
        $compiled = glob(storage_path('framework/views/*.php')) ?: [];

        $this->line(sprintf('   %d compiled view%s in storage/framework/views',
            count($compiled), count($compiled) === 1 ? '' : 's'));

        foreach (['config.php', 'routes-v7.php', 'events.php'] as $file) {
            if (file_exists(base_path('bootstrap/cache/' . $file))) {
                $this->line("   <comment>cached</comment>  bootstrap/cache/{$file}");
            }
        }

        $this->line('   permission cache store: ' . config('permission.cache.store')
            . ' (default driver: ' . config('cache.default') . ')');

        /* ---- The account itself ---- */
        if ($email = $this->argument('email')) {
            $this->newLine();
            $this->line('<options=bold>4. The account</>');

            $user = User::where('email', $email)->first();

            if (! $user) {
                $this->line("   <error>No account with that email.</error>");
            } else {
                $this->line('   ' . $user->name . '  <' . $user->email . '>');
                $this->line('   active: ' . ($user->is_active ? '<info>yes</info>' : '<error>no</error>'));
                $this->line('   roles:  ' . ($user->roles->pluck('name')->join(', ') ?: '<error>none</error>'));

                foreach (self::PERMISSIONS as $name) {
                    $this->line(sprintf('   can(%s): %s', $name,
                        $user->can($name) ? '<info>yes</info>' : '<error>no</error>'));
                }

                /* What the sidebar actually turns on, stated the way the
                   template states it - so a reader can see which half of
                   an "and" is false. */
                $enforcement = $user->canAny(['fine.view', 'fine.confirm', 'document.draft']);

                $this->newLine();
                $this->line('   The One Stop Center group needs can(osc.portal): '
                    . ($user->can('osc.portal') ? '<info>yes</info>' : '<error>no</error>'));
                $this->line('   The Enforcement cross-link needs that AND one of');
                $this->line('   fine.view / fine.confirm / document.draft: '
                    . ($enforcement ? '<info>yes</info>' : '<error>no</error>'));
                $this->line('   The To Decide queue needs can(review.decide): '
                    . ($user->can('review.decide') ? '<info>yes</info>' : '<error>no</error>'));
            }
        } else {
            $this->newLine();
            $this->comment('   Pass an email to test one account: php artisan osc:check-access someone@kigali.rw');
        }

        /* ---- What to do about it ---- */
        $this->newLine();

        if ($missing) {
            $this->line('<options=bold>Next:</> run <info>php artisan migrate --force</info> - '
                . count($missing) . ' of these migrations has not run.');

            return self::FAILURE;
        }

        if ($this->option('fix')) {
            $this->line('<options=bold>Clearing</>');

            app(PermissionRegistrar::class)->forgetCachedPermissions();
            $this->line('   permission map forgotten');

            $this->callSilent('view:clear');
            $this->line('   compiled views cleared');

            $this->callSilent('config:clear');
            $this->line('   config cache cleared');

            $this->callSilent('route:clear');
            $this->line('   route cache cleared');

            $this->newLine();
            $this->info('Done. If the host caches views for speed, run view:cache again afterwards.');

            return self::SUCCESS;
        }

        $this->line('<options=bold>Next:</> if the grants above look right and the screen still does not,');
        $this->line('it is a cache. Run <info>php artisan osc:check-access --fix</info> to clear them,');
        $this->line('and restart php-fpm if this host runs OPcache.');

        return self::SUCCESS;
    }
}
