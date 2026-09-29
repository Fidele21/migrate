<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\DocumentTransition;
use App\Services\ReportSealer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Re-seal a report that was sealed before reports became signed PDFs.
 *
 * Those reports hold Word-flavoured HTML and carry no signature inside the
 * file. They cannot be converted - a signature covers bytes, and rewriting
 * the bytes into a PDF would leave a document whose signature belongs to
 * something else. What can be done is what this does: the officer signs
 * again, now, over a PDF, and the result is a genuine seal rather than a
 * conversion wearing one.
 *
 * That is a real act and is recorded as one. The original sealing date is
 * kept in the audit trail, the new seal carries today's date, and the
 * verification address is preserved so a link already printed on paper still
 * reaches the document.
 *
 * The officer must be present: their certificate password is asked for here
 * and is never stored. Nobody can re-seal a report on somebody else's behalf,
 * which is the whole point of requiring a certificate in the first place.
 */
class ResealReport extends Command
{
    protected $signature = 'report:reseal
        {report? : The report document id. Omit to list what needs re-sealing}
        {--all : Re-seal every report still in the old format}';

    protected $description = 'Re-seal an older report as a signed PDF';

    public function handle(ReportSealer $sealer): int
    {
        $pending = Document::where('type', 'report')
            ->whereNotNull('sealed_at')
            ->whereNotNull('sealed_path')
            ->where(fn ($q) => $q->where('sealed_format', '!=', 'pdf')->orWhereNull('sealed_format'))
            ->with(['sealer', 'inspection.entity'])
            ->get();

        if ($pending->isEmpty()) {
            $this->info('Every sealed report is already a signed PDF.');

            return self::SUCCESS;
        }

        $id = $this->argument('report');

        if (! $id && ! $this->option('all')) {
            $this->warn($pending->count() . ' sealed '
                . \Illuminate\Support\Str::plural('report', $pending->count())
                . ' still in the old format:');

            $this->table(['Report', 'Premises', 'Sealed', 'Sealed by', 'Format'],
                $pending->map(fn ($r) => [
                    $r->id,
                    $r->inspection?->entity?->name ?? '—',
                    $r->sealed_at?->format('j M Y'),
                    $r->sealer?->name ?? 'unknown',
                    $r->sealed_format ?: 'unknown',
                ])->all());

            $this->newLine();
            $this->line('Re-seal one with:  php artisan report:reseal <id>');
            $this->line('The officer who seals it must be at the keyboard: their certificate');
            $this->line('password is asked for, and re-sealing is a new signature, not a conversion.');

            return self::SUCCESS;
        }

        $targets = $id
            ? $pending->where('id', (int) $id)
            : $pending;

        if ($targets->isEmpty()) {
            $this->error("Report {$id} is not a sealed report in the old format.");

            return self::FAILURE;
        }

        foreach ($targets as $report) {
            if (! $this->reseal($report, $sealer)) {
                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    private function reseal(Document $report, ReportSealer $sealer): bool
    {
        $officer = $report->sealer;

        $this->newLine();
        $this->info('Report ' . $report->id . ' — ' . ($report->inspection?->entity?->name ?? 'premises'));
        $this->line('  originally sealed ' . $report->sealed_at?->format('j F Y \a\t H:i')
                  . ' by ' . ($officer?->name ?? 'an unknown officer'));

        if (! $officer) {
            $this->error('  No sealing officer is recorded, so nobody can sign for it.');

            return false;
        }

        if (! $report->inspection) {
            $this->error('  The inspection behind this report is gone; it cannot be rebuilt.');

            return false;
        }

        if (! $officer->canSignWithCertificate()) {
            $this->error('  ' . $officer->name . ' has no usable certificate. Register one under');
            $this->error('  My Account first — re-sealing means signing again, for real.');

            return false;
        }

        $this->warn('  Re-sealing signs this report again, today, over a new PDF.');
        $this->warn('  The original sealing date is kept in the audit trail.');

        if (! $this->confirm('  ' . $officer->name . ', re-seal it?', false)) {
            $this->line('  Left as it is.');

            return true;
        }

        $password = (string) $this->secret('  Certificate password for ' . $officer->name);

        $previousPath = $report->sealed_path;
        $previousDate = $report->sealed_at;

        try {
            DB::transaction(function () use ($report, $officer, $password, $sealer, $previousDate) {
                $frozen = $sealer->seal($report, $officer, $password, null, $report->verify_token);

                $report->forceFill($frozen)->save();

                DocumentTransition::create([
                    'document_id' => $report->id,
                    'actor_id'    => $officer->id,
                    'actor_role'  => $officer->position ?: $officer->roles->pluck('name')->first(),
                    'from_status' => $report->status,
                    'to_status'   => $report->status,
                    'comment'     => 'Re-sealed as a signed PDF. Originally sealed '
                                   . $previousDate?->format('j F Y \a\t H:i')
                                   . ' in the earlier format, which carried no signature inside '
                                   . 'the file. Contents unchanged; signed again over the PDF.',
                    'ip_address'  => '127.0.0.1',
                ]);
            });
        } catch (\Throwable $e) {
            $this->error('  Not re-sealed: ' . $e->getMessage());

            return false;
        }

        /* The old file goes only once the new one is recorded, so a failure
           halfway leaves the report with the artefact it already had. */
        if ($previousPath && $previousPath !== $report->sealed_path) {
            Storage::disk('local')->delete($previousPath);
        }

        $this->info('  Re-sealed. ' . number_format((int) $report->sealed_bytes) . ' bytes, '
                  . ($report->sealed_signature ? 'signed' : 'NOT signed'));
        $this->line('  Verify at ' . url('/verify/' . $report->verify_token) . ' — unchanged, so any');
        $this->line('  link already printed still works.');

        return true;
    }
}
