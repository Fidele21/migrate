<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Sign in and sign out.
 *
 * There is deliberately no public registration. Accounts are created
 * by an Administrator, who assigns the role and district. An inspector
 * choosing their own authority level would defeat the whole access
 * control model. A forgotten password, though, is the holder's own to
 * fix - see ForgotPasswordController - without waiting on one.
 */
class AuthController extends Controller
{
    public function showLogin()
    {
        return view('auth.login');
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'email'    => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        $user = User::where('email', $credentials['email'])->first();

        /* Checked before the password itself - a lockout from three
           wrong attempts in a row has to be waited out, not bypassed
           by happening to get it right on the next try. See
           User::recordFailedLogin(). */
        if ($user && $user->isLocked()) {
            $this->countFailedAttempt($request);

            throw ValidationException::withMessages([
                'email' => "Too many failed attempts. Try again in {$user->lockedForMinutes()} minute(s), "
                         . "or reset your password.",
            ]);
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            $user?->recordFailedLogin();
            $this->countFailedAttempt($request);

            throw ValidationException::withMessages([
                'email' => 'Those credentials do not match our records.',
            ]);
        }

        if (! Auth::user()->is_active) {
            Auth::logout();
            $this->countFailedAttempt($request);

            throw ValidationException::withMessages([
                'email' => 'This account has been deactivated. Contact the administrator.',
            ]);
        }

        /* The password was right, and that is half of the answer. Every
           account on this platform has a second factor: an authenticator
           app where one has been enrolled, and an emailed code
           otherwise, which needs no setting up and so leaves nobody
           signing in on a password alone.

           The session is NOT regenerated and the sign-in is NOT recorded
           here: nothing about this account is treated as signed in until
           a code is right too. All that is kept is which account is
           waiting and whether it asked to be remembered - see
           TwoFactorChallengeController. */
        $id = Auth::id();

        Auth::logout();

        $request->session()->put('login.2fa', [
            'id'       => $id,
            'remember' => $request->boolean('remember'),
            'at'       => now()->timestamp,
        ]);

        return redirect()->route('two-factor.challenge');
    }

    /**
     * Everything that makes a verified identity into a session.
     *
     * Shared with TwoFactorChallengeController, which reaches this point
     * one screen later and must do exactly the same things - regenerate
     * the session against fixation, clear both failure counters, and
     * stamp the sign-in. Two copies of this would drift, and the half
     * that drifted would be a security control.
     */
    public static function completeLogin(Request $request)
    {
        $request->session()->regenerate();
        $request->session()->forget('login_fail_count');

        Auth::user()->forceFill(['last_login_at' => now()])->save();
        Auth::user()->clearLoginLockout();

        return redirect()->intended(route('dashboard'));
    }

    public function logout(Request $request)
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->with('status', 'You have been signed out.');
    }

    /**
     * How many sign-in attempts have failed in a row this session -
     * kept here rather than on the account, since a mistyped email
     * matches no User at all and User::recordFailedLogin() is never
     * reached. The login view reads this to decide when to offer the
     * WhatsApp contact: not on the first slip, only once it looks like
     * someone is genuinely stuck.
     */
    private function countFailedAttempt(Request $request): void
    {
        $request->session()->put('login_fail_count', $request->session()->get('login_fail_count', 0) + 1);
    }
}
