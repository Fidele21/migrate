<?php

namespace App\Http\Controllers;

use App\Models\OwnerEvidence;
use App\Models\OwnerInvitation;
use App\Models\OwnerInvitationEvent;
use App\Models\OwnerResponse;
use App\Models\User;
use App\Services\OwnerEvidenceStore;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The files a premises owner attaches, and reading them back.
 *
 * Two audiences with nothing in common, and the thing worth noticing here
 * is that they do not share an endpoint.
 *
 *   The OWNER, who has no account, is authorised by an invitation token
 *   and a verified session, and may see only their own files.
 *
 *   An OFFICER, who signs in, is authorised by permission and district,
 *   and may see the files on any inspection they can read.
 *
 * It would be tidier to serve both from one route that worked out which
 * kind of caller it had. It would also be the single most dangerous
 * function in this module: one method holding two authorisation models,
 * where a change to either has to be reasoned about against the other, and
 * where "no signed-in user" has to mean "fall through to the token check"
 * rather than "refuse". So there are two, each with one rule, and neither
 * can be reached by the other's caller.
 *
 * NOTHING IS SERVED INLINE. Every file goes out as an attachment with
 * X-Content-Type-Options: nosniff. An image could safely be shown in a
 * page and a PDF could not - a PDF is a scriptable document, and these
 * arrive from outside the building - so rather than deciding per type, the
 * rule is one line and has no exception to get wrong. The review screen
 * shows thumbnails of nothing; an officer opens the file.
 */
class OwnerEvidenceController extends Controller
{
    public function __construct(private OwnerEvidenceStore $store)
    {
    }

    /* ==============================================================
       The owner's side
       ============================================================== */

    /**
     * Attach a photograph or a document.
     *
     * The finding it belongs to arrives as a key the form built, never as
     * a database id, and is resolved against this invitation's own
     * findings once the file has been accepted - see attachToFinding().
     */
    public function upload(Request $request)
    {
        $invitation = $this->ownerInvitation($request);

        abort_unless($invitation->mayAcceptWork(), 403,
            $invitation->closedReason() ?? 'This invitation can no longer be used.');

        $request->validate([
            /* The real checks are in OwnerEvidenceStore, which reads the
               bytes. This is the cheap gate in front of them: a file must
               be present, and must not be so large that validating it is
               itself the attack. */
            'file'        => ['required', 'file',
                              'max:' . (int) config('owner_portal.uploads.max_file_kb', 8192)],
            'response_key' => ['nullable', 'string', 'max:40'],
            'caption'     => ['nullable', 'string', 'max:200'],
        ], [
            'file.max' => 'That file is larger than this form accepts.',
        ]);

        try {
            /* The file is taken first; the finding's row is attached
               afterwards, in attachToFinding() below. Resolving the row
               before the file has been accepted - which reads more
               naturally - would leave an empty response row behind every
               refused upload, one per finding somebody tries, each then
               needing to be cleaned up by a later draft save. Nothing is
               created for a file we are not keeping. */
            $evidence = $this->store->store(
                invitation: $invitation,
                file:       $request->file('file'),
                caption:    $request->input('caption'),
            );
        } catch (RuntimeException $e) {
            /* A refusal the owner can act on - the wrong kind of file, too
               many already, contents that do not match the name. Recorded
               as well as shown: a run of refusals on one invitation is
               worth an officer being able to see. */
            $invitation->record(
                OwnerInvitationEvent::ACCESS_REFUSED,
                OwnerInvitationEvent::OWNER,
                null,
                ['reason' => 'upload refused', 'detail' => $e->getMessage()],
            );

            return back()->withErrors(['file' => $e->getMessage()]);
        }

        $this->attachToFinding($invitation, $evidence, $request->input('response_key'));

        $invitation->record(
            OwnerInvitationEvent::EVIDENCE_UPLOADED,
            OwnerInvitationEvent::OWNER,
            null,
            [
                'evidence' => $evidence->id,
                'name'     => $evidence->original_name,
                'bytes'    => $evidence->size_bytes,
                'sha256'   => $evidence->sha256,
                'verdict'  => $evidence->scan_verdict,
            ],
        );

        return back()->with('status', 'Attached. It will be sent with your response.');
    }

    /**
     * The owner opening a file they attached.
     *
     * The signature order is not cosmetic. These routes sit under a
     * /{token}/ prefix, and a controller method receives its route
     * parameters positionally, in the order the URI declares them, with
     * injected classes spliced in by reflection position. A method
     * declared (Request, OwnerEvidence) therefore receives the token
     * string where the model should be - silently, as a TypeError at the
     * boundary rather than anywhere informative. So the route's own
     * parameters come first, in the URI's order, and Request last.
     */
    public function download(string $token, OwnerEvidence $evidence, Request $request): StreamedResponse
    {
        $invitation = $this->ownerInvitation($request);

        /* The file has to belong to this invitation. Without this, any
           file on the platform could be fetched through an invitation the
           visitor legitimately holds - which is the whole of IDOR in one
           missing line. */
        abort_unless((int) $evidence->owner_invitation_id === (int) $invitation->id, 404);

        return $this->send($evidence);
    }

    /**
     * Remove one before submitting.
     *
     * Only while the invitation still accepts work. An owner cannot
     * withdraw evidence after submitting it: what was sent to the City is
     * what the City read, and a response that can be quietly edited
     * afterwards is not a submission.
     */
    public function remove(string $token, OwnerEvidence $evidence, Request $request)
    {
        $invitation = $this->ownerInvitation($request);

        abort_unless((int) $evidence->owner_invitation_id === (int) $invitation->id, 404);

        abort_unless($invitation->mayAcceptWork(), 403,
            'Evidence cannot be removed once your response has been submitted or the '
            . 'period has closed.');

        $invitation->record(
            OwnerInvitationEvent::EVIDENCE_REMOVED,
            OwnerInvitationEvent::OWNER,
            null,
            ['evidence' => $evidence->id, 'name' => $evidence->original_name,
             'sha256' => $evidence->sha256],
        );

        /* The audit line is written first, deliberately. The row is about
           to be gone and with it everything that identified the file; a
           deletion recorded after the fact is a deletion that is not
           recorded at all if the write fails. */
        $evidence->delete();

        return back()->with('status', 'Removed.');
    }

    /* ==============================================================
       The officer's side
       ============================================================== */

    /**
     * An officer opening a file an owner sent.
     *
     * Recorded. Unusually - this platform does not log every read - but
     * owner evidence is material a business handed the City in a dispute,
     * and "who in the Unit opened our photographs" is a question somebody
     * is entitled to an answer to.
     */
    public function show(OwnerInvitation $invitation, OwnerEvidence $evidence, Request $request): StreamedResponse
    {
        abort_unless((int) $evidence->owner_invitation_id === (int) $invitation->id, 404);

        /* The same rule the review screen and the listing use, asked
           where it is stated - see OwnerInvitation::readableBy(). */
        abort_unless($invitation->readableBy($request->user()), 403,
            'You may only open evidence from inspections in your district, or from '
            . 'inspections you carried out.');

        $invitation->record(
            OwnerInvitationEvent::EVIDENCE_READ,
            OwnerInvitationEvent::OFFICER,
            $request->user(),
            ['evidence' => $evidence->id, 'name' => $evidence->original_name],
        );

        return $this->send($evidence);
    }

    /* ==============================================================
       Shared ground
       ============================================================== */

    /**
     * Send the bytes.
     *
     * Streamed rather than read into memory - a response with ten
     * photographs is a great deal of memory to hold for something that is
     * about to be written to a socket - and always as an attachment. See
     * the class docblock on why there is no inline case.
     */
    private function send(OwnerEvidence $evidence): StreamedResponse
    {
        abort_unless($evidence->exists(), 404, 'That file is no longer on the server.');

        return Storage::disk($evidence->disk)->download(
            $evidence->path,
            $evidence->original_name ?: basename($evidence->path),
            [
                'Content-Type' => $evidence->mime,

                /* The browser must not reconsider what this is. A file
                   from outside the building, served from a City domain,
                   is exactly the case content sniffing was a mistake
                   for. */
                'X-Content-Type-Options' => 'nosniff',

                /* Cached by the reader's own browser and by nothing in
                   between. A shared cache holding a business's evidence
                   would undo the point of serving it privately. */
                'Cache-Control' => 'private, max-age=0, no-store',
            ]
        );
    }

    /**
     * Hang an accepted file off the finding the form named.
     *
     * The key is "answer:41" or "fault:7" as the form built it, never a
     * database id, and it is resolved against this invitation's own
     * findings - so no id from the request reaches a lookup. A key naming
     * anything else resolves to nothing and the file stays attached to the
     * response as a whole, which is the harmless outcome and needs no
     * message: an honest owner's form cannot have produced it.
     */
    private function attachToFinding(
        OwnerInvitation $invitation,
        OwnerEvidence $evidence,
        ?string $key,
    ): void {
        if (! $key || ! str_contains($key, ':')) {
            return;
        }

        [$type, $id] = explode(':', $key, 2);

        if (! in_array($type, [OwnerResponse::SUBJECT_ANSWER, OwnerResponse::SUBJECT_FAULT], true)
            || ! ctype_digit($id)) {
            return;
        }

        /* The key has to name a finding this invitation was actually
           issued about. Checked against OwnerFindings - the same list the
           portal rendered - rather than taken on trust, so a file cannot
           be filed against a finding on somebody else's inspection even
           though it would only ever be visible to this owner. */
        $belongs = app(\App\Services\OwnerFindings::class)
            ->forInspection($invitation->inspection)
            ->contains(fn ($finding) => $finding['subject_type'] === $type
                && (int) $finding['subject_id'] === (int) $id);

        if (! $belongs) {
            return;
        }

        /* firstOrCreate, because an owner may attach a photograph before
           typing anything: the row has to exist for the file to hang off
           it. It carries no claim and no explanation, and the draft save
           knows not to delete such a row while a file is attached to it -
           see OwnerPortalController::writeResponses(). */
        $response = $invitation->responses()->firstOrCreate(
            ['subject_type' => $type, 'subject_id' => (int) $id],
            ['inspection_id' => $invitation->inspection_id],
        );

        $evidence->forceFill(['owner_response_id' => $response->id])->save();
    }

    private function ownerInvitation(Request $request): OwnerInvitation
    {
        $invitation = $request->attributes->get('ownerInvitation');

        abort_unless($invitation instanceof OwnerInvitation, 500,
            'The owner portal was reached without its guard.');

        return $invitation;
    }
}
