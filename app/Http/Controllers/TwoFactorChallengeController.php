<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The screen between a correct password and a session.
 *
 * Reached only from AuthController::login(), which has already checked
 * the password, the lockout and whether the account is active, and has
 * then deliberately signed the account back out again. What it left
 * behind is a session key naming the account that is waiting. That key
 * is the whole of the state here, and three things follow from it:
 *
 *   - Nothing is authenticated yet. These routes sit in the guest group
 *     with the sign-in page, because the holder is not signed in and
 *     will not be until the code is right.
 *
 *   - The pending key is not a credential. It names an account and
 *     proves nothing; it is only ever written after a password has been
 *     accepted, and it is thrown away on use, on expiry and on sign-out.
 *
 *   - It expires. A browser left on this page over a weekend must not
 *     still be one correct code from a session, so the stash carries the
 *     minute it was written and is refused once it is stale.
 *
 * A wrong code counts against exactly the same three-strikes lockout a
 * wrong password does - see User::recordFailedLogin(). An attacker who
 * has the password and is guessing six digits gets three tries every
 * fifteen minutes, which is the same arithmetic that makes the password
 * lockout worth having.
 */
class TwoFactorChallengeController extends Controller
{
    /**
     * How long a half-finished sign-in stays open, in minutes.
     *
     * Long enough to find a phone, unlock it and read a code - including
     * the officer who left the phone in the car. Not long enough to be a
     * standing invitation on a shared workstation.
     */
    private const PENDING_MINUTES = 10;

    public function show(Request $request)
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return $this->abandon($request);
        }

        return view('auth.two-factor-challenge', [
            'recoveryCodesLeft' => $user->twoFactorRecoveryCodesLeft(),
        ]);
    }

    public function verify(Request $request, TwoFactor $twoFactor)
    {
        $request->validate([
            'code' => ['required', 'string', 'max:40'],
        ]);

        $user = $this->pendingUser($request);

        if (! $user) {
            return $this->abandon($request);
        }

        /* Re-checked here and not only at the password step. A lockout
           may have been triggered by attempts on another browser in the
           minutes since, and an account whose state has changed while
           this page sat open is re-read rather than assumed. */
        if ($user->isLocked()) {
            throw ValidationException::withMessages([
                'code' => "Too many failed attempts. Try again in {$user->lockedForMinutes()} minute(s).",
            ]);
        }

        if (! $user->is_active) {
            return $this->abandon($request, 'This account has been deactivated. Contact the administrator.');
        }

        $code = trim($request->input('code'));

        /* A six-digit code from the app, or one of the eight recovery
           codes. Both are accepted in the same field: an officer whose
           phone is in a drawer at home should not have to find a second
           link to say so, and the two cannot be confused - a recovery
           code is never six digits. */
        $passed = $twoFactor->verify($user, $code)
               || $twoFactor->consumeRecoveryCode($user, $code);

        if (! $passed) {
            $user->recordFailedLogin();

            throw ValidationException::withMessages([
                'code' => $user->isLocked()
                    ? "That code is not right, and the account is now locked for {$user->lockedForMinutes()} minute(s)."
                    : 'That code is not right. Check the six digits showing in your authenticator app now.',
            ]);
        }

        $pending = $request->session()->pull('login.2fa');

        Auth::loginUsingId($user->id, (bool) ($pending['remember'] ?? false));

        return AuthController::completeLogin($request);
    }

    /**
     * The account waiting on a code, if there is one and the wait has
     * not gone stale.
     *
     * Re-read from the database on every request rather than carried in
     * the session, so that a deactivation, a lockout or an enrolment
     * withdrawn between the password and the code is seen here.
     */
    private function pendingUser(Request $request): ?User
    {
        $pending = $request->session()->get('login.2fa');

        if (! is_array($pending) || ! isset($pending['id'], $pending['at'])) {
            return null;
        }

        if ($pending['at'] < now()->subMinutes(self::PENDING_MINUTES)->timestamp) {
            return null;
        }

        $user = User::find($pending['id']);

        /* An account that is no longer enrolled has nothing to check
           here. Sending it back to the sign-in page is right: the
           password alone is now enough, and that is decided there. */
        return $user?->twoFactorEnabled() ? $user : null;
    }

    private function abandon(Request $request, ?string $message = null)
    {
        $request->session()->forget('login.2fa');

        return redirect()->route('login')->with(
            'status',
            $message ?? 'That sign-in timed out. Please enter your email and password again.'
        );
    }
}
