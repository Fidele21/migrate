<?php

namespace App\Services;

use App\Models\User;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Support\Carbon;
use PragmaRX\Google2FA\Google2FA;

/**
 * The one-time codes an authenticator app shows, and everything the
 * platform needs to issue and check them.
 *
 * Plain TOTP, RFC 6238: a shared secret, the clock, and six digits that
 * change every thirty seconds. Google Authenticator, Microsoft
 * Authenticator, Authy, FreeOTP and 1Password all speak it, and nothing
 * here is specific to any of them - the enrolment screen says "an
 * authenticator app" for that reason.
 *
 * Gathered into one class because the same three questions are asked
 * from three places - the enrolment screen, the sign-in challenge and
 * the tests - and a window or a digit count that disagreed between them
 * would be a bug nobody could see.
 */
class TwoFactor
{
    /**
     * How many 30-second slices either side of now are accepted.
     *
     * One, which is a tolerance of thirty seconds in each direction.
     * A phone whose clock has drifted further than that shows codes
     * the server will refuse, and the remedy is to fix the phone's
     * clock rather than to widen this: every slice added here is
     * another code an intercepted screenshot stays valid for.
     */
    public const WINDOW = 1;

    /** Seconds a code lives. The protocol's own figure; not a setting. */
    private const SLICE = 30;

    /** How many single-use codes an enrolment is issued. */
    public const RECOVERY_CODE_COUNT = 8;

    /**
     * The alphabet recovery codes are drawn from.
     *
     * No 0/O and no 1/I/L. These are read off a screen and typed back
     * months later, quite possibly off a printout from a shared office
     * printer, and a code that cannot be transcribed with certainty is
     * not a way back into an account.
     */
    private const RECOVERY_ALPHABET = '23456789ABCDEFGHJKMNPQRSTUVWXYZ';

    private Google2FA $engine;

    public function __construct()
    {
        $this->engine = new Google2FA();

        /* Google Authenticator reads six digits over SHA1 on thirty
           seconds and offers no way to be told otherwise. Stated rather
           than left to the library's defaults, so that a future version
           changing one of them cannot quietly lock out every phone
           already enrolled. */
        $this->engine->setAlgorithm('sha1');
        $this->engine->setOneTimePasswordLength(6);
        $this->engine->setKeyRegeneration(self::SLICE);
        $this->engine->setEnforceGoogleAuthenticatorCompatibility(true);
    }

    /** A fresh base32 secret, 160 bits, as the apps expect. */
    public function newSecret(): string
    {
        return $this->engine->generateSecretKey(32);
    }

    /**
     * The otpauth:// address an authenticator app reads from the QR
     * code, built here rather than taken from the library so that the
     * label and the issuer are the City's own wording.
     *
     * The issuer is repeated as a parameter as well as a label prefix.
     * Older apps read only the prefix, newer ones only the parameter,
     * and an account that lands in the app labelled with neither is one
     * the holder cannot tell apart from their personal accounts.
     */
    public function otpauthUri(User $user, string $secret): string
    {
        $issuer = $this->issuer();

        return 'otpauth://totp/'
            . rawurlencode($issuer . ':' . $user->email)
            . '?' . http_build_query([
                'secret'    => $secret,
                'issuer'    => $issuer,
                'algorithm' => 'SHA1',
                'digits'    => 6,
                'period'    => self::SLICE,
            ], '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * The QR code itself, as an SVG to be written straight into the
     * page.
     *
     * Drawn here, on this server. The usual shortcut is an <img> at
     * chart.googleapis.com with the otpauth address in the query
     * string, which hands every officer's TOTP secret to a third party
     * in a URL, in plaintext, and leaves it in that service's logs. The
     * secret is the whole of the second factor; it does not leave the
     * building.
     *
     * Inline SVG rather than a data: URI so that the page's own
     * Content-Security-Policy has nothing extra to allow.
     */
    public function qrSvg(string $uri, int $size = 220): string
    {
        $writer = new Writer(new ImageRenderer(
            new RendererStyle($size, 1),
            new SvgImageBackEnd()
        ));

        /* The XML declaration BaconQrCode writes is valid at the head of
           a document and not in the middle of one, which is where this
           is going. */
        return preg_replace('/<\?xml[^?]*\?>\s*/', '', $writer->writeString($uri));
    }

    /**
     * Is this the code the holder's app is showing - and is it one that
     * has not already been spent?
     *
     * The second half is the part worth reading. A six-digit code is
     * valid for its whole slice, so a code read over somebody's
     * shoulder, or left in a phishing proxy's log, can be replayed
     * within the same thirty seconds. verifyKeyNewer refuses any slice
     * at or before the last one accepted, which closes that window to
     * the first person to use it - and the first person is the holder,
     * who is typing it into the real sign-in page.
     *
     * The slice accepted is recorded on the account before this
     * returns, so the caller cannot forget to.
     */
    public function verify(User $user, string $code): bool
    {
        $secret = $user->two_factor_secret;
        $code   = preg_replace('/\D/', '', $code);

        if (! $secret || strlen((string) $code) !== 6) {
            return false;
        }

        /* Zero rather than null for an account that has never used a
           code. With null the library reports success as a bare true
           and there is no slice to record; with a number it reports the
           slice, and zero is older than every slice there has ever
           been. See Google2FA::findValidOTP(). */
        $since = $user->two_factor_last_used_at
            ? intdiv($user->two_factor_last_used_at->getTimestamp(), self::SLICE)
            : 0;

        $slice = $this->engine->verifyKeyNewer($secret, $code, $since, self::WINDOW);

        if ($slice === false) {
            return false;
        }

        $user->forceFill([
            'two_factor_last_used_at' => Carbon::createFromTimestamp((int) $slice * self::SLICE),
        ])->save();

        return true;
    }

    /**
     * Check a code against a secret that is not on an account yet.
     *
     * Enrolment only. The secret is written to the account when the QR
     * code is drawn but the account is not yet enrolled, and nothing
     * should be recorded as spent on a key that may never be confirmed.
     */
    public function verifyForEnrolment(string $secret, string $code): bool
    {
        $code = preg_replace('/\D/', '', $code);

        if (strlen((string) $code) !== 6) {
            return false;
        }

        return $this->engine->verifyKey($secret, $code, self::WINDOW) !== false;
    }

    /** Eight fresh single-use codes, in the shape XXXXX-XXXXX. */
    public function newRecoveryCodes(): array
    {
        return array_map(
            fn () => $this->recoveryCode(),
            range(1, self::RECOVERY_CODE_COUNT)
        );
    }

    /**
     * Spend one recovery code, if the one given is among those issued.
     *
     * Single use, so the code is struck off before this returns: a
     * printout found in a drawer two years from now opens nothing that
     * has already been opened with it.
     *
     * Compared with hash_equals and in full, against every remaining
     * code rather than stopping at the first match, so that the time
     * this takes says nothing about how close a guess came.
     */
    public function consumeRecoveryCode(User $user, string $code): bool
    {
        $given     = $this->normaliseRecoveryCode($code);
        $remaining = [];
        $matched   = false;

        foreach ($user->two_factor_recovery_codes ?? [] as $issued) {
            if (hash_equals($this->normaliseRecoveryCode($issued), $given)) {
                $matched = true;
                continue;                // spent: not carried forward
            }

            $remaining[] = $issued;
        }

        if ($matched) {
            $user->forceFill(['two_factor_recovery_codes' => $remaining])->save();
        }

        return $matched;
    }

    /**
     * The name the account appears under in the authenticator app.
     *
     * The app lists it beside the holder's personal accounts, so it has
     * to say which system it belongs to. A colon would break the
     * otpauth label, which uses one as its own separator.
     */
    public function issuer(): string
    {
        return str_replace(':', ' ', (string) config('two_factor.issuer', 'CoK-IDMS'));
    }

    private function recoveryCode(): string
    {
        return $this->randomBlock(5) . '-' . $this->randomBlock(5);
    }

    private function randomBlock(int $length): string
    {
        $alphabet = self::RECOVERY_ALPHABET;
        $block    = '';

        for ($i = 0; $i < $length; $i++) {
            $block .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $block;
    }

    /**
     * A recovery code as it should be compared: upper case, with the
     * hyphen and any stray spacing taken out.
     *
     * Somebody reading eight codes off a printout will type one of them
     * in lower case, or without the hyphen, and being told that is the
     * wrong code would be this platform failing a person who has the
     * right one in their hand.
     */
    private function normaliseRecoveryCode(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code) ?? '');
    }
}
