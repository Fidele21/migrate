<?php

namespace App\Services;

use RuntimeException;

/**
 * Re-encrypting a certificate file the server cannot read.
 *
 * Certificate authorities, GovCA among them, still issue PKCS#12 files
 * encrypted with SHA1-3DES for the key and RC2-40 for the certificates.
 * OpenSSL 3 moved those ciphers into a legacy provider that is not loaded
 * unless openssl.cnf says so, and PHP's openssl extension therefore cannot
 * open such a file at all - the password is never even reached.
 *
 * Two ways out. Enable that provider for the whole machine, which changes
 * the cryptography available to everything else running on it; or load it
 * for a single command, convert the file once, and keep the converted copy.
 * This takes the second: the openssl command reads the file with -legacy,
 * and PHP writes it back out with AES-256-CBC and a SHA-256 MAC, which is
 * what OpenSSL 3 produces by default and can always read again.
 *
 * The point is that the officer does nothing. They upload the file their
 * certificate authority gave them; if this server cannot read it, it is
 * converted on the way in.
 *
 * What is protected here, and how:
 *
 *   the password   is written to the command's standard input, never into
 *                  its arguments or its environment, so it cannot be read
 *                  from the process list by anybody on the machine
 *   the key        is decrypted to standard output and kept in memory for
 *                  the length of one request. It is never written to disk.
 *   the file       is written to a temporary file because the command reads
 *                  a path, but only in its still-encrypted form, and it is
 *                  removed whether the conversion succeeds or fails
 */
class LegacyPkcs12
{
    /** Whether the command-line tool can do this, worked out once per request. */
    private static ?bool $available = null;

    /**
     * Can this server convert a legacy certificate file?
     *
     * False where the openssl command is missing, cannot be run because the
     * host disables process functions, or is a build without the legacy
     * provider. In that case an old file genuinely cannot be registered here
     * and the holder has to be told so.
     */
    public static function available(): bool
    {
        if (self::$available !== null) {
            return self::$available;
        }

        if (! self::canRunProcesses()) {
            return self::$available = false;
        }

        $version = self::run(['version'], null);

        if ($version['status'] !== 0) {
            return self::$available = false;
        }

        /* OpenSSL 1.x reads these files without being asked; 3.x needs the
           -legacy switch, so on 3.x its presence is what settles it. */
        if (! str_contains($version['out'], 'OpenSSL 3')) {
            return self::$available = true;
        }

        $help = self::run(['pkcs12', '-help'], null);

        return self::$available = str_contains($help['out'] . $help['err'], '-legacy');
    }

    /** Forget what was probed. For tests that change the configured binary. */
    public static function forgetProbe(): void
    {
        self::$available = null;
    }

    /**
     * Convert a legacy PKCS#12 into one this server can read.
     *
     * @param  string  $bundle    the file as uploaded
     * @param  string  $password  the holder's password for it
     * @return string  the same certificate and key, encrypted with AES-256
     *                 under the same password
     *
     * @throws RuntimeException when the file cannot be read even with the
     *         legacy provider, or cannot be written back out.
     */
    public function convert(string $bundle, string $password): string
    {
        if (! self::available()) {
            throw new RuntimeException('This server has no openssl command able to read older '
                                     . 'certificate files.');
        }

        $pem = $this->decrypt($bundle, $password);

        try {
            return $this->reEncrypt($pem, $password);
        } finally {
            /* PHP cannot wipe a string, but it can stop holding it. */
            $pem = null;
            unset($pem);
        }
    }

    /**
     * Read the file with the legacy provider loaded, giving PEM on stdout.
     *
     * -nodes leaves the private key unencrypted in that output, which is why
     * it is captured into memory and never redirected to a file.
     */
    private function decrypt(string $bundle, string $password): string
    {
        $path = tempnam(sys_get_temp_dir(), 'p12');

        if ($path === false) {
            throw new RuntimeException('No temporary file could be created for the conversion.');
        }

        try {
            @chmod($path, 0600);

            if (file_put_contents($path, $bundle) === false) {
                throw new RuntimeException('The certificate could not be written for conversion.');
            }

            $result = self::run(['pkcs12', '-in', $path, '-nodes', '-passin', 'stdin', '-legacy'], $password);

            /* OpenSSL 1.x has no -legacy switch and does not need one. */
            if ($result['status'] !== 0 && $this->rejectedTheSwitch($result['err'])) {
                $result = self::run(['pkcs12', '-in', $path, '-nodes', '-passin', 'stdin'], $password);
            }

            if ($result['status'] !== 0) {
                throw new RuntimeException($this->readable($result['err']));
            }

            if (! str_contains($result['out'], 'PRIVATE KEY')) {
                throw new RuntimeException('That file carries no private key, so it cannot sign.');
            }

            return $result['out'];
        } finally {
            @unlink($path);
        }
    }

    /**
     * Write the certificate and key back out under modern encryption.
     *
     * Done in PHP rather than by a second command, so the decrypted key is
     * never handed to another process or to the filesystem. OpenSSL 3
     * defaults to AES-256-CBC with a SHA-256 MAC here, which is exactly what
     * was wanted; naming the algorithms explicitly is not possible through
     * this function, so the defaults are relied on and then verified by
     * reading the result back.
     */
    private function reEncrypt(string $pem, string $password): string
    {
        $key = openssl_pkey_get_private($pem);

        if ($key === false) {
            throw new RuntimeException('The private key in that file could not be read.');
        }

        $certificates = $this->certificatesIn($pem);

        if ($certificates === []) {
            throw new RuntimeException('That file carries no certificate.');
        }

        /* Which of them is the holder's own certificate is not a matter of
           order: it is the one the private key belongs to. The rest are the
           issuing chain, and they are kept so a signature can be traced back
           to the authority that issued the certificate. */
        $leaf  = null;
        $chain = [];

        foreach ($certificates as $certificate) {
            if ($leaf === null && openssl_x509_check_private_key($certificate, $key)) {
                $leaf = $certificate;

                continue;
            }

            $chain[] = $certificate;
        }

        if ($leaf === null) {
            throw new RuntimeException('The certificate in that file does not match its private key.');
        }

        $converted = '';

        $exported = openssl_pkcs12_export($leaf, $converted, $key, $password, ['extracerts' => $chain]);

        if (! $exported || $converted === '') {
            throw new RuntimeException('The certificate could not be re-encrypted for this server.');
        }

        /* Proof rather than assumption: the whole purpose is a file PHP can
           open, so open it before handing it back. */
        $check = [];

        if (! openssl_pkcs12_read($converted, $check, $password)) {
            throw new RuntimeException('The converted certificate still could not be opened.');
        }

        return $converted;
    }

    /** @return array<int, string> every certificate in a PEM blob. */
    private function certificatesIn(string $pem): array
    {
        $found = [];

        preg_match_all('/-----BEGIN CERTIFICATE-----.+?-----END CERTIFICATE-----/s', $pem, $found);

        return $found[0] ?? [];
    }

    private function rejectedTheSwitch(string $stderr): bool
    {
        $flat = mb_strtolower($stderr);

        return str_contains($flat, 'unknown option') || str_contains($flat, 'unrecognized')
            || str_contains($flat, 'unknown switch');
    }

    /** openssl's own words, trimmed to the first line that says something. */
    private function readable(string $stderr): string
    {
        foreach (preg_split('/\r?\n/', trim($stderr)) ?: [] as $line) {
            $line = trim($line);

            if ($line !== '' && ! str_starts_with($line, 'Enter ')) {
                return $line;
            }
        }

        return 'The certificate could not be read.';
    }

    /**
     * Run openssl, with anything secret going in through standard input.
     *
     * @return array{out: string, err: string, status: int}
     */
    private static function run(array $arguments, ?string $stdin): array
    {
        $command = array_merge([(string) config('certificates.openssl', 'openssl')], $arguments);

        $pipes   = [];
        $process = @proc_open($command, [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ], $pipes);

        if (! is_resource($process)) {
            return ['out' => '', 'err' => 'The openssl command could not be run.', 'status' => -1];
        }

        if ($stdin !== null) {
            fwrite($pipes[0], $stdin . "\n");
        }

        fclose($pipes[0]);

        $out = (string) stream_get_contents($pipes[1]);
        $err = (string) stream_get_contents($pipes[2]);

        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['out' => $out, 'err' => $err, 'status' => proc_close($process)];
    }

    /** Shared hosting often disables these, and it is not an error worth raising. */
    private static function canRunProcesses(): bool
    {
        if (! function_exists('proc_open')) {
            return false;
        }

        $disabled = array_map('trim', explode(',', (string) ini_get('disable_functions')));

        return ! in_array('proc_open', $disabled, true);
    }
}
