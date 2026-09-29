<?php

namespace App\Http\Controllers;

use App\Models\Document;
use App\Services\ReportSealer;

/**
 * Letting the holder of a report find out whether to believe it.
 *
 * Reached by a token printed on the document itself, not by signing in. The
 * people who most need to check an enforcement report are the ones with no
 * account and no reason to trust us: the business it was served on, their
 * lawyer, a court clerk. A verification that required our permission would
 * be worth nothing to them.
 *
 * The token is unguessable and is the whole key, so sealing a report does not
 * publish it - only somebody holding the paper or the file can look it up.
 * That is the balance being struck: an inspection report names a business and
 * what it was accused of, and must not be browsable, but it must be
 * checkable by whoever holds it.
 */
class ReportVerificationController extends Controller
{
    public function show(string $token, ReportSealer $sealer)
    {
        $report = $this->find($token);

        return view('report.verify', [
            'report' => $report->load(['sealer', 'sealedCertificate', 'signatures.signer',
                                       'inspection.entity']),
            'check'  => $sealer->check($report),
        ]);
    }

    /** The sealed file itself, exactly as it was signed. */
    public function download(string $token, ReportSealer $sealer)
    {
        $report = $this->find($token);
        $bytes  = $sealer->bytes($report);

        abort_if($bytes === null, 404, 'The sealed file for this report is missing.');

        /* Inline for a PDF, because a reader showing its signature panel is
           the simplest verification there is - and the reason it is a PDF.
           An older sealed report holds Word-flavoured HTML and is sent as
           that: served as application/pdf it would fail to open at all. */
        $media = $report->sealedMedia();

        return response($bytes, 200, [
            'Content-Type'        => $media['mime'],
            'Content-Disposition' => ($media['extension'] === 'pdf' ? 'inline' : 'attachment')
                                     . '; filename="report-' . $report->id . '.'
                                     . $media['extension'] . '"',
        ]);
    }

    /**
     * The file, its signature, the certificate and the instructions.
     *
     * Sent as one archive because verification needs all four together, and
     * a reader who has to collect them separately will not bother.
     */
    public function bundle(string $token, ReportSealer $sealer)
    {
        $report = $this->find($token);

        try {
            $zip = $sealer->bundle($report);
        } catch (\RuntimeException $e) {
            abort(404, $e->getMessage());
        }

        return response()->download($zip, 'verify-report-' . $report->id . '.zip', [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend();
    }

    /**
     * A sealed report by its token.
     *
     * Only sealed reports resolve: an unsealed one has no token, and a token
     * that names nothing must look exactly like a token that names something
     * private, so both are a plain 404.
     */
    private function find(string $token): Document
    {
        return Document::where('verify_token', $token)
            ->where('type', 'report')
            ->whereNotNull('sealed_at')
            ->firstOr(fn () => abort(404, 'No sealed report matches that reference.'));
    }
}
