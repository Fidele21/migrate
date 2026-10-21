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
            throw ValidationException::withMessages([
                'email' => "Too many failed attempts. Try again in {$user->lockedForMinutes()} minute(s), "
                         . "or reset your password.",
            ]);
        }

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            $user?->recordFailedLogin();

            throw ValidationException::withMessages([
                'email' => 'Those credentials do not match our records.',
            ]);
        }

        if (! Auth::user()->is_active) {
            Auth::logout();
            throw ValidationException::withMessages([
                'email' => 'This account has been deactivated. Contact the administrator.',
            ]);
        }

        $request->session()->regenerate();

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
}
