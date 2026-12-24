<?php

return [

    /*
    |--------------------------------------------------------------------------
    | The name this platform appears under in an authenticator app
    |--------------------------------------------------------------------------
    |
    | Its own setting rather than config('app.name'), which is "CoK Inspection
    | Platform" and titles every page and email. An authenticator app lists
    | this in a narrow column beside an officer's personal accounts, where a
    | four-word name is truncated to something they cannot pick out.
    |
    | A colon cannot appear here: the otpauth label uses one as its own
    | separator, and App\Services\TwoFactor::issuer() takes any out.
    |
    | Changing it does NOT break an enrolment already made. The shared secret
    | is what signs the codes and this is only the label printed beside them,
    | so an officer who enrolled before a change keeps signing in - their app
    | just goes on showing the old name until they enrol again.
    |
    */

    'issuer' => env('TWO_FACTOR_ISSUER', 'CoK-IDMS'),

    /*
    |--------------------------------------------------------------------------
    | The code sent by email
    |--------------------------------------------------------------------------
    |
    | The owner portal's figures, deliberately - see config/owner_portal.php,
    | where the same four questions are answered for the premises owner's
    | one-time code. An officer's code and an owner's code are the same kind
    | of thing, and two sets of numbers that drifted apart would be two
    | security policies nobody decided on.
    |
    */

    'email' => [

        /* Six digits, which is what the authenticator app shows too, so an
           officer typing a code into this platform always types six of
           them whichever way it arrived. */
        'length' => 6,

        /* Long enough for a government mail server to deliver and for an
           officer to switch to their inbox and back. */
        'ttl_minutes' => 10,

        /* Wrong guesses at the CURRENT code before it is dead and a fresh
           one has to be asked for. Not the account lockout, which counts
           failed sign-ins and is three - see User::MAX_LOGIN_ATTEMPTS. */
        'max_attempts' => 5,

        /* A fresh code may be asked for this often and no more. Protects
           the officer's inbox as much as our mail server. */
        'resend_seconds' => 60,
    ],

];
