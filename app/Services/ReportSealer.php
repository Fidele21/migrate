<?php

namespace App\Services;

use App\Models\Document;
use App\Models\User;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Freezing a report, and letting anybody check it afterwards.
 *
 * The question this answers is not "does our database say this was signed" -
 * a database can say anything, and the people who most need to trust an
 * enforcement report are exactly the people with no reason to trust us. It
 * answers "did the holder of this certificate sign precisely these bytes",
 * which is checkable with openssl, on any machine, with this platform
 * switched off.
 *
 * Three things have to be true for that, and each is done here:
 *
 *   the artefact is rendered once and kept, so there is a definite set of
 *   bytes to talk about rather than a fresh rendering every download
 *
 *   the signature covers those bytes, not a hash the database assembled
 *
 *   what is needed to verify - the file, the signature, the certificate and
 *   the command - travels together, so nobody has to ask us how
 *
 * The seal is the sealing officer's. The signatures of everyone else appear
 * inside the document and in its own signature record; the file-level
 * signature says who closed it.
 */
class ReportSealer
{
    /** Where frozen reports live. Private: a report names a business. */
    private const DIRECTORY = 'sealed/reports';

    public function __construct(
        private CertificateSigner $signer,
        private ReportRenderer $renderer,
    ) {
    }

    /**
     * Render the report, store it, and sign the stored bytes.
     *
     * Called inside the transaction that records the closing signature, so a
     * report is never marked sealed without its file, nor the file left
     * behind by a signature that rolled back.
     *
     * The token and the sealing time are settled before the document is
     * rendered, because both are printed inside it and the signature covers
     * the bytes. Deciding the token afterwards would leave the document with
     * no way back to its own verification page.
     *
     * @param  string  $password  the sealing officer's, held only long enough
     *                            to sign. Never stored, never logged.
     */
    public function seal(Document $report, User $officer, string $password, ?string $html = null): array
    {
        $token    = $this->token();
        $sealedAt = now();

        $bytes = $this->normalise($html ?? $this->renderer->html($report->inspection, [
            'verifyToken' => $token,
            'sealedAt'    => $sealedAt,
        ]));

        $path = self::DIRECTORY . '/' . $report->id . '-' . $token . '.doc';

        Storage::disk('local')->put($path, $bytes);

        /* Signed after storing and read back from the disk, not from the
           string in memory. If anything about writing the file changed a
           single byte, the signature would cover what was written rather
           than what we believed we wrote - and the file would then fail its
           own verification, which is the one outcome nobody could explain. */
        $stored = Storage::disk('local')->get($path);

        $seal = $this->signer->seal($officer, $password, $stored);

        return [
            'sealed_path'           => $path,
            'sealed_file_hash'      => hash('sha256', $stored),
            'sealed_bytes'          => strlen($stored),
            'sealed_format'         => 'html',
            'sealed_signature'      => $seal['value'],
            'sealed_algorithm'      => $seal['algorithm'],
            'sealed_by'             => $officer->id,
            'sealed_certificate_id' => $seal['certificate_id'],
            'verify_token'          => $token,
            'sealed_at'             => $sealedAt,
        ];
    }

    /**
     * Does the stored file still match what was sealed, and who says so?
     *
     * Two separate claims, deliberately not merged. The hash says the file has
     * not changed since it was stored - useful, but the hash is in our
     * database, so it is only as good as our database. The signature says the
     * holder of a private key signed these bytes, and that survives us
     * entirely.
     *
     * @return array{stored: bool, unchanged: bool, signature: bool|null}
     */
    public function check(Document $report): array
    {
        if (! $report->sealed_path || ! Storage::disk('local')->exists($report->sealed_path)) {
            return ['stored' => false, 'unchanged' => false, 'signature' => null];
        }

        $bytes = Storage::disk('local')->get($report->sealed_path);

        $unchanged = hash_equals((string) $report->sealed_file_hash, hash('sha256', $bytes));

        $signature = null;

        if ($report->sealed_signature && $report->sealedCertificate) {
            $signature = $this->signer->verify($report->sealedCertificate, $bytes, $report->sealed_signature);
        }

        return ['stored' => true, 'unchanged' => $unchanged, 'signature' => $signature];
    }

    /** The frozen bytes, for download or verification. */
    public function bytes(Document $report): ?string
    {
        if (! $report->sealed_path || ! Storage::disk('local')->exists($report->sealed_path)) {
            return null;
        }

        return Storage::disk('local')->get($report->sealed_path);
    }

    /**
     * Everything a stranger needs to verify the report without asking us.
     *
     * A zip holding the sealed file, the detached signature, the signing
     * certificate, and the two openssl commands that check one against the
     * other. Written for somebody who has been handed an enforcement report
     * and wants to know whether to believe it - a business, a lawyer, a
     * court clerk - so the instructions assume nothing about this platform.
     *
     * @return string path to a temporary zip the caller must send and delete
     */
    public function bundle(Document $report): string
    {
        $bytes = $this->bytes($report);

        if ($bytes === null) {
            throw new \RuntimeException('This report has no sealed file to package.');
        }

        $zipPath = tempnam(sys_get_temp_dir(), 'seal') . '.zip';
        $zip     = new \ZipArchive();

        if ($zip->open($zipPath, \ZipArchive::CREATE | \ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('The verification bundle could not be created.');
        }

        $stem = 'report-' . $report->id;

        $zip->addFromString($stem . '.doc', $bytes);

        if ($report->sealed_signature) {
            /* Binary, because that is what openssl dgst -verify expects. */
            $zip->addFromString($stem . '.sig', base64_decode($report->sealed_signature, true));
        }

        if ($report->sealedCertificate?->certificate_pem) {
            $zip->addFromString('certificate.pem', $report->sealedCertificate->certificate_pem);
        }

        $zip->addFromString('HOW-TO-VERIFY.txt', $this->instructions($report, $stem));

        $zip->close();

        return $zipPath;
    }

    /**
     * Plain instructions, for a reader who does not work here.
     *
     * Deliberately not a summary of what we believe: it tells the reader how
     * to find out for themselves, and says plainly what each result does and
     * does not prove.
     */
    private function instructions(Document $report, string $stem): string
    {
        $certificate = $report->sealedCertificate;

        $lines = [
            'HOW TO VERIFY THIS REPORT',
            '=========================',
            '',
            'City of Kigali — Digital Inspection Platform',
            'Report reference : ' . ($report->reference_number ?: ('Document ' . $report->id)),
            'Sealed on        : ' . ($report->sealed_at?->format('j F Y \a\t H:i') ?: 'unknown'),
            'Sealed by        : ' . ($report->sealer?->name ?: 'unknown'),
            'File             : ' . $stem . '.doc',
            'SHA-256          : ' . $report->sealed_file_hash,
            '',
        ];

        if (! $report->sealed_signature || ! $certificate) {
            $lines[] = 'THIS COPY CARRIES NO CRYPTOGRAPHIC SIGNATURE.';
            $lines[] = '';
            $lines[] = 'The officer who sealed it had no digital certificate registered, so the';
            $lines[] = 'only assurance available is the hash above, which is recorded in the';
            $lines[] = "City of Kigali's system. You can confirm the file has not been altered";
            $lines[] = 'since it was sealed:';
            $lines[] = '';
            $lines[] = '    openssl dgst -sha256 ' . $stem . '.doc';
            $lines[] = '';
            $lines[] = 'and compare the result with the SHA-256 above. Note what this does not';
            $lines[] = 'prove: the hash comes from the same system that produced the file, so it';
            $lines[] = 'shows the file is intact, not that any particular person signed it.';

            return implode("\n", $lines) . "\n";
        }

        return implode("\n", array_merge($lines, [
            'Signed by        : ' . $certificate->subject_name,
            'Certificate from : ' . $certificate->issuer_name,
            'Algorithm        : ' . ($report->sealed_algorithm ?: 'RSA-SHA256'),
            '',
            'WHAT TO CHECK',
            '-------------',
            'This report carries a detached digital signature made with the private key',
            'of the certificate above. Verifying it needs nothing from the City of',
            'Kigali: only the three files in this archive and openssl, which is already',
            'on macOS and Linux and available for Windows.',
            '',
            'Step 1 — take the public key out of the certificate:',
            '',
            '    openssl x509 -in certificate.pem -pubkey -noout > pubkey.pem',
            '',
            'Step 2 — verify the signature over the report:',
            '',
            '    openssl dgst -sha256 -verify pubkey.pem -signature ' . $stem . '.sig '
                . $stem . '.doc',
            '',
            'A correct report prints:',
            '',
            '    Verified OK',
            '',
            'WHAT THAT PROVES',
            '----------------',
            'That the holder of the private key belonging to the certificate above signed',
            'exactly these bytes, and that not one byte has changed since. Change any',
            'character of the report and the check fails. This does not depend on trusting',
            "the City of Kigali's systems, because the check uses only the certificate and",
            'the file.',
            '',
            'WHAT TO CHECK NEXT, IF IT MATTERS TO YOU',
            '----------------------------------------',
            'That the certificate is genuine and was valid on the sealing date. Inspect it:',
            '',
            '    openssl x509 -in certificate.pem -noout -text',
            '',
            'and confirm the issuer with that authority. A signature is only worth the',
            'certificate behind it, and only the issuing authority can vouch for that.',
            '',
            'IF THE CHECK FAILS',
            '------------------',
            'Do not assume the report is forged: a file altered in transit fails in exactly',
            "the same way, and so does one opened and re-saved by a word processor. Ask the",
            'City of Kigali for the sealed file again, unopened, and repeat the check.',
        ])) . "\n";
    }

    /**
     * The bytes are what is signed, so they are fixed here and nowhere else.
     *
     * Line endings are normalised because a file that travels through Windows
     * and back can arrive with every newline changed, which would break a
     * signature over content nobody edited.
     */
    private function normalise(string $html): string
    {
        return str_replace(["\r\n", "\r"], "\n", $html);
    }

    /** Unguessable, so sealing a report does not publish it. */
    private function token(): string
    {
        return Str::lower(Str::random(24));
    }
}
