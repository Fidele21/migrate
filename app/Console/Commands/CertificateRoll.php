<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/**
 * Who can sign, and who cannot.
 *
 * Signing now requires a digital certificate, which means an officer without
 * one cannot complete a report - and would find that out at the moment they
 * tried, with work already done. This exists so the roll can be checked
 * before that happens rather than after, and so whoever is enrolling officers
 * can see how far they have got.
 */
class CertificateRoll extends Command
{
    protected $signature = 'certificate:roll {--blocked : Only those who cannot sign}';

    protected $description = 'List which officers hold a usable signing certificate';

    public function handle(): int
    {
        $users = User::with(['roles', 'certificates'])
            ->where('is_active', true)
            ->orderBy('name')
            ->get();

        $rows    = [];
        $blocked = 0;

        foreach ($users as $user) {
            $certificate = $user->activeCertificate();
            $usable      = (bool) $certificate?->isUsable();

            if (! $usable) {
                $blocked++;
            }

            if ($this->option('blocked') && $usable) {
                continue;
            }

            $rows[] = [
                $user->name,
                $user->roles->pluck('name')->implode(', ') ?: '—',
                $usable ? 'yes' : 'NO',
                $certificate
                    ? ($certificate->valid_to?->format('j M Y') ?? 'no expiry recorded')
                    : '—',
                $usable ? '' : ($certificate?->unusableReason() ?? 'none registered'),
            ];
        }

        if ($rows === []) {
            $this->info('Every active officer can sign.');

            return self::SUCCESS;
        }

        $this->table(['Officer', 'Role', 'Can sign', 'Certificate valid to', 'Why not'], $rows);

        $this->newLine();
        $this->line('Active officers: ' . $users->count()
            . ' — able to sign: ' . ($users->count() - $blocked)
            . ', blocked: ' . $blocked . '.');

        if ($blocked > 0) {
            $this->warn('An officer without a certificate cannot sign a report or approve a');
            $this->warn('letter. Enrol them before they need to, not after.');
        }

        return self::SUCCESS;
    }
}
