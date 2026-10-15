<?php

namespace App\Policies;

use App\Models\Document;
use App\Models\User;

/**
 * The single place that decides who may act on a document.
 *
 * Every check combines three questions:
 *   1. Is this transition legal from the document's current status?
 *   2. Does the user hold the permission that transition requires?
 *   3. Does the user's district cover the document's district?
 *
 * All three must pass. In the current live platform these questions
 * are scattered across many files and answered inconsistently, which
 * is how a Director came to outrank the Chief Inspector.
 */
class DocumentPolicy
{
    /**
     * Who may read a document - not act on it, just open it.
     *
     * inspection.view.district (Director and above) already sees
     * everything in its reach. Below that, inspection.view.own is
     * read as the Archive list already reads it: any active officer
     * covering the document's own district, not literally only its
     * creator. A colleague who conducted the same inspection, or who
     * simply works the same district desk, could already find this
     * letter listed in the Archive - denying them the letter itself
     * once they opened it was a second, stricter rule the Archive's
     * own listing never applied, and the gap between the two was the
     * only thing either of them had to show for it.
     */
    public function view(User $user, Document $document): bool
    {
        if (! $user->is_active) {
            return false;
        }
        if ($user->can('inspection.view.all')) {
            return true;
        }
        if (! $user->coversDistrict($document->district_id)) {
            return false;
        }
        return $user->can('inspection.view.district') || $user->can('inspection.view.own');
    }

    /**
     * Who may change a document while it is still editable.
     *
     * Everyone who carried out the inspection, not only whoever happened to
     * open the report first. The team attended together and the report speaks
     * for all of them, so one officer being locked out of a document their
     * own name will be signed on - because a colleague clicked "Draft Report"
     * before they did - is an accident of order, not a rule about authority.
     *
     * The creator is kept as well, for documents that belong to no inspection
     * at all.
     */
    public function update(User $user, Document $document): bool
    {
        if (! $document->isEditable()
            || ! $user->can('document.edit')
            || ! $user->coversDistrict($document->district_id)) {
            return false;
        }

        return $document->created_by === $user->id
            || (bool) $document->inspection?->conductedBy($user);
    }

    /**
     * The core check. Legal transition + required permission + district scope.
     */
    public function transition(User $user, Document $document, string $toStatus): bool
    {
        if (! $user->is_active || ($document->isFrozen() && $toStatus !== Document::ISSUED)) {
            return false;
        }

        $permission = $document->permissionFor($toStatus);
        if ($permission === null) {
            return false;   // not a legal move from here
        }

        $held = $user->can($permission)
            || $this->mayApproveThisClosure($user, $document, $permission);

        return $held && $user->coversDistrict($document->district_id);
    }

    /**
     * The Mayors' narrow approval.
     *
     * Closing a premises is a decision the city carries politically, so the
     * Lord Mayor and the Vice Mayor sign off a closure notice themselves.
     * It buys them nothing anywhere else: the permission is additive and
     * reaches only the approval step of a closure letter, which is why it
     * is checked here rather than widening document.approve.
     */
    private function mayApproveThisClosure(User $user, Document $document, string $permission): bool
    {
        if ($permission !== 'document.approve' || ! $document->isClosureLetter()) {
            return false;
        }

        /* Which closure, and whose signature it takes. Shutting a business
           permanently and shutting it for a season are not the same decision,
           and one permission covering both let either Mayor sign either
           letter. The two are now distinct, so the signature on a permanent
           closure is the Lord Mayor's and nobody else's. */
        return $user->can($document->closureApprovalPermission());
    }

    public function submit(User $user, Document $document): bool
    {
        return $this->transition($user, $document, Document::PENDING_DIRECTOR);
    }

    public function verifyAsDirector(User $user, Document $document): bool
    {
        return $this->transition($user, $document, Document::PENDING_SENIOR);
    }

    public function verifyAsSenior(User $user, Document $document): bool
    {
        return $this->transition($user, $document, Document::PENDING_CHIEF);
    }

    public function approve(User $user, Document $document): bool
    {
        return $this->transition($user, $document, Document::APPROVED);
    }

    public function issue(User $user, Document $document): bool
    {
        return $this->transition($user, $document, Document::ISSUED);
    }

    public function returnForRevision(User $user, Document $document): bool
    {
        return $this->transition($user, $document, Document::RETURNED);
    }

    /** Nothing is ever hard deleted. Archiving requires explicit permission. */
    public function delete(User $user, Document $document): bool
    {
        return false;
    }
}
