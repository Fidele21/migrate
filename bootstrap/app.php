<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->alias([
            'password.changed' => \App\Http\Middleware\EnsurePasswordChanged::class,

            /* An authenticator app, for the four inspection ranks. Listed
               after password.changed wherever both are applied, and the
               middleware's own docblock says why that order is not
               arbitrary. */
            'two-factor' => \App\Http\Middleware\RequireTwoFactor::class,

            /* The premises owner portal, which has no account behind it:
               the invitation token is the credential and a one-time code
               proves the address. See the middleware's own docblock - it
               re-reads the invitation on every request rather than
               trusting the session, so a revocation takes effect while
               the holder has the page open. */
            'owner.verified' => \App\Http\Middleware\VerifiedPremisesOwner::class,
        ]);

        /* Appended to the web group rather than replacing it: the
           Blade application is untouched by this, since a request only
           becomes an Inertia response when a controller renders one.
           See App\Http\Middleware\HandleInertiaRequests. */
        $middleware->web(append: [
            \App\Http\Middleware\HandleInertiaRequests::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        /* An upload larger than post_max_size reaches the application with
           its body already discarded by PHP, token and all, so it surfaces
           as an expired page. Say what actually happened instead, or an
           inspector hunts a session problem that was never there. */
        $exceptions->render(function (
            \Illuminate\Session\TokenMismatchException $e,
            \Illuminate\Http\Request $request
        ) {
            $message = \App\Http\Middleware\ExplainOversizedUpload::explains($request);

            if ($message === null) {
                return null;   // a genuine token mismatch: handled as usual
            }

            return $request->expectsJson()
                ? response()->json(['message' => $message], 413)
                : back()->withErrors(['photos' => $message]);
        });
    })->create();
