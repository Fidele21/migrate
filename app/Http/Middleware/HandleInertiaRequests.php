<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

/**
 * What every Inertia page is handed without asking.
 *
 * The Vue pilot runs beside the Blade application rather than over
 * it, so this does not touch any of the existing screens: only the
 * routes that return Inertia::render() pass through it, and only they
 * read $rootView.
 */
class HandleInertiaRequests extends Middleware
{
    /**
     * Deliberately not Laravel's default 'app' - this application
     * already has a layouts/app.blade.php that every Blade screen
     * extends, and Inertia resolves 'app' to resources/views/app.blade.php.
     * Naming the shell 'inertia' keeps the two from ever being
     * mistaken for one another.
     */
    protected $rootView = 'inertia';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /**
     * Who is looking, and anything the server wants to say to them.
     *
     * The user is shared rather than passed per page: every screen
     * draws the same topbar, and a page that had to remember to send
     * its own viewer would eventually forget. Only the fields the
     * interface actually shows are sent - this crosses the wire on
     * every request, and a whole User model would carry columns no
     * page needs.
     *
     * EVERY value here is a closure, and that is not a style choice.
     * Inertia\Middleware::handle() calls share() on every request
     * through the web group - the Blade screens included, which is
     * nearly all of them - but only evaluates a closure when it is
     * actually building an Inertia page. Reading $user->roles and
     * $user->district eagerly here would put two extra queries on
     * every page load in the application, for data only this one
     * screen reads.
     *
     * The same laziness is why a flash message cannot be resurrected:
     * it is read from the session at render, not at middleware time.
     *
     * @return array<string, mixed>
     */
    public function share(Request $request): array
    {
        return [
            ...parent::share($request),

            'auth' => fn () => [
                'user' => ($user = $request->user()) ? [
                    'id'       => $user->id,
                    'name'     => $user->name,
                    'role'     => $user->roles->pluck('name')->first(),
                    'district' => $user->district?->name,
                    'sector'   => $user->sector,
                    'cityWide' => $user->isCityWide(),
                ] : null,
            ],

            'flash' => fn () => [
                'status' => $request->session()->get('status'),
                'error'  => $request->session()->get('error'),
            ],
        ];
    }
}
