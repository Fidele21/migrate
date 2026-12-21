<?php

namespace App\Http\Middleware;

use App\Models\OwnerInvitation;
use App\Models\OwnerInvitationEvent;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards every portal screen that shows or takes anything.
 *
 * The owner's half of this module has no authentication in the ordinary
 * sense - there is no account, no guard, no user. What stands in its place
 * is this: a token that resolves to exactly one invitation, and a session
 * that says the registered address proved itself with a code.
 *
 * Four things it insists on, and each is here because leaving it to the
 * controllers would mean leaving it to whichever controller was written
 * last.
 *
 *   THE INVITATION IS RE-READ ON EVERY REQUEST. Not cached in the
 *   session, not trusted from the last one. An officer who revokes an
 *   invitation expects it to stop working now, while the holder has the
 *   page open - not at their next sign-in, because there is no next sign-
 *   in. Expiry is the same: the clock is asked every time.
 *
 *   THE SESSION IS BOUND TO THE TOKEN, NOT JUST TO THE INVITATION. The
 *   session holds a fingerprint of the token it was opened with. So a
 *   session verified against one invitation cannot be carried to another
 *   by changing the URL, and - the subtler case - a session cannot
 *   outlive a re-issued invitation whose old token has been replaced.
 *
 *   ONE INVITATION AT A TIME. Verifying against a second link drops the
 *   first. "Single-purpose access" is the requirement, and the cheapest
 *   way to honour it is for the session to have exactly one slot: there
 *   is then no set of credentials to confuse, and no way for a request to
 *   be authorised by the wrong one of two.
 *
 *   THE SESSION EXPIRES ON ITS OWN CLOCK. Independently of the
 *   application's session lifetime, which is set for officers at their
 *   desks. A portal verified at eleven in the morning should not still be
 *   open on a shared computer in the evening.
 *
 * A refusal here is recorded against the invitation - see
 * OwnerInvitationEvent::ACCESS_REFUSED. A trail that keeps only what
 * succeeded cannot show that somebody was trying.
 */
class VerifiedPremisesOwner
{
    /** The session's one slot. */
    public const SESSION_KEY = 'owner_portal';

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->route('token');

        $invitation = OwnerInvitation::byToken($token);

        /* A token that names nothing and a token that names something
           private must be indistinguishable. Same status, same page, no
           hint either way. */
        if (! $invitation) {
            abort(404);
        }

        /* Revoked or wholly expired: nothing to show, not even read-only.
           The owner is sent to the landing screen, which states which of
           the two it was and what to do about it - the one place where
           explaining is better than a blank 404, because by this point
           the holder has already proved the link was real. */
        if (! $invitation->mayBeRead()) {
            $invitation->record(OwnerInvitationEvent::ACCESS_REFUSED, OwnerInvitationEvent::OWNER,
                null, ['reason' => $invitation->isRevoked() ? 'revoked' : 'expired']);

            return redirect()->route('owner.portal.open', ['token' => $token]);
        }

        if (! $this->sessionProves($request, $invitation, $token)) {
            $invitation->record(OwnerInvitationEvent::ACCESS_REFUSED, OwnerInvitationEvent::OWNER,
                null, ['reason' => 'not verified']);

            return redirect()->route('owner.portal.open', ['token' => $token])
                ->with('status', 'Please confirm your email address again to continue.');
        }

        /* Handed on so no controller resolves the token a second time.
           Two lookups of the same credential in one request is two places
           for the rules to differ. */
        $request->attributes->set('ownerInvitation', $invitation);

        return $next($request);
    }

    /**
     * Does this session prove the registered address answered?
     *
     * Every clause has to hold. Written as separate checks rather than one
     * expression because each of them is a different attack and a reader
     * should be able to see which is which.
     */
    private function sessionProves(Request $request, OwnerInvitation $invitation, string $token): bool
    {
        $slot = $request->session()->get(self::SESSION_KEY);

        if (! is_array($slot)) {
            return false;
        }

        /* The session was opened for this invitation. */
        if ((int) ($slot['invitation'] ?? 0) !== (int) $invitation->id) {
            return false;
        }

        /* ...and with this token. A re-issued invitation has a new hash,
           so a session held against the old one stops working - which is
           what re-issuing is for. hash_equals because this compares a
           stored secret's digest against one derived from the request. */
        if (! hash_equals(
            (string) ($slot['token'] ?? ''),
            OwnerInvitation::hashToken($token)
        )) {
            return false;
        }

        /* ...and recently enough. Carbon's clock rather than PHP's time(),
           so this honours a frozen or travelled clock the way every other
           deadline on the platform does - a guard that reads the system
           clock directly is a guard no test can advance past. */
        $minutes = (int) config('owner_portal.otp.session_minutes', 120);
        $at      = (int) ($slot['at'] ?? 0);

        if ($at <= 0 || $at + ($minutes * 60) < now()->getTimestamp()) {
            return false;
        }

        /* ...and the invitation still agrees that this address was
           verified. An officer has no reason to clear verified_at today,
           but a session that would survive it being cleared is a session
           authorised by nothing but itself. */
        return $invitation->verified_at !== null;
    }

    /**
     * Open the session's slot for an invitation whose code has just been
     * checked.
     *
     * Called by the controller after a successful verification, and the
     * only thing anywhere that writes this key. The session id is
     * regenerated by the caller immediately before: a session that was
     * handed to the visitor before they proved anything must not be the
     * one that now proves it.
     */
    public static function remember(Request $request, OwnerInvitation $invitation, string $token): void
    {
        $request->session()->put(self::SESSION_KEY, [
            'invitation' => $invitation->id,
            'token'      => OwnerInvitation::hashToken($token),
            'at'         => now()->getTimestamp(),
        ]);
    }

    /** Close it - on submission, or when the owner says they are done. */
    public static function forget(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }
}
