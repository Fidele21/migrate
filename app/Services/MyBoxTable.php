<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Inspection;
use App\Models\User;
use App\Support\BuildingCategory;
use App\Support\Kigali;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One row of My Box's work queues, decided once.
 *
 * Two of the queues on that page are the same table: a report waiting
 * on a signature and a report waiting on its letter are both an
 * inspection with a premises, a place, a plot, a building, a date, a
 * verdict and a wait. They were built twice in the template, which is
 * how a column comes to say one thing in the first table and another
 * in the second.
 *
 * They are built here instead, and the file the reader takes away is
 * built from the same rows - a spreadsheet that disagrees with the
 * table it was downloaded from is worse than no spreadsheet. The
 * template decides how a row looks; this decides what is in it.
 */
class MyBoxTable
{
    /**
     * The columns, in order, for both inspection-backed queues.
     *
     * The compliance score is deliberately not among them. It is a
     * proportion that means nothing on a desk review or a construction
     * visit, it is already folded into the verdict the Decision column
     * states, and a queue is read to decide what to do next rather
     * than to compare percentages. The score is still on the
     * inspection and on the register's own lists, which are where it
     * is read.
     */
    public const COLUMNS = [
        'Premises', 'Location', 'Zoning', 'Category',
        'Inspected', 'Decision', 'Letter', 'Waiting',
    ];

    /**
     * A report waiting on this reader's signature.
     *
     * @param  array{report: Document, letter: ?Document, letterIsMine: bool, since: mixed}  $row
     */
    public static function signature(array $row, ?User $reader): array
    {
        $report     = $row['report'];
        $letter     = $row['letter'];
        $together   = (bool) $row['letterIsMine'];
        $inspection = $report->inspection;

        /* Three things can be true of the letter and each is said in
           one word: it is here with the report, it is elsewhere in the
           chain, or none is owed. Which kind of letter it is, and why
           none is owed, are on the cell rather than under it - a queue
           of thirty rows carrying the same sentence thirty times is a
           paragraph the reader has to look past to find the column. */
        $sealed = $letter
            ? LetterTemplates::typeName((string) $letter->letter_type)
            : null;

        $state = match (true) {
            $together      => ['Attached', $sealed, 'live'],
            (bool) $letter => [Str::headline($letter->status), $sealed, null],
            (bool) $inspection?->letterWaived()
                           => ['None', 'The team decided no letter is needed', null],
            default        => ['None', 'No letter is owed on this inspection', null],
        };

        return self::common($inspection) + [
            'premises' => $inspection?->entity?->name ?: $report->title,
            'who'      => $inspection?->conductedBy($reader) ? 'Your signature' : 'As Director',
            'letter'   => ['label' => $state[0], 'detail' => $state[1], 'tone' => $state[2]],
            'waited'   => self::waited($row['since']),
            'link'     => $together
                ? route('letter.review', $letter)
                : route('inspection.show', $inspection->id),
            'action'   => $together ? 'Review both' : 'Sign',
        ];
    }

    /**
     * A report of this reader's own, finished but for its letter.
     *
     * @param  array{inspection: Inspection, letter: ?Document, since: mixed}  $row
     */
    public static function letter(array $row): array
    {
        $inspection = $row['inspection'];

        /* At most one letter stands against an inspection at a time -
           Inspection::activeLetter(). Where one is already written the
           row leads to it, because what is left is to finish and
           submit it rather than start another. */
        $pending = $row['letter'];

        $label = match (true) {
            ! $pending => 'Not yet drafted',
            $pending->status === Document::RETURNED => 'Returned for revision',
            default => 'Drafted, not submitted',
        };

        return self::common($inspection) + [
            'premises' => $inspection->entity?->name ?: 'Premises',
            'who'      => 'Your letter',
            'letter'   => [
                'label'  => $label,
                'detail' => $pending
                    ? LetterTemplates::typeName((string) $pending->letter_type)
                    : null,
                'tone'   => $pending ? null : 'live',
            ],
            'waited'   => self::waited($row['since']),
            'link'     => $pending
                ? route('letter.show', $pending)
                : route('inspection.show', $inspection->id),
            'action'   => $pending ? 'Open' : 'Draft',
        ];
    }

    /** Everything the two rows hold in common, read off the inspection. */
    private static function common(?Inspection $inspection): array
    {
        return [
            'upi'       => $inspection?->entity?->upi,
            'location'  => $inspection?->locationLabel() ?: '—',
            'zoning'    => self::zoning($inspection),
            'category'  => self::category($inspection),
            'inspected' => $inspection?->inspection_date?->format('j M Y') ?? '—',
            'decision'  => self::decision($inspection),
        ];
    }

    /**
     * Every zoning the premises spans, primary first.
     *
     * A plot can straddle a Master Plan boundary, and the second code
     * is as true as the first - a yard reaching into a wetland buffer
     * is sited in a wetland. See Entity::zoningLabel().
     */
    public static function zoning(?Inspection $inspection): string
    {
        return $inspection?->entity?->zoningLabel() ?: '—';
    }

    /**
     * The building's category, which the sanction is priced by.
     *
     * The inspection's own, not the premises': a building is
     * categorised when it is inspected. A hygiene inspection is never
     * asked for one, so its rows say nothing rather than reporting a
     * gap that is not a gap - App\Support\BuildingCategory is where
     * that is decided.
     */
    public static function category(?Inspection $inspection): string
    {
        if (! $inspection) {
            return '—';
        }

        if ($stated = trim((string) $inspection->building_category)) {
            return $stated;
        }

        return BuildingCategory::requiredFor($inspection->type_code)
            ? 'Not stated'
            : '—';
    }

    /**
     * What the inspection team deliberated.
     *
     * Read off Inspection::band(), which is the one place this is
     * decided, so the queue, the inspection's own page and the report
     * being signed can never disagree about the verdict a signature is
     * for. Where the team recorded decisions, theirs stand and the
     * most severe carries the cell; where they did not, the score's
     * band stands in.
     *
     * Nothing is inferred on the types whose percentage means nothing.
     * A desk review reads a file against a checklist and a
     * construction visit checks works against a permit; a band derived
     * from such a proportion would put a verdict on the row that
     * nobody ever reached. A siting violation is the exception, being
     * a finding rather than an arithmetic consequence.
     *
     * The short form is what the cell carries - "Improvement notice
     * and fine" set in a queue column wraps to three lines and pushes
     * every row below it down the page. The sentence itself is on the
     * cell, and is its own column in the exported file.
     *
     * @return array{label: string, full: string, tone: string, decided: bool}
     */
    public static function decision(?Inspection $inspection): array
    {
        $undecided = [
            'label' => 'Not decided', 'full' => 'The inspection team has not decided',
            'tone'  => 'na', 'decided' => false,
        ];

        if (! $inspection) {
            return $undecided;
        }

        $band    = $inspection->band();
        $chosen  = $band['decisions'] ?? [];
        $decided = (bool) $chosen;

        if (! $decided && ! $inspection->scoreIsMeaningful()
            && ($band['key'] ?? null) !== 'permanent') {
            return $undecided;
        }

        /* Where more than one decision stands, the cell carries the
           most severe and the full form names them all - a fine
           alongside a removal order is two things, and the heavier of
           them must not swallow the other. */
        $full = $decided && count($chosen) > 1
            ? collect($chosen)->map(fn ($d) => Inspection::DECISIONS[$d]['label'])->join(' · ')
            : $band['label'];

        return [
            'label'   => $band['short'],
            'full'    => $decided ? $full : $full . ' — from the score',
            'tone'    => $band['tone'],
            'decided' => $decided,
        ];
    }

    /**
     * How long a row has been somebody's to act on, as a figure and a
     * severity.
     *
     * The queues are ordered by this, so it has to be on the row as
     * well or the order looks arbitrary: a reader who cannot see why
     * one case is above another reads the list as unsorted.
     *
     * Whole days once there is a day to report, hours before that -
     * "3 days" is what somebody would say out loud, "3 days 4 hours"
     * is a stopwatch nobody asked for. The severity is what turns the
     * figure into a judgement: a fortnight on one desk is not the same
     * fact as an afternoon, and the colour says so without the reader
     * doing the arithmetic.
     *
     * The absolute time converts to Kigali, like every other time this
     * platform puts on a screen or in a file: the application runs in
     * UTC and is two hours behind, which is enough to print the wrong
     * evening.
     *
     * @return array{label: string, tone: string, title: string}
     */
    public static function waited(?Carbon $since): array
    {
        if (! $since) {
            return ['label' => '—', 'tone' => 'none', 'title' => 'No start date recorded'];
        }

        /* Floored to whole units on purpose. Carbon 3 returns these as
           floats - twenty days ago is 20.00000003888889 - and printing
           one straight gives "20.000000055532 days", which is how a
           readable figure turns into noise. */
        $days  = (int) floor($since->diffInDays(now()));
        $hours = (int) floor($since->diffInHours(now()));

        return [
            'label' => $days >= 1
                ? $days . ' ' . Str::plural('day', $days)
                : max(1, $hours) . ' ' . Str::plural('hour', max(1, $hours)),
            'tone'  => match (true) {
                $days >= 14 => 'late',
                $days >= 7  => 'slow',
                default     => 'fresh',
            },
            'title' => 'Waiting since '
                . $since->timezone(Kigali::ZONE)->format('j M Y, H:i'),
        ];
    }
}
