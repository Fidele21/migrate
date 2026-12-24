<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Sends an officer whose role requires an authenticator app to the
 * enrolment screen before they can reach anything else.
 *
 * The shape of EnsurePasswordChanged, and it runs after it, which is the
 * one ordering decision in this file. A new account is handed a password
 * by an administrator; replacing that password comes first, and binding
 * a phone to the account second, because enrolling against credentials
 * somebody else has read out would bind the phone to a sign-in that is
 * not yet the holder's alone.
 *
 * Which roles, and why those four, is on App\Models\User - see
 * TWO_FACTOR_REQUIRED_ROLES. This only decides when to insist.
 */
class RequireTwoFactor
{
    /**
     * The screens an un-enrolled officer may still reach.
     *
     * The enrolment itself, obviously. Sign out, because somebody who
     * has reached the wrong account must be able to leave it. And the
     * password screens, so that EnsurePasswordChanged's own redirect is
     * not fought over by this one - between them they would bounce a
     * new account back and forth between two screens forever.
     */
    private const PERMITTED = [
        'two-factor.setup',
        'two-factor.confirm',
        'two-factor.codes',
        'logout',
        'password.edit',
        'password.update',
    ];

    public function handle(Request $request, Closure $next)
    {
        $user = $request->user();

        if ($user && $user->mustRegisterTwoFactor() && ! $request->routeIs(self::PERMITTED)) {
            /* A fetch behind a screen that is already open gets an
               answer it can act on rather than a login page's HTML in a
               JSON parser. */
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Your role requires an authenticator app. Please finish setting one up.',
                ], 403);
            }

            return redirect()->route('two-factor.setup');
        }

        return $next($request);
    }
}
