<?php

namespace App\Console\Commands;

use App\Models\ReportSchedule;
use App\Services\SummaryReport;

/**
 * The month's inspection Summary, sent to the offices named in
 * config/reports.php.
 *
 * Run by the scheduler on the last day of each month, at the hour the
 * Transmit panel sets — 18:00 Kigali time by default — covering the month
 * that ends with it. See routes/console.php, and TransmitSummary for
 * everything this command does; what is here is only which period it
 * covers and which schedule row it belongs to.
 *
 * The month is not stated as two dates anywhere a reader sees it: the
 * mail and the file say "December 2026", because that is what a monthly
 * report is called in the meeting it is read at.
 *
 *   php artisan reports:monthly-summary
 *   php artisan reports:monthly-summary --from=2026-11-01 --to=2026-11-30
 *   php artisan reports:monthly-summary --district=Gasabo
 *   php artisan reports:monthly-summary --dry
 */
class TransmitMonthlySummary extends TransmitSummary
{
    protected $signature = 'reports:monthly-summary
                            {--from= : First day of the window (YYYY-MM-DD). Defaults to the month ending with this send}
                            {--to= : Last day of the window (YYYY-MM-DD)}
                            {--district= : Narrow to one district. City-wide by default}
                            {--dry : Build it and name the recipients, but send nothing}';

    protected $description = "Send the inspection Summary for a month to the City's named offices";

    protected function period(): array
    {
        return SummaryReport::lastMonth();
    }

    protected function scheduleReport(): string
    {
        return ReportSchedule::SUMMARY_MONTHLY;
    }
}
