<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A report or enforcement letter moving through the CoK approval chain.
 *
 *   DRAFT
 *     -> PENDING_DIRECTOR   inspector completes and signs
 *     -> PENDING_SENIOR     director of the district verifies and signs
 *     -> PENDING_CHIEF      senior inspector verifies
 *     -> APPROVED           chief inspector approves and signs; frozen
 *     -> ISSUED             served on the owner
 *
 * Any reviewer may RETURN a document, which sends it back to the
 * drafting inspector with a mandatory written reason.
 */
class Document extends Model
{
    use SoftDeletes;

    public const DRAFT            = 'draft';
    public const PENDING_DIRECTOR = 'pending_director';
    public const PENDING_SENIOR   = 'pending_senior';
    public const PENDING_CHIEF    = 'pending_chief';
    public const RETURNED         = 'returned';
    public const APPROVED         = 'approved';
    public const ISSUED           = 'issued';
    public const CANCELLED        = 'cancelled';

    /**
     * Letter types that shut a premises, defined in config/letters.php.
     *
     * Held here because who may approve one is a rule about authority, not
     * about wording: closing a business is the Mayor's call, so the two
     * types have to be nameable from the policy.
     */
    public const CLOSURE_LETTERS = ['closure_permanent', 'closure_temporary'];

    /** Does this letter order a premises closed, permanently or temporarily? */
    public function isClosureLetter(): bool
    {
        return $this->type === 'letter'
            && in_array($this->letter_type, self::CLOSURE_LETTERS, true);
    }

    /**
     * Whose signature this closure takes.
     *
     * Shutting a business permanently and shutting it for a season are not
     * the same decision. One permission covering both let either Mayor sign
     * either letter; a permanent closure is the Lord Mayor's and a temporary
     * one the Vice Mayor's.
     */
    public function closureApprovalPermission(): string
    {
        return $this->letter_type === 'closure_permanent'
            ? 'document.approve.closure.permanent'
            : 'document.approve.closure.temporary';
    }

    protected $fillable = [
        'type', 'version', 'supersedes_id', 'inspection_id', 'status',
        'current_holder_id', 'district_id', 'reference_number',
        'title', 'body_html', 'created_by',
        'letter_type', 'subject', 'salutation', 'deadline_days', 'deadline_date','prior_reference', 'prior_date', 'reply_date', 'serial',
        /* The fine in words, which the officer writes. See the migration
           that records it, and LetterTemplateController::fields(). */
        'fine_amount_words',
        'content_html', 'letter_body', 'is_manual', 'imported_from', 'case_reference', 'signature_stage', 'signatures_opened_at', 'sealed_at', 'sealed_hash',
        /* A report sent back off the signing chain to be corrected. See
           ::returnableBy() and ReportSignatureController::returnForCorrection(). */
        'returned_at', 'returned_by', 'returned_reason',
        /* The frozen artefact: the file that was signed, rather than the
           content a download would re-render. See ReportSealer. */
        'sealed_path', 'sealed_file_hash', 'sealed_bytes', 'sealed_format',
        'sealed_signature', 'sealed_algorithm', 'sealed_by', 'sealed_certificate_id',
        'verify_token',
        /* A combined report covers a period and one inspection type. */
        'period_from', 'period_to', 'subject_type_code',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at'   => 'datetime',
            'approved_at'    => 'datetime',
            'issued_at'      => 'datetime',
            'referenced_at'  => 'datetime',
            'printed_at'     => 'datetime',
            'dispatched_at'  => 'datetime',
            'edited_at'      => 'datetime',
            'deadline_date'  => 'date',
            'prior_date'     => 'date',
            'reply_date'     => 'date',
            'is_manual'      => 'boolean',
            'approved_at'  => 'datetime',
            'issued_at'    => 'datetime',
            'version'      => 'integer',
            'deadline_date' => 'date',
            'prior_date'    => 'date',
            'reply_date'    => 'date',
            'is_manual' => 'boolean',
            'edited_at' => 'datetime',
            'signatures_opened_at' => 'datetime',
            'returned_at' => 'datetime',
            'sealed_at' => 'datetime',
            /* When the letter's own file was last written. Compared
               against updated_at to decide whether a derived file is a
               stale copy of a letter since edited. See LetterFile. */
            'letter_file_at' => 'datetime',
        ];
        
    }

    /**
     * Legal transitions, and the permission each one requires.
     * A transition not listed here cannot happen.
     */
    public static function transitions(): array
    {
        return [
            self::DRAFT            => [self::PENDING_DIRECTOR => 'document.sign.inspector'],
            self::RETURNED         => [self::PENDING_DIRECTOR => 'document.sign.inspector'],
            self::PENDING_DIRECTOR => [
                self::PENDING_SENIOR => 'document.verify.district',
                self::RETURNED       => 'document.return',
            ],
            self::PENDING_SENIOR   => [
                self::PENDING_CHIEF => 'document.verify.city',
                self::RETURNED      => 'document.return',
            ],
            self::PENDING_CHIEF    => [
                self::APPROVED => 'document.approve',
                self::RETURNED => 'document.return',
            ],
            self::APPROVED         => [self::ISSUED => 'document.issue'],
            self::ISSUED           => [],
            self::CANCELLED        => [],
        ];
    }

    public function permissionFor(string $toStatus): ?string
    {
        return self::transitions()[$this->status][$toStatus] ?? null;
    }

    public function canTransitionTo(string $toStatus): bool
    {
        return $this->permissionFor($toStatus) !== null;
    }

    /** Editing is permitted only before the document enters review. */
    /**
     * May the content still be changed?
     *
     * A sealed report cannot. A signature that does not fix the content
     * is not a signature, so once the Director has signed, the only
     * remaining actions are download and transmission.
     */
    public function isEditable(): bool
    {
        if ($this->sealed_at) {
            return false;
        }

        if ($this->type === 'report') {
            return $this->signature_stage !== 'pending_signatures';
        }

        return in_array($this->status, [self::DRAFT, self::RETURNED], true);
    }

    /**
     * Is this person the reviewer the document is currently waiting on?
     *
     * Read off the transition table rather than listed again, so there is
     * one statement of who holds a document at each stage. Moving it
     * forward is what counts: returning it for revision is something any
     * reviewer may do and is not a claim to be holding it.
     *
     * The Mayors are the exception the table cannot express. A closure
     * notice awaiting signature is approved on a permission of its own -
     * permanent is the Lord Mayor's, temporary the Vice Mayor's - so that
     * is asked separately.
     */
    public function reviewerMayAct(?User $user): bool
    {
        if (! $user || ! $user->is_active || ! $this->isAwaitingReview()) {
            return false;
        }

        if (! $user->coversDistrict($this->district_id)) {
            return false;
        }

        foreach (self::transitions()[$this->status] ?? [] as $to => $permission) {
            if ($to !== self::RETURNED && $user->can($permission)) {
                return true;
            }
        }

        return $this->status === self::PENDING_CHIEF
            && $this->isClosureLetter()
            && $user->can($this->closureApprovalPermission());
    }

    /**
     * The one stage that follows this one, leaving RETURNED aside.
     *
     * transitions() lists two moves out of every review stage: forward,
     * and back for revision. Returning a letter is something any reviewer
     * may do from wherever it sits and is not part of the chain's
     * progress, so anything walking the chain wants only the other one.
     *
     * @return array{0: string, 1: string}|null  the next status and the
     *         permission it takes
     */
    public function forwardFrom(string $status): ?array
    {
        foreach (self::transitions()[$status] ?? [] as $to => $permission) {
            if ($to !== self::RETURNED) {
                return [$to, $permission];
            }
        }

        return null;
    }

    /**
     * The review stages this officer may carry the document through in
     * one act.
     *
     * Normally one: a Director verifies and the letter goes to the Senior
     * Inspector, whose stage is somebody else's. The exception is a
     * handover between the two city offices. The Senior Inspector holds
     * document.verify.city and the Chief Inspector holds
     * document.approve, and those are consecutive stages - so a Senior
     * standing in for an absent Chief holds both, and could verify a
     * letter at pending_senior and then approve it themselves on the next
     * click.
     *
     * Two clicks by one person writes two transition rows that read as
     * two independent reviews. They would not be. A letter contested
     * later would show a chain that did not happen, which is worse than
     * showing a shorter chain that did - so where one officer holds
     * consecutive stages the screen offers a single act that passes them
     * all, and the log says plainly that one person passed both.
     *
     * The letter is not left unreviewed by this: it still passed the
     * Director at pending_director. Three reviewers become two for the
     * duration of the absence, which is the honest cost of the handover.
     *
     * There is precedent for the shape. signatureOwedBy() already returns
     * STAGE_BOTH where one officer owes both the team's signature and the
     * approval, for exactly this reason - one act, said once.
     *
     * The run always stops at APPROVED. The Senior Inspector holds
     * document.issue as well, and issuing a letter is the registry's own
     * act of sending it to a premises owner; it must never be swept up in
     * an approval.
     *
     * @return string[]  statuses in the order they would be passed, empty
     *                   where this officer may not move it at all
     */
    public function reviewPathFor(?User $user): array
    {
        if (! $user || ! $user->is_active || ! $this->isAwaitingReview()) {
            return [];
        }

        if (! $user->coversDistrict($this->district_id)) {
            return [];
        }

        $path   = [];
        $status = $this->status;

        while ($status !== self::APPROVED) {
            [$to, $permission] = $this->forwardFrom($status) ?? [null, null];

            if ($to === null) {
                break;
            }

            /* The Mayors' narrow approval, the one thing the transition
               table cannot express. Asked the same way DocumentPolicy
               asks it, so the walk and the policy cannot disagree about
               who may approve a closure notice. */
            $held = $user->can($permission)
                || ($permission === 'document.approve'
                    && $this->isClosureLetter()
                    && $user->can($this->closureApprovalPermission()));

            if (! $held) {
                break;
            }

            $path[]  = $to;
            $status  = $to;
        }

        return $path;
    }

    /**
     * Is this officer about to pass more than one stage at once?
     *
     * Asked by the review screen, so the button says what it will do and
     * the officer is told that both stages are theirs to pass rather than
     * finding out by watching the letter jump.
     */
    public function collapsesStagesFor(?User $user): bool
    {
        return count($this->reviewPathFor($user)) > 1;
    }

    /**
     * May this person change the wording as it stands today?
     *
     * A letter used to be editable by its drafter and by nobody else, and
     * only while it was a draft or had been returned. So a Director who
     * found a wrong deadline had one move available: send the whole letter
     * back down the chain, wait for the inspector to retype one line, and
     * wait for it to climb again - for a correction they were about to
     * sign off anyway.
     *
     * The reviewer holding it may now correct it where it stands. They
     * may still return it, and should where the fault is the inspector's
     * to answer for; this is for the small corrections that do not need a
     * journey. Every edit is the same single body the screen, the review
     * and the export all read, so there is no version to reconcile.
     *
     * Approved and issued letters are not covered: a signature that does
     * not fix the content is not a signature.
     */
    public function mayBeEditedBy(?User $user): bool
    {
        if (! $user || $this->sealed_at || $this->isFrozen()) {
            return false;
        }

        return $this->reviewerMayAct($user);
    }

    /** Approved and issued documents are frozen for legal reasons. */
    public function isFrozen(): bool
    {
        return in_array($this->status, [self::APPROVED, self::ISSUED], true);
    }

    public function isAwaitingReview(): bool
    {
        return in_array($this->status, [
            self::PENDING_DIRECTOR, self::PENDING_SENIOR, self::PENDING_CHIEF,
        ], true);
    }

    /** SHA-256 of the content, used to make signatures tamper-evident. */
    public function computeHash(): string
    {
        return hash('sha256', $this->title . '|' . $this->body_html);
    }

    public function inspection(): BelongsTo   { return $this->belongsTo(Inspection::class); }

    /** Who closed the report, and the certificate the file was signed with. */
    public function sealer(): BelongsTo { return $this->belongsTo(User::class, 'sealed_by'); }

    /**
     * Who supplied this letter's file, where it was imported rather than
     * drafted from the approved form.
     *
     * An import puts the officer's own wording in place of the unit's, so
     * the reviewers are shown whose wording they are reading. See
     * App\Services\LetterFile.
     */
    public function importer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'letter_imported_by');
    }

    public function sealedCertificate(): BelongsTo
    {
        return $this->belongsTo(UserCertificate::class, 'sealed_certificate_id');
    }

    /** Is there a frozen file behind this report, and not merely a date? */
    public function isSealedToFile(): bool
    {
        return $this->sealed_path !== null && $this->sealed_file_hash !== null;
    }

    /**
     * How to serve the sealed file, according to what it actually is.
     *
     * Reports sealed before the artefact became a PDF hold Word-flavoured
     * HTML, and those files cannot be re-made - the moment of signing is
     * past. Serving one as application/pdf hands a browser's PDF viewer a
     * page of HTML, which fails with a dialog that says only "something went
     * wrong". So the stored format decides, and nothing assumes.
     *
     * @return array{mime: string, extension: string}
     */
    public function sealedMedia(): array
    {
        return $this->sealed_format === 'pdf'
            ? ['mime' => 'application/pdf', 'extension' => 'pdf']
            : ['mime' => 'application/msword; charset=UTF-8', 'extension' => 'doc'];
    }

    /**
     * The scanned, signed copy the Secretary uploaded - the signed-by-hand
     * counterpart to approving on screen, see LetterWorkflowController.
     *
     * Written to the private disk now, served only through the policy
     * every other route to a letter already asks. It used to sit on the
     * public disk and be linked straight off it, so a scan - a signed
     * letter naming a business and what it was told to do - was readable
     * by anyone holding the address, signed in or not. A scan uploaded
     * before that change is still on the public disk until
     * `letters:privatise-scans` moves it; both are read so nothing stops
     * opening because of where it happens to be.
     */
    public function scanDisk(): ?string
    {
        return \App\Services\StoredImage::diskNameFor($this->scan_path);
    }

    public function hasScan(): bool
    {
        return $this->scanDisk() !== null;
    }

    public function district(): BelongsTo    { return $this->belongsTo(District::class); }
    public function creator(): BelongsTo     { return $this->belongsTo(User::class, 'created_by'); }
    public function holder(): BelongsTo      { return $this->belongsTo(User::class, 'current_holder_id'); }
    public function supersedes(): BelongsTo  { return $this->belongsTo(Document::class, 'supersedes_id'); }

    /** Who sent this report back to be corrected, where one did. */
    public function returnedBy(): BelongsTo { return $this->belongsTo(User::class, 'returned_by'); }

    public function transitionLog(): HasMany
    {
        return $this->hasMany(DocumentTransition::class)->orderBy('created_at');
    }

    /**
     * The signatures that stand on this document.
     *
     * Only the live ones. A report sent back for correction has its
     * signatures voided - they covered content that no longer exists,
     * and a signature that does not fix the content is not a signature
     * - so every question asked through here reads a returned report as
     * unsigned: who still owes one, how far the chain has got, whether
     * the team has finished. That is the whole of what returning a
     * report does to the chain, stated once.
     *
     * ::allSignatures() is the record, including what was set aside.
     * Use it wherever the question is "has anybody ever signed this",
     * which is the question deletion asks.
     */
    public function signatures(): HasMany
    {
        return $this->hasMany(DocumentSignature::class)
            ->whereNull('voided_at')
            ->orderBy('signed_at');
    }

    /** Every signature ever given here, voided ones included. */
    public function allSignatures(): HasMany
    {
        return $this->hasMany(DocumentSignature::class)->orderBy('signed_at');
    }

    /* --------------------------------------------------------------
       The registry's stages

       One definition, because there were two and they disagreed. The
       registry desk read the steps in the order the work happens -
       print, then reference, then scan, then dispatch - and the
       Secretary's dashboard read them in an older order where the
       reference came before the printing. So a letter printed but not
       yet referenced was counted twice on the dashboard, once as
       "awaiting reference" and again as "awaiting scan", and the two
       screens gave different totals for the same queue.

       Held on the model rather than on either controller: the stage a
       letter stands at is a fact about the letter.
       -------------------------------------------------------------- */

    /** The stages, in the order a letter passes through them. */
    public const REGISTRY_STAGES = [
        'print'     => 'To print',
        'reference' => 'Awaiting reference',
        'scan'      => 'Awaiting signed copy',
        'dispatch'  => 'Ready to dispatch',
        'issued'    => 'Issued',
    ];

    /**
     * The correspondence the registry handles at all.
     *
     * appeal_response is kept a distinct type from 'letter' so it never
     * confuses Fine::letter()/Inspection::activeLetter() (see
     * FineAppeal), but it goes through the same registry as any other
     * letter.
     */
    public function scopeInTheRegistry($query)
    {
        return $query->whereIn('type', ['letter', 'appeal_response'])
            ->whereIn('status', [self::APPROVED, self::ISSUED]);
    }

    /**
     * Narrow to the letters standing at one stage.
     *
     * The five are mutually exclusive, because each step gates the next:
     * nothing carries a reference before it is printed, and nothing is
     * scanned before it carries a reference. So a letter is at exactly
     * one stage at any moment, which is what lets a screen show them
     * separately without a letter falling between two or appearing in
     * both.
     *
     * Written against the columns rather than filtered in PHP after the
     * fact, so a screen can count a stage without loading it. The
     * blank-string arms matter for letters recorded before these columns
     * were consistently nulled - the version of this that filtered in
     * PHP used blank(), and dropping to whereNull() alone would strand
     * those rows at a stage they had already left.
     */
    public function scopeAtRegistryStage($query, string $stage)
    {
        /* printed_at and dispatched_at are TIMESTAMP columns, not
           strings - the one thing they can never honestly hold is '',
           only NULL or a real moment. MySQL 8 runs STRICT_TRANS_TABLES
           by default, under which comparing a TIMESTAMP column to ''
           is invalid: the CLI refuses it outright (error 1525,
           "Incorrect TIMESTAMP value"), and the very same comparison
           run as a prepared statement through PDO does not error - it
           just never matches, silently, so printed_at != '' excluded
           every letter that had in fact been printed from the
           "Awaiting reference" count in production, while a lookup by
           id still found them. Dropping the '' arm for these two
           columns is not a style choice; whereNull() is the only test
           a TIMESTAMP column can correctly answer. */
        $temporal = ['printed_at', 'dispatched_at'];

        $blank = fn (string $column) => fn ($q) => in_array($column, $temporal, true)
            ? $q->whereNull($column)
            : $q->whereNull($column)->orWhere($column, '');

        $filled = fn ($q, string $column) => in_array($column, $temporal, true)
            ? $q->whereNotNull($column)
            : $q->whereNotNull($column)->where($column, '!=', '');

        /* A letter the record already calls issued has left the registry,
           whatever the four columns above say, so the four earlier stages
           exclude it - otherwise one letter stands at two stages and is
           counted twice.

           The orWhereNull arm keeps a row carrying no status at all
           inside the pipeline rather than dropping it out of every
           stage: in SQL, `status != 'issued'` is NULL for a NULL status,
           which excludes the row, and a letter nobody can see is worse
           than a letter at the wrong step. */
        $notIssued = fn ($q) => $q->where(fn ($w) => $w
            ->where('status', '!=', self::ISSUED)->orWhereNull('status'));

        return match ($stage) {
            'print'     => $notIssued($query)->where($blank('printed_at')),
            'reference' => $filled($notIssued($query), 'printed_at')->where($blank('reference_number')),
            'scan'      => $filled($notIssued($query), 'reference_number')->where($blank('scan_path')),
            'dispatch'  => $filled($notIssued($query), 'scan_path')->where($blank('dispatched_at')),

            /* Dispatched by this office, or recorded as issued somewhere
               else. Both, because there are two ways a letter goes out
               and only one of them passes this desk: the Secretary's own
               dispatch (SecretaryController::dispatch(), which writes
               dispatched_at), and the reviewer's "record as issued"
               (LetterWorkflowController::issue(), which writes the
               status and no registry column at all). Read on
               dispatched_at alone, every letter issued the second way -
               and every letter carried in from the old system - sat in
               "To print" for ever while the Issued queue read nought.
               That is not a display nicety: it invites a Secretary to
               print and serve again a letter the owner already has. */
            'issued'    => $query->where(fn ($q) => $q
                ->where('status', self::ISSUED)
                ->orWhere(fn ($w) => $filled($w, 'dispatched_at'))),

            /* A stage that does not exist holds nothing, rather than
               quietly holding everything. */
            default     => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * Which stage this one letter stands at.
     *
     * The same five conditions scopeAtRegistryStage() asks of the
     * database, asked of a letter already in hand - so a list can label
     * each row without a query per row. The two are written as one pair
     * and tested as one: see the stage-agreement test in
     * tests/Feature/SecretaryDashboardTest.php.
     */
    public function registryStage(): string
    {
        /* The record's own statement that the letter went out settles
           it, before any registry column is consulted. A letter issued
           by the reviewer rather than dispatched by this office carries
           no printed_at, and read from the columns alone it answered
           'print' - the first step of a journey it had already
           finished. See the 'issued' arm of scopeAtRegistryStage(),
           which this has to agree with exactly. */
        if ($this->status === self::ISSUED) {
            return 'issued';
        }

        return match (true) {
            blank($this->printed_at)       => 'print',
            blank($this->reference_number) => 'reference',
            blank($this->scan_path)        => 'scan',
            blank($this->dispatched_at)    => 'dispatch',
            default                        => 'issued',
        };
    }

    /** That stage in the registry's own words. */
    public function registryStageLabel(): string
    {
        return self::REGISTRY_STAGES[$this->registryStage()];
    }

    /**
     * The day this letter actually went out.
     *
     * dispatched_at where this office sent it, issued_at where the
     * reviewer recorded it as issued instead. One accessor rather than
     * the same fallback written out on each screen that shows it, and
     * the same expression the Secretary's own month and year figures
     * are counted through - see DashboardController::secretary().
     *
     * Null only for a letter that has not gone out at all, which is
     * every letter at one of the four earlier stages.
     */
    public function wentOutAt(): ?Carbon
    {
        return $this->dispatched_at ?? $this->issued_at;
    }

    /**
     * Corrections made to this letter's registry entry, newest first.
     *
     * Most letters have none. Where there are any, the registry shows
     * them against the letter rather than tucking them away: a reference
     * that has been changed, or a signed copy that has been replaced,
     * is something the next reader of this letter needs to know without
     * having to go looking. See LetterAmendment.
     */
    public function amendments(): HasMany
    {
        return $this->hasMany(LetterAmendment::class)->orderByDesc('created_at');
    }
    
    /** A report whose content is fixed by signature. */
    public function isSealed(): bool
    {
        return (bool) $this->sealed_at;
    }

    /** Is the content still exactly what was signed? */
    public function sealIntact(): bool
    {
        return $this->sealed_hash
            && hash_equals($this->sealed_hash, $this->computeHash());
    }

    /* --------------------------------------------------------------
       The signature stages.

       Declared here rather than on the controller that writes them: two
       independent lists of the same three strings is how the approval came
       to be looked up under one name and recorded under another.
       -------------------------------------------------------------- */

    /** Given by an officer who was on the visit. */
    public const STAGE_INSPECTOR = 'inspector';

    /** The approval that closes and seals the report. */
    public const STAGE_DIRECTOR = 'director';

    /**
     * One signature serving both roles.
     *
     * Where the district's Director of Inspection was on the visit, the
     * same person owes the team's signature and the approval. Asking two
     * of one officer deadlocked the report: having signed as a team member
     * they could never be asked again, and in a district with one Director
     * there was nobody else to ask.
     */
    public const STAGE_BOTH = 'inspector_director';

    /** The stages that carry the Director's approval. */
    public const APPROVAL_STAGES = [self::STAGE_DIRECTOR, self::STAGE_BOTH];

    /**
     * The seal on a desk review's report, held by the Senior Inspector.
     *
     * Every other report seals on the Director's own signature - see
     * APPROVAL_STAGES. A desk review's takes one more: the Director's
     * signature verifies it, and the Senior Inspector's is what fixes
     * the content and sets sealed_at - the same office that already
     * verifies at the CoK office and already decides a review sent
     * back for one, not the Chief Inspector. See isDeskReviewReport()
     * and sealingStages(), which is the one place this distinction is
     * read from rather than tested again at each caller.
     */
    public const STAGE_SENIOR = 'senior';

    /**
     * Every stage that carries a reviewer's signature, Inspector aside -
     * what the signed document's own approval block prints, and what a
     * signer is barred from giving twice. Wider than either
     * APPROVAL_STAGES or sealingStages(): a desk review's report carries
     * both the Director's verification and the Senior Inspector's seal,
     * and both belong in that block.
     *
     * Safe to use unconditionally, for any document - self::STAGE_SENIOR
     * is never offered by signatureOwedBy() except on a desk review's
     * report, so it never matches a signature on anything else.
     */
    public const REVIEW_STAGES = [self::STAGE_DIRECTOR, self::STAGE_BOTH, self::STAGE_SENIOR];

    /**
     * Is this a desk review's own report?
     *
     * The one test that decides whether a third signature stands between
     * the Director's verification and the seal - see sealingStages() and
     * deskReviewSignatureOwedBy(), the only two places that ask it.
     */
    public function isDeskReviewReport(): bool
    {
        return $this->type === 'report' && $this->inspection?->type_code === 'desk_review';
    }

    /**
     * The stage or stages whose signature actually seals this document.
     *
     * APPROVAL_STAGES for every report but a desk review's; for one of
     * those, the Director's signature only verifies, and the seal is the
     * Senior Inspector's alone.
     */
    public function sealingStages(): array
    {
        return $this->isDeskReviewReport() ? [self::STAGE_SENIOR] : self::APPROVAL_STAGES;
    }

    /** Officers who must sign, with whether each has. */
    public function signatureProgress(): array
    {
        $signed = $this->signatures()->get()->keyBy('signer_id');

        $team = $this->inspection?->team()->whereNotNull('user_id')->get() ?? collect();

        return [
            'officers' => $team->map(fn ($m) => [
                'user_id'  => $m->user_id,
                'name'     => $m->name,
                'position' => $m->position,
                'is_lead'  => (bool) $m->is_lead,
                'signed'   => $signed->has($m->user_id),
                'signed_at'=> $signed->get($m->user_id)?->signed_at,
            ])->all(),

            /* Looked up by stage rather than by 'director' alone, or the
               approval of an officer who was also on the team would read as
               missing and the report would look unapproved. */
            'director' => $signed->first(
                fn ($sig) => in_array($sig->stage, self::APPROVAL_STAGES, true)
            ),

            /* Null on every report but a desk review's - see
               isDeskReviewReport(). Harmless to look up unconditionally:
               nothing is ever signed at STAGE_SENIOR on any other kind. */
            'senior' => $signed->first(fn ($sig) => $sig->stage === self::STAGE_SENIOR),

            'awaiting' => $team->reject(fn ($m) => $signed->has($m->user_id))->count(),
        ];
    }

    /**
     * Officers still to sign, not counting this one.
     *
     * The rule that the Director signs last has to be asked without
     * counting the Director against themselves, for the officer who holds
     * both signatures: they are on the team, so they would otherwise be
     * told to wait for their own.
     */
    public function awaitingOtherThan($user): int
    {
        $signed = $this->signatures()->pluck('signer_id')->push($user->id);

        return ($this->inspection?->team()->whereNotNull('user_id')->pluck('user_id')
                ?? collect())
            ->reject(fn ($id) => $signed->contains($id))
            ->count();
    }

    /**
     * The accounts of officers on the visit who have not yet signed.
     *
     * Resolved through the team's account link, which is why that link
     * matters: an unlinked row names somebody the platform cannot
     * address, so it can neither count them as outstanding nor ask them
     * to sign.
     *
     * Held here rather than on the controller that asks it, because
     * three things now ask the same question: the signing screen, the
     * notifier that chases whoever is outstanding, and teamHasSigned()
     * below - which decides whether a letter may be drafted yet.
     *
     * @return \Illuminate\Support\Collection<int, int>
     */
    public function outstandingSignerIds($excluding = null): \Illuminate\Support\Collection
    {
        $inspection = $this->inspection;

        if (! $inspection) {
            return collect();
        }

        $signed = $this->signatures()->pluck('signer_id');

        if ($excluding) {
            $signed = $signed->push($excluding->id);
        }

        $linked = $inspection->team()->whereNotNull('user_id')->pluck('user_id');

        $ids = $linked->reject(fn ($id) => $signed->contains($id))->values();

        /* The recorder counts only where there is no team to read - a
           draft saved before anybody was named, or a record made before
           the team became a list of accounts. Pushing them in regardless
           would hold a report open for an officer deliberately left off
           the team, because recording an inspection is not conducting
           one. */
        if ($linked->isEmpty()
            && $inspection->inspector_id
            && ! $signed->contains($inspection->inspector_id)) {
            $ids->push($inspection->inspector_id);
        }

        return $ids->unique()->values();
    }

    /**
     * Has every officer who conducted the inspection signed?
     *
     * What the letter is now drafted on - see
     * Inspection::reportSignedByTeam(). The Director's approval is not
     * part of it.
     *
     * At least one signature has to exist for this to be true. An
     * inspection with no team linked to any account and no recorder has
     * nobody outstanding, which is not the same as everybody having
     * signed, and a letter must not be openable on a report nobody has
     * put their name to.
     *
     * With one exception, which is why this is not simply "nobody is
     * outstanding": where the only officer left to sign is the Director
     * who was on the visit, their single signature serves both roles and
     * seals the report (STAGE_BOTH). They cannot be asked to hold it back
     * until the letter arrives while the letter waits on them having
     * signed - a Director inspecting alone would deadlock, with neither
     * document able to move. The letter opens for them before their
     * signature, which is the whole point of it: they write it, and then
     * seal the report with it in front of them.
     */
    public function teamHasSigned(): bool
    {
        if ($this->type !== 'report') {
            return false;
        }

        /* A sealed report cannot have sealed without them. */
        if ($this->sealed_at) {
            return true;
        }

        $outstanding = $this->outstandingSignerIds();

        if ($outstanding->isEmpty()) {
            return $this->signatures()->exists();
        }

        return User::whereIn('id', $outstanding)->get()
            ->every(fn (User $u) => $this->signatureOwedBy($u) === self::STAGE_BOTH);
    }

    /**
     * When this report left the inspection team and reached the
     * Director of Inspection - null while it is still with the team.
     *
     * The moment the team's own part of the work is finished and what
     * happens next is the Director's to do. It is deliberately not the
     * seal. The seal is the City adopting the findings, and how long
     * that takes is the Director's clock, not the inspector's - an
     * officer who handed everything over on the due date was being
     * marked late for a signature they could neither give nor chase.
     * See App\Services\InspectorMarks, which marks timeliness from this.
     *
     * Two things arrive, not one. Every officer who conducted the visit
     * has to have signed, and where the findings require something of an
     * owner the letter saying so has to have gone up with the report -
     * the report and its letter travel together and are read together,
     * which is the rule Inspection::sealRefusal() enforces on the
     * Director's side. So the handover is the later of the two: the
     * team has not finished while either is still with them. Where
     * nothing is owed to anybody - a compliant finding, or a category no
     * letter ever follows - the signatures are the whole of it.
     *
     * A report sealed with no signatures on record, or with no letter on
     * record where one would now be required, is dated by its seal:
     * those are reports closed before the platform asked for either, and
     * the seal is the only moment they have.
     *
     * The same point Assignment::WORK_SUBMITTED describes on the work
     * plan: signed by the team, not yet sealed.
     */
    /**
     * When the last officer on the visit signed this report.
     *
     * The moment the team's part finished, whatever happens after it.
     * handedToDirectorAt() below is this plus the letter where one is
     * owed; My Box reads it on its own to say how long a report has
     * been sitting with the officers waiting for that letter to be
     * written.
     *
     * The approval given by an officer who was also on the visit counts
     * as the team's: it is their team signature as much as their
     * approval. See STAGE_BOTH.
     */
    public function teamSignedAt(): ?Carbon
    {
        /* Read off the loaded signatures where they have been loaded,
           the same way Inspection::accompanyingLetter() reads loaded
           documents and for the same reason: a screen that asks this of
           every row it lists would otherwise spend a query per row.
           App\Services\DirectorMarks asks it of a whole window of
           reports at once. The filtering is the same either way, and
           the relation is already the live signatures only. */
        if ($this->relationLoaded('signatures')) {
            $last = $this->signatures
                ->whereIn('stage', [self::STAGE_INSPECTOR, self::STAGE_BOTH])
                ->max('signed_at');

            return $last ? Carbon::parse($last) : null;
        }

        $last = $this->signatures()
            ->whereIn('stage', [self::STAGE_INSPECTOR, self::STAGE_BOTH])
            ->max('signed_at');

        return $last ? Carbon::parse($last) : null;
    }

    public function handedToDirectorAt(): ?Carbon
    {
        if ($this->type !== 'report' || ! $this->teamHasSigned()) {
            return null;
        }

        $signedAt = $this->teamSignedAt() ?? $this->sealed_at;

        $inspection = $this->inspection;

        if (! $signedAt || ! $inspection || ! $inspection->letterIsRequired()) {
            return $signedAt;
        }

        $letterAt = $inspection->accompanyingLetter()?->reachedDirectorAt();

        /* The letter is still being written, so the report has not
           arrived - it does not go up without it. Unless it sealed all
           the same, which only older work can have done, and then the
           seal is the arrival. */
        if (! $letterAt) {
            return $this->sealed_at;
        }

        return $letterAt->greaterThan($signedAt) ? $letterAt : $signedAt;
    }

    /**
     * When this document first left its drafter for the Director of
     * Inspection - null if it never has.
     *
     * submitted_at is written the first time it is sent up and never
     * rewritten (LetterWorkflowController::move()), so a letter returned
     * for revision and sent again keeps the date it was first handed
     * over. That is on purpose: a correction the reviewer asked for does
     * not make the officer late for a deadline they met. The transition
     * log answers for anything moved before that column was written.
     */
    public function reachedDirectorAt(): ?Carbon
    {
        if ($this->submitted_at) {
            return $this->submitted_at;
        }

        $firstMove = $this->transitionLog()
            ->where('to_status', self::PENDING_DIRECTOR)
            ->min('created_at');

        return $firstMove ? Carbon::parse($firstMove) : null;
    }

    /**
     * The documents waiting on this person to act.
     *
     * One definition, because two screens ask it: My Box, which lists
     * them, and the dashboard's own Inbox button, which counts them. A
     * button reading 4 above a box holding 3 is worse than no button,
     * and that is what two copies of this drifting apart would give.
     *
     * Which stage a person answers for is a matter of permission, and
     * a district-bound account answers only for its own district. A
     * Mayor who approves one kind of closure notice and nothing else
     * gets exactly that kind: PENDING_CHIEF would otherwise hand them
     * every report in the city awaiting the Chief Inspector.
     */
    public function scopeAwaitingAction($query, $user)
    {
        $has = fn (string $p) => $user->can($p);

        $statuses = [];

        if ($has('document.verify.district')) $statuses[] = self::PENDING_DIRECTOR;
        if ($has('document.verify.city'))     $statuses[] = self::PENDING_SENIOR;
        if ($has('document.approve'))         $statuses[] = self::PENDING_CHIEF;
        if ($has('letter.reference'))         $statuses[] = self::APPROVED;

        $closureTypes = collect([
            'closure_permanent' => 'document.approve.closure.permanent',
            'closure_temporary' => 'document.approve.closure.temporary',
        ])->filter(fn ($permission) => $has($permission))->keys()->all();

        $closureOnly = ! $has('document.approve') && $closureTypes !== [];

        /* Nothing is this person's to act on. Said as a query that
           matches nothing rather than as null, so every caller can go
           on treating it as a query. */
        if (! $statuses && ! $closureOnly) {
            return $query->whereRaw('1 = 0');
        }

        $query->where(function ($q) use ($statuses, $closureOnly, $closureTypes) {
            if ($statuses) {
                $q->whereIn('status', $statuses);
            }

            if ($closureOnly) {
                $q->orWhere(fn ($c) => $c
                    ->where('status', self::PENDING_CHIEF)
                    ->where('type', 'letter')
                    ->whereIn('letter_type', $closureTypes));
            }
        });

        /* readsWholeCity() rather than isCityWide(), so an officer
           standing in for one of the two city offices is handed that
           office's queue. Narrowing by the account's own district_id
           would hand them an empty box and the office in name only. */
        return $user->readsWholeCity()
            ? $query
            : $query->where('district_id', $user->district_id);
    }

    /**
     * Which signature this person still owes on this report, if any.
     *
     * The single answer to that question. The inbox and the signing screen
     * used to work it out separately, in slightly different words, which is
     * how a Senior Inspector came to be shown a report they could not sign.
     *
     * Returns one of the stage names in ReportSignatureController, or null
     * where nothing is owed.
     */
    public function signatureOwedBy($user): ?string
    {
        if ($this->type !== 'report'
            || $this->signature_stage !== 'pending_signatures'
            || $this->sealed_at) {
            return null;
        }

        /* A desk review's report answers to its own three-stage chain -
           see deskReviewSignatureOwedBy() - kept apart from the rest of
           this method rather than threaded through it, so the ordinary
           two-stage rule below (and its acting-Director handling) stays
           exactly as it was for every other category. */
        if ($this->isDeskReviewReport()) {
            return $this->deskReviewSignatureOwedBy($user);
        }

        $given = $this->signatures()->where('signer_id', $user->id)->pluck('stage');

        /* Already approved it: there is nothing further to give. */
        if ($given->intersect(self::APPROVAL_STAGES)->isNotEmpty()) {
            return null;
        }

        $onTeam = (bool) $this->inspection?->conductedBy($user);

        /* Closing an inspection report is narrower than reviewing documents
           in a district. Asking document.verify.district put this report in
           the inbox of all six roles that hold it, so a Senior Inspector was
           being asked to sign work they had no part in. */
        $approves = $user->can('report.approve')
                 && $user->coversDistrict($this->district_id);

        /* An acting Director meeting their own fieldwork.
           ------------------------------------------------------------
           An Inspector standing in for an absent Director will find
           reports from inspections they were on the visit for, and
           approving one is approving their own work. Where the office is
           genuinely theirs that is already allowed and already thought
           about - see STAGE_BOTH below, which is the district's own
           Director having joined a visit. Where the office is only lent,
           the line falls on when the work was done.

           Work carried out during the handover is work done by whoever
           held the office that day, and they held it: they may close it,
           on the same footing as a Director who went out on a visit.
           Work they carried out as a plain Inspector before the handover
           began is a different thing - borrowed authority applied
           backwards to their own earlier findings - and it waits for the
           Director to return. Nobody else is given it either; the report
           simply sits, which is the cost of having been on that visit.

           The visit's own date is the test. There is no completion
           timestamp on an inspection, and the date of the visit is the
           better question anyway: it asks who held the office when the
           work was done, not when somebody got round to typing it up.

           holdsInOwnRight() is what separates the two cases. can() sees
           a handover by design - that is the whole of Gate::after in
           AppServiceProvider - so it cannot tell a Director from an
           acting one, and this is the one place that difference decides
           the answer. */
        if ($approves && $onTeam && ! $user->holdsInOwnRight('report.approve')) {
            $approves = (bool) $user->actingDelegation()
                ?->covers($this->inspection?->inspection_date);
        }

        /* This officer signed as a team member under the older rule, which
           asked two signatures of one person and then refused the second.
           The approval is still owed, and is given now as its own act with
           its own timestamp - rather than by rewriting the signature already
           on record, which would claim an approval nobody gave. */
        if ($given->isNotEmpty()) {
            return $approves && $this->awaitingOtherThan($user) === 0
                ? self::STAGE_DIRECTOR
                : null;
        }

        /* An officer who was on the visit and also approves the report gives
           one signature for both, and it seals - so it is owed only once
           every other officer has signed, not the moment the report opens. */
        if ($onTeam && $approves) {
            return $this->awaitingOtherThan($user) === 0 ? self::STAGE_BOTH : null;
        }

        if ($onTeam) {
            return self::STAGE_INSPECTOR;
        }

        return $approves && $this->signatureProgress()['awaiting'] === 0
            ? self::STAGE_DIRECTOR
            : null;
    }

    /**
     * May this person send this report back to be corrected?
     *
     * The question is asked of a report that is open for signature and
     * not yet sealed. After the seal there is nothing to send back -
     * the content is fixed and the report is part of the record - and
     * before the chain opens there is nothing to send it back from: the
     * team still has it and can simply edit it.
     *
     * Everybody the report passes through may do it, not only whoever
     * it is waiting on at this moment. An officer on the visit who has
     * already signed and then sees the wrong UPI should not have to
     * wait for the Director to notice; a Director with half the team's
     * signatures in front of them should not have to collect the rest
     * before sending back a report they can already see is wrong. The
     * cost of the wider rule is one more person who can set aside
     * signatures; the cost of the narrow one is reports sealed with
     * known faults, which is the thing this exists to prevent.
     *
     * The approving offices are asked here rather than through
     * signatureOwedBy(), which answers null for a Director whose team
     * has not finished - correctly, for the question it answers.
     */
    public function returnableBy($user): bool
    {
        if (! $user || ! $user->is_active || $this->type !== 'report') {
            return false;
        }

        if ($this->sealed_at || $this->signature_stage !== 'pending_signatures') {
            return false;
        }

        /* An officer who conducted the visit - whether they have signed
           yet or not. The report is their account of it. */
        if ($this->inspection?->conductedBy($user)) {
            return true;
        }

        /* The district's Director of Inspection, and on a desk review's
           report the Senior Inspector who seals it - both of them, at
           any point in the chain, for the reason above. */
        if ($user->can('report.approve') && $user->coversDistrict($this->district_id)) {
            return true;
        }

        return $this->isDeskReviewReport() && $user->can('report.approve.senior');
    }

    /**
     * Is this report sitting with its team after being sent back?
     *
     * returned_at alone is not the answer: it stays on the row after
     * the report is corrected, opened for signature again and sealed,
     * because it happened. What makes a report *currently* returned is
     * that it was sent back and has not been resubmitted - which is
     * exactly a report with no signing chain open on it.
     */
    public function isReturnedForCorrection(): bool
    {
        return $this->returned_at !== null
            && $this->signature_stage === null
            && $this->sealed_at === null;
    }

    /**
     * Which signature this person owes on a desk review's report.
     *
     * The ordinary report answers to two stages - the team's, and the
     * Director's, which seals. A desk review's answers to three: the
     * reviewer's own signature, the district Director of Inspection's
     * verification, and the Senior Inspector's seal above that - held
     * city-wide, like every other final approval on this platform, so
     * it is never asked to coversDistrict() the way the Director's own
     * stage is. The Senior Inspector rather than the Chief Inspector,
     * because this office already verifies at the CoK office and
     * already decides a review sent back for one - the seal follows
     * the same hand.
     *
     * Kept as its own method rather than folded into signatureOwedBy()
     * because the two chains do not share a shape: STAGE_BOTH there
     * collapses the team's signature into the one that seals, and here
     * it cannot - the Director's verification never seals a desk
     * review's report, whoever gives it, so a Director who was also the
     * reviewer still leaves the Senior Inspector's seal outstanding.
     *
     * There is no combined stage for the Director and the Senior
     * Inspector, and no acting-delegation handling at the Senior
     * Inspector's own stage the way report.approve needs it at the
     * Director's - this is a city-wide grant with nobody standing in
     * for it from within the district being reviewed. Where one officer
     * does hold both offices they sign twice, in turn, and the record
     * shows two acts at two times rather than one standing for both.
     * See the note on the seal below for why that is allowed at all.
     */
    private function deskReviewSignatureOwedBy($user): ?string
    {
        $given = $this->signatures()->where('signer_id', $user->id)->pluck('stage');

        /* Already sealed it: there is nothing after the seal. */
        if ($given->contains(self::STAGE_SENIOR)) {
            return null;
        }

        $onTeam   = (bool) $this->inspection?->conductedBy($user);
        $verifies = $user->can('report.approve') && $user->coversDistrict($this->district_id);
        $seals    = $user->can('report.approve.senior');

        $verified = $this->signatures()
            ->whereIn('stage', self::APPROVAL_STAGES)
            ->exists();

        /* The Senior Inspector's seal: once every reviewer has signed
           and the Director's verification is on record.
           ------------------------------------------------------------
           Asked before the stages below it, and deliberately without
           regard to what this person has already signed. Barring
           anybody who had given a verification from giving the seal
           deadlocked two cases outright:

           the officer who holds both offices - the same deadlock
             STAGE_BOTH exists to prevent one stage lower down, and the
             same answer: a report nobody can close is worse than two
             signatures from one hand, which the record shows plainly
             as two rows at two times under two stages

           and every report already part-signed when this rule arrived.
             A desk review signed under the old two-stage rule carries a
             director or a combined signature that sealed it then and
             verifies it now, and its seal is still owed. The same thing
             signatureOwedBy() says of an officer who signed as a team
             member before the rules changed: the signature that is
             owed is still owed, and is given as its own act with its
             own timestamp rather than by rewriting what is on record. */
        if ($seals && $verified && $this->signatureProgress()['awaiting'] === 0) {
            return self::STAGE_SENIOR;
        }

        /* Already verified it: the seal above was the only thing that
           could still have been theirs, and it is not - either they do
           not hold it, or it is not due yet. */
        if ($given->intersect(self::APPROVAL_STAGES)->isNotEmpty()) {
            return null;
        }

        /* Signed as a team member already, so the team's signature is
           not asked twice - but the verification above it may still be
           owed, and is given as its own act. */
        if ($given->isNotEmpty()) {
            return $verifies && $this->awaitingOtherThan($user) === 0
                ? self::STAGE_DIRECTOR
                : null;
        }

        if ($onTeam && $verifies) {
            return $this->awaitingOtherThan($user) === 0 ? self::STAGE_BOTH : null;
        }

        if ($onTeam) {
            return self::STAGE_INSPECTOR;
        }

        return $verifies && $this->signatureProgress()['awaiting'] === 0
            ? self::STAGE_DIRECTOR
            : null;
    }

    /**
     * May this person add their signature now?
     *
     * A narrower question than signatureOwedBy(), and the difference is
     * the whole reason both exist. That one answers whose signature a
     * stage belongs to, which is what the signing screen needs in order
     * to say "the report cannot be sealed yet" rather than "you are not
     * among those who must sign this". This one answers whether the
     * signature can actually be given today, which is what a queue
     * needs: an inbox is a list of work somebody can do.
     *
     * So a report still waiting on the letter that answers it is not
     * awaiting the Director's signature. They cannot give it - the seal
     * is refused while the letter is being written, see
     * Inspection::sealRefusal() - and sixty-four rows a Director can
     * only open and close again is not an inbox, it is a wall. The
     * report stays with the officers who conducted it, whose work it
     * still is: writing the letter. See
     * MyBoxController's $lettersOwed, which is where it sits instead.
     *
     * Only the sealing signature is withheld. A report waiting on its
     * letter is still awaiting every team signature outstanding on it -
     * those are exactly what the letter is waiting for.
     */
    public function awaitingSignatureFrom($user): bool
    {
        $stage = $this->signatureOwedBy($user);

        if ($stage === null) {
            return false;
        }

        if (! in_array($stage, $this->sealingStages(), true)) {
            return true;
        }

        return $this->inspection?->sealRefusal() === null;
    }
}
