<?php

namespace App\Http\Controllers;

use App\Services\TwoFactor;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\ValidationException;

/**
 * Enrolling a phone, and taking one off again.
 *
 * The officer's own, like their signature and their signing
 * certificate: an administrator cannot enrol a phone on somebody's
 * behalf, because the whole point of the second factor is that it is
 * held by one person and nobody else. What an administrator can do is
 * clear an enrolment - see UserController - which is the lost-phone
 * remedy of last resort and leaves the account on its password until
 * the holder enrols again.
 *
 * Three screens, and the order matters:
 *
 *   SETUP      the QR code and the manual key. Reached by the four
 *              inspection ranks whether they want it or not - see
 *              App\Http\Middleware\RequireTwoFactor - and by anybody
 *              else from the panel on My Account.
 *
 *   CONFIRM    a code typed back. Nothing is switched on until this
 *              succeeds. A secret written to the account is not an
 *              enrolment; a code generated from it is proof the app
 *              holds the same key, and that proof is what
 *              two_factor_confirmed_at records.
 *
 *   CODES      the eight recovery codes, shown once. The one screen in
 *              this platform whose contents cannot be recovered after
 *              it is closed, which is why it says so.
 */
class TwoFactorController extends Controller
{
    public function __construct(private TwoFactor $twoFactor)
    {
    }

    /**
     * The QR code to scan.
     *
     * The secret is written to the account here, on a GET, which is
     * unusual enough to say why: the alternative is generating one per
     * page load, and then an officer who scans the code and reloads the
     * page - or opens it in a second tab - is holding an app set up
     * against a key the server has already discarded. They would type a
     * correct code and be told it is wrong, with nothing on screen to
     * explain it. Writing it once and keeping it until the enrolment
     * either completes or is abandoned is what makes the screen
     * survivable.
     *
     * It is not an enrolment, and nothing treats it as one: that is
     * two_factor_confirmed_at, which this does not touch.
     */
    public function setup(Request $request)
    {
        $user = $request->user();

        if ($user->twoFactorEnabled()) {
            return redirect()->route('profile.edit');
        }

        if (! $user->two_factor_secret) {
            $user->forceFill(['two_factor_secret' => $this->twoFactor->newSecret()])->save();
        }

        $secret = $user->two_factor_secret;

        return view('auth.two-factor-setup', [
            'user'     => $user,
            'secret'   => $secret,
            'qr'       => $this->twoFactor->qrSvg($this->twoFactor->otpauthUri($user, $secret)),
            /* Whether this screen can be walked away from, which decides
               whether it offers a way back. */
            'required' => $user->mustUseTwoFactor(),
        ]);
    }

    /**
     * A code typed back from the app - the step that switches it on.
     */
    public function confirm(Request $request)
    {
        $request->validate(['code' => ['required', 'string', 'max:10']]);

        $user = $request->user();

        if ($user->twoFactorEnabled()) {
            return redirect()->route('profile.edit');
        }

        if (! $user->two_factor_secret) {
            return redirect()->route('two-factor.setup');
        }

        if (! $this->twoFactor->verifyForEnrolment($user->two_factor_secret, $request->input('code'))) {
            throw ValidationException::withMessages([
                'code' => 'That code is not right. Make sure you scanned the code above, '
                        . 'then type the six digits your app is showing now.',
            ]);
        }

        $codes = $this->twoFactor->newRecoveryCodes();

        $user->forceFill([
            'two_factor_confirmed_at'   => now(),
            'two_factor_recovery_codes' => $codes,
        ])->save();

        /* Flashed rather than passed, because the next thing that
           happens is a redirect - a refresh of the codes page must not
           re-post this form. They are in the session for exactly one
           request and are not written anywhere else in readable form. */
        return redirect()->route('two-factor.codes')->with('two_factor_codes', $codes);
    }

    /**
     * The recovery codes, shown once.
     *
     * Only ever reached with the codes in the session - from the
     * confirmation above, or from a deliberate regeneration. There is no
     * "show me them again": the stored copy is encrypted and could be
     * decrypted to this page, but a screen that reprints eight standing
     * credentials to anybody holding an unlocked session is a worse
     * thing to have than an officer who has to generate fresh ones.
     */
    public function codes(Request $request)
    {
        $codes = $request->session()->get('two_factor_codes');

        if (! $codes) {
            return redirect()->route('profile.edit');
        }

        return view('auth.two-factor-codes', ['codes' => $codes]);
    }

    /**
     * Eight fresh codes, and the old eight struck off.
     *
     * Behind the account password, like every other change on this
     * screen: an unattended session must not be able to mint a set of
     * standing credentials and read them off the page.
     */
    public function regenerate(Request $request)
    {
        $user = $this->confirmPassword($request);

        if (! $user->twoFactorEnabled()) {
            return redirect()->route('two-factor.setup');
        }

        $codes = $this->twoFactor->newRecoveryCodes();

        $user->forceFill(['two_factor_recovery_codes' => $codes])->save();

        return redirect()->route('two-factor.codes')->with('two_factor_codes', $codes);
    }

    /**
     * Take the phone off the account.
     *
     * Refused outright for the four inspection ranks. Their enrolment is
     * not a preference they may change their mind about, and an officer
     * who has lost the phone needs the enrolment cleared and replaced
     * rather than removed - which is an administrator's job, with a
     * record of who asked.
     */
    public function destroy(Request $request)
    {
        $user = $this->confirmPassword($request);

        if ($user->mustUseTwoFactor()) {
            return back()->withErrors([
                'current_password' => 'Your role requires an authenticator app, so it cannot be switched off. '
                                    . 'If you have lost the phone, ask an administrator to reset it for you.',
            ]);
        }

        $user->clearTwoFactor();

        return redirect()->route('profile.edit')
            ->with('status', 'The authenticator app has been removed from your account.');
    }

    /**
     * The account's own password, asked again.
     *
     * The same rule the signing certificate follows - see
     * ProfileController - and for the same reason: a session left open
     * on a shared desk is not the account holder.
     */
    private function confirmPassword(Request $request)
    {
        $request->validate(['current_password' => ['required', 'string']]);

        $user = $request->user();

        if (! Hash::check($request->input('current_password'), $user->password)) {
            throw ValidationException::withMessages([
                'current_password' => 'That is not your current password.',
            ]);
        }

        return $user;
    }
}
