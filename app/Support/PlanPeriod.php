<?php

namespace App\Support;

use Carbon\Carbon;

/**
 * The window a work plan is read over: one day, one week, one month or
 * one financial quarter, anchored on a date and steppable either way.
 *
 * FiscalPeriod answers a different question - "this month", "last
 * quarter", named presets for a report. A plan is walked rather than
 * picked from a list: a Director looks at next week, then the week
 * after, then the month those sit in. So a window here is a scale plus
 * the date it is anchored on, and stepping is simply moving the anchor
 * one day past either edge.
 *
 * Quarters are the government financial year's, borrowed from
 * FiscalPeriod, so a quarterly plan covers the same three months every
 * quarterly return to the City does.
 */
class PlanPeriod
{
    public const DAY     = 'day';
    public const WEEK    = 'week';
    public const MONTH   = 'month';
    public const QUARTER = 'quarter';

    /** The selector, in the order a planner widens their view. */
    public const SCALES = [
        self::DAY     => 'Daily',
        self::WEEK    => 'Weekly',
        self::MONTH   => 'Monthly',
        self::QUARTER => 'Quarterly',
    ];

    public function __construct(
        public readonly string $scale,
        public readonly Carbon $from,
        public readonly Carbon $to,
        public readonly string $label,
        public readonly string $span,
    ) {}

    /**
     * Resolve a scale and an anchor date into the window they name.
     * An unknown scale reads as a week, and an unreadable anchor as
     * today - a hand-typed address must land somewhere sensible rather
     * than on an error page.
     */
    public static function resolve(?string $scale, ?string $anchor): self
    {
        $scale = array_key_exists((string) $scale, self::SCALES) ? (string) $scale : self::WEEK;
        $on    = self::anchorDate($anchor);

        return match ($scale) {
            self::DAY => new self(
                $scale,
                $on->copy()->startOfDay(),
                $on->copy()->endOfDay(),
                $on->format('l, j F Y'),
                $on->format('j M Y'),
            ),

            self::MONTH => new self(
                $scale,
                $on->copy()->startOfMonth(),
                $on->copy()->endOfMonth(),
                $on->format('F Y'),
                $on->copy()->startOfMonth()->format('j') . ' – '
                    . $on->copy()->endOfMonth()->format('j M Y'),
            ),

            self::QUARTER => (function () use ($scale, $on) {
                $year = FiscalPeriod::yearOf($on);
                $q    = FiscalPeriod::quarterOf($on);
                [$from, $to] = FiscalPeriod::quarter($year, $q);

                return new self(
                    $scale,
                    $from,
                    $to,
                    'Q' . $q . ' ' . FiscalPeriod::label($year),
                    $from->format('j M Y') . ' – ' . $to->format('j M Y'),
                );
            })(),

            default => (function () use ($scale, $on) {
                $from = $on->copy()->startOfWeek();
                $to   = $on->copy()->endOfWeek();

                return new self(
                    $scale,
                    $from,
                    $to,
                    'Week of ' . $from->format('j M Y'),
                    $from->format('j M') . ' – ' . $to->format('j M Y'),
                );
            })(),
        };
    }

    /** The anchor that steps this window back one, as Y-m-d. */
    public function previous(): string
    {
        return $this->from->copy()->subDay()->toDateString();
    }

    /** The anchor that steps this window on one, as Y-m-d. */
    public function next(): string
    {
        return $this->to->copy()->addDay()->toDateString();
    }

    /** Whether today falls inside this window. */
    public function isCurrent(): bool
    {
        return now()->betweenIncluded($this->from, $this->to);
    }

    /** The anchor as the date input on the bar should show it. */
    public function anchor(): string
    {
        return $this->from->toDateString();
    }

    /** Every day in the window, for a plan laid out day by day. */
    public function days(): array
    {
        $days = [];

        for ($d = $this->from->copy()->startOfDay(); $d->lte($this->to); $d->addDay()) {
            $days[] = $d->copy();
        }

        return $days;
    }

    public function scaleLabel(): string
    {
        return self::SCALES[$this->scale];
    }

    private static function anchorDate(?string $anchor): Carbon
    {
        if (! filled($anchor)) {
            return now()->startOfDay();
        }

        try {
            return Carbon::parse($anchor)->startOfDay();
        } catch (\Throwable) {
            return now()->startOfDay();
        }
    }
}
