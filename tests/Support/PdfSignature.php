<?php

namespace Tests\Support;

/**
 * Reading the signature out of a signed PDF, the way a reader does.
 *
 * A PDF signature is a detached PKCS#7 over a byte range with a hole in it:
 * everything before the signature, and everything after. Tests verify it the
 * same way Adobe does rather than trusting that TCPDF was asked to sign -
 * "we called setSignature" is not evidence that a signature is there, and the
 * failure it would hide is a document that looks sealed and proves nothing.
 */
class PdfSignature
{
    /** @return array{signed: string, der: string}|null */
    public static function extract(string $pdf): ?array
    {
        if (! preg_match('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $m)) {
            return null;
        }

        [$a, $b, $c, $d] = [(int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]];

        $der = @hex2bin(substr($pdf, $b + 1, $c - $b - 2));

        if ($der === false || $der === '' || $der[0] !== "\x30") {
            return null;
        }

        return [
            'signed' => substr($pdf, $a, $b) . substr($pdf, $c, $d),
            /* Trimmed to the length the structure declares: the rest is the
               zero padding TCPDF reserves, and openssl will not read a
               structure with rubbish after it. */
            'der'    => self::trimToLength($der),
        ];
    }

    /**
     * Verify with the openssl command, which is what actually settles it.
     *
     * PHP's openssl_cms_verify and openssl_pkcs7_verify both refuse these with
     * "no content type" whatever the argument order - a known dead end, not
     * worth chasing. The command line reads them correctly.
     */
    public static function verifies(string $pdf, string $scratch): bool
    {
        $parts = self::extract($pdf);

        if ($parts === null) {
            return false;
        }

        $data = $scratch . '/pdf-signed-' . getmypid() . '.bin';
        $sig  = $scratch . '/pdf-sig-' . getmypid() . '.der';
        /* A real file rather than /dev/null, which does not exist for a
           Windows openssl and would fail for the wrong reason. */
        $null = $scratch . '/pdf-out-' . getmypid() . '.tmp';

        file_put_contents($data, $parts['signed']);
        file_put_contents($sig, $parts['der']);

        $pipes   = [];
        $process = @proc_open(
            [self::binary(), 'smime', '-verify',
             '-inform', 'DER', '-in', $sig, '-content', $data, '-noverify', '-out', $null],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        if (! is_resource($process)) {
            @unlink($data);
            @unlink($sig);

            return false;
        }

        fclose($pipes[0]);
        stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $status = proc_close($process);

        @unlink($data);
        @unlink($sig);
        @unlink($null);

        return $status === 0 && str_contains($err, 'Verification successful');
    }

    /**
     * An openssl this machine can actually run.
     *
     * On the server it is on PATH. On a Windows development machine it
     * usually is not - the one that ships with Git is on PATH inside Git Bash
     * and nowhere else - and a test that silently could not run openssl would
     * report "the signature does not verify" for every document, including
     * good ones. That is a worse lie than failing.
     */
    public static function binary(): ?string
    {
        static $found;

        if ($found !== null) {
            return $found ?: null;
        }

        $candidates = array_filter([
            (string) config('certificates.openssl', 'openssl'),
            getenv('OPENSSL_BINARY') ?: null,
            'C:/Program Files/Git/mingw64/bin/openssl.exe',
            'C:/Program Files/Git/usr/bin/openssl.exe',
            '/usr/bin/openssl',
        ]);

        foreach ($candidates as $candidate) {
            $pipes   = [];
            $process = @proc_open([$candidate, 'version'],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);

            if (! is_resource($process)) {
                continue;
            }

            fclose($pipes[0]);
            $out = stream_get_contents($pipes[1]);
            stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            if (proc_close($process) === 0 && str_contains($out, 'OpenSSL')) {
                return $found = $candidate;
            }
        }

        $found = false;

        return null;
    }

    private static function trimToLength(string $der): string
    {
        $len   = ord($der[1]);
        $start = 2;

        if ($len > 0x80) {
            $n     = $len - 0x80;
            $len   = (int) hexdec(bin2hex(substr($der, 2, $n)));
            $start = 2 + $n;
        }

        return substr($der, 0, $start + $len);
    }
}
