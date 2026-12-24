<?php

use App\Http\Controllers\AnalysisController;
use App\Http\Controllers\AppealResponseController;
use App\Http\Controllers\ArchiveController;
use App\Http\Controllers\AssignmentController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DeskReviewDecisionController;
use App\Http\Controllers\DirectorMarkController;
use App\Http\Controllers\EditorController;
use App\Http\Controllers\EntityController;
use App\Http\Controllers\FineAppealController;
use App\Http\Controllers\FineController;
use App\Http\Controllers\FineImportController;
use App\Http\Controllers\FineOverrideController;
use App\Http\Controllers\FineExportController;
use App\Http\Controllers\ForgotPasswordController;
use App\Http\Controllers\InspectionController;
use App\Http\Controllers\InspectionPhotoController;
use App\Http\Controllers\InspectionTypeController;
use App\Http\Controllers\LetterController;
use App\Http\Controllers\LetterTemplateController;
use App\Http\Controllers\LetterTemplatesController;
use App\Http\Controllers\LetterWorkflowController;
use App\Http\Controllers\MyBoxController;
use App\Http\Controllers\OscController;
use App\Http\Controllers\OwnerInvitationController;
use App\Http\Controllers\OwnerPortalController;
use App\Http\Controllers\OwnerResponseReviewController;
use App\Http\Controllers\ParcelController;
use App\Http\Controllers\PasswordController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\RegisterController;
use App\Http\Controllers\ReportDocumentController;
use App\Http\Controllers\ReportSignatureController;
use App\Http\Controllers\RoadController;
use App\Http\Controllers\RoleDelegationController;
use App\Http\Controllers\CombinedReportController;
use App\Http\Controllers\MyWorkController;
use App\Http\Controllers\ReportVerificationController;
use App\Http\Controllers\SearchController;
use App\Http\Controllers\SecretaryController;
use App\Http\Controllers\ShowcaseController;
use App\Http\Controllers\StaffPerformanceController;
use App\Http\Controllers\TwoFactorChallengeController;
use App\Http\Controllers\TwoFactorController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\WorkPlanController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Web Routes
|--------------------------------------------------------------------------
|
| There is no public registration. Accounts are created by an Administrator,
| who assigns the role and district and hands the initial credentials to the
| user, who must then set their own password before reaching anything else.
|
| Route order matters where paths share a prefix: the more specific pattern
| must be declared first, or /inspection/{code} will swallow
| /inspection/{code}/new.
|
*/

/* ---------------------------------------------------------------
   Guest
   --------------------------------------------------------------- */
Route::middleware('guest')->group(function () {
    Route::get('/login',  [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login']);

    // Self-service password reset - see ForgotPasswordController.
    Route::get('/forgot-password',  [ForgotPasswordController::class, 'request'])->name('password.request');
    Route::post('/forgot-password', [ForgotPasswordController::class, 'email'])->name('password.email');
    Route::get('/reset-password/{token}', [ForgotPasswordController::class, 'reset'])->name('password.reset');
    Route::post('/reset-password', [ForgotPasswordController::class, 'store'])->name('password.store');

    /* The code from the authenticator app, asked after a correct
       password and before there is any session at all - which is why
       these two sit here among the guest routes rather than behind
       'auth'. See TwoFactorChallengeController.

       Throttled on top of the account's own three-strikes lockout. The
       lockout is per account; this is per IP, and it is what stops one
       machine from working through a list of accounts at three guesses
       each. */
    Route::get('/two-factor', [TwoFactorChallengeController::class, 'choose'])
         ->name('two-factor.challenge');
    Route::post('/two-factor', [TwoFactorChallengeController::class, 'select'])
         ->name('two-factor.method')->middleware('throttle:20,1');

    Route::get('/two-factor/code', [TwoFactorChallengeController::class, 'show'])
         ->name('two-factor.code');
    Route::post('/two-factor/code', [TwoFactorChallengeController::class, 'verify'])
         ->name('two-factor.verify')->middleware('throttle:10,1');

    /* Mailing a code is a POST and is throttled twice over: here per IP,
       and on the account itself by config('two_factor.email.resend_seconds'),
       so neither this mail server nor an officer's inbox can be used as a
       weapon by whoever knows one password. */
    Route::post('/two-factor/send', [TwoFactorChallengeController::class, 'send'])
         ->name('two-factor.send')->middleware('throttle:6,1');
});

Route::post('/logout', [AuthController::class, 'logout'])
     ->middleware('auth')->name('logout');

/* ---------------------------------------------------------------
   Signed in, but before the first password change
   --------------------------------------------------------------- */
Route::middleware('auth')->group(function () {
    Route::get('/password',  [PasswordController::class, 'edit'])->name('password.edit');
    Route::post('/password', [PasswordController::class, 'update'])->name('password.update');
});

/* ---------------------------------------------------------------
   Signed in, but before the phone is enrolled

   Deliberately outside the platform group below, which carries the
   'two-factor' middleware: these are the screens that middleware
   redirects TO, and a screen inside its own guard is a loop.

   'password.changed' still applies, so a new account replaces the
   password it was handed before it binds a phone to it - see
   App\Http\Middleware\RequireTwoFactor.
   --------------------------------------------------------------- */
Route::middleware(['auth', 'password.changed'])->group(function () {
    Route::get('/two-factor/setup',  [TwoFactorController::class, 'setup'])->name('two-factor.setup');
    Route::post('/two-factor/setup', [TwoFactorController::class, 'confirm'])->name('two-factor.confirm');
    Route::get('/two-factor/recovery-codes', [TwoFactorController::class, 'codes'])->name('two-factor.codes');
});

/* ---------------------------------------------------------------
   Verifying a sealed report — deliberately outside authentication

   Whoever was served an enforcement report must be able to check it, and
   they have no account here. The unguessable token printed on the document
   is the key, so this lets a holder verify their own report without letting
   anybody browse reports. Rate limited because a token is a secret.
   --------------------------------------------------------------- */
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/verify/{token}',          [ReportVerificationController::class, 'show'])->name('report.verify');
    Route::get('/verify/{token}/document', [ReportVerificationController::class, 'download'])->name('report.verify.download');
    Route::get('/verify/{token}/bundle',   [ReportVerificationController::class, 'bundle'])->name('report.verify.bundle');
});

/* ---------------------------------------------------------------
   The Premises Owner Portal — also outside authentication

   A premises owner answering an inspection has no account here and is not
   given one: the invitation itself is the credential. See
   App\Models\OwnerInvitation, and App\Http\Middleware\VerifiedPremisesOwner
   for what stands in place of a sign-in.

   THE TOKEN IS A URL SEGMENT AND IS CONSTRAINED. [A-Za-z0-9_-]{20,128}
   matches what mintToken() produces, so a request carrying a path, a
   quote, a null byte or an SQL fragment where the token should be never
   reaches a controller, never reaches a query, and never reaches a log
   line an officer will later read. It is not the defence - the lookup is
   a hash comparison on a bound parameter, and nothing here interpolates -
   it is the cheap first refusal in front of it.

   THREE RATE LIMITS, NOT ONE, because the things being protected are not
   alike: following the link, asking for a code, and trying a code. They
   are declared as NAMED limiters in
   AppServiceProvider rather than written inline here, and that is not a
   matter of taste - an inline `throttle:30,1` is keyed on the request's
   address and not on the limit, so two of them on one route share a
   single counter and each request increments it twice. The limit then
   silently becomes half of what either line says. See
   AppServiceProvider::registerOwnerPortalRateLimits(), which states what
   each of the four actually allows and why.

   One limiter per route, therefore, and never a second stacked on top.

   Every limiter is keyed on the caller's address rather than on the
   invitation, which is the right way round for a credential that may be
   held by anybody. The per-invitation limits - five code attempts, and a
   wait before a fresh code - are held on the row itself, in
   App\Models\OwnerInvitation, and are not a substitute for these.
   --------------------------------------------------------------- */
Route::prefix('premises-response/{token}')
    ->where(['token' => '[A-Za-z0-9_-]{20,128}'])
    ->group(function () {

        /* Getting in. Outside the verified middleware by necessity: this
           is where verification happens. */
        Route::get('/', [OwnerPortalController::class, 'open'])
            ->middleware('throttle:owner-portal')->name('owner.portal.open');

        Route::post('/code', [OwnerPortalController::class, 'sendCode'])
            ->middleware('throttle:owner-portal-code')->name('owner.portal.code');

        Route::post('/verify', [OwnerPortalController::class, 'verify'])
            ->middleware('throttle:owner-portal-verify')->name('owner.portal.verify');

        /* Everything past this point requires the registered address to
           have proved itself. The middleware re-reads the invitation on
           every request rather than trusting the session, so a revocation
           or an expiry takes effect while the page is open. */
        Route::middleware('owner.verified')->group(function () {
            Route::middleware('throttle:owner-portal')->group(function () {
                Route::get('/respond',  [OwnerPortalController::class, 'respond'])->name('owner.portal.respond');
                Route::post('/save',    [OwnerPortalController::class, 'save'])->name('owner.portal.save');
                Route::post('/submit',  [OwnerPortalController::class, 'submit'])->name('owner.portal.submit');
                Route::post('/more-time', [OwnerPortalController::class, 'requestExtension'])
                    ->name('owner.portal.extension');
            });
        });
    });

/* ---------------------------------------------------------------
   The platform
   --------------------------------------------------------------- */
Route::middleware(['auth', 'password.changed', 'two-factor'])->group(function () {

    /* ---- Overview ---- */
    Route::get('/my-box', [MyBoxController::class, 'index'])->name('mybox');
    /* The same desk as a file - the spreadsheet a unit totals, the PDF
       tabled at a Monday meeting, the Word document pasted into a
       report. The filters come from the same query string the screen
       reads, so what leaves is what was being read. */
    Route::get('/my-box/export/{format}', [MyBoxController::class, 'export'])
        ->whereIn('format', ['excel', 'pdf', 'word'])
        ->name('mybox.export');
    /* Every figure on an officer's own dashboard opens what it counted. */
    Route::get('/my-work/{set}', [MyWorkController::class, 'show'])->name('mywork');
    Route::get('/',       [DashboardController::class, 'index'])->name('dashboard');

    /* The recovery desk rebuilt on Vue/Inertia, beside the Blade one
       rather than instead of it - same figures, same service, its own
       address while it is being judged. See RecoveryPilotController. */
    Route::get('/recovery', [\App\Http\Controllers\RecoveryPilotController::class, 'index'])
        ->name('recovery.pilot');
    /* The same Blade recovery desk DashboardController::index() already
       sends the four revenue roles to at '/' - at its own address for
       the Lord Mayor and the Vice Mayor, whose own '/' answers to the
       executive view instead. See DashboardController::recoveryDesk(). */
    Route::get('/recovery-desk', [DashboardController::class, 'recoveryDesk'])->name('recovery.desk');
    /* The Director's own marking, which the card on My Box opens: how
       promptly they have cleared what the inspection teams sent up for
       sealing - owed by 13:00 on the day after it arrived. The reader's
       own, so there is no scope to choose. */
    Route::get('/my-marking', [DirectorMarkController::class, 'mine'])->name('marking.mine');
    /* The same screen read by an office above them, which the Monitor
       screen's Directors panel opens. Its own path rather than
       /staff/{director}, which would be caught by the inspector route
       below it. */
    Route::get('/marking/{director}', [DirectorMarkController::class, 'show'])->name('marking.show');
    Route::get('/staff',  [StaffPerformanceController::class, 'index'])->name('staff.index');
    Route::get('/staff/{inspector}/{type}', [StaffPerformanceController::class, 'show'])->name('staff.show');
    /* The Work Plan: the same assignments, read by period instead of by
       owner. The Assignments list answers "what did I give out and what
       do I hold"; this answers "what is the city down to do this week",
       which is the question the Mayor's office asks. Who sees how much
       of it is User::workPlanScope(). */
    Route::get('/work-plan', [WorkPlanController::class, 'index'])->name('workplan');
    /* The same plan as a file - the spreadsheet the unit totals in Excel,
       or the landscape PDF it prints for a meeting and signs off. Scope,
       period, filters and order all come from the same query string the
       screen uses, so what is exported is what was being read. */
    Route::get('/work-plan/export/{format}', [WorkPlanController::class, 'export'])
        ->whereIn('format', ['csv', 'pdf'])
        ->name('workplan.export');
    Route::get('/access', [ShowcaseController::class, 'index'])->name('showcase');
    Route::get('/search', [SearchController::class, 'index'])->name('entity.search');
    /* The rows behind one of the executive dashboard's figures,
       fetched when a reader opens that panel rather than carried by
       the page. The lists are whole - a city-wide year is thousands
       of rows - so the page would otherwise be built, and sent, three
       times over for panels most readers never open. */
    Route::get('/dashboard/list/{pane}', [DashboardController::class, 'executiveList'])
        ->whereIn('pane', ['inspections', 'premises', 'fines', 'summary', 'summary-panel',
                           'desk-reviews'])
        ->name('dashboard.list');

    /* A panel taken away as a file - a spreadsheet, a PDF for a meeting,
       or a Word document to paste into a report. The rows are posted up
       from the panel as the reader had narrowed it, because a fresh
       query here would not know what they were looking at; see
       DashboardController::exportPane() on what that means for trust. */
    Route::post('/dashboard/export/{format}', [DashboardController::class, 'exportPane'])
        ->whereIn('format', ['excel', 'pdf', 'word'])
        ->name('dashboard.export');

    /* The Summary sent out rather than downloaded - the same sheet, as a
       PDF, to the offices config/reports.php names: the City Manager,
       with the Vice Mayor and the Director of Inspection copied in. Sent
       by the two offices holding report.summary.transmit and by no other
       reader of this page. The scope rides in the query string so
       that executiveScope() reads it here exactly as it reads it for the
       panel, and the report covers what the reader had narrowed the
       Summary to.

       A POST because it leaves the building. A link that mails the City
       Manager is a link somebody can be made to follow; this carries the
       page's token. See DashboardController::transmitSummary(), and the
       weekly send at reports:weekly-summary, which is the same service
       with nobody pressing anything. */
    Route::post('/dashboard/summary/transmit', [DashboardController::class, 'transmitSummary'])
        ->name('dashboard.transmit');

    /* What a send would do, before anybody does it: the addresses it
       would reach, the scope it would cover, and the state of the
       automatic send. A GET because it sends nothing and is safe to open
       twice - which is exactly why the send beside it is not one. */
    Route::get('/dashboard/summary/transmit', [DashboardController::class, 'transmitPreview'])
        ->name('dashboard.transmit.preview');

    /* The automatic send: on or off, which day, what time, and who else
       it copies. Held by the same two offices that may send by hand -
       moving this week's figures to Tuesday is the same kind of act as
       sending them. Who the City addresses the report to is not here and
       is not editable from any screen; that is config/reports.php's. */
    Route::post('/dashboard/summary/schedule', [DashboardController::class, 'saveSummarySchedule'])
        ->name('dashboard.transmit.schedule');

    Route::get('/drafts', [InspectionController::class, 'drafts'])->name('inspection.drafts');

    /* ---- Register ---- */
    Route::get('/register/{code}', [RegisterController::class, 'index'])->name('register.index');

    /* ---- Recording an inspection ----
       Declared before /inspection/{code} so the specific paths win. */
    Route::get('/inspection/{code}/new',               [InspectionController::class, 'create'])->name('inspection.create');
    /* The checklist in force, as a spreadsheet - read on the inspection
       form, where an "Export checklist" link sits against whichever one
       is currently showing. */
    Route::get('/checklist-templates/{template}/export', [InspectionController::class, 'exportChecklist'])
        ->name('checklist.export');
    Route::get('/inspection/{code}/add',               [EntityController::class, 'addFile'])->name('entity.add');
    Route::get('/inspection/{code}/followup/{entity}', [InspectionController::class, 'followUp'])->name('inspection.followup');
    Route::post('/inspection/{code}',                  [InspectionController::class, 'store'])->name('inspection.store');

    /* ---- Category dashboard ---- */
    Route::get('/inspection/{code}', [InspectionTypeController::class, 'show'])->name('type.show');

    /* ---- Desk reviews waiting on a decision ----
       The Unit's own queue: a review sealed with no finding recorded,
       and a refused file the One Stop Center has since answered. The
       one act on it is saying whether the submission complies; the
       review itself is edited on the inspection form and nowhere else.
       Declared before /inspections/{inspection} so neither word is read
       as an inspection id. See App\Services\DeskReviewDecisions. */
    Route::get('/reviews/to-decide',
        [DeskReviewDecisionController::class, 'index'])->name('review.decisions');
    Route::get('/reviews/to-decide/{inspection}',
        [DeskReviewDecisionController::class, 'form'])->name('review.decide');
    Route::post('/reviews/to-decide/{inspection}',
        [DeskReviewDecisionController::class, 'store'])->name('review.decide.store');

    /* ---- A single inspection ---- */
    Route::get('/inspections/{inspection}',      [InspectionController::class, 'show'])->name('inspection.show');
    Route::get('/inspections/{inspection}/edit', [InspectionController::class, 'edit'])->name('inspection.edit');
    Route::get('/inspections/{inspection}/word', [InspectionController::class, 'word'])->name('inspection.word');

    /* A photograph is evidence and is served through the application, never
       off the public disk: the request is checked against the district and
       the inspection team before any bytes are sent. It was a public file,
       openable by anybody holding the address. */
    Route::get('/inspections/{inspection}/photos/{photo}',
        [InspectionPhotoController::class, 'show'])->name('inspection.photo');
    /* The report as it will be signed, so an officer signs what they read. */
    Route::get('/inspections/{inspection}/report.pdf', [InspectionController::class, 'preview'])->name('inspection.preview');

    /* ---- Combined reports ----
       One document over many premises for a period. Drawn up by an officer
       who inspected at least one of them, and sealed by the Director only
       once every inspector whose work it covers has signed. */
    Route::get('/combined',                 [CombinedReportController::class, 'index'])->name('combined.index');
    Route::get('/combined/new',             [CombinedReportController::class, 'create'])->name('combined.create');
    Route::post('/combined',                [CombinedReportController::class, 'store'])->name('combined.store');
    Route::get('/combined/{combined}',      [CombinedReportController::class, 'show'])->name('combined.show');
    Route::post('/combined/{combined}/open',[CombinedReportController::class, 'open'])->name('combined.open');
    Route::post('/combined/{combined}/sign',[CombinedReportController::class, 'sign'])->name('combined.sign');
    Route::post('/combined/{combined}/return',[CombinedReportController::class, 'returnForCorrection'])->name('combined.return');
    Route::get('/combined/{combined}/pdf',  [CombinedReportController::class, 'download'])->name('combined.download');
    Route::get('/combined/{combined}/word', [CombinedReportController::class, 'word'])->name('combined.word');
    Route::put('/inspections/{inspection}',      [InspectionController::class, 'update'])->name('inspection.update');
    // Ownership is the gate, not a permission: the controller admits only
    // an inspector who was on the visit.
    Route::delete('/inspections/{inspection}',   [InspectionController::class, 'destroy'])->name('inspection.destroy');

    /* ---- The premises owner's own follow-up ----

       The Unit's side of the Premises Owner Portal: inviting an owner to
       answer an inspection, and reading what comes back. The owner's own
       side is outside authentication entirely, above.

       Two different sets of officers, deliberately, and the permission
       sits on the issuing half only. owner.invite - the Chief Inspector,
       the Senior Inspector and the Director of Inspection - puts the
       City's name to an email carrying a key to an inspection file.
       Reading the response is wider: the inspector who conducted the
       visit is the person who can say whether the photograph attached to
       it shows the wall that was cracked, and the controllers scope both
       halves by district on top of whatever permission applies. See
       OwnerInvitationController and OwnerResponseReviewController.

       `/owner-invitations` is declared before any route binding
       {inspection}, so neither word is ever read as an inspection id. */
    Route::get('/owner-invitations', [OwnerInvitationController::class, 'index'])
        ->name('owner.invitations');
    Route::get('/owner-invitations/{invitation}', [OwnerResponseReviewController::class, 'show'])
        ->name('owner.review');
    Route::post('/owner-invitations/{invitation}/responses/{response}',
        [OwnerResponseReviewController::class, 'decide'])->name('owner.response.decide');

    Route::middleware('can:owner.invite')->group(function () {
        Route::get('/inspections/{inspection}/invite-owner',
            [OwnerInvitationController::class, 'create'])->name('owner.invite');
        Route::post('/inspections/{inspection}/invite-owner',
            [OwnerInvitationController::class, 'store'])->name('owner.invite.store');
        /* POST and not DELETE: withdrawing takes a written reason, the
           same as every other undoing on this platform, and a reason is a
           body. */
        Route::post('/owner-invitations/{invitation}/revoke',
            [OwnerInvitationController::class, 'revoke'])->name('owner.invitation.revoke');
        Route::post('/owner-invitations/{invitation}/more-time',
            [OwnerInvitationController::class, 'extend'])->name('owner.invitation.extend');
    });

    /* ---- The One Stop Center portal ----
       The office that grants the permit, reading what the Inspection
       Unit made of the file afterwards. Its own register of permits
       given, desk review status, the parcels carrying a fine, a removal
       or a fault, and one page per UPI that carries all of it.

       Order matters twice over here. 'permits/new' is declared before
       anything binding {permit}, or the word is read as a permit id; and
       the parcel page is declared last because its {upi} carries
       slashes and is let through whole, exactly as /parcel/{upi} is
       below. See App\Http\Controllers\OscController. */
    Route::prefix('osc')->group(function () {
        Route::get('/',                    [OscController::class, 'index'])->name('osc.index');
        Route::get('/search',              [OscController::class, 'search'])->name('osc.search');

        Route::get('/permits',             [OscController::class, 'permits'])->name('osc.permits');
        Route::get('/permits/new',         [OscController::class, 'createPermit'])->name('osc.permit.create');
        Route::post('/permits',            [OscController::class, 'storePermit'])->name('osc.permit.store');
        /* The loaded copy, served through the application and never off
           the public disk - a permit names an owner and a plot. */
        Route::get('/permits/{permit}/file', [OscController::class, 'permitFile'])->name('osc.permit.file');

        /* The signed copy of an enforcement letter. The Unit's own
           /letters/{letter}/scan gates on the document policy, which no
           OSC office passes by design; this serves the same file behind
           the portal's own gate, and only where a scan exists. See
           OscController::letterScan(). */
        Route::get('/letters/{letter}/scan', [OscController::class, 'letterScan'])->name('osc.letter.scan');

        Route::get('/reviews',             [OscController::class, 'reviews'])->name('osc.reviews');
        /* The same list as a spreadsheet, carrying the narrowing and the
           tab in force. Declared before anything binding {inspection}
           so the word is never read as an inspection id. */
        Route::get('/reviews/export',      [OscController::class, 'reviewsExport'])->name('osc.reviews.export');
        /* Reporting what this office did about a file the review
           refused. The review itself is never written to from here. */
        Route::get('/reviews/{inspection}/report',  [OscController::class, 'reportForm'])->name('osc.report');
        Route::post('/reviews/{inspection}/report', [OscController::class, 'storeAction'])->name('osc.action.store');

        Route::get('/issues',              [OscController::class, 'issues'])->name('osc.issues');

        Route::get('/parcel/{upi}',        [OscController::class, 'upi'])
            ->where('upi', '[0-9]/[0-9]{2}/[0-9]{2}/[0-9]{2}/[0-9]+(-[0-9]+)?')
            ->name('osc.upi');
    });

    /* ---- Parcels ----
       A UPI is a parcel, not a building, and one parcel may carry
       several buildings in separate occupancy. The lookup answers the
       inspection form as the UPI is typed; the page lists what stands
       on a parcel. Declared before the page so the specific path wins,
       and the UPI itself is let through whole because it carries
       slashes. */
    Route::get('/parcel/lookup', [ParcelController::class, 'lookup'])->name('parcel.lookup');
    Route::get('/parcel/{upi}',  [ParcelController::class, 'show'])
        ->where('upi', '[0-9]/[0-9]{2}/[0-9]{2}/[0-9]{2}/[0-9]+(-[0-9]+)?')
        ->name('parcel.show');

    /* ---- Premises ---- */
    Route::get('/entity/{entity}',                     [EntityController::class, 'show'])->name('entity.show');
    Route::get('/entity/{entity}/report/{inspection}', [EntityController::class, 'report'])->name('entity.report');

    /* ---- Enforcement correspondence ---- */
    Route::get('/inspections/{inspection}/letter',  [LetterController::class, 'create'])->name('letter.create');
    Route::post('/inspections/{inspection}/letter', [LetterController::class, 'store'])->name('letter.store');

    /* Which letters the unit can write, by inspection type. Declared
       before /letters/{letter} or it would be read as a letter named
       "templates". */
    Route::get('/letters/templates', [LetterTemplatesController::class, 'index'])->name('letter.templates');

    Route::get('/letters/{letter}',                 [LetterController::class, 'show'])->name('letter.show');
    Route::get('/letters/{letter}/edit',            [LetterController::class, 'edit'])->name('letter.edit');
    Route::put('/letters/{letter}',                 [LetterController::class, 'update'])->name('letter.update');
    Route::get('/letters/{letter}/word',            [LetterController::class, 'word'])->name('letter.word');
    Route::get('/letters/{letter}/docx',            [LetterTemplateController::class, 'download'])->name('letter.docx');
    Route::get('/letters/{letter}/scan',            [LetterController::class, 'scan'])->name('letter.scan');

    /* Discard a letter that never left draft, freeing its inspection to
       start a fresh one. See Inspection::activeLetter(). */
    Route::delete('/letters/{letter}', [LetterController::class, 'destroy'])->name('letter.destroy');

    /* A letter the unit wrote in Word, for what the approved forms do not
       cover. Open to the officers who conducted the inspection - the same
       authority that lets them draft the letter - and recorded as an
       import, so the reviewers know the wording is the officer's. */
    Route::post('/letters/{letter}/import',   [LetterController::class, 'import'])->name('letter.import');
    Route::delete('/letters/{letter}/import', [LetterController::class, 'discardImport'])->name('letter.import.discard');

    Route::get('/letters/{letter}/review',   [LetterWorkflowController::class, 'review'])->name('letter.review');
    Route::post('/letters/{letter}/submit',  [LetterWorkflowController::class, 'submit'])->name('letter.submit');
    Route::post('/letters/{letter}/advance', [LetterWorkflowController::class, 'advance'])->name('letter.advance');
    Route::post('/letters/{letter}/return',  [LetterWorkflowController::class, 'returnForRevision'])->name('letter.return');
    Route::post('/letters/{letter}/issue',   [LetterWorkflowController::class, 'issue'])->name('letter.issue');

    /* ---- Documents ---- */
    Route::get('/documents/{document}/edit',            [EditorController::class, 'edit'])->name('editor.edit');
    Route::put('/documents/{document}',                 [EditorController::class, 'update'])->name('editor.update');
    Route::post('/documents/{document}/regenerate',     [EditorController::class, 'regenerate'])->name('editor.regenerate');
    Route::post('/documents/{document}/image',          [EditorController::class, 'uploadImage'])->name('editor.image');
    Route::post('/documents/{document}/attach',         [ReportDocumentController::class, 'attach'])->name('document.attach');
    Route::delete('/documents/{document}/attach/{asset}',[ReportDocumentController::class, 'detach'])->name('document.detach');

    /* ---- Reports ---- */
    Route::post('/reports/{report}/open', [ReportSignatureController::class, 'open'])->name('report.submit');
    Route::post('/reports/{report}/sign', [ReportSignatureController::class, 'sign'])->name('report.sign');
    /* The way back off the signing chain, short of the seal: the report
       returns to the team with a reason, and the signatures given so far
       are set aside. See ReportSignatureController::returnForCorrection(). */
    Route::post('/reports/{report}/return', [ReportSignatureController::class, 'returnForCorrection'])->name('report.return');
    Route::delete('/reports/{report}',    [ReportSignatureController::class, 'destroy'])->name('report.destroy');
    Route::get('/inspections/{inspection}/report/edit', [ReportDocumentController::class, 'open'])->name('report.edit');

    /* ---- Registry ----
       'registry/entities' and 'registry/amendments/...' before anything
       binding {letter}, or the words are read as letter ids. */
    Route::get('/registry',          [SecretaryController::class, 'desk'])->name('secretary.desk');
    Route::get('/registry/entities', [SecretaryController::class, 'entities'])->name('secretary.entities');

    /* A signed copy that has since been replaced - the document that was
       actually served, which a replacement must not be able to erase.
       Behind the same policy as the current copy; see
       SecretaryController::supersededScan(). */
    Route::get('/registry/amendments/{amendment}/scan',
        [SecretaryController::class, 'supersededScan'])->name('secretary.amendment.scan');

    Route::post('/registry/{letter}/reference', [SecretaryController::class, 'assignReference'])->name('secretary.reference');
    Route::post('/registry/{letter}/printed',   [SecretaryController::class, 'markPrinted'])->name('secretary.printed');
    Route::post('/registry/{letter}/scan',      [SecretaryController::class, 'uploadScan'])->name('secretary.scan');
    Route::post('/registry/{letter}/dispatch',  [SecretaryController::class, 'dispatch'])->name('secretary.dispatch');

    /* Correcting an entry that is already standing - a mistyped
       reference, or a signed copy that turns out to be the wrong page -
       after the steps above have closed. PUT rather than POST because
       each replaces a value that is already there, and separate from
       the recording routes because the authority is separate: both take
       letter.amend and a written reason. See the "Correcting an entry"
       block in SecretaryController. */
    Route::put('/registry/{letter}/reference', [SecretaryController::class, 'amendReference'])->name('secretary.reference.amend');
    Route::put('/registry/{letter}/scan',      [SecretaryController::class, 'replaceScan'])->name('secretary.scan.replace');

    /* ---- Assignments ----
       'assignments/new' before 'assignments/{assignment}', or "new" is
       read as an assignment id. */
    Route::get('/assignments/new',                    [AssignmentController::class, 'create'])->name('assignment.create');
    Route::get('/assignments',                        [AssignmentController::class, 'index'])->name('assignment.index');
    Route::post('/assignments',                       [AssignmentController::class, 'store'])->name('assignment.store');
    Route::get('/assignments/{assignment}',           [AssignmentController::class, 'show'])->name('assignment.show');
    Route::get('/assignments/{assignment}/edit',      [AssignmentController::class, 'edit'])->name('assignment.edit');
    Route::put('/assignments/{assignment}',           [AssignmentController::class, 'update'])->name('assignment.update');
    Route::post('/assignments/{assignment}/cancel',   [AssignmentController::class, 'cancel'])->name('assignment.cancel');

    /* ---- Fines ----
       'fines/export' before 'fines/{fine}', same reason. */
    Route::get('/fines/export',          FineExportController::class)->name('fine.export');
    Route::get('/fines',                 [FineController::class, 'index'])->name('fine.index');
    Route::get('/fines/{fine}',          [FineController::class, 'show'])->name('fine.show');
    Route::post('/fines/{fine}/confirm', [FineController::class, 'confirm'])->name('fine.confirm');
    Route::post('/fines/{fine}/adjust',  [FineController::class, 'adjust'])->name('fine.adjust');
    Route::post('/fines/{fine}/pay',     [FineController::class, 'pay'])->name('fine.pay');
    Route::post('/fines/{fine}/payments/{payment}/confirm', [FineController::class, 'confirmPayment'])->name('fine.payment.confirm');
    Route::put('/fines/{fine}/payments/{payment}',          [FineController::class, 'editPayment'])->name('fine.payment.edit');
    Route::delete('/fines/{fine}/payments/{payment}',       [FineController::class, 'destroyPayment'])->name('fine.payment.destroy');
    Route::post('/fines/payments/confirm-bulk', [FineController::class, 'confirmPaymentsBulk'])->name('fine.payment.confirm.bulk');

    /* Correcting a fine after it was confirmed, and deleting one.
       Governed by fine.override, which the Senior Inspector alone holds -
       every other route into a fine is one-way, and this is the only way
       back for a row confirmed with the wrong figure, status or premises
       name. A reason is required and recorded. See FineOverrideController.
       On /fines/{fine} itself rather than a verb of its own: it is the
       fine being changed and removed, not a stage of it. */
    Route::put('/fines/{fine}',    [FineOverrideController::class, 'update'])->name('fine.override');
    Route::delete('/fines/{fine}', [FineOverrideController::class, 'destroy'])->name('fine.destroy');
    /* The signed letter that waived a fine. Read by fine.view and not by
       fine.override: the Recovery Officer who would otherwise be chasing
       the money is who most needs to read why they are not. Declared
       before the two above only for readability - the verbs differ, so
       no ordering question arises. */
    Route::get('/fines/{fine}/waiver', [FineOverrideController::class, 'waiver'])->name('fine.waiver');

    /* ---- An owner's appeal against a fine ----
       Filing is FineAppealController's; answering it is a separate
       controller once the appeal exists, since that part is scoped to
       the district's own Director of Inspection, not to whoever may
       record the appeal in the first place. See both classes' own
       doc comments and FineAppeal::mayBeDraftedBy(). */
    Route::get('/fines/{fine}/appeal',   [FineAppealController::class, 'create'])->name('fine.appeal.create');
    Route::post('/fines/{fine}/appeal',  [FineAppealController::class, 'store'])->name('fine.appeal.store');
    Route::get('/appeals',                   [FineAppealController::class, 'index'])->name('appeal.index');
    Route::get('/appeals/{appeal}',          [FineAppealController::class, 'show'])->name('appeal.show');
    Route::get('/appeals/{appeal}/evidence', [FineAppealController::class, 'evidence'])->name('appeal.evidence');
    Route::get('/appeals/{appeal}/response',  [AppealResponseController::class, 'create'])->name('appeal.response.create');
    Route::post('/appeals/{appeal}/response', [AppealResponseController::class, 'store'])->name('appeal.response.store');

    /* ---- Loading the paper register ----
       Governed by fine.confirm, which the Secretary and Senior Inspector
       already hold for every district. An uploaded row becomes a proposal,
       which is owed by nobody until it is confirmed. */
    Route::get('/fines-import',          [FineImportController::class, 'index'])->name('fine.import.index');
    Route::post('/fines-import',         [FineImportController::class, 'store'])->name('fine.import.store');
    /* One premises, typed instead of uploaded - the same act, so the same
       permission governs it. See FineImportController::storeManual(). */
    Route::post('/fines-import/manual',  [FineImportController::class, 'storeManual'])->name('fine.import.manual');
    /* Looking before recording: one search across the whole register, by
       letter reference, UPI or owner, whichever batch a fine came in on.
       Read-only, so fine.view governs it rather than fine.confirm - see
       FineImportController::check(). Both must be declared before the
       /{import} route below, or the batch binding swallows the word. */
    Route::get('/fines-import/check',      [FineImportController::class, 'check'])->name('fine.import.check');
    Route::get('/fines-import/duplicates', [FineImportController::class, 'duplicates'])->name('fine.import.duplicates');
    Route::get('/fines-import/removals', [FineImportController::class, 'removals'])->name('fine.import.removals');
    Route::get('/fines-import/{import}', [FineImportController::class, 'show'])->name('fine.import.show');
    Route::post('/fines-import/{import}/confirm-all', [FineImportController::class, 'confirmAll'])->name('fine.import.confirmAll');
    /* A register loaded in error, removed whole - the fines it created, the
       premises it invented and the uploaded sheet itself. Refused once
       anybody has paid against it or appealed one of its fines.
       See FineImportController::destroy(). */
    Route::delete('/fines-import/{import}',           [FineImportController::class, 'destroy'])->name('fine.import.destroy');
    Route::put('/fines-import/fines/{fine}',          [FineImportController::class, 'updateFine'])->name('fine.import.fine.update');
    Route::post('/fines-import/fines/{fine}/confirm', [FineImportController::class, 'confirmFine'])->name('fine.import.fine.confirm');
    /* Attaching the missing letter to a fine, confirmed or not - distinct
       from updateFine(), which stays locked once a fine is confirmed.
       See FineImportController::attachLetter(). */
    Route::post('/fines-import/fines/{fine}/attach-letter', [FineImportController::class, 'attachLetter'])->name('fine.import.fine.attach');
    Route::delete('/fines-import/fines/{fine}',       [FineImportController::class, 'destroyFine'])->name('fine.import.fine.destroy');
    /* The scanned letter is served through the application, never from a
       public path: it names a person and what they were accused of. */
    Route::get('/fines-import/fines/{fine}/letter',   [FineImportController::class, 'evidence'])->name('fine.import.fine.evidence');

    /* ---- Analysis ----
       The item path before the group path, or {group} swallows 'item'. */
    Route::get('/analysis/{code}/item/{item}', [AnalysisController::class, 'item'])->name('analysis.item');
    Route::get('/analysis/{code}/{group}',     [AnalysisController::class, 'group'])->name('analysis.group');

    /* ---- E-Archive ----
       Restoring is destructive enough to belong behind sign-in with
       everything else, not in an open prefix group of its own. */
    Route::get('/archive',                  [ArchiveController::class, 'index'])->name('archive.index');
    Route::get('/archive/case/{reference}', [ArchiveController::class, 'case'])
         ->where('reference', '.*')->name('archive.case');
    Route::put('/archive/inspection/{id}/restore', [ArchiveController::class, 'restoreInspection'])->name('archive.restore.inspection');
    Route::put('/archive/letter/{id}/restore',     [ArchiveController::class, 'restoreDocument'])->name('archive.restore.document');

    /* ---- My account ---- */
    Route::get('/account',             [ProfileController::class, 'edit'])->name('profile.edit');
    Route::put('/account',             [ProfileController::class, 'update'])->name('profile.update');
    Route::post('/account/signature',  [ProfileController::class, 'storeSignature'])->name('profile.signature');
    Route::delete('/account/signature',[ProfileController::class, 'destroySignature'])->name('profile.signature.destroy');
    /* A certificate is registered and withdrawn by its holder alone. */
    Route::post('/account/certificate',   [ProfileController::class, 'storeCertificate'])->name('profile.certificate.store');
    Route::delete('/account/certificate', [ProfileController::class, 'destroyCertificate'])->name('profile.certificate.destroy');

    /* Changes to an enrolment already in place. Both ask for the account
       password again, like the signing certificate above. */
    Route::post('/account/two-factor/recovery-codes', [TwoFactorController::class, 'regenerate'])
         ->name('two-factor.regenerate');
    Route::delete('/account/two-factor', [TwoFactorController::class, 'destroy'])
         ->name('two-factor.destroy');

    /* ---- Leave: covering an office during an absence ----
       No permission gate on the group. Any account may be asked to cover,
       so any account needs to reach the list to answer; who may request
       cover is asked of the office itself, in the controller - see
       User::officeToDelegate().

       Named delegation.* rather than leave.*: what is recorded is a
       delegation of authority, which is what RoleDelegation and every
       permission check call it. Leave is what occasions it, and is the
       word the screens use. */
    Route::get('/leave',                      [RoleDelegationController::class, 'index'])->name('delegation.index');
    Route::get('/leave/new',                  [RoleDelegationController::class, 'create'])->name('delegation.create');
    Route::post('/leave',                     [RoleDelegationController::class, 'store'])->name('delegation.store');
    Route::post('/leave/{delegation}/answer', [RoleDelegationController::class, 'respond'])->name('delegation.respond');
    Route::delete('/leave/{delegation}',      [RoleDelegationController::class, 'revoke'])->name('delegation.revoke');

    /* ---- Administration ---- */
    Route::middleware('can:user.manage')->group(function () {
        Route::get('/users',                        [UserController::class, 'index'])->name('users.index');
        Route::get('/users/create',                 [UserController::class, 'create'])->name('users.create');
        Route::post('/users',                       [UserController::class, 'store'])->name('users.store');
        Route::get('/users/{user}/edit',            [UserController::class, 'edit'])->name('users.edit');
        Route::put('/users/{user}',                 [UserController::class, 'update'])->name('users.update');
        Route::post('/users/{user}/toggle',         [UserController::class, 'toggle'])->name('users.toggle');
        Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword'])->name('users.reset');
        /* The lost phone. Puts the account back on its password alone;
           an officer whose role requires a code is then met by the
           enrolment screen on their next sign-in. */
        Route::post('/users/{user}/reset-two-factor', [UserController::class, 'resetTwoFactor'])->name('users.reset.2fa');
    });

    /* ---- Roads ---- */
    Route::middleware('can:road.manage')->group(function () {
        Route::get('/roads',             [RoadController::class, 'index'])->name('road.index');
        Route::get('/roads/add',         [RoadController::class, 'create'])->name('road.create');
        Route::post('/roads',            [RoadController::class, 'store'])->name('road.store');
        Route::get('/roads/{road}/edit', [RoadController::class, 'edit'])->name('road.edit');
        Route::put('/roads/{road}',      [RoadController::class, 'update'])->name('road.update');
        Route::delete('/roads/{road}',   [RoadController::class, 'destroy'])->name('road.destroy');
    });
});