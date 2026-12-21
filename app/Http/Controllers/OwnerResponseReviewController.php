<?php

namespace App\Http\Controllers;

use App\Models\OwnerInvitation;
use App\Models\OwnerInvitationEvent;
use App\Models\OwnerResponse;
use App\Models\User;
use App\Services\OwnerFindings;
use App\Services\OwnerSelfAssessment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The inspector reading what the premises owner sent back.
 *
 * WHO. Not owner.invite. Reviewing is deliberately wider than issuing:
 * the officer who conducted the visit is the person who stood in front of
 * the cracked wall, and they are the only one who can say whether "the
 * wall was repaired in March" is plausible. A review queue restricted to
 * the two senior offices would have the Chief Inspector deciding
 * clarifications about faults they never recorded.
 *
 * So the rule is the one every other inspection screen uses - city-wide
 * viewers, the district's own viewers, and the officers who conducted the
 * visit - and it is the same rule in InspectionPhotoController and in
 * OwnerInvitation::readableBy(), which holds it once for every screen in
 * this module - a policy for viewing an inspection does not exist on this
 * platform yet, and inventing one here would be a wider change than this.
 *
 * WHAT A DECISION HERE IS, AND WHAT IT IS NOT.
 *
 * Accepting a response does not make the premises compliant. Rejecting
 * one does not make it worse. A decision here is an officer's finding
 * about the owner's answer - "yes, that photograph shows the guard rail
 * fitted", "no, that is a different doorway", "tell me when the tank was
 * last emptied" - and it changes nothing on the inspection.
 *
 * Where the owner's answer means the official finding should change,
 * the officer changes it on the inspection, through the inspection
 * workflow, where the change carries a reason and a signature and reaches
 * the report. This screen links them there and does not do it for them.
 * That is not an omission: a screen that could flip a compliance status
 * from a premises owner's claim would be a screen where a business's
 * assertion and the City's finding had become the same thing.
 */
class OwnerResponseReviewController extends Controller
{
    public function __construct(
        private OwnerFindings $findings,
        private OwnerSelfAssessment $assessment,
    ) {
    }

    /** Everything that came back, beside what was asked. */
    public function show(OwnerInvitation $invitation, Request $request)
    {
        $this->authorizeReview($invitation, $request->user());

        $invitation->load([
            'entity', 'inspection.entity', 'inspection.inspector', 'createdBy', 'revokedBy',
            'extensionDecidedBy', 'responses.item', 'responses.decidedBy',
            'inspection.answers', 'inspection.template.sections.items',
            'inspection.faults.fault', 'events.actor',
        ]);

        return view('owner.review', [
            'invitation' => $invitation,
            'inspection' => $invitation->inspection,
            'checklist'  => $this->findings->checklist($invitation->inspection),
            'faults'     => $this->findings->faults($invitation->inspection),
            'answers'    => $this->findings->responsesByKey($invitation),
            'overall'    => $this->findings->overall($invitation),
            'progress'   => $this->findings->progress($invitation),
            /* What the business made of itself, beside what the City made
               of it. The comparison is the point of the screen: an owner
               self-assessing at 97% against an inspection that scored 62%
               has made a claim an inspector can go and test. */
            'assessment' => $this->assessment->for($invitation),
            /* Whether this reader may also act on the invitation itself -
               withdraw it, answer a request for more time. An inspector
               who may read the responses does not necessarily hold that. */
            'mayManage'  => $request->user()->can('owner.invite')
                            && $invitation->readableBy($request->user()),
            /* Only what the owner actually answered is awaiting a
               decision. A seventy-item checklist would otherwise report
               seventy outstanding the moment it was submitted, most of
               them requirements the owner marked compliant and nobody
               needs to rule on one by one. */
            'undecided'  => $invitation->responses
                                ->where('subject_type', '!=', OwnerResponse::SUBJECT_OVERALL)
                                ->filter(fn ($r) => $r->decision === null
                                    && ($r->status !== null || $r->compliance !== null))
                                ->count(),
        ]);
    }

    /**
     * Decide one response.
     *
     * One at a time rather than a single form for all of them. An officer
     * deciding nine findings is making nine judgements, and a screen that
     * accepts them in a batch invites the one press that accepts all nine
     * without reading the ninth.
     *
     * A rejection or a request for clarification takes a note. An owner
     * who is told "rejected" and nothing else has been told nothing, and
     * will ring the Unit to ask - which is a worse use of everybody's time
     * than the sentence the officer did not write.
     */
    public function decide(OwnerInvitation $invitation, OwnerResponse $response, Request $request)
    {
        $officer = $request->user();

        $this->authorizeReview($invitation, $officer);

        /* The response has to belong to the invitation in the address.
           Without this, any response on the platform could be decided
           through an invitation the officer happens to be allowed to
           read. */
        abort_unless(
            (int) $response->owner_invitation_id === (int) $invitation->id, 404
        );

        abort_unless($invitation->isSubmitted(), 422,
            'This response has not been submitted yet. An owner may still be working on it, '
            . 'and deciding a draft would be deciding something they have not said.');

        $data = $request->validate([
            'decision' => ['required', Rule::in(array_keys(OwnerResponse::DECISIONS))],
            'note'     => ['nullable', 'string', 'max:2000',
                           Rule::requiredIf(fn () => in_array(
                               $request->input('decision'),
                               [OwnerResponse::REJECTED, OwnerResponse::CLARIFY],
                               true
                           ))],
        ], [
            'note.required' => 'Say why. The owner is told what you decided, and a decision '
                             . 'with no reason is one they can only answer by telephoning '
                             . 'the Unit.',
        ]);

        DB::transaction(function () use ($invitation, $response, $data, $officer) {
            $response->recordDecision($data['decision'], $data['note'] ?? null, $officer);

            $invitation->record(
                OwnerInvitationEvent::RESPONSE_DECIDED,
                OwnerInvitationEvent::OFFICER,
                $officer,
                [
                    'response' => $response->id,
                    'subject'  => $response->subject_type . ':' . $response->subject_id,
                    'decision' => $data['decision'],
                    'note'     => $data['note'] ?? null,
                ],
            );
        });

        return back()->with('status', 'Recorded as '
            . strtolower((string) $response->fresh()->decisionLabel())
            . '. This does not change the inspection — if the finding itself should change, '
            . 'make that change on the inspection.');
    }

    /* ==============================================================
       Who may read and decide
       ============================================================== */

    /**
     * The rule as stated in the class docblock, asked where it lives.
     *
     * OwnerInvitation::readableBy() holds it, beside the query form the
     * listing narrows by, so this screen and that list cannot come to
     * disagree about who may look.
     */
    private function authorizeReview(OwnerInvitation $invitation, ?User $officer): void
    {
        abort_if($officer === null, 403);
        abort_if($invitation->inspection === null, 404);

        abort_unless($invitation->readableBy($officer), 403,
            'You may only review owner responses on inspections in your district, '
            . 'or on inspections you carried out.');
    }
}
