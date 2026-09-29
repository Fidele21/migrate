<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserCertificate;
use Illuminate\Validation\ValidationException;

/**
 * Signing with the holder's own certificate.
 *
 * Three jobs, deliberately separated:
 *
 *   register()  reads a PKCS#12 once, to prove the password opens it and
 *               that the certificate names the person registering it
 *   sign()      opens the bundle with a password supplied at that moment,
 *               signs the document hash, and lets the key go
 *   verify()    checks a signature against the stored certificate, using
 *               no secret whatsoever
 *
 * That last property is the point of the whole exercise. The existing
 * content hash can only say "this matches what the database holds", which
 * anyone able to write to the database could arrange. A signature verified
 * against a certificate says "the holder of this private key signed exactly
 * these bytes", and it can be checked outside this application entirely.
 *
 * The password is never stored, never logged and never cached. It exists
 * in memory for the length of one request.
 */
class CertificateSigner
{
    private const ALGORITHM = 'RSA-SHA256';

    /**
     * Can this server read certificate files that use the older encryption?
     *
     * OpenSSL 3 keeps RC2 in a legacy provider that is off unless the
     * environment asks for it, and most certificate authorities still issue
     * PKCS#12 files encrypted that way. Probed by looking for RC2, which
     * exists nowhere else.
     *
     * Worth surfacing rather than discovering: without it a correct password
     * on a valid certificate fails, and the failure looks exactly like a
     * wrong password.
     */
    public static function legacyFilesSupported(): bool
    {
        return in_array('rc2-40-cbc', openssl_get_cipher_methods(), true);
    }

    /**
     * Can an older certificate file be registered here at all?
     *
     * True either because PHP can read such a file directly, or because the
     * openssl command can read it and the file is converted on upload. Only
     * when both fail is there anything the holder needs to be told, which is
     * what the profile page asks about.
     */
    public static function legacyFilesHandled(): bool
    {
        return self::legacyFilesSupported() || LegacyPkcs12::available();
    }

    /**
     * Read a PKCS#12 and record it against its holder.
     *
     * @param  string  $bundle    raw .p12 / .pfx contents
     * @param  string  $password  the holder's own password for it
     *
     * @throws ValidationException when the file cannot be opened, the
     *         certificate has expired, it names somebody else, or it is
     *         already registered to another account.
     */
    public function register(User $user, string $bundle, string $password): UserCertificate
    {
        /* What is stored is what this server can open. Where the uploaded
           file used an encryption PHP cannot read, open() converts it and
           hands back the converted bytes - so the officer uploads whatever
           their certificate authority gave them and nothing more is asked
           of them. The password is unchanged by that: it is their own. */
        $usable = $bundle;
        $parsed = $this->open($bundle, $password, $usable);
        $info   = openssl_x509_parse($parsed['cert']);

        if ($info === false) {
            throw ValidationException::withMessages([
                'certificate' => 'The certificate inside the file could not be read.',
            ]);
        }

        $fingerprint = openssl_x509_fingerprint($parsed['cert'], 'sha256');
        $validTo     = isset($info['validTo_time_t']) ? now()->setTimestamp($info['validTo_time_t']) : null;

        if ($validTo && $validTo->isPast()) {
            throw ValidationException::withMessages([
                'certificate' => 'That certificate expired on ' . $validTo->format('j M Y')
                               . '. Register a current one.',
            ]);
        }

        /* A certificate belongs to one person. Registering somebody else's
           would let an officer sign under another name, which is precisely
           what a certificate is supposed to prevent. */
        $existing = UserCertificate::where('fingerprint', $fingerprint)->first();

        if ($existing && $existing->user_id !== $user->id) {
            throw ValidationException::withMessages([
                'certificate' => 'That certificate is already registered to another account.',
            ]);
        }

        $subject = $this->subjectName($info);

        if (! $this->namesMatch($subject, $user->name)) {
            throw ValidationException::withMessages([
                'certificate' => "That certificate is issued to \"{$subject}\", which does not match "
                               . "the name on this account (\"{$user->name}\"). A certificate must "
                               . 'belong to the person signing with it.',
            ]);
        }

        /* One live certificate per person. A renewal withdraws the previous
           one rather than deleting it, so signatures already made with it
           stay verifiable. */
        UserCertificate::where('user_id', $user->id)
            ->whereNull('revoked_at')
            ->where('fingerprint', '!=', $fingerprint)
            ->update([
                'revoked_at'     => now(),
                'revoked_reason' => 'Replaced by a newly registered certificate.',
            ]);

        return UserCertificate::updateOrCreate(
            ['fingerprint' => $fingerprint],
            [
                'user_id'         => $user->id,
                'subject_name'    => $subject,
                'subject_email'   => $info['subject']['emailAddress'] ?? null,
                'issuer_name'     => $this->subjectName($info, 'issuer') ?: 'Unknown issuer',
                'serial_number'   => (string) ($info['serialNumberHex'] ?? $info['serialNumber'] ?? '0'),
                'certificate_pem' => $parsed['cert'],
                'bundle'          => base64_encode($usable),
                'valid_from'      => isset($info['validFrom_time_t'])
                                        ? now()->setTimestamp($info['validFrom_time_t']) : null,
                'valid_to'        => $validTo,
                'registered_at'   => now(),
                'revoked_at'      => null,
                'revoked_reason'  => null,
            ]
        );
    }

    /**
     * The certificate and private key as PEM, for a signer that needs them.
     *
     * Wanted by TCPDF, which signs a PDF itself rather than handing us bytes
     * to sign: a PDF signature covers a byte range around a hole the signature
     * is then written into, so it cannot be produced before the document
     * exists. That means the key has to be passed to the PDF writer, and the
     * only safe way to do it is in memory - never through a temporary file,
     * where anything on the machine could read it.
     *
     * The caller must unset what it gets back as soon as it is done. The
     * password is not kept anywhere, here or there.
     *
     * @return array{cert: string, key: string, chain: array<int, string>}
     */
    public function pemFor(UserCertificate $certificate, string $password): array
    {
        if (! $certificate->isUsable()) {
            throw ValidationException::withMessages([
                'certificate_password' => $certificate->unusableReason()
                                        ?? 'This certificate cannot be used to sign.',
            ]);
        }

        $parsed = $this->open(base64_decode($certificate->bundle, true) ?: '', $password);

        $key = '';

        if (! openssl_pkey_export($parsed['pkey'], $key)) {
            unset($parsed);

            throw ValidationException::withMessages([
                'certificate_password' => 'The private key could not be read for signing.',
            ]);
        }

        $result = [
            'cert'  => $parsed['cert'],
            'key'   => $key,
            /* The issuing chain, so a reader can build a path to the authority
               rather than being told the certificate is untrusted. */
            'chain' => array_values($parsed['extracerts'] ?? []),
        ];

        unset($parsed['pkey'], $parsed, $key);

        return $result;
    }

    /**
     * Sign a payload with the certificate, given its password.
     *
     * Returns the signature as base64. The private key is released as soon
     * as the signature is made.
     */
    public function sign(UserCertificate $certificate, string $password, string $payload): string
    {
        if (! $certificate->isUsable()) {
            throw ValidationException::withMessages([
                'certificate_password' => $certificate->unusableReason()
                                        ?? 'This certificate cannot be used to sign.',
            ]);
        }

        $parsed    = $this->open(base64_decode($certificate->bundle, true) ?: '', $password);
        $signature = '';

        $signed = openssl_sign($payload, $signature, $parsed['pkey'], OPENSSL_ALGO_SHA256);

        /* Let the key go rather than leaving it to garbage collection. */
        unset($parsed['pkey'], $parsed);

        if (! $signed) {
            throw ValidationException::withMessages([
                'certificate_password' => 'The signature could not be produced. Try again.',
            ]);
        }

        return base64_encode($signature);
    }

    /**
     * Does this signature belong to this payload and this certificate?
     *
     * Needs no password and no private key, which is what allows a
     * signature to be checked long after it was made, by anyone.
     */
    public function verify(UserCertificate $certificate, string $payload, string $signature): bool
    {
        $public = openssl_pkey_get_public($certificate->certificate_pem);

        if ($public === false) {
            return false;
        }

        $raw = base64_decode($signature, true);

        if ($raw === false) {
            return false;
        }

        return openssl_verify($payload, $raw, $public, OPENSSL_ALGO_SHA256) === 1;
    }

    /**
     * The signature parts for one signing act, whoever is signing.
     *
     * An officer who has registered a certificate signs the payload with
     * it, and the password they gave is their certificate password. An
     * officer who has not registered one gives their account password
     * instead: no certificate, but still evidence that the person holding
     * the account was at the keyboard.
     *
     * Both paths exist on purpose. Requiring a certificate before anybody
     * has registered one would halt every report and letter in the system,
     * and the signatures already in the register stay as valid as they were.
     *
     * Shared by the report and letter flows so the rule cannot differ
     * between them - a letter is the document that reaches the premises,
     * and it must not be the easier one to sign.
     *
     * @return array{certificate_id: ?int, method: string, value: ?string, algorithm: ?string}
     */
    public function seal(User $user, string $password, string $payload): array
    {
        $certificate = $user->activeCertificate();

        if ($certificate && $certificate->isUsable()) {
            return [
                'certificate_id' => $certificate->id,
                'method'         => 'certificate',
                'value'          => $this->sign($certificate, $password, $payload),
                'algorithm'      => self::ALGORITHM,
            ];
        }

        if ($certificate) {
            throw ValidationException::withMessages([
                'password' => $certificate->unusableReason()
                            . ' Register a current certificate under My Account before signing.',
            ]);
        }

        /* No certificate, no signature. There used to be a fallback here that
           checked the account password instead, and it is what let a document
           be "signed" by something no outsider could ever check: an account
           password proves that whoever was at the keyboard knew a secret this
           database can verify, and produces nothing that survives somebody
           with write access to it. On a platform whose reports are served on
           businesses and may be produced in court, that is not a signature. */
        throw ValidationException::withMessages([
            'password' => 'You need a digital certificate to sign. Register yours under '
                        . 'My Account — a signature has to be something the person receiving '
                        . 'the document can verify, and an account password is not.',
        ]);
    }

    /**
     * Open a PKCS#12, or say why not.
     *
     * A wrong password and a corrupt file are reported the same way on
     * purpose: the holder's remedy is the same either way, and openssl's
     * own messages are not fit to show anyone.
     */
    private function open(string $bundle, string $password, ?string &$usable = null): array
    {
        $usable = $bundle;

        if ($bundle === '') {
            throw ValidationException::withMessages([
                'certificate' => 'No certificate file was read.',
            ]);
        }

        $parsed = [];

        /* Clear anything left in openssl's error queue, so what is read
           back afterwards belongs to this attempt and no other. */
        $this->flushErrors();

        if (openssl_pkcs12_read($bundle, $parsed, $password)) {
            return $this->withPrivateKey($parsed);
        }

        $errors = $this->takeErrors();

        /* Only an encryption this server cannot read is worth a second
           attempt. A wrong password stays wrong however the file is
           re-encrypted, and trying again would just be slower. */
        if ($this->failureKind($errors) !== 'encryption') {
            throw ValidationException::withMessages([
                'certificate_password' => $this->messageFor($errors),
            ]);
        }

        try {
            $converted = (new LegacyPkcs12())->convert($bundle, $password);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages([
                'certificate_password' => $this->cannotConvert($errors, $e->getMessage()),
            ]);
        }

        $parsed = [];
        $this->flushErrors();

        if (! openssl_pkcs12_read($converted, $parsed, $password)) {
            $this->takeErrors();

            throw ValidationException::withMessages([
                'certificate_password' => 'That certificate was converted for this server but '
                                        . 'still could not be opened. Check the password.',
            ]);
        }

        /* The caller stores this instead of what was uploaded, so the file is
           converted once at registration and never again at signing time. */
        $usable = $converted;

        return $this->withPrivateKey($parsed);
    }

    /** @param  array<string, mixed>  $parsed */
    private function withPrivateKey(array $parsed): array
    {
        if (empty($parsed['cert']) || empty($parsed['pkey'])) {
            throw ValidationException::withMessages([
                'certificate' => 'That file carries no private key, so it cannot be used to sign.',
            ]);
        }

        return $parsed;
    }

    private function flushErrors(): void
    {
        while (openssl_error_string() !== false) {
            // discard
        }
    }

    /** @return array<int, string> */
    private function takeErrors(): array
    {
        $errors = [];

        while (($line = openssl_error_string()) !== false) {
            $errors[] = $line;
        }

        return $errors;
    }

    /**
     * What kind of failure this was: the encryption, the password, or unknown.
     *
     * @param  array<int, string>  $errors
     */
    private function failureKind(array $errors): string
    {
        $joined = mb_strtolower(implode(' ', $errors));

        if (str_contains($joined, 'unsupported') || str_contains($joined, 'rc2')
            || str_contains($joined, 'algorithm')) {
            return 'encryption';
        }

        if (str_contains($joined, 'mac verify') || str_contains($joined, 'password')) {
            return 'password';
        }

        return 'unknown';
    }

    /**
     * Say why a certificate would not open, in terms the holder can act on.
     *
     * A wrong password and an unreadable file used to be reported
     * identically, which made the one failure nobody can guess at look like
     * the one everybody guesses first. OpenSSL 3 moved the older PKCS#12
     * ciphers - RC2-40 and some SHA-1 combinations, still used by many
     * certificate authorities - into a legacy provider that is not loaded
     * by default. A file encrypted that way fails with "unsupported" no
     * matter how right the password is.
     */
    /** @param  array<int, string>  $errors */
    private function messageFor(array $errors): string
    {
        if ($this->failureKind($errors) === 'password') {
            return 'That password did not open the certificate. Check it and try again.';
        }

        if ($errors === []) {
            return 'The certificate could not be opened. Check the password, and that the '
                 . 'file is a .p12 or .pfx certificate.';
        }

        return 'The certificate could not be opened: ' . $errors[0];
    }

    /**
     * An old file that could not be converted either.
     *
     * The holder can do nothing about this one, so it says so plainly and
     * carries the detail somebody with access to the server can act on.
     *
     * @param  array<int, string>  $errors
     */
    private function cannotConvert(array $errors, string $reason): string
    {
        return 'This certificate uses an older encryption that this server cannot read, and '
             . 'converting it here did not work either. It is not a problem with your password '
             . 'or your certificate. Show this to whoever maintains the platform: the OpenSSL '
             . 'legacy provider needs enabling, or the openssl command needs to be reachable '
             . 'from the web server. (' . $reason . ($errors !== [] ? ' / ' . $errors[0] : '') . ')';
    }

    /** The common name, falling back to the whole distinguished name. */
    private function subjectName(array $info, string $part = 'subject'): string
    {
        $cn = $info[$part]['CN'] ?? null;

        if (is_array($cn)) {
            $cn = reset($cn);
        }

        return trim((string) ($cn ?: ($info["{$part}_name"] ?? '')));
    }

    /**
     * Is the certificate issued to the person registering it?
     *
     * Compared loosely on purpose. A certificate may read "ITANGISHAKA
     * Fidele" where the account reads "Itangishaka Fidele", and the order
     * of given and family name varies. Every word of the shorter name must
     * appear in the longer one, which accepts those differences while still
     * refusing an unrelated name.
     */
    private function namesMatch(string $subject, string $account): bool
    {
        if ($this->wordsAgree($subject, $account, false)) {
            return true;
        }

        /* A certificate authority appends a digit to keep subject names
           unique when it issues a second certificate to the same person -
           GovCA gives "ITANGISHAKA Fidele2" to the holder of "ITANGISHAKA
           Fidele". Compared again without those trailing digits, so a
           reissued certificate is not refused as somebody else's. A digit
           is only ever dropped from the end of a word, so two genuinely
           different names still fail. */
        return $this->wordsAgree($subject, $account, true);
    }

    /**
     * Does every word of the shorter name appear in the longer one?
     *
     * @param  bool  $stripTrailingDigits  treat "fidele2" as "fidele"
     */
    private function wordsAgree(string $subject, string $account, bool $stripTrailingDigits): bool
    {
        $normalise = function (string $v) use ($stripTrailingDigits): array {
            $v = mb_strtolower($v);
            $v = preg_replace('/[^a-z0-9 ]+/u', ' ', $v) ?? '';

            $words = array_filter(
                preg_split('/\s+/', $v) ?: [],
                fn ($w) => mb_strlen($w) > 1
            );

            if ($stripTrailingDigits) {
                $words = array_map(
                    fn ($w) => preg_replace('/\d+$/', '', $w) ?: $w,
                    $words
                );
                /* A word that was only digits leaves nothing behind. */
                $words = array_filter($words, fn ($w) => mb_strlen($w) > 1);
            }

            return array_values($words);
        };

        $a = $normalise($subject);
        $b = $normalise($account);

        if ($a === [] || $b === []) {
            return false;
        }

        [$shorter, $longer] = count($a) <= count($b) ? [$a, $b] : [$b, $a];

        foreach ($shorter as $word) {
            if (! in_array($word, $longer, true)) {
                return false;
            }
        }

        return true;
    }
}
