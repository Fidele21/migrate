<?php

namespace App\Providers;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        /* Links this platform generates are https in production.
           ----------------------------------------------------------------
           Asked for by the premises owner portal, and not only for it. A
           portal link is emailed to somebody outside the building, is the
           credential to an inspection file, and carries a one-time code
           back over the same connection; an http:// link in that email is
           a credential sent in clear, and the owner has no way to know it.
           A reverse proxy terminating TLS leaves the application seeing
           plain http, so route() builds exactly the wrong scheme unless it
           is told - which is what this tells it.

           Production only, deliberately. Forcing it in development would
           break `php artisan serve`, and the redirect it causes is the
           kind that gets worked around with an env flag nobody removes. */
        if ($this->app->environment('production')) {
            \Illuminate\Support\Facades\URL::forceScheme('https');
        }

        $this->registerOwnerPortalRateLimits();

        /* Every ->links() on this platform renders the City's own pager.
           ----------------------------------------------------------------
           resources/views/vendor/pagination/cok.blade.php was written to
           be that pager, and says so, but a file in that directory only
           overrides a bundled view of the same name - "cok" is not one -
           so nothing had ever rendered it. Seven screens were printing
           Laravel's Tailwind markup instead, on a platform that loads no
           Tailwind: a column of unstyled links. Named here, once,
           because the alternative is naming it at every call. */
        Paginator::defaultView('pagination::cok');

        /* An officer standing in for an absent colleague holds that
           colleague's office for the stated period.
           ----------------------------------------------------------------
           Granted here, once, rather than at the places that ask. "May
           you?" is asked in some hundred and fifty places in this
           application, and a handover that had to be remembered at each
           of them would be forgotten at some of them - which is the worse
           failure of the two, because the forgotten ones are the screens
           that quietly refuse an acting officer with no explanation.

           This works because of how the Gate composes its answers.
           Spatie's own check runs as a before callback and returns null
           rather than false when an account lacks a permission
           (PermissionRegistrar::registerPermissions), a bare permission
           string matches no policy and no defined ability so Laravel's
           fallback returns null too (Gate::resolveAuthCallback), and
           after callbacks fill in only where the result is still null -
           $result ??= $afterResult in Gate::callAfterCallbacks. So
           returning true here adds authority and returning null changes
           nothing. It must never return false: that would take authority
           away from an account that had just been granted it.

           Nothing in this path calls can(), so it cannot recurse. */
        Gate::after(function ($user, string $ability) {
            if (! $user instanceof \App\Models\User) {
                return null;
            }

            return $user->actingGrants($ability) ? true : null;
        });

      /* The topbar's My Box button carries one badge per reason it might
           need a visit - a report owed a signature, a letter sent back
           for revision, work assigned that is not yet done - rather than
           one number that says only "something" without saying what.
           Each is kept cheap: every filter here runs over a list that is
           already short by its own nature. */
        View::composer('layouts.app', function ($view) {
            $user = auth()->user();

            /* One definition, read by three screens.
               ----------------------------------------------------------
               This badge counted reports owed a signature and nothing
               else, so every document sitting at a review stage was
               missing from it: a Director saw "My Box 20" here, "Inbox
               42" on the dashboard and thirty-three rows when they
               opened My Box. A badge that disagrees with the page it
               opens teaches the reader not to trust it.

               The counting - including the rule that a report and the
               letter it is sealed with are one piece of work, not two -
               now lives in App\Services\Workload, which the dashboard's
               Inbox button and My Box itself read as well. */
            $desk = $user
                ? app(\App\Services\Workload::class)->summaryFor($user)
                : ['total' => 0, 'reasons' => []];

            $view->with('deskTotal', $desk['total']);
            $view->with('deskReasons', $desk['reasons']);

            $view->with('toReviewOrSign', $desk['reasons']['to review or sign'] ?? 0);
            $view->with('lettersToWrite', $desk['reasons']['a letter to write'] ?? 0);
            $view->with('lettersToRevise', $desk['reasons']['returned for revision'] ?? 0);
            $view->with('assignmentsDue', $desk['reasons']['assigned and not yet done'] ?? 0);

            /* Cover requests waiting on this person's answer. Counted so
               the sidebar can offer Leave to somebody asked to cover who
               holds no office of their own - an Inspector asked to cover
               for their Director. Without it their only route to the
               answer is the email, and a request nobody can find is a
               stage still blocked. */
            $view->with('leaveRequests', $user && \Schema::hasTable('role_delegations')
                ? \App\Models\RoleDelegation::where('delegate_id', $user->id)
                    ->awaitingAnswer()
                    ->count()
                : 0);

            /* Desk reviews waiting on a finding from this officer: one
               sealed with no decision recorded, and a refused file the
               One Stop Center has answered and that needs a second
               reading. Counted here so the sidebar can offer the queue
               only when something is on it - see
               App\Services\DeskReviewDecisions.

               Guarded on the column as well as the table, because the
               count's own definition reads inspections.decided_at and
               the sidebar renders on every request, migration state
               included. */
            $view->with('reviewsToDecide', $user
                && $user->can('review.decide')
                && \Schema::hasTable('osc_actions')
                && \Schema::hasColumn('inspections', 'decided_at')
                ? app(\App\Services\DeskReviewDecisions::class)->count($user)
                : 0);

            /* Read off the same summary as the badges above it, rather
               than asked a second time here with a second copy of the
               rule. */
            $view->with('appealsToRespond', $desk['reasons']['awaiting your response'] ?? 0);
        });
    }

    /**
     * Rate limits for the Premises Owner Portal.
     *
     * Named limiters rather than inline `throttle:30,1`, for a reason that
     * cost an afternoon to find and would have shipped silently.
     *
     * ThrottleRequests keys an inline limit on the request's signature -
     * route domain and client address - and not on the limit itself. So
     * two inline throttles on one route share a single counter: a request
     * reaching `throttle:30,1` on a group and `throttle:20,1` on the route
     * increments that one counter twice, and the effective limit is half
     * what either line says. The portal's upload route had exactly that
     * pair, and refused an owner's eleventh photograph of twenty with no
     * explanation on the screen and nothing in the log to say why.
     *
     * A named limiter gets its own key, so these four are four buckets,
     * each meaning what it says. Keyed on the address rather than the
     * invitation deliberately: the invitation is a credential that may be
     * held by anybody, so the thing worth limiting is the caller.
     *
     * The per-invitation limits are elsewhere and are not a substitute for
     * these - five code attempts and a resend wait, both held on the row -
     * see App\Models\OwnerInvitation.
     */
    private function registerOwnerPortalRateLimits(): void
    {
        /* Following the link and working the form. Generous: an owner
           filling in a long response saves drafts, attaches files and
           reloads, and what actually protects the link is 256 bits of
           entropy rather than a counter. */
        \Illuminate\Support\Facades\RateLimiter::for('owner-portal',
            fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(60)->by($request->ip()));

        /* Asking for a code. Protects the owner's inbox and our mail
           server, and meets an attacker enumerating invitations before
           the per-invitation wait does. */
        \Illuminate\Support\Facades\RateLimiter::for('owner-portal-code',
            fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(5)->by($request->ip()));

        /* Trying codes. The one that matters: six digits is a million
           possibilities and a patient script would walk it. This and the
           five-attempt lock on the invitation are what make that
           impossible rather than merely slow. */
        \Illuminate\Support\Facades\RateLimiter::for('owner-portal-verify',
            fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(10)->by($request->ip()));

        /* Uploading. The only portal request that costs real work - a
           decode and a re-encode - so it has a limit of its own, set above
           the number of files the form will accept at all. */
        \Illuminate\Support\Facades\RateLimiter::for('owner-portal-upload',
            fn ($request) => \Illuminate\Cache\RateLimiting\Limit::perMinute(30)->by($request->ip()));
    }
}
