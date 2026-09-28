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
