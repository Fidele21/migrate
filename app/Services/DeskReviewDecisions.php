<?php

namespace App\Services;

use App\Models\Inspection;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;

/**
 * Desk reviews waiting on a decision from the Inspection Unit.
 *
 * The One Stop Center's portal made two gaps visible and could answer
 * neither, because the answer to both belongs to the office that read
 * the file.
 *
 * A review that decided nothing. Sealed, completed, and recording no
 * finding either way - 180 of the production register's 644. The Center
 * cannot withhold a permit on it and the owner cannot be told anything.
 *
 * And a review the Center has answered. The Unit refused the file, the
 * Center withheld the permit or sent it back and recorded what it did,
 * and nothing then asked the reviewer whether the submission complies
 * after all. The loop had no closing side.
 *
 * Both are one state: this file is waiting on a decision. What this
 * class is, is that state asked of the database, in the same order and
 * on the same conditions Inspection::awaitsReviewerDecision() asks it
 * of a loaded row and OscRegister::standingQuery() counts it. Three
 * places, one definition - the portal's own figures went wrong once
 * from exactly that kind of drift, and the note at the head of
 * OscRegister says how.
 *
 * Who may answer. A desk review belongs to the officer who conducted it
 * and to the district it was recorded in, which is the rule every other
 * screen in the Unit applies - see Inspection::visibleTo(). It is
 * applied here rather than in the controller so the worklist, its
 * count and the decision itself cannot come to disagree about whose
 * file it is.
 */
class DeskReviewDecisions
{
    /**
     * Every desk review waiting on a decision, narrowed to what this
     * officer may answer.
     */
    public function awaitingQuery(User $officer): Builder
    {
        return Inspection::query()
            ->where('type_code', 'desk_review')
            ->where('status', Inspection::COMPLETED)
            /* Sealed, or it is not waiting on anybody: an unsealed
               report is still the reviewer's own draft and the decision
               on it belongs on the form they are already filling in,
               not on a worklist telling them to decide again. */
            ->whereHas('documents', fn ($d) => $d
                ->where('type', 'report')
                ->whereNotNull('sealed_at'))
            ->where(fn (Builder $q) => $q
                /* It decided nothing. The exact complement of the LIKE
                   the other arm uses, NULL spelled out because in SQL a
                   NULL compared with LIKE is neither true nor false. */
                ->where(fn (Builder $w) => $w
                    ->whereNull('decision')
                    ->orWhere('decision', 'not like', '%' . Inspection::DECISION_COMPLIANT . '%'))
                /* Or it was refused and the Center has closed its part
                   since the decision was recorded - the same condition
                   the portal's own "Pending" tab counts, read from the
                   one place it is defined. */
                ->orWhere(fn (Builder $w) => $w
                    ->where('decision', 'like', '%' . Inspection::DECISION_INCOMPLIANT . '%')
                    ->answeredSinceDecision()))
            ->tap(fn (Builder $q) => $this->visibleTo($q, $officer));
    }

    /**
     * The worklist itself, oldest first.
     *
     * Oldest first and not newest: this is a queue of files somebody is
     * waiting on at a counter, and the one that has been waiting
     * longest is the one to answer next. Every other list in the portal
     * is newest-first because it is a register being read, which is a
     * different thing.
     */
    public function awaiting(User $officer, int $perPage = 25)
    {
        return $this->awaitingQuery($officer)
            ->with(['entity.upis', 'oscActions.actor'])
            ->withCount('oscActions')
            ->orderBy('inspection_date')
            ->orderBy('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    /** How many, for the badge beside the menu entry. */
    public function count(User $officer): int
    {
        return $this->awaitingQuery($officer)->count();
    }

    /**
     * May this officer answer this particular review?
     *
     * The same question awaitingQuery() narrows by, asked of one row so
     * the controller can refuse an address that was typed rather than
     * clicked.
     */
    public function mayDecide(User $officer, Inspection $review): bool
    {
        return $this->awaitingQuery($officer)->whereKey($review->getKey())->exists();
    }

    /**
     * Whose files these are.
     *
     * An officer who reads the whole city reads the whole queue. One
     * bound to a district answers that district's files and the ones
     * they were on the team for - a review recorded in a district the
     * officer no longer covers is still theirs to answer if they were
     * the one who read it.
     */
    private function visibleTo(Builder $q, User $officer): void
    {
        if ($officer->can('inspection.view.all')) {
            return;
        }

        $q->where(fn (Builder $w) => $w
            ->where('inspector_id', $officer->id)
            ->orWhereHas('team', fn ($t) => $t->where('user_id', $officer->id))
            ->orWhere(fn (Builder $d) => $d
                ->whereNotNull('district_id')
                ->where('district_id', $officer->district_id)));
    }
}
