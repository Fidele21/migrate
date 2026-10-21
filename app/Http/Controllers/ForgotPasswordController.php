<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Self-service password reset.
 *
 * Accounts are still only ever created by an Administrator - see
 * AuthController - but a holder who has forgotten their password no
 * longer has to wait on one to issue a new temporary one. The link
 * itself is Laravel's own signed, hashed, time-limited broker
 * (config/auth.php, 'passwords.users'); only the email around it
 * (User::sendPasswordResetNotification()) and the screens here are
 * this app's own.
 */
class ForgotPasswordController extends Controller
{
    public function request()
    {
        return view('auth.forgot-password');
    }

    public function email(Request $request)
    {
        $request->validate(['email' => ['required', 'email']]);

        Password::sendResetLink($request->only('email'));

        /* The same message whether or not the address holds an
           account - confirming it does not would hand an outsider a
           way to find out who is, and is not, on the platform. */
        return back()->with('status',
            'If that address holds an account, a link to reset its password has been sent to it.'
        );
    }

    public function reset(string $token, Request $request)
    {
        return view('auth.reset-password', [
            'token' => $token,
            'email' => $request->query('email', ''),
        ]);
    }

    public function store(Request $request)
    {
        $request->validate([
            'token'    => ['required'],
            'email'    => ['required', 'email'],
            'password' => ['required', 'string', 'min:8', 'confirmed'],
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user) use ($request) {
                $user->forceFill([
                    'password'             => Hash::make($request->password),
                    'must_change_password' => false,
                    'password_changed_at'  => now(),
                ])->save();

                $user->clearLoginLockout();

                /* A reset is also an unlock - any session opened under
                   the old password, forgotten or not, should not
                   outlive it. Same rule UserController::resetPassword()
                   applies when an administrator does this instead. */
                DB::table('sessions')->where('user_id', $user->id)->delete();
            }
        );

        if ($status !== Password::PASSWORD_RESET) {
            throw ValidationException::withMessages([
                'email' => [__($status)],
            ]);
        }

        return redirect()->route('login')
            ->with('status', 'Your password has been reset. Sign in below.');
    }
}
