<?php

namespace App\Http\Controllers;

use App\Mail\SignInCode;
use App\Models\User;
use App\Services\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * The screens between a correct password and a session.
 *
 * Reached only from AuthController::login(), which has already checked
 * the password, the lockout and whether the account is active, and has
 * then deliberately signed the account back out again. What it left
 * behind is a session key naming the account that is waiting. That key
 * is the whole of the state here, and three things follow from it:
 *
 *   - Nothing is authenticated yet. These routes sit in the guest group
 *     with the sign-in page, because the holder is not signed in and
 *     will not be until a code is right.
 *
 *   - The pending key is not a credential. It names an account and
 *     proves nothing; it is only ever written after a password has been
 *     accepted, and it is thrown away on use, on expiry and on sign-out.
 *
 *   - It expires. A browser left on this page over a weekend must not
 *     still be one correct code from a session.
 *
 * Three screens, not one, because there are two ways to get a code:
 *
 *   CHOOSE    which way. Skipped where there is only one - an account
 *             with no authenticator app enrolled has nothing to choose
 *             between, and a menu of one is a page that wastes a click
 *             every morning.
 *
 *   SEND      only for email, and only on a POST. A code is mailed
 *             because somebody asked for one, never as a side effect of
 *             loading a page: a GET that sends mail is a way to flood an
 *             officer's inbox by reloading.
 *
 *   VERIFY    the code, whichever way it arrived.
 *
 * Which method is in use is held in the session rather than the URL. A
 * query string saying "app" on an account with no app enrolled is a
 * state the officer can type for themselves, and it would land them on
 * a screen asking for a code nothing can produce.
 *
 * A wrong code counts against exactly the same three-strikes lockout a
 * wrong password does - see User::recordFailedLogin() - whichever way it
 * arrived. The emailed code carries a second, narrower limit of its own
 * (five guesses, then that code is dead and a fresh one is needed),
 * which is the owner portal's rule and sits alongside the account one
 * rather than replacing it.
 */
class TwoFactorChallengeController extends Controller
{
    /**
     * How long a half-finished sign-in stays open, in minutes.
     *
     * Longer than the emailed code's own ten minutes, deliberately, and
     * this is the whole of the reason: if the two matched, a code that
     * expired would take the sign-in with it, and the "send another
     * code" button would be unreachable at exactly the moment it is
     * needed. The gap is what lets an officer whose first code arrived
     * late ask for a second one without starting from the password
     * again.
     *
     * Still short enough not to be a standing invitation on a shared
     * workstation - and it buys nobody anything on its own, since what
     * it keeps open is a screen that still demands a code.
     */
    private const PENDING_MINUTES = 15;

    /* ==============================================================
       Choosing where the code comes from
       ============================================================== */

    public function choose(Request $request)
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return $this->abandon($request);
        }

        $methods = $user->twoFactorMethods();

        /* Nothing to choose between. The account has no authenticator
           app, so email is the only way and the chooser would be a menu
           with one item on it. */
        if (count($methods) === 1) {
            $this->remember($request, array_key_first($methods));

            return redirect()->route('two-factor.code');
        }

        return $this->dialog([
            'screen'      => 'choose',
            'methods'     => $methods,
            'maskedEmail' => $user->maskedEmail(),
        ]);
    }

    /**
     * The officer picked one.
     *
     * A POST, so that choosing email - which sends mail - is something
     * they did rather than something a reload did.
     */
    public function select(Request $request)
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return $this->abandon($request);
        }

        $method = (string) $request->input('method');

        /* Checked against what this account actually has, not against a
           list of what exists. */
        if (! array_key_exists($method, $user->twoFactorMethods())) {
            return redirect()->route('two-factor.challenge');
        }

        $this->remember($request, $method);

        if ($method === 'email') {
            $this->dispatchCode($user);
        }

        return redirect()->route('two-factor.code');
    }

    /* ==============================================================
       The code itself
       ============================================================== */

    public function show(Request $request)
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return $this->abandon($request);
        }

        $method = $this->chosenMethod($request, $user);

        if (! $method) {
            return redirect()->route('two-factor.challenge');
        }

        return $this->dialog([
            'screen'            => 'code',
            'method'            => $method,
            'maskedEmail'       => $user->maskedEmail(),
            'codeSent'          => $user->hasSignInCodePending(),
            'codeDead'          => $user->signInCodeIsLocked(),
            'resendIn'          => $user->signInCodeResendIn(),
            'recoveryCodesLeft' => $user->twoFactorRecoveryCodesLeft(),
            /* Whether to offer a way back to the chooser at all. */
            'otherMethods'      => count($user->twoFactorMethods()) > 1,
        ]);
    }

    /**
     * Both of these screens are the sign-in page with a dialog over it.
     *
     * The officer is in the middle of signing in. They typed a password
     * on that page thirty seconds ago, and the question being put to
     * them now follows from it - so it is asked there, over the City's
     * photographs and the sheet they typed into, rather than on a
     * separate screen that looks like somewhere they navigated to.
     *
     * A real page at a real URL that happens to draw the sign-in page
     * behind itself. Nothing is fetched and nothing is toggled: the
     * dialog is server-rendered markup, which is what keeps it working
     * where JavaScript does not arrive. See
     * auth/partials/two-factor-dialog.blade.php.
     */
    private function dialog(array $state)
    {
        return view('auth.login', ['twoFactor' => $state]);
    }

    /** Send a first code, or a fresh one in place of a dead one. */
    public function send(Request $request)
    {
        $user = $this->pendingUser($request);

        if (! $user) {
            return $this->abandon($request);
        }

        if ($this->chosenMethod($request, $user) !== 'email') {
            return redirect()->route('two-factor.challenge');
        }

        if ($user->signInCodeResendTooSoon()) {
            return back()->withErrors([
                'code' => "A code has just been sent. You can ask for another in {$user->signInCodeResendIn()} second(s).",
            ]);
        }

        $this->dispatchCode($user);

        return redirect()->route('two-factor.code');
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

        $method = $this->chosenMethod($request, $user);

        if (! $method) {
            return redirect()->route('two-factor.challenge');
        }

        $code = trim($request->input('code'));

        /* A recovery code is accepted whichever screen it is typed on.
           It is the way back for somebody who has lost the phone, and
           making them first pick the method they cannot use would be a
           riddle. The three cannot be confused: a recovery code is never
           six digits, and the emailed code is checked against a hash
           that only matches what was actually mailed. */
        $passed = match ($method) {
            'app'   => $twoFactor->verify($user, $code),
            'email' => $user->verifySignInCode($code),
        } ?: $twoFactor->consumeRecoveryCode($user, $code);

        if (! $passed) {
            $user->recordFailedLogin();

            throw ValidationException::withMessages([
                'code' => $this->refusalMessage($user->fresh(), $method),
            ]);
        }

        $pending = $request->session()->pull('login.2fa');

        /* Any emailed code still outstanding dies with the sign-in it
           was issued for, even where the app was what completed it. */
        $user->clearSignInCode();

        Auth::loginUsingId($user->id, (bool) ($pending['remember'] ?? false));

        return AuthController::completeLogin($request);
    }

    /* ==============================================================
       Shared
       ============================================================== */

    /**
     * Issue a code and mail it.
     *
     * A failure is logged and swallowed rather than thrown. The officer
     * is told on the screen that a code is on its way either way, and a
     * stack trace on the sign-in page would say more about this platform
     * to whoever is looking at it than it would help them - the remedy
     * for a mail server that is down is the authenticator app, or the
     * administrator, not a retry.
     */
    private function dispatchCode(User $user): void
    {
        $code = $user->issueSignInCode();

        try {
            Mail::to($user->email)->send(new SignInCode($user, $code));
        } catch (\Throwable $e) {
            Log::error('Sign-in code could not be sent', [
                'user_id' => $user->id,
                'error'   => $e->getMessage(),
            ]);
        }
    }

    /** What to say about a code that was not right. */
    private function refusalMessage(User $user, string $method): string
    {
        if ($user->isLocked()) {
            return "That code is not right, and the account is now locked for {$user->lockedForMinutes()} minute(s).";
        }

        if ($method === 'email' && $user->signInCodeIsLocked()) {
            return 'That code is not right, and this code has now been used up. Ask for a new one below.';
        }

        return $method === 'email'
            ? 'That code is not right. Check the most recent email - an older code will not work.'
            : 'That code is not right. Check the six digits showing in your authenticator app now.';
    }

    private function remember(Request $request, string $method): void
    {
        $request->session()->put('login.2fa.via', $method);
    }

    /**
     * The method in use, re-checked against the account.
     *
     * An account whose authenticator app was cleared by an
     * administrator while this page sat open must not be left on a
     * screen asking for a code from it.
     */
    private function chosenMethod(Request $request, User $user): ?string
    {
        $method = $request->session()->get('login.2fa.via');

        return is_string($method) && array_key_exists($method, $user->twoFactorMethods())
            ? $method
            : null;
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

        return User::find($pending['id']);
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
