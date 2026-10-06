<?php

namespace App\Services;

use App\Models\Document;
use App\Models\Inspection;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * What an officer's own dashboard figures actually refer to.
 *
 * Each tile on the inspector's dashboard is a count, and each is now a link to
 * the things counted. Those two must agree: a tile reading 2 that opens a list
 * of 3 destroys confidence in every other figure on the page, and it is the
 * easiest bug in the world to introduce by writing the query twice.
 *
 * So the query is written once, here, and the dashboard counts it while the
 * listing pages it. There is no second definition to drift.
 */
class MyWork
{
    /** The tiles, in the order they appear, and what each one means. */
    public const SETS = [
        'drafts' => [
            'label'   => 'My drafts',
            'heading' => 'Inspections you were on that are not yet completed',
            'empty'   => 'You have no inspections in progress.',
        ],
        'returned' => [
            'label'   => 'Returned to me',
            'heading' => 'Documents a reviewer has sent back to you',
            'empty'   => 'Nothing has been returned to you.',
        ],
        'reviewers' => [
            'label'   => 'With reviewers',
            'heading' => 'Documents you have submitted and are waiting on',
            'empty'   => 'You have nothing awaiting review.',
        ],
        'month' => [
            'label'   => 'Completed this month',
            'heading' => 'Inspections you were on that were completed this month',
            'empty'   => 'You have completed no inspections this month.',
        ],
        'completed' => [
            'label'   => 'Completed in total',
            'heading' => 'Every inspection you were on that has been completed',
            'empty'   => 'You have completed no inspections yet.',
        ],
    ];

    /** Which sets list documents rather than inspections. */
    public const DOCUMENT_SETS = ['returned', 'reviewers'];

    public function exists(string $set): bool
    {
        return array_key_exists($set, self::SETS);
    }

    /**
     * The query behind one tile.
     *
     * Returns a builder rather than results, so the caller decides whether to
     * count it, page it or take the first few.
     */
    public function query(string $set, User $user)
    {
        return match ($set) {
            'drafts'    => $this->inspections($user)->where('status', 'draft'),
            'completed' => $this->inspections($user)->where('status', 'completed'),
            'month'     => $this->inspections($user)->where('status', 'completed')
                                ->whereMonth('inspection_date', now()->month)
                                ->whereYear('inspection_date', now()->year),
            'returned'  => $this->documents($user)->where('status', Document::RETURNED),
            'reviewers' => $this->documents($user)->whereIn('status', [
                                Document::PENDING_DIRECTOR,
                                Document::PENDING_SENIOR,
                                Document::PENDING_CHIEF,
                            ]),
            default     => throw new \InvalidArgumentException("Unknown set: {$set}"),
        };
    }

    public function count(string $set, User $user): int
    {
        return $this->query($set, $user)->count();
    }

    /** The same records, ready to show, newest first. */
    public function listing(string $set, User $user)
    {
        $query = $this->query($set, $user);

        return in_array($set, self::DOCUMENT_SETS, true)
            ? $query->with(['inspection.entity'])->orderByDesc('updated_at')
            : $query->with('entity')->orderByDesc('updated_at');
    }

    /**
     * The inspections this officer carried out.
     *
     * Work they were on, not work their account happened to type in. This
     * asked for inspector_id alone, so two officers who inspected a
     * premises together saw one count each of one and the same visit
     * counted for whoever reached the form first - while both were
     * entitled to edit it and both were asked to sign the report. A visit
     * belongs to the officers who made it.
     */
    private function inspections(User $user)
    {
        return Inspection::forOfficer($user);
    }

    /**
     * Documents this officer raised.
     *
     * Guarded because the dashboard has to render on an installation where
     * the documents table has not been created yet, and a dashboard that
     * fails to load is worse than one missing a figure.
     */
    private function documents(User $user)
    {
        if (! Schema::hasTable('documents')) {
            return Document::whereRaw('1 = 0');
        }

        return Document::where('created_by', $user->id);
    }
}
