<?php

namespace App\Console\Commands;

use App\Models\ReportSchedule;
use App\Services\SummaryReport;

/**
 * The week's inspection Summary, sent to the offices named in
 * config/reports.php.
 *
 * Run by the scheduler on the day and hour the Transmit panel sets — by
 * default Friday at 18:00 Kigali time, covering the seven days that end
 * with it. See routes/console.php, and TransmitSummary for everything
 * this command does; what is here is only which period it covers and
 * which schedule row it belongs to.
 *
 *   php artisan reports:weekly-summary
 *   php artisan reports:weekly-summary --from=2026-12-01 --to=2026-12-07
 *   php artisan reports:weekly-summary --district=Gasabo
 *   php artisan reports:weekly-summary --dry
 */
class TransmitWeeklySummary extends TransmitSummary
{
    protected $signature = 'reports:weekly-summary
                            {--from= : First day of the window (YYYY-MM-DD). Defaults to the week ending with this send}
                            {--to= : Last day of the window (YYYY-MM-DD)}
                            {--district= : Narrow to one district. City-wide by default}
                            {--dry : Build it and name the recipients, but send nothing}';

    protected $description = "Send the inspection Summary for a week to the City's named offices";

    protected function period(): array
    {
        return SummaryReport::lastWeek();
    }

    protected function scheduleReport(): string
    {
        return ReportSchedule::SUMMARY;
    }
}
