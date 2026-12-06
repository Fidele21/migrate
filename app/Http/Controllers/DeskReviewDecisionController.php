<?php

namespace App\Http\Controllers;

use App\Models\Inspection;
use App\Models\OscAction;
use App\Services\DeskReviewDecisions;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Desk reviews the Inspection Unit still has to decide.
 *
 * The queue and the one act it exists for: saying whether a submission
 * complies. Two kinds of file arrive on it, and they are the same
 * question from two directions - see App\Services\DeskReviewDecisions.
 *
 * A review that decided nothing. The report was sealed with no finding
 * recorded either way, so there is nothing for the One Stop Center to
 * act on and nothing the owner can be told.
 *
 * And a review the Center has answered. The Unit refused the file, the
 * Center withheld the permit or sent it back for correction and
 * recorded what it did, and the question is now whether the submission
 * complies after all. That is the Unit's to answer and nobody else's,
 * which is the whole reason this screen exists: the loop had no closing
 * side, so a refused file stayed refused on the record however
 * thoroughly it had been put right.
 *
 * What this screen does NOT do is edit the review. The observations,
 * the recommendations and the score are what the officer recorded on
 * the day and they stay exactly as recorded; the inspection form is
 * where those are changed, by somebody who was there. The one field
 * here is the decision, and recording it keeps what the sealed report
 * states - see Inspection::recordReviewerDecision(), which leaves the
 * seal alone and lets the amendment travel beside the file.
 */
class DeskReviewDecisionController extends Controller
{
    public function __construct(private DeskReviewDecisions $queue) {}

    /**
     * Who may be here at all.
     *
     * The Chief Inspector, the Senior Inspector, and the Director of
     * Inspection - and nobody else.
     *
     * It was inspection.create to start with - the permission that lets
     * an officer record an inspection - on the reasoning that recording
     * a desk review is recording an inspection. That let every field
     * inspector re-decide a sealed finding, including one they had read
     * themselves and one the Center had already acted on, which is a
     * great deal of authority to have arrived by default. The office
     * asked for it to be the two senior offices' first, and asked since
     * for the district's own Director of Inspection to answer for their
     * own district's files the same way - that is what review.decide
     * now says.
     *
     * Whose files they then see is a separate question, answered per row
     * - see DeskReviewDecisions::awaitingQuery(). The two senior offices
     * read the whole city, so for them it is the whole queue; a Director
     * reads only their own district's, as everywhere else they work from.
     */
    private function mayDecide(): void
    {
        abort_unless(auth()->user()->can('review.decide'), 403);
    }

    public function index(Request $request)
    {
        $this->mayDecide();

        return view('review.decisions', [
            'reviews' => $this->queue->awaiting($request->user()),
        ]);
    }

    public function form(Inspection $inspection)
    {
        $this->mayDecide();
        $this->mustBeWaiting($inspection);

        return view('review.decide', [
            'review'    => $inspection->load(['entity.upis', 'oscActions.actor']),
            'decisions' => Inspection::decisionsFor('desk_review'),
        ]);
    }

    public function store(Request $request, Inspection $inspection)
    {
        $this->mayDecide();
        $this->mustBeWaiting($inspection);

        $data = $request->validate([
            /* One of the two a desk review may reach, and one only. A
               desk review records no fault and carries no sanction of
               its own - see the note on fault_schedules in
               config/construction.php - so the set it may decide is
               Compliant or Incompliant and nothing beside either. */
            'decision' => ['required', Rule::in(Inspection::DESK_REVIEW_DECISIONS)],
            /* Why, in the officer's own words, and a floor under it for
               the same reason the Center's own report form has one:
               this is the record of a finding being changed after a
               report was sealed, and "ok" is not an account of that. */
            'note'     => ['required', 'string', 'min:15', 'max:2000'],
        ], [
            'note.min' => 'Say what the file now shows — this is the record of the decision.',
        ]);

        $inspection->recordReviewerDecision([$data['decision']], $request->user());

        /* The reasoning, appended to the recommendations rather than
           replacing them: what the officer wrote on the day is their
           account of the day and is not overwritten here. A dated line
           underneath it is how the same record reads in the Unit's
           letters and in its reports. */
        $inspection->forceFill([
            'recommendations' => trim(
                trim((string) $inspection->recommendations) . "\n\n"
                . '[' . now()->format('j M Y') . '] Decided '
                . Inspection::DECISIONS[$data['decision']]['label'] . ' on review: '
                . $data['note']
            ),
        ])->save();

        return redirect()
            ->route('review.decisions')
            ->with('status', 'Recorded as '
                 . Inspection::DECISIONS[$data['decision']]['label'] . ' on '
                 . ($inspection->entity?->fullName() ?: 'the review') . '.');
    }

    /**
     * This screen answers waiting desk reviews and nothing else.
     *
     * A 404 rather than a 403 where the review is not waiting: there is
     * nothing to decide on it, so the address is not a thing that
     * exists rather than a thing this officer is refused. A 403 is for
     * a waiting review that belongs to another district's officers,
     * which mayDecide() on the queue answers.
     */
    private function mustBeWaiting(Inspection $inspection): void
    {
        abort_unless($inspection->type_code === 'desk_review', 404,
            'Only a desk review is decided from here.');

        abort_unless($inspection->awaitsReviewerDecision(), 404,
            'This desk review is not waiting on a decision.');

        abort_unless($this->queue->mayDecide(auth()->user(), $inspection), 403,
            'This review belongs to another district.');
    }

    /** What the Center did about this file, for the officer deciding it. */
    public static function centerActions(Inspection $inspection)
    {
        return $inspection->oscActions
            ->sortByDesc('acted_on')
            ->map(fn (OscAction $a) => [
                'label'  => $a->label(),
                'detail' => $a->detail,
                'on'     => $a->acted_on,
                'closed' => (bool) $a->resolved,
                /* The office, not the person. Which officer at the
                   Center acted is their own record; what the Unit needs
                   is which office answered for it. */
                'office' => $a->actor_role,
            ])
            ->values();
    }
}
