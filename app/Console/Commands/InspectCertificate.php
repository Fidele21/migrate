<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;

/**
 * Report what a PKCS#12 file contains, or exactly why it cannot be read.
 *
 * Exists because the web form can only ever show one sentence, and the
 * useful detail when a certificate will not open is the OpenSSL error
 * itself. Run this against the file and the real cause is on screen.
 *
 * The password is prompted for rather than passed as an argument, so it
 * does not end up in the shell history.
 */
class InspectCertificate extends Command
{
    protected $signature = 'certificate:inspect {file : Path to the .p12 or .pfx file}';

    protected $description = 'Report the contents of a certificate file, or why it cannot be opened';

    /**
     * Is OpenSSL's legacy provider available?
     *
     * Probed by looking for RC2, which OpenSSL 3 keeps in that provider and
     * nowhere else. If RC2 is listed the provider is loaded, and the older
     * PKCS#12 files most certificate authorities still issue can be read.
     */
    public static function legacyProviderLoaded(): bool
    {
        return \App\Services\CertificateSigner::legacyFilesSupported();
    }

    public function handle(): int
    {
        $path = $this->argument('file');

        if (! is_readable($path)) {
            $this->error("Cannot read {$path}");

            return self::FAILURE;
        }

        $legacy = self::legacyProviderLoaded();

        $this->line('OpenSSL          : ' . OPENSSL_VERSION_TEXT);
        $this->line('Legacy provider  : ' . ($legacy ? 'loaded' : 'NOT loaded — PHP cannot open an older .pfx directly'));
        $this->line('Conversion       : ' . (\App\Services\LegacyPkcs12::available()
            ? 'available — an older file is re-encrypted on upload'
            : 'NOT available — check that ' . config('certificates.openssl') . ' can be run'));
        $this->line('OPENSSL_CONF     : ' . (getenv('OPENSSL_CONF') ?: 'unset'));
        $this->line('File             : ' . $path . ' (' . number_format(filesize($path)) . ' bytes)');
        $this->newLine();

        $bundle = (string) file_get_contents($path);
        $password = (string) $this->secret('Certificate password');

        while (openssl_error_string() !== false) {
            // drain the queue so what follows belongs to this attempt
        }

        $parsed = [];

        if (openssl_pkcs12_read($bundle, $parsed, $password)) {
            $this->info('The certificate opened successfully.');
            $this->newLine();

            $info = openssl_x509_parse($parsed['cert']);

            $this->table(['Field', 'Value'], [
                ['Subject CN',  $info['subject']['CN'] ?? '—'],
                ['Subject',     $info['name'] ?? '—'],
                ['Email',       $info['subject']['emailAddress'] ?? '—'],
                ['Issuer CN',   $info['issuer']['CN'] ?? '—'],
                ['Serial',      $info['serialNumberHex'] ?? $info['serialNumber'] ?? '—'],
                ['Valid from',  isset($info['validFrom_time_t']) ? date('Y-m-d', $info['validFrom_time_t']) : '—'],
                ['Valid to',    isset($info['validTo_time_t']) ? date('Y-m-d', $info['validTo_time_t']) : '—'],
                ['Expired',     isset($info['validTo_time_t']) && $info['validTo_time_t'] < time() ? 'YES' : 'no'],
                ['Private key', empty($parsed['pkey']) ? 'MISSING — cannot sign' : 'present'],
                ['Fingerprint', openssl_x509_fingerprint($parsed['cert'], 'sha256')],
            ]);

            $this->newLine();
            $this->line('Register this against an account whose name matches the Subject CN above.');

            return self::SUCCESS;
        }

        $this->error('The certificate did not open. OpenSSL reported:');
        $this->newLine();

        $any = false;

        while (($line = openssl_error_string()) !== false) {
            $this->line('  ' . $line);
            $any = true;
        }

        if (! $any) {
            $this->line('  (no detail — most often simply a wrong password)');
        }

        $this->newLine();
        $this->line('An "unsupported" or RC2 error means the file uses the older PKCS#12');
        $this->line('encryption that OpenSSL 3 keeps in its legacy provider. The password is');
        $this->line('not the problem. Re-encrypting the same key and certificate with modern');
        $this->line('algorithms is the surest way through, and needs an OpenSSL 1.x binary');
        $this->line('(XAMPP ships one) or OpenSSL 3 with -legacy on the first command:');
        $this->newLine();
        $this->line('  openssl pkcs12 -in original.pfx -nodes -out temp.pem');
        $this->line('  openssl pkcs12 -export -in temp.pem -out converted.p12 \\');
        $this->line('          -keypbe AES-256-CBC -certpbe AES-256-CBC -macalg sha256');
        $this->newLine();
        /* Without those three flags OpenSSL 1.x writes the old algorithms
           straight back and the converted file fails in exactly the same
           way, which is a confusing half hour for anyone who omits them. */
        $this->warn('The -keypbe/-certpbe/-macalg flags are required: without them the new');
        $this->warn('file is encrypted the old way again and fails identically.');
        $this->newLine();
        $this->warn('temp.pem holds the private key with no password at all. Delete it as soon');
        $this->warn('as the conversion is done, and do this on your own machine only.');

        return self::FAILURE;
    }
}
