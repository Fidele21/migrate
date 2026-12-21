@extends('layouts.app')
@section('title', $inspection->entity->name)

@section('content')

@php
  use App\Support\ComplianceBand;
  use App\Models\WastewaterInspection as WW;

  $entity = $inspection->entity;
  $report = $inspection->report();
  $sealed = $report && $report->sealed_at;
  $mine   = $inspection->conductedBy(auth()->user());

  /* What the sealed file actually is, so the button does not promise a PDF
     and hand over a Word document. Reports sealed before the artefact became
     a PDF hold Word-flavoured HTML and cannot be re-made - the moment of
     signing is past - so the label follows the file rather than the wish. */
  $sealedIsPdf = $sealed && $report->isSealedToFile()
                 && $report->sealedMedia()['extension'] === 'pdf';

  /* Wastewater has no checklist and no compliance band — the form ends
     in the inspector's own judgement, not a percentage. Everything
     below that depends on a template is skipped for this one category,
     and its own summary is shown in place of it further down the page. */
  $hasChecklist = (bool) $inspection->template;

  /* No marks on a desk review: whether the submission complies is the
     decision recorded under DESK_REVIEW_DECISIONS, not a percentage -
     band() already gives the decision priority over the score for its
     label, but the verdict block below still prints the score itself,
     which this flag suppresses. */
  $isDeskReview = $inspection->type_code === 'desk_review';

  $band = $hasChecklist ? $inspection->band() : null;
  $ww   = $hasChecklist ? null : $inspection->wastewaterInspection;

  $yes = 0; $no = 0; $na = 0;

  if ($hasChecklist) {
    /* Counted with prohibition items understood: a requirement asking
       whether something forbidden is present — a kitchen at a petrol
       station — is complied with by answering no. */
    foreach ($inspection->template->sections as $s) {
      foreach ($s->items as $it) {
        $a = $answers->get($it->id);
        if (! $a || ! $a->status) continue;

        if ($a->status === 'na') { $na++; continue; }

        $complied = $it->is_prohibition ? $a->status === 'no' : $a->status === 'yes';
        $complied ? $yes++ : $no++;
      }
    }
  }
@endphp

<div class="page-head">
  <div>
    <div class="crumb">
      @if($inspection->case_reference)
        Case {{ $inspection->case_reference }} &middot;
      @endif
      {{-- The inspection's own category, named by config/inspection_types.
           This read the entity's type through a ternary that knew two
           categories and called everything else an occupied building, so a
           desk review was headed "Occupied Building" - and the entity is
           the premises, which does not decide what kind of inspection was
           carried out on it. See Inspection::typeName(). --}}
      {{ $inspection->typeName() }} &middot;
      Visit {{ $inspection->visit_number }} of {{ count($history) }}
      @if($inspection->isFollowUp()) &middot; Follow-up @endif
    </div>
    <h2>{{ $entity->fullName() }}</h2>
    <p>
      {{ $inspection->inspection_date->format('j F Y') }} &middot;
      {{ collect([$entity->district, $entity->sector, $entity->cell])->filter()->implode(' · ') }}
      {{-- The team, not one name standing for it. They attended together and
           they sign together, so singling out whoever typed it in misstates
           who carried out the inspection. --}}
      &middot; Inspected by
      {{ $inspection->team->count()
            ? $inspection->team->pluck('name')->implode(', ')
            : $inspection->inspector_name }}
    </p>
  </div>

  <div class="head-actions">
    @if($canEdit && ! $sealed)
      <a href="{{ route('inspection.edit', $inspection) }}" class="btn btn-primary">Edit</a>
    @endif

    {{-- The report as it will be signed. An officer signs on this screen while
         the thing sealed is the document, and the two are not alike - so the
         document itself has to be one click away, not one download away. --}}
    <a href="{{ route('inspection.preview', $inspection) }}" target="_blank" rel="noopener"
       class="btn btn-primary">
      @if($sealedIsPdf)
        Open signed PDF
      @elseif($sealed)
        Open sealed report (Word)
      @else
        View report
      @endif
    </a>
    <a href="{{ route('inspection.word', $inspection) }}" class="btn btn-ghost">Export Word</a>
    {{-- The checklist this visit was scored against, not the inspection's
         own answers — the blank criteria, for whoever wants to read or
         print them on their own. Wastewater, and any record from before
         a template was attached, carries none to export. --}}
    @if($hasChecklist)
      <a href="{{ route('checklist.export', $inspection->template) }}" class="btn btn-ghost">Export checklist (CSV)</a>
    @endif
    <button onclick="window.print()" class="btn btn-ghost">Print</button>

    {{-- The report, at whatever stage it has reached --}}
    @can('document.draft')
      @if($inspection->status === 'completed' && $mine)
        @if(! $report)
          <a href="{{ route('report.edit', $inspection) }}" class="btn btn-primary">Draft Report</a>
        @elseif($report->isEditable())
          <a href="{{ route('report.edit', $inspection) }}" class="btn btn-primary">Edit Report</a>
        @endif
      @endif
    @endcan
    {{-- No Propose Fine action: completing the inspection raises the
         proposal from the faults, and editing it adjusts the figure. A
         second way in would let an officer raise a duplicate. --}}

    {{--
      Asking the premises owner to answer this inspection.

      Offered only once the visit is recorded: inviting a business to
      explain findings that are still being typed would show them items
      about to change, and invite an explanation of a fault that may be
      withdrawn before anybody reads it. The controller refuses a draft
      too - a button that does not appear is a courtesy and never a
      control.

      Where an invitation is already open the button opens it instead of
      issuing a second. One live invitation per inspection, because a
      business holding two working links can answer one and find the
      other still asking, and withdrawing one would leave the other
      alive. See OwnerInvitationController::store(). --}}
    @can('owner.invite')
      @php $ownerInvitation = $inspection->ownerInvitations()->live()->first(); @endphp
      @if($inspection->status === 'completed')
        @if($ownerInvitation)
          <a href="{{ route('owner.review', $ownerInvitation->id) }}" class="btn btn-ghost">
            Owner response ({{ $ownerInvitation->daysLeft() }}d left)
          </a>
        @else
          <a href="{{ route('owner.invite', $inspection) }}" class="btn btn-ghost">
            Invite the owner to respond
          </a>
        @endif
      @endif
    @endcan

    {{--
      A letter states findings; the report evidences them.

      The rule is asked of the inspection rather than spelled out here, so
      the button and the controller behind it cannot disagree - they did,
      and the controller was the looser of the two. It covers the Director
      of Inspection, who may write a letter for their district, closes
      once a letter has been served, and opens on the signatures of the
      officers who attended rather than on the Director's seal: the letter
      travels up with the report, which cannot seal without it.
    --}}
    @if($inspection->letterMayBeDraftedBy(auth()->user()))
      <a href="{{ route('letter.create', $inspection) }}" class="btn btn-primary">Draft Letter</a>
    @elseif($inspection->letterIsRequired() && ! $inspection->reportSignedByTeam()
            && ! $inspection->activeLetter()
            && ($mine || auth()->user()->can('report.approve')))
      {{-- Said rather than left as an absent button: the letter opens on
           the team's signatures now, not the Director's, and the officers
           waiting for it should know which signature they are waiting on. --}}
      <span class="pill" title="The letter is drafted once every officer who attended has signed">
        Letter opens once the team has signed
      </span>
    @elseif($inspection->letterWaived())
      {{-- Said rather than left as an absent button, for the same reason
           the line above is: an officer looking for Draft Letter should
           find out that the team answered the question, not wonder
           whether the screen is broken. --}}
      <span class="pill" title="The inspection team decided this premises does not have to be written to, so the report goes to the Director on the officers' signatures alone">
        No letter &middot; decided by the team
      </span>
    @elseif($served = $inspection->servedLetter())
      <span class="pill good" title="Served {{ $served->dispatched_at?->format('j F Y') }}">
        Letter served
      </span>
    @elseif($active = $inspection->activeLetter())
      {{-- At most one letter stands against an inspection at a time; this
           one is still on its way. See Inspection::activeLetter(). --}}
      <a href="{{ route('letter.show', $active) }}" class="btn btn-ghost">
        Letter in progress &middot; {{ Str::headline($active->status) }}
      </a>
    @endif

    @if(count($history) > 1)
      <a href="{{ route('inspection.show', $history->firstWhere('visit_number', $inspection->visit_number - 1) ?? $inspection) }}"
         class="btn btn-ghost">Previous visit</a>
    @endif

    @can('inspection.followup')
      {{-- Revisiting is still conducting an inspection, so it is offered
           only where this category is the officer's own - the page behind
           the button asks the same question. See
           App\Services\AssignedActivities. --}}
      @if(\App\Services\AssignedActivities::mayStart(auth()->user(), $inspection->type_code))
        <a href="{{ route('inspection.followup', [$inspection->type_code, $inspection->entity_id]) }}"
           class="btn btn-ghost">New Follow-up</a>
      @endif
    @endcan

    <a href="{{ route('register.index', $inspection->type_code) }}" class="btn btn-ghost">Register</a>
  </div>
</div>

@if(session('warning'))
  <div class="note warn"><strong>Note</strong>{{ session('warning') }}</div>
@endif

@if($errors->any())
  <div class="note bad"><strong>Could not proceed</strong>{{ $errors->first() }}</div>
@endif

@if($inspection->isDraft())
  <div class="note warn">
    <strong>Draft</strong>
    This inspection is still a draft. Complete it before a report or letter can be drawn from it.
  </div>
@endif

{{-- ══════════ Signature ══════════ --}}
@if($report && $inspection->status === 'completed')
  @php
    $progress = $report->signature_stage ? $report->signatureProgress() : null;
    $owedStage = $report->signatureOwedBy(auth()->user());
    $canSign   = $owedStage !== null;
    /* allSignatures(), not signatures(): a report sent back for
       correction reads as unsigned everywhere else, and must not read as
       unsigned here. Somebody put their name to these findings. */
    $mayBin   = ! $sealed && ! $report->allSignatures()->exists()
                && ($mine || auth()->user()->can('document.approve'));

    /* The way back off the signing chain - see
       Document::returnableBy() - and whether this report has taken it
       and is now sitting with the team. */
    $mayReturn = $report->returnableBy(auth()->user());
    $sentBack  = $report->isReturnedForCorrection();

    /* The letter the report has to travel with, and why it is not here
       yet. Asked of the inspection so this screen and the signature that
       would seal cannot answer differently - see
       Inspection::sealRefusal(). Shown to whoever would seal, and to the
       team once they have finished signing, which is when the letter is
       the only thing outstanding.

       The sign form is withheld where it applies: offering a Director the
       button, taking their certificate password and then refusing is a
       worse way to say the letter is missing. */
    $wouldSeal   = in_array($owedStage, $report->sealingStages(), true);
    $sealRefusal = $sealed ? null : $inspection->sealRefusal();
    $showRefusal = $sealRefusal && ($wouldSeal || $report->teamHasSigned());
    $pendingLetter = $sealRefusal ? $inspection->accompanyingLetter() : null;
  @endphp

  <section class="sign-panel {{ $sealed ? 'sealed' : '' }}">
    <div class="sp-head">
      <div>
        <h3>
          @if($sealed)
            Report signed and sealed
          @elseif($report->signature_stage === 'pending_signatures')
            Report awaiting signature
          @elseif($sentBack)
            Report returned for correction
          @else
            Report in draft
          @endif
        </h3>
        <div class="sp-desc">
          @if($sealed)
            Signed {{ $report->sealed_at->format('j F Y') }}. The content is fixed and
            can no longer be altered.
            @unless($report->sealIntact())
              <strong class="sp-warn">The content has changed since it was signed.</strong>
            @endunless

            @if($sealed && $report->isSealedToFile() && ! $sealedIsPdf)
              {{-- Said rather than left to be discovered by clicking a button
                   labelled PDF and receiving a Word file. --}}
              <div class="sp-verify" style="border-left:3px solid var(--secondary)">
                <strong>Sealed before reports became signed PDFs</strong>
                <span>This report was sealed as a Word document, so it carries no digital
                  signature inside the file. It cannot be converted — a signature covers bytes,
                  and rewriting them into a PDF would leave a document whose signature belongs
                  to something else. What it can be is sealed again: the officer who sealed it
                  signs once more, over a PDF, and the verification address below stays the
                  same. Ask an administrator to run
                  <code>php artisan report:reseal {{ $report->id }}</code>.</span>
              </div>
            @endif

            @if($report->isSealedToFile())
              {{-- The address is printed inside the document too. Repeated here
                   because an officer asked to prove a report is genuine needs
                   something to send, and this is the link that does it without
                   the recipient needing an account or trusting them. --}}
              <div class="sp-verify">
                <strong>Anyone can verify this report</strong>
                <code>{{ route('report.verify', $report->verify_token) }}</code>
                <span>
                  The link is on the document itself. It shows who signed, and lets the holder
                  check the signature against the certificate with no access to this platform.
                  @if(! $report->sealed_signature)
                    This one was sealed without a certificate, so it can be shown intact but
                    not proved cryptographically.
                  @endif
                </span>
              </div>
            @endif
          @elseif($report->signature_stage === 'pending_signatures')
            @if($report->isDeskReviewReport())
              Each officer who attended signs, then the Director of Inspection verifies it,
              then the Senior Inspector approves and seals it.
            @else
              Each officer who attended signs, then the Director of Inspection.
            @endif
            @if($inspection->letterIsRequired())
              The letter is drawn up once the officers have signed, and goes to the
              Director with the report: the report is not sealed without it.
            @elseif($inspection->letterNeverApplies())
              {{-- Said in its own terms rather than borrowed from the compliant
                   case: a finding that failed is not compliant, and telling
                   the team it was would be plainly wrong. --}}
              @if($inspection->type_code === 'construction')
                A substructure-stage inspection is answered by its report, so nothing
                accompanies it and the report is sealed on the Director's signature alone
                &mdash; whatever the decision.
              @else
                A desk review is answered by its report, so nothing accompanies it &mdash;
                whether the application was found to comply or not &mdash; but the report
                is not sealed on the Director's signature. The Director of Inspection
                verifies it; the Senior Inspector approves it, and that signature is
                the seal.
              @endif
            @elseif($inspection->letterWaived())
              {{-- The team's own answer, said as theirs. Not the compliant
                   wording: the premises was found short of what is required
                   and telling the team otherwise would be wrong - what they
                   decided is that nothing needs to be written to the owner
                   about it. See Inspection::letterIsOptional(). --}}
              The inspection team decided this premises does not have to be written to,
              so no letter is drafted: the report goes to the Director of Inspection on
              the officers' signatures alone.
            @else
              The inspection was found compliant, so no letter accompanies it and the
              report is sealed on its own.
            @endif
            No letter can be transmitted until the report is sealed.
          @elseif($sentBack)
            {{-- The reason is the whole of this message, so it is said
                 here rather than left in the history: this is the screen
                 the team comes back to. --}}
            Sent back by {{ $report->returnedBy?->name ?? 'a reviewer' }}
            on {{ $report->returned_at->timezone(\App\Support\Kigali::ZONE)->format('j F Y, H:i') }}.
            It can be edited again, and has to be submitted for signature afresh.
            @if($report->allSignatures()->whereNotNull('voided_at')->exists())
              The signatures given before it went back have been set aside: they covered the
              report as it then stood, so each officer is asked for theirs again.
            @endif
            <div class="sp-verify" style="border-left:3px solid var(--warning)">
              <strong>What has to be corrected</strong>
              <span style="font-size:13px;color:var(--body-text)">{{ $report->returned_reason }}</span>
            </div>
          @else
            Submit it for signature when the findings are settled. Editing stops at that point.
          @endif
        </div>
      </div>

      <div class="sp-acts">
        @if(! $report->signature_stage && $mine)
          <form method="post" action="{{ route('report.submit', $report) }}"
                onsubmit="return confirm('Submit this report for signature? It cannot be edited afterwards.')">
            @csrf
            <button type="submit" class="btn btn-primary">Submit for signature</button>
          </form>
        @endif

        @if($mayReturn)
          <button type="button" class="btn btn-ghost sp-ret"
                  onclick="document.getElementById('ret-report').style.display='block';this.style.display='none'">
            Return for correction
          </button>
        @endif

        @if($mayBin)
          <button type="button" class="btn btn-ghost sp-del"
                  onclick="document.getElementById('del-report').style.display='block';this.style.display='none'">
            Delete report
          </button>
        @endif

        @if($sealed)
          <a href="{{ route('inspection.preview', $inspection) }}" target="_blank" rel="noopener"
             class="btn btn-success">
            {{ $sealedIsPdf ? 'Download signed PDF' : 'Download sealed report' }}
          </a>
        @endif
      </div>
    </div>

    @if($progress)
      <div class="sig-grid">
        @foreach($progress['officers'] as $o)
          <div class="sig {{ $o['signed'] ? 'done' : '' }}">
            <span class="sig-mark">{{ $o['signed'] ? '✓' : '' }}</span>
            <div>
              <b>{{ $o['name'] }}</b>
              <span>{{ $o['position'] ?: 'Inspector' }}@if($o['is_lead']) &middot; Lead @endif</span>
              <em>{{ $o['signed'] ? $o['signed_at']->format('j M Y, H:i') : 'Not yet signed' }}</em>
            </div>
          </div>
        @endforeach

        <div class="sig director {{ $progress['director'] ? 'done' : '' }}">
          <span class="sig-mark">{{ $progress['director'] ? '✓' : '' }}</span>
          <div>
            <b>{{ $progress['director']->signer_name ?? 'Director of Inspection' }}</b>
            <span>Director of Inspection{{ $report->isDeskReviewReport() ? ' · Verifies' : '' }}</span>
            <em>
              @if($progress['director'])
                {{ $progress['director']->signed_at->format('j M Y, H:i') }}
              @elseif($progress['awaiting'] > 0)
                Waiting on {{ $progress['awaiting'] }} {{ Str::plural('officer', $progress['awaiting']) }}
              @else
                Ready to sign
              @endif
            </em>
          </div>
        </div>

        {{-- The seal on a desk review's report, above the Director's own
             verification - see Document::isDeskReviewReport(). Absent
             from every other report's grid, which has nothing to show
             here: STAGE_SENIOR is never signed on anything else. --}}
        @if($report->isDeskReviewReport())
          <div class="sig director {{ $progress['senior'] ? 'done' : '' }}">
            <span class="sig-mark">{{ $progress['senior'] ? '✓' : '' }}</span>
            <div>
              <b>{{ $progress['senior']->signer_name ?? 'Senior Inspector' }}</b>
              <span>Senior Inspector &middot; Approves and seals</span>
              <em>
                @if($progress['senior'])
                  {{ $progress['senior']->signed_at->format('j M Y, H:i') }}
                @elseif($progress['director'])
                  Ready to seal
                @else
                  Waiting on the Director to verify
                @endif
              </em>
            </div>
          </div>
        @endif
      </div>
    @endif

    @if($showRefusal)
      <div class="sp-verify" style="border-left:3px solid var(--warning)">
        <strong>{{ $wouldSeal ? 'The report cannot be sealed yet' : 'The letter is still outstanding' }}</strong>
        <span>{{ $sealRefusal }}</span>

        @if($pendingLetter)
          <span style="margin-top:6px;display:block">
            <a href="{{ route('letter.show', $pendingLetter) }}">
              Open the letter &middot; {{ Str::headline($pendingLetter->status) }}
            </a>
          </span>
        @elseif($inspection->letterMayBeDraftedBy(auth()->user()))
          <span style="margin-top:6px;display:block">
            <a href="{{ route('letter.create', $inspection) }}">Draft the letter now</a>
          </span>
        @endif
      </div>
    @endif

    @if($canSign && ! ($wouldSeal && $sealRefusal))
      @php $signingCert = auth()->user()->activeCertificate(); @endphp

      <form method="post" action="{{ route('report.sign', $report) }}" class="sign-form">
        @csrf
        <label for="remark">Remark, if any</label>
        <div class="sign-row">
          <input type="text" name="remark" id="remark" maxlength="500"
                 placeholder="Optional — recorded with your signature">
        </div>

        <label for="password" style="margin-top:12px;display:block">
          {{ $signingCert ? 'Your certificate password' : 'Your password' }}
        </label>
        <div class="sign-row">
          <input type="password" name="password" id="password" required autocomplete="off"
                 placeholder="{{ $signingCert ? 'Opens your signing certificate' : 'Confirms it is you signing' }}">
          <button type="submit" class="btn btn-primary"
                  onclick="return confirm('Sign this report? Your signature records the content as it now stands.')">
            Sign
          </button>
        </div>

        @if($signingCert && $signingCert->isUsable())
          <div class="hint" style="margin-top:8px">
            Signed with your certificate, issued by {{ $signingCert->issuer_name }}.
            Your password is used to open it and is not stored.
          </div>
        @elseif($signingCert)
          <div class="sp-warn" style="margin-top:8px">
            {{ $signingCert->unusableReason() }} Register a current certificate under My Account.
          </div>
        @else
          <div class="hint" style="margin-top:8px">
            You have no signing certificate registered. Register one under My Account so your
            signature can be proved cryptographically.
          </div>
        @endif

        @unless(auth()->user()->signature_path)
          <div class="sp-warn" style="margin-top:8px">
            Register your signature under My Account before signing.
          </div>
        @endunless
      </form>
    @endif

    @if($mayReturn)
      <div id="ret-report" class="ret-box" style="display:none">
        <form method="post" action="{{ route('report.return', $report) }}">
          @csrf
          <b>Send this report back to the inspection team</b>
          <p>
            It leaves the signing chain and becomes editable again, and must be submitted for
            signature afresh. Any signature already given is set aside and asked for again,
            because it covers the report as it stands now. The reason below goes to the
            officers who conducted the inspection and stays on the record.
          </p>
          <div class="del-row">
            <input type="text" name="reason" required minlength="10" maxlength="500"
                   placeholder="What has to be corrected — e.g. the UPI is that of the neighbouring plot">
            <button type="submit" class="btn btn-primary">Return for correction</button>
            <button type="button" class="btn btn-ghost"
                    onclick="document.getElementById('ret-report').style.display='none';document.querySelector('.sp-ret').style.display=''">
              Cancel
            </button>
          </div>
        </form>
      </div>
    @endif

    <div id="del-report" class="del-box" style="display:none">
      <form method="post" action="{{ route('report.destroy', $report) }}">
        @csrf
        @method('DELETE')
        <b>Delete this report permanently</b>
        <p>It cannot be recovered. The deletion is recorded against the case.</p>
        <div class="del-row">
          <input type="text" name="reason" required maxlength="300"
                 placeholder="Reason — e.g. drafted twice by mistake">
          <input type="text" name="confirm" required placeholder="Type DELETE">
          <button type="submit" class="btn btn-danger">Delete</button>
          <button type="button" class="btn btn-ghost"
                  onclick="document.getElementById('del-report').style.display='none';document.querySelector('.sp-del').style.display=''">
            Cancel
          </button>
        </div>
      </form>
    </div>
  </section>
@endif

@if($hasChecklist)

  {{-- ══════════ Verdict ══════════ --}}
  <div class="verdict {{ $band['tone'] }}">
    {{-- No score on a desk review: band() already gives the recorded
         decision priority over the percentage for its own label below,
         but the percentage itself is still nothing this screen owes a
         desk review - compliance here is Compliant or Incompliant,
         decided by the reviewer, not a mark. --}}
    @unless($isDeskReview)
      <div>
        <div class="v-label">Overall compliance</div>
        <div class="v-score">{{ round((float) $inspection->compliance, 1) }}%</div>
        <div class="v-sub">{{ $inspection->earned_score }} of {{ $inspection->possible_score }} points</div>
      </div>
    @endunless
    <div style="text-align:right">
      <div class="v-label">Deliberation</div>
      <div class="v-verdict">{{ $band['label'] }}</div>
      <div class="v-sub">{{ $band['note'] }}</div>
    </div>
  </div>

  <div class="stats">
    <div class="stat g"><b>{{ $yes }}</b><span>Complied</span></div>
    <div class="stat r"><b>{{ $no }}</b><span>Did not comply</span></div>
    <div class="stat"><b>{{ $na }}</b><span>Not applicable</span></div>
    <div class="stat t"><b>{{ count($history) }}</b><span>Visits to this premises</span></div>
    @if(($previousCompare ?? null) !== null)
      <div class="stat {{ $previousCompare >= 0 ? 'g' : 'r' }}">
        <b>{{ $previousCompare >= 0 ? '+' : '' }}{{ round($previousCompare, 1) }}</b>
        <span>Change since last visit</span>
      </div>
    @endif
  </div>

@else

  {{-- ══════════ Wastewater verdict ══════════ --}}
  {{-- No score exists for this category — this is the inspector's own
       judgement, shown with the same visual weight the compliance band
       carries elsewhere, so the page reads consistently, without
       pretending a percentage exists where the form deliberately has
       none. --}}
  @if($ww)
    <div class="verdict {{ $ww->complianceTone() }}">
      <div>
        <div class="v-label">Compliance status</div>
        <div class="v-verdict" style="font-size:26px">{{ $ww->complianceLabel() }}</div>
        <div class="v-sub">The inspector's own judgement &mdash; not a computed score</div>
      </div>
      <div style="text-align:right">
        @if($ww->compliance_deadline)
          <div class="v-label">Compliance deadline</div>
          <div class="v-sub" style="font-size:14px;color:#fff">{{ $ww->compliance_deadline->format('j F Y') }}</div>
        @endif
        @if($ww->followup_inspection_date)
          <div class="v-label" style="margin-top:8px">Follow-up inspection</div>
          <div class="v-sub" style="font-size:14px;color:#fff">{{ $ww->followup_inspection_date->format('j F Y') }}</div>
        @endif
      </div>
    </div>

    <div class="stats">
      <div class="stat t"><b>{{ count($history) }}</b><span>Visits to this premises</span></div>
      @if($ww->system_type)
        <div class="stat"><b style="font-size:15px">{{ WW::SYSTEM_TYPES[$ww->system_type] ?? $ww->system_type }}</b><span>System type</span></div>
      @endif
      @if($ww->isSepticTank() && $ww->tank_adequacy)
        <div class="stat {{ $ww->tank_adequacy === 'adequate' ? 'g' : 'r' }}">
          <b style="font-size:15px">{{ WW::TANK_ADEQUACY[$ww->tank_adequacy] ?? $ww->tank_adequacy }}</b>
          <span>Tank adequacy</span>
        </div>
      @endif
      @if($ww->isTreatmentPlant() && $ww->operational_status)
        <div class="stat {{ $ww->operational_status === 'functional' ? 'g' : 'r' }}">
          <b style="font-size:15px">{{ WW::OPERATIONAL_STATUSES[$ww->operational_status] ?? $ww->operational_status }}</b>
          <span>Operational status</span>
        </div>
      @endif
    </div>
  @else
    <div class="note bad">
      <strong>No wastewater record found</strong>
      This inspection has no accompanying wastewater detail record — it
      may have been created before that table existed, or something did
      not save correctly.
    </div>
  @endif

@endif

<div class="grid2">
  {{-- ---------- Premises ---------- --}}
  <section>
    <h3>Premises</h3>
    <div class="desc">As recorded at this inspection</div>
    <table>
      <tbody>
        <tr><td class="k">Parcels</td><td>
          @forelse($entity->upis as $u)
            <div style="font-variant-numeric:tabular-nums;font-weight:{{ $u->is_primary ? 700 : 400 }}">
              {{ $u->upi }}@if($u->is_primary)<span class="pill good" style="margin-left:7px;font-size:9.5px">primary</span>@endif
            </div>
          @empty
            {{ $entity->upi ?: '—' }}
          @endforelse
        </td></tr>
        {{-- Which building on the parcel this inspection concerns. A UPI
             identifies a parcel, not a building, and one parcel may carry
             several in separate occupancy - each inspected on its own. --}}
        @if($entity->unit_label)
          <tr><td class="k">Building or unit</td>
              <td><strong>{{ $entity->unit_label }}</strong></td></tr>
        @endif
        <tr><td class="k">Owner</td><td>{{ $entity->owner ?: '—' }}</td></tr>
        @if($ww?->tin_number)
          <tr><td class="k">TIN</td><td>{{ $ww->tin_number }}</td></tr>
        @endif
        <tr><td class="k">Telephone</td><td>{{ $entity->telephone ?: '—' }}</td></tr>
        <tr><td class="k">Email</td><td>{{ $entity->email ?: '—' }}</td></tr>
        {{-- Every zoning the premises spans, each with its name. A
             premises can sit across a Master Plan boundary, and on a
             petrol station a wetland code among them is what makes the
             siting a permanent-closure matter however it scored. --}}
        <tr><td class="k">Zoning</td><td>
          @forelse($entity->zonings as $z)
            <div @class(['soft-row' => ! $loop->first])>
              <strong>{{ $z->code }}</strong>
              @if($z->isWetland())<span class="pill warn" style="margin-left:7px;font-size:9.5px">wetland</span>@endif
              @php $name = collect(config('zoning'))->flatMap(fn($g) => $g)->get($z->code); @endphp
              @if($name)<br><span class="soft">{{ $name }}</span>@endif
            </div>
          @empty
            @if($entity->zoning)
              <strong>{{ $entity->zoning }}</strong>
              @php $z = collect(config('zoning'))->flatMap(fn($g) => $g)->get($entity->zoning); @endphp
              @if($z)<br><span class="soft">{{ $z }}</span>@endif
            @else — @endif
          @endforelse
        </td></tr>
        <tr><td class="k">Use</td><td>{{ $entity->use_type ?: '—' }}</td></tr>
        <tr><td class="k">Location</td><td>{{ collect([$entity->district, $entity->sector, $entity->cell])->filter()->implode(' · ') ?: '—' }}</td></tr>
        <tr><td class="k">Coordinates</td><td>
          @if($entity->latitude && $entity->longitude)
            <span style="font-variant-numeric:tabular-nums">{{ $entity->latitude }}, {{ $entity->longitude }}</span>
          @else
            <span class="soft">Not recorded</span>
          @endif
        </td></tr>
      </tbody>
    </table>
  </section>

  {{-- ---------- History ---------- --}}
  <section>
    <h3>Inspection history</h3>
    <div class="desc">{{ count($history) }} {{ Str::plural('visit', count($history)) }} on record</div>
    <table>
      <thead><tr><th>Date</th><th>Inspector</th><th style="text-align:right">{{ $hasChecklist ? 'Score' : 'Status' }}</th><th></th></tr></thead>
      <tbody>
        @foreach($history as $h)
          <tr class="{{ $h->id === $inspection->id ? 'viewing' : '' }}">
            <td>{{ $h->inspection_date->format('j M Y') }}
              <br><span class="soft">Visit {{ $h->visit_number }}@if($h->id === $inspection->id) &middot; viewing @endif</span>
            </td>
            <td style="font-size:12.5px">{{ $h->inspector_name }}</td>
            <td class="num">
              @if($h->template)
                <span class="pill {{ ComplianceBand::tone((float) $h->compliance) }}">
                  {{ round((float) $h->compliance, 1) }}%
                </span>
              @else
                @php $hww = $h->wastewaterInspection; @endphp
                @if($hww)
                  <span class="pill {{ $hww->complianceTone() }}">{{ $hww->complianceLabel() }}</span>
                @else
                  <span class="soft">—</span>
                @endif
              @endif
            </td>
            <td class="num">
              @if($h->id !== $inspection->id)
                <a href="{{ route('inspection.show', $h) }}" class="btn btn-ghost btn-sm">Open</a>
              @endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </section>
</div>

{{-- ---------- Photographs ---------- --}}
@if($inspection->photos->count())
<section>
  <h3>Photographs</h3>
  <div class="desc">{{ $inspection->photos->count() }} recorded on site</div>
  <div class="gallery">
    @foreach($inspection->photos as $p)
      <a href="{{ $p->url() }}" target="_blank" class="shot">
        <img src="{{ $p->url() }}" alt="{{ $p->caption ?: 'Inspection photograph' }}">
        @if($p->caption)<span class="cap">{{ $p->caption }}</span>@endif
      </a>
    @endforeach
  </div>
</section>
@endif

@if($hasChecklist)

  {{-- ---------- Checklist ---------- --}}
  <section>
    <h3>Assessment checklist</h3>
    <div class="desc">{{ $inspection->template->name }} &middot; version {{ $inspection->template->version }}</div>

    @foreach($inspection->template->sections as $section)
      @php
        $earned = 0; $possible = 0;
        foreach ($section->items as $it) {
          $a = $answers->get($it->id);
          if (! $a || ! in_array($a->status, ['yes','no'], true)) continue;
          $possible += (float) $it->max_score;
          $ok = $it->is_prohibition ? $a->status === 'no' : $a->status === 'yes';
          if ($ok) $earned += (float) $it->max_score;
        }
        $pct = $possible > 0 ? round(100 * $earned / $possible) : null;
      @endphp

      <div class="sec-head">
        <div><span class="sec-no">{{ $section->section_number }}</span> {{ $section->title }}</div>
        @if($pct !== null)
          <span class="pill {{ ComplianceBand::tone((float) $pct) }}">{{ $pct }}%</span>
        @endif
      </div>

      <table class="chk">
        <tbody>
          @foreach($section->items as $item)
            @php
              $a  = $answers->get($item->id);
              $st = optional($a)->status;
              $ok = $st && in_array($st, ['yes','no'], true)
                    ? ($item->is_prohibition ? $st === 'no' : $st === 'yes')
                    : null;
            @endphp
            <tr class="{{ $ok === false ? 'fail' : '' }}">
              <td>
                {{ rtrim($item->label, '. ') }}
                @if($item->is_prohibition)
                  <span class="prohibited">Prohibited &mdash; must be absent</span>
                @endif
                @if(optional($a)->comment)<br><span class="cmt">{{ $a->comment }}</span>@endif
              </td>
              <td style="width:150px;text-align:right">
                @if($st === 'na')      <span class="pill na">Not applicable</span>
                @elseif($ok === true)  <span class="pill good">Complied</span>
                @elseif($ok === false) <span class="pill poor">Did not comply</span>
                @else                  <span class="soft">Not answered</span>
                @endif
              </td>
            </tr>
          @endforeach
        </tbody>
      </table>
    @endforeach
  </section>

  @include('partials.inspection-faults-panel')

@else

  {{-- ---------- Wastewater detail ---------- --}}
  @if($ww)
  <section>
    <h3>Wastewater Management Inspection</h3>
    <div class="desc">Recorded directly &mdash; nothing here is scored</div>

    <table>
      <tbody>
        @if($ww->village)<tr><td class="k">Village</td><td>{{ $ww->village }}</td></tr>@endif
        @if($ww->inspection_type)<tr><td class="k">Inspection type</td><td>{{ WW::INSPECTION_TYPES[$ww->inspection_type] ?? $ww->inspection_type }}</td></tr>@endif
        @if($ww->design_capacity_m3)<tr><td class="k">Design capacity</td><td>{{ $ww->design_capacity_m3 }} m&sup3;/day</td></tr>@endif
        @if($ww->population_served)<tr><td class="k">Population served</td><td>{{ $ww->population_served }}</td></tr>@endif
        @if($ww->year_constructed)<tr><td class="k">Year constructed</td><td>{{ $ww->year_constructed }}</td></tr>@endif
        @if($ww->maintenance_company)<tr><td class="k">Maintenance company</td><td>{{ $ww->maintenance_company }}</td></tr>@endif
        @if($ww->last_maintenance_date)<tr><td class="k">Last maintenance</td><td>{{ $ww->last_maintenance_date->format('j F Y') }}</td></tr>@endif
        @if($ww->last_desludging_date)<tr><td class="k">Last desludging</td><td>{{ $ww->last_desludging_date->format('j F Y') }}</td></tr>@endif
        @if($ww->desludging_frequency)<tr><td class="k">Desludging frequency</td><td>{{ WW::DESLUDGING_FREQUENCIES[$ww->desludging_frequency] ?? $ww->desludging_frequency }}</td></tr>@endif
      </tbody>
    </table>

    @if($ww->isSepticTank())
      <div class="sec-head"><div>Septic tank system details</div></div>
      <table>
        <tbody>
          @if($ww->septic_tank_type)<tr><td class="k">Tank type</td><td>{{ WW::SEPTIC_TANK_TYPES[$ww->septic_tank_type] ?? $ww->septic_tank_type }}</td></tr>@endif
          @if($ww->septic_chamber_count)<tr><td class="k">Chambers</td><td>{{ $ww->septic_chamber_count }}</td></tr>@endif
          @if($ww->septic_tank_material)<tr><td class="k">Material</td><td>{{ WW::SEPTIC_TANK_MATERIALS[$ww->septic_tank_material] ?? $ww->septic_tank_material_other }}</td></tr>@endif
          @if($ww->septic_tank_location)<tr><td class="k">Location</td><td>{{ WW::SEPTIC_TANK_LOCATIONS[$ww->septic_tank_location] ?? $ww->septic_tank_location_other }}</td></tr>@endif
          @if($ww->tank_adequacy)<tr><td class="k">Tank adequacy</td><td>{{ WW::TANK_ADEQUACY[$ww->tank_adequacy] ?? $ww->tank_adequacy }}</td></tr>@endif
          @if($ww->desludging_provider)<tr><td class="k">Desludging provider</td><td>{{ $ww->desludging_provider }}</td></tr>@endif
        </tbody>
      </table>

      @if($ww->septic_components)
        <table class="chk" style="margin-top:10px">
          <thead><tr><th>Component</th><th style="text-align:right">Condition</th></tr></thead>
          <tbody>
            @foreach(WW::SEPTIC_COMPONENTS as $ck => $clabel)
              @if(!empty($ww->septic_components[$ck]))
                <tr>
                  <td>{{ $clabel }}</td>
                  <td style="text-align:right">
                    <span class="pill {{ $ww->septic_components[$ck] === 'good' ? 'good' : ($ww->septic_components[$ck] === 'poor' ? 'poor' : 'na') }}">
                      {{ WW::CONDITION_RATINGS[$ww->septic_components[$ck]] ?? $ww->septic_components[$ck] }}
                    </span>
                  </td>
                </tr>
              @endif
            @endforeach
          </tbody>
        </table>
      @endif

      @php
        $yn = [
          'signs_of_leakage'          => 'Signs of leakage / seepage',
          'signs_of_overflow'         => 'Signs of overflow / ponding',
          'structural_damage_visible' => 'Structural cracks / damage',
          'odour_detected'            => 'Odour detected',
        ];
      @endphp
      <div class="stats" style="margin-top:10px">
        @foreach($yn as $field => $label)
          @if(! is_null($ww->$field))
            <div class="stat {{ $ww->$field ? 'r' : 'g' }}">
              <b>{{ $ww->$field ? 'Yes' : 'No' }}</b><span>{{ $label }}</span>
            </div>
          @endif
        @endforeach
      </div>

      @if($ww->septic_observations)
        <div class="fnd-label" style="margin-top:16px">Septic tank observations</div>
        <div class="prose">{!! nl2br(e($ww->septic_observations)) !!}</div>
      @endif
    @endif

    @if($ww->isTreatmentPlant())
      <div class="sec-head"><div>Operational status</div></div>
      <table>
        <tbody>
          @if($ww->operational_status)<tr><td class="k">Status</td><td>{{ WW::OPERATIONAL_STATUSES[$ww->operational_status] ?? $ww->operational_status }}</td></tr>@endif
        </tbody>
      </table>

      @if($ww->stp_components)
        <table class="chk" style="margin-top:10px">
          <thead><tr><th>Component</th><th style="text-align:right">Condition</th></tr></thead>
          <tbody>
            @foreach(WW::STP_COMPONENTS as $ck => $clabel)
              @if(!empty($ww->stp_components[$ck]))
                <tr>
                  <td>{{ $clabel }}</td>
                  <td style="text-align:right">
                    <span class="pill {{ $ww->stp_components[$ck] === 'good' ? 'good' : ($ww->stp_components[$ck] === 'poor' ? 'poor' : 'na') }}">
                      {{ WW::CONDITION_RATINGS[$ww->stp_components[$ck]] ?? $ww->stp_components[$ck] }}
                    </span>
                  </td>
                </tr>
              @endif
            @endforeach
          </tbody>
        </table>
      @endif

      @if($ww->general_condition)
        <div class="fnd-label" style="margin-top:16px">General condition</div>
        <div class="prose">{!! nl2br(e($ww->general_condition)) !!}</div>
      @endif
    @endif

    <div class="sec-head"><div>Environmental compliance</div></div>
    <table>
      <tbody>
        @if(! is_null($ww->effluent_test_available))
          <tr><td class="k">Effluent test available</td><td>{{ $ww->effluent_test_available ? 'Yes' : 'No' }}</td></tr>
        @endif
        @if($ww->effluent_test_date)<tr><td class="k">Latest test date</td><td>{{ $ww->effluent_test_date->format('j F Y') }}</td></tr>@endif
        @if($ww->laboratory_name)<tr><td class="k">Laboratory</td><td>{{ $ww->laboratory_name }}</td></tr>@endif
        @if($ww->effluent_meets_standards)<tr><td class="k">Meets standards</td><td>{{ WW::EFFLUENT_STANDARDS[$ww->effluent_meets_standards] ?? $ww->effluent_meets_standards }}</td></tr>@endif
        @if($ww->final_discharge_point)<tr><td class="k">Final discharge point</td><td>{{ WW::DISCHARGE_POINTS[$ww->final_discharge_point] ?? $ww->final_discharge_point_other }}</td></tr>@endif
        @if(! is_null($ww->untreated_discharge_evidence))
          <tr><td class="k">Untreated discharge evidence</td><td>{{ $ww->untreated_discharge_evidence ? 'Yes' : 'No' }}</td></tr>
        @endif
        @if(! is_null($ww->pollution_evidence))
          <tr><td class="k">Pollution evidence</td><td>{{ $ww->pollution_evidence ? 'Yes' : 'No' }}</td></tr>
        @endif
      </tbody>
    </table>

    @if(!empty($ww->pollution_types))
      <div class="fnd-label" style="margin-top:14px">Type of pollution</div>
      <div>
        @foreach($ww->pollution_types as $pt)
          <span class="pill poor" style="margin:3px 4px 3px 0">{{ WW::POLLUTION_TYPES[$pt] ?? $pt }}</span>
        @endforeach
      </div>
    @endif

    @if($ww->key_findings)
      <div class="fnd-label" style="margin-top:16px">Key findings</div>
      <div class="prose">{!! nl2br(e($ww->key_findings)) !!}</div>
    @endif

    @if($ww->environmental_risks)
      <div class="fnd-label" style="margin-top:16px">Environmental risks identified</div>
      <div class="prose">{!! nl2br(e($ww->environmental_risks)) !!}</div>
    @endif

    @if(!empty($ww->non_compliances))
      <div class="fnd-label" style="margin-top:16px">Observed non-compliances</div>
      <div>
        @foreach($ww->non_compliances as $nc)
          <span class="pill poor" style="margin:3px 4px 3px 0">{{ WW::NON_COMPLIANCES[$nc] ?? $nc }}</span>
        @endforeach
        @if($ww->non_compliances_other)
          <span class="pill poor" style="margin:3px 4px 3px 0">{{ $ww->non_compliances_other }}</span>
        @endif
      </div>
    @endif
  </section>
  @endif

@endif

{{-- ---------- Findings ---------- --}}
@if($inspection->observations || $inspection->recommendations)
<section>
  <h3>Findings</h3>
  @if($inspection->observations)
    <div class="fnd-label">Observations</div>
    <div class="prose">{!! nl2br(e($inspection->observations)) !!}</div>
  @endif
  @if($inspection->recommendations)
    <div class="fnd-label" style="margin-top:18px">Recommendations</div>
    <div class="prose">{!! nl2br(e($inspection->recommendations)) !!}</div>
  @endif
</section>
@endif

{{-- ---------- Team ---------- --}}
@if($inspection->team->count())
<section>
  <h3>Inspection team</h3>
  <div class="desc">Only these officers may draft the report and letter for this visit</div>
  <table>
    <thead><tr><th>Name</th><th>Position</th><th>Institution</th><th>Account</th></tr></thead>
    <tbody>
      @foreach($inspection->team as $m)
        <tr>
          <td><strong>{{ $m->name }}</strong>@if($m->is_lead) <span class="pill good" style="font-size:9.5px">Lead</span>@endif</td>
          <td style="font-size:12.5px">{{ $m->position ?: '—' }}</td>
          <td style="font-size:12.5px">{{ $m->institution ?: '—' }}</td>
          <td style="font-size:12px">
            @php
              /* The badge states the rule that actually governs signing, not
                 a proxy for it. A row may carry no account link and still
                 belong to an officer who may sign, because the name matches
                 theirs - which is how an officer came to be told they could
                 not sign their own inspection. */
              $matches = $m->user_id
                  ? \App\Models\User::where('id', $m->user_id)->get()
                  : \App\Models\User::whereRaw('LOWER(TRIM(name)) = ?',
                        [mb_strtolower(trim($m->name))])->get();
            @endphp
            @if($matches->count() === 1)
              <span class="pill good" style="font-size:9.5px">May sign</span>
              @unless($m->user_id)
                <div style="font-size:10.5px;color:var(--tertiary);margin-top:2px">
                  matched by name
                </div>
              @endunless
            @elseif($matches->count() > 1)
              {{-- Several accounts carry this name, so the platform cannot
                   say which officer this is — and every one of them can
                   currently sign as though they were. Worth stating rather
                   than showing a reassuring tick. --}}
              <span class="pill poor" style="font-size:9.5px">{{ $matches->count() }} accounts share this name</span>
              <div style="font-size:10.5px;color:var(--danger);margin-top:2px">
                any of them could sign as this officer
              </div>
            @else
              <span class="pill na" style="font-size:9.5px">No account &mdash; cannot sign</span>
            @endif
          </td>
        </tr>
      @endforeach
    </tbody>
  </table>
</section>
@endif

{{-- ---------- Delete the inspection ---------- --}}
@php
  // Mirrors InspectionController::destroy(): only an inspector who was on
  // the visit, and only while nothing has been signed or issued.
  $mayDeleteInspection = $mine
      && ! $sealed
      && ! ($report && $report->allSignatures()->exists())
      && ! $inspection->documents()->where('status', \App\Models\Document::ISSUED)->exists();
@endphp

@if($mayDeleteInspection)
<section class="danger-zone">
  <h3>Remove this inspection</h3>
  <div class="desc">
    For an entry made in error &mdash; a test record, the wrong premises, or the same
    visit entered twice. Once a report is signed or a letter issued, it can no longer
    be removed.
  </div>

  <button type="button" class="link-danger"
          onclick="document.getElementById('del-insp').style.display='block';this.style.display='none'">
    Delete this inspection
  </button>

  <div id="del-insp" class="del-box" style="display:none;margin-top:0">
    <form method="post" action="{{ route('inspection.destroy', $inspection) }}">
      @csrf
      @method('DELETE')
      <b>Delete the whole inspection</b>
      <p>
        The visit, its answers, its photographs and any unsigned report go with it.
        Recorded against your name with the reason you give.
      </p>
      <div class="del-row">
        <input type="text" name="reason" required maxlength="300"
               placeholder="Reason — e.g. test entry, or wrong premises">
        <input type="text" name="confirm" required placeholder="Type DELETE">
        <button type="submit" class="btn btn-danger">Delete inspection</button>
        <button type="button" class="btn btn-ghost"
                onclick="document.getElementById('del-insp').style.display='none';document.querySelector('.link-danger').style.display=''">
          Cancel
        </button>
      </div>
    </form>
  </div>
</section>
@endif

@endsection

@push('styles')
<style>
  /* The short names are defined in the layout now, for every screen at
     once. This bridge used to set them here - and set them to the brand
     tints, which cannot carry text: white on --primary is 2.70:1 and
     --danger on white is 3.82:1, both under the 4.5:1 floor. Removing it
     lets the layout's deepened values through. */

  .soft{color:var(--tertiary);font-size:11.5px}
  td.k{color:var(--tertiary);width:34%;font-size:12.5px}
  tr.viewing td{background:#EDF6FB}

  .note{padding:14px 18px;margin-bottom:18px;font-size:14px;line-height:1.6;
        border-left:4px solid var(--primary);background:#E8F4FA}
  .note strong{display:block;font-family:var(--f-head);font-size:11px;font-weight:600;
               letter-spacing:.8px;text-transform:uppercase;margin-bottom:4px}
  .note.ok{border-left-color:var(--success);background:#E9F5EE}
  .note.ok strong{color:#00612B}
  .note.warn{border-left-color:var(--warning);background:#FFF8E5}

  /* A premises may span more than one zoning, so the codes stack. The
     second and later ones are spaced off the first rather than running
     together, and a wetland code is called out: on a petrol station it
     is what makes the siting a permanent-closure matter however the
     station scored. */
  .soft-row{margin-top:7px;padding-top:7px;border-top:1px solid var(--line)}
  .pill.warn{background:#FFF4E6;color:#8A4B00}
  .note.warn strong{color:#8A6D00}
  .note.bad{border-left-color:var(--danger);background:#FDECEA}
  .note.bad strong{color:#C62828}

  /* ---- Verdict ---- */
  .verdict{display:flex;justify-content:space-between;align-items:center;gap:18px;
           flex-wrap:wrap;padding:20px 24px;margin-bottom:18px;color:#fff}
  .verdict.good{background:var(--success)} .verdict.fair{background:#8BC34A}
  .verdict.weak{background:var(--warning)} .verdict.poor{background:var(--danger)}
  .verdict.na{background:var(--tertiary)}
  .v-label{font-family:var(--f-head);font-size:10px;letter-spacing:1.2px;
           text-transform:uppercase;opacity:.9;font-weight:600}
  .v-score{font-family:var(--f-head);font-size:38px;font-weight:800;line-height:1.05;
           letter-spacing:-1px}
  .v-sub{font-size:11.5px;opacity:.92;margin-top:2px}
  .v-verdict{font-family:var(--f-head);font-size:19px;font-weight:700}

  /* ---- Checklist ---- */
  .sec-head{display:flex;justify-content:space-between;align-items:center;gap:12px;
    background:#EDF6FB;color:var(--primary);padding:10px 15px;margin:18px 0 0;
    font-family:var(--f-head);font-size:13px;font-weight:600}
  .sec-no{display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;
    background:var(--primary);color:#fff;font-size:11px;margin-right:8px}
  table.chk td{font-size:13px;padding:9px 10px}
  table.chk tr.fail td{background:#FFF8F7}
  table.chk tr:last-child td{border-bottom:none}
  .cmt{color:var(--tertiary);font-size:11.5px;font-style:italic}
  .pill.na{background:var(--canvas);color:var(--body-text)}
  .prohibited{display:inline-block;margin-left:8px;font-family:var(--f-head);font-size:9.5px;
    font-weight:700;letter-spacing:.5px;text-transform:uppercase;color:#B71C1C;
    background:#FDECEA;padding:2px 7px;vertical-align:1px}

  /* ---- Photographs ---- */
  .gallery{display:flex;gap:12px;flex-wrap:wrap}
  .shot{display:block;width:200px;border:1px solid var(--border);overflow:hidden;
        text-decoration:none}
  .shot img{width:100%;height:138px;object-fit:cover;display:block;transition:transform .2s}
  .shot:hover img{transform:scale(1.04)}
  .shot .cap{display:block;padding:7px 9px;font-size:11.5px;color:var(--body-text);
             background:var(--white)}

  .fnd-label{font-family:var(--f-head);font-size:10.5px;font-weight:600;letter-spacing:1px;
             text-transform:uppercase;color:var(--primary);margin-bottom:6px}
  .prose{font-size:13.5px;line-height:1.75;color:var(--ink)}

  /* ---- Signature ---- */
  .sign-panel{border-left:4px solid var(--warning)}
  .sign-panel.sealed{border-left-color:var(--success)}
  .sp-head{display:flex;justify-content:space-between;align-items:flex-start;
           gap:16px;flex-wrap:wrap;margin-bottom:16px}
  .sp-desc{font-size:13px;color:var(--body-text);margin-top:3px;max-width:640px;line-height:1.6}
  .sp-warn{color:var(--danger);font-weight:600}
  .sp-verify{margin-top:12px;padding:12px 14px;background:#fff;border:1px solid var(--border);
             border-radius:8px;max-width:640px}
  .sp-verify strong{display:block;font-size:12px;text-transform:uppercase;letter-spacing:.05em;
                    color:var(--muted);margin-bottom:6px}
  .sp-verify code{display:block;font-family:Consolas,monospace;font-size:12px;word-break:break-all;
                  color:var(--primary);margin-bottom:6px}
  .sp-verify span{display:block;font-size:12px;color:var(--muted);line-height:1.55}
  .sp-acts{display:flex;gap:9px;flex-wrap:wrap}

  .sig-grid{display:grid;gap:10px;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));
            padding-top:14px;border-top:1px solid var(--border)}
  .sig{display:flex;gap:11px;align-items:flex-start;padding:11px 13px;background:var(--canvas)}
  .sig.done{background:#E8F5E9}
  .sig.director{border-left:3px solid var(--primary)}
  .sig-mark{width:22px;height:22px;display:flex;align-items:center;justify-content:center;
            background:var(--border);color:#fff;font-size:13px;font-weight:700;flex-shrink:0}
  .sig.done .sig-mark{background:var(--success)}
  .sig b{display:block;font-family:var(--f-head);font-size:13px;color:var(--ink)}
  .sig span{display:block;font-size:11px;color:var(--tertiary);margin-top:1px}
  .sig em{display:block;font-size:11px;color:var(--body-text);font-style:normal;margin-top:3px}

  .sign-form{margin-top:16px;padding-top:14px;border-top:1px solid var(--border)}
  .sign-row{display:flex;gap:9px}
  .sign-row input{flex:1}

  /* ---- Deletion ---- */
  .danger-zone{border-left:4px solid var(--border)}
  .link-danger{background:none;border:0;color:var(--danger);cursor:pointer;padding:0;
               font-family:var(--f-head);font-size:11px;font-weight:600;letter-spacing:.7px;
               text-transform:uppercase}
  .link-danger:hover{text-decoration:underline}
  .ret-box{margin-top:16px;padding:16px 18px;background:#FFF6E5;border-left:4px solid var(--warning)}
  .ret-box b{font-family:var(--f-head);color:var(--body-text);display:block;margin-bottom:4px}
  .ret-box p{font-size:12.5px;color:var(--muted);margin-bottom:12px;max-width:620px;line-height:1.55}
  .del-box{margin-top:16px;padding:16px 18px;background:#FDECEA;border-left:4px solid var(--danger)}
  .del-box b{font-family:var(--f-head);color:var(--danger);display:block;margin-bottom:4px}
  .del-box p{font-size:12.5px;color:var(--body-text);margin-bottom:12px;max-width:620px}
  .del-row{display:flex;gap:8px;flex-wrap:wrap}
  .del-row input{flex:1;min-width:150px}
  .btn-danger{background:var(--danger);color:#fff}
  .btn-danger:hover{background:#C62828}

  @media print{
    .topbar,.sidebar,.backdrop,.head-actions,.note,
    .sp-acts,.sign-form,.del-box,.ret-box,.danger-zone{display:none!important}
    .content{padding:0}
    section{break-inside:avoid;box-shadow:none;border:1px solid #ddd}
    .verdict,.sec-head,.pill{-webkit-print-color-adjust:exact;print-color-adjust:exact}
  }
</style>
@endpush