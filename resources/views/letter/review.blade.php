@extends('layouts.app')
@section('title', 'Review — ' . $letter->title)

@section('content')

@php
  $cfg  = config('letters');
  $type = $cfg['types'][$letter->letter_type] ?? $cfg['types']['enforcement'];
  $e    = $inspection->entity;
  [$verdict, $tone] = $inspection->deliberation();

  $stageName = [
    \App\Models\Document::DRAFT            => 'Draft',
    \App\Models\Document::RETURNED         => 'Returned for revision',
    \App\Models\Document::PENDING_DIRECTOR => 'With the Director of Inspection',
    \App\Models\Document::PENDING_SENIOR   => 'With the Senior Inspector',
    \App\Models\Document::PENDING_CHIEF    => 'Awaiting the Chief Inspector',
    \App\Models\Document::APPROVED         => 'Approved',
    \App\Models\Document::ISSUED           => 'Issued',
  ][$letter->status] ?? $letter->status;

  $actionLabel = match($letter->status) {
    \App\Models\Document::DRAFT, \App\Models\Document::RETURNED => 'Submit for Verification',
    \App\Models\Document::PENDING_DIRECTOR => 'Verify and Send to CoK Office',
    \App\Models\Document::PENDING_SENIOR   => 'Verify and Send to Chief Inspector',
    \App\Models\Document::PENDING_CHIEF    => 'Approve',
    \App\Models\Document::APPROVED         => 'Record as Issued',
    default => null,
  };

  $failed = $inspection->answers->where('status', 'no')
      ->map(fn ($a) => $a->item?->label)->filter()->values();

  /* The same values the Word export is filled with — the one source
     both this review page and show.blade.php read, so a reviewer sees
     exactly the letter that will be signed and served, not a separate
     reconstruction of it. */
  $f = \App\Http\Controllers\LetterTemplateController::fields($letter);

  /* The letter as one assembly, shared with the letter page, the print
     view and the Word export. */
  $body = \App\Services\LetterBody::for($letter);

  /* Whether anything actually differs - not merely whether the letter holds
     its own copy of the wording. A letter whose stored body now reads
     exactly as the approved wording does (an administrator having since
     revised the form to match) gives a reviewer nothing to check, and
     offering them a tab of unchanged paragraphs would waste the one
     signal that is meant to mean something. */
  $hasDiff = \App\Services\LetterWordingDiff::changed($letter);
@endphp

<div class="page-head">
  <div>
    <div class="crumb">{{ $type['name'] }} &middot; {{ $stageName }}</div>
    <h2>{{ $e->name }}</h2>
    <p>
      Inspected {{ $inspection->inspection_date->format('j F Y') }} by {{ $inspection->inspector_name }}
      &middot; {{ round((float) $inspection->compliance, 1) }}% compliance
      &middot; drafted by {{ $letter->creator?->name }}
    </p>
  </div>
    <div class="head-actions">
    <a href="{{ route('letter.word', $letter) }}"
       class="btn btn-primary btn-lg"
       style="font-weight:700">
      &#128196; {{ $body['template']['ready'] ? 'Open Official Letter (Word)' : 'Open Letter (Word)' }}
    </a>
    {{-- The report the letter rests on, as it will be read: a letter
         states findings and the signed report is what evidences them, so
         whoever is about to sign this can read the evidence without going
         looking for it. --}}
    <a href="{{ route('inspection.preview', $inspection) }}" target="_blank"
       class="btn btn-ghost">Report (PDF)</a>
    <a href="{{ route('inspection.word', $inspection) }}" class="btn btn-ghost">Report (Word)</a>

    {{-- A reviewer holding the letter may correct it here rather than
         send it back down the chain for one line. --}}
    @if($letter->mayBeEditedBy(auth()->user()))
      <a href="{{ route('letter.edit', $letter) }}" class="btn btn-primary">Edit the wording</a>
    @endif
  </div>
</div>

@if($errors->any())
  <div class="callout"><b>Cannot proceed</b><p style="font-size:14px;font-weight:400">{{ $errors->first() }}</p></div>
@endif

@if($letter->status === \App\Models\Document::RETURNED)
  <div class="callout">
    <b>Returned for revision</b>
    <p style="font-size:14.5px">{{ $letter->transitionLog->last()?->comment }}</p>
    <small>Returned by {{ $letter->transitionLog->last()?->actor?->name }},
      {{ $letter->transitionLog->last()?->created_at->diffForHumans() }}</small>
  </div>
@endif

{{-- ══════════ Action panel ══════════ --}}
@if($canAct || $canReturn)
<section class="action-panel no-print">
  <div class="ap-left">
    <div class="ap-stage">{{ $stageName }}</div>
    <div class="ap-note">
      @switch($letter->status)
        @case(\App\Models\Document::PENDING_DIRECTOR)
          Verify the findings and the wording, then send to the CoK office.
          @if(! $inspection->hasSealedReport())
            {{-- The report arrives here unsealed on purpose: the letter is
                 drafted on the team's signatures so that the Director sees
                 both together. Sealing the report is the Director's own
                 act, and it is what lets this letter go further - see
                 LetterWorkflowController::assertReportIsSealed(). --}}
            <strong style="display:block;margin-top:6px">
              The report is not sealed yet. Sign it on the
              <a href="{{ route('inspection.show', $inspection) }}">inspection page</a>
              first &mdash; the letter cannot be passed on until it is.
            </strong>
          @endif
          @break
        @case(\App\Models\Document::PENDING_SENIOR)
          Verify centrally before it reaches the Chief Inspector for signature.
          @break
        @case(\App\Models\Document::PENDING_CHIEF)
          Approving freezes the letter and readies it for print. It is signed
          by hand once printed, not here.
          @break
        @case(\App\Models\Document::APPROVED)
          Approved. Assign the reference, print, stamp and dispatch to the owner.
          @break
        @case(\App\Models\Document::ISSUED)
          This letter has been served on the owner. It cannot be returned or
          amended. A correction requires a new letter on the same case.
          @break
        @default
          Submitting sends the letter and its report to the Director of Inspection.
      @endswitch
    </div>
  </div>
  <div class="ap-right">
    @if($canReturn && ! in_array($letter->status, [\App\Models\Document::DRAFT, \App\Models\Document::RETURNED], true))
      <button type="button" class="btn btn-ghost" id="return-btn">Return for Revision</button>
    @endif
    @if($canAct && $actionLabel)
      {{-- Approving a letter is a plain move to the next stage, the same
           as verifying it - not a signature. The letter is signed by hand
           once printed; nothing here asks for a password or a certificate. --}}
      <form method="post" action="{{ $letter->status === \App\Models\Document::APPROVED
            ? route('letter.issue', $letter)
            : ($letter->status === \App\Models\Document::DRAFT || $letter->status === \App\Models\Document::RETURNED
                ? route('letter.submit', $letter)
                : route('letter.advance', $letter)) }}"
            style="display:inline">
        @csrf
        {{-- Where this officer is standing in for the office holding the
             next stage, both stages are theirs and the letter passes
             through both in one act. Said on the button, so they are not
             left to work it out from the letter having jumped two stages.
             See Document::reviewPathFor(). --}}
        <button type="submit" class="btn btn-success">
          {{ $carries ? 'Verify and approve' : $actionLabel }}
        </button>
      </form>
      @if($carries)
        <div class="mini" style="margin-top:6px;max-width:34ch">
          You hold this stage and the next, acting {{ $actingAs }}. Both are
          passed together and recorded as such.
        </div>
      @endif
    @endif
  </div>
</section>

@if($canReturn)
<section id="return-form" class="no-print" style="display:none">
  <h3>Return for revision</h3>
  <div class="desc">
    Say which part needs correcting. The letter goes back to
    {{ $letter->creator?->name }} with this attached.
  </div>
  <form method="post" action="{{ route('letter.return', $letter) }}">
    @csrf

    <label style="display:block;margin-bottom:8px;font-weight:600">
      What needs changing?
    </label>
    <select name="flagged_section" required
            style="width:100%;padding:10px;margin-bottom:14px;
                   border:1px solid var(--border);font-family:var(--f-body)">
      <option value="">Choose the part that is wrong</option>
      <option value="reference_date">Reference number / date</option>
      <option value="addressee">Addressee name / phone / district</option>
      <option value="subject">Subject line (Impamvu)</option>
      <option value="body">Main body wording</option>
      <option value="requirements">Requirements / recommendations list</option>
      <option value="deadline">Deadline period</option>
      <option value="signatory">Signatory name</option>
      <option value="distribution">Distribution list (Bimenyeshejwe)</option>
      <option value="other">Something else</option>
    </select>

    <textarea name="comment" rows="4" required minlength="10"
              placeholder="Exactly what is wrong and what it should say instead…"
              style="width:100%">{{ old('comment') }}</textarea>

    <div style="margin-top:14px;display:flex;gap:10px">
      <button type="submit" class="btn btn-primary">Return the Letter</button>
      <button type="button" class="btn btn-ghost" id="return-cancel">Cancel</button>
    </div>
  </form>
</section>
@endif
@endif

{{-- ══════════ Tabs ══════════ --}}
<div class="tabs no-print">
  <button class="tab on" data-pane="pane-letter">The Letter</button>
  @if($hasDiff)
    <button class="tab" data-pane="pane-changes">What Changed</button>
  @endif
  <button class="tab" data-pane="pane-report">Inspection Report</button>
  <button class="tab" data-pane="pane-history">History</button>
</div>

{{-- ---------- Letter ---------- --}}
<section id="pane-letter" class="pane">

  {{--
    The letter, from partials/letter-document - the same assembly the
    letter page, the print view and the Word export render from. A
    reviewer approving a letter here is approving what the premises will
    actually receive, which was not previously true: this pane printed the
    enforcement paragraphs whatever letter it was shown.
  --}}
  @if($body['template']['refusal'])
    <div class="note no-print" style="border-left-color:var(--warning);background:#FFF8E1">
      <strong style="color:#8D6E63">Not yet printable</strong>
      {{ $body['template']['refusal'] }}
    </div>
  @endif

  @php
    $imported = \App\Services\LetterFile::isImported($letter);
    $pending  = ! $imported && \App\Services\LetterTemplates::isPendingFor($letter);
  @endphp

  @unless($pending)
    @include('partials.letter-cautions', ['body' => $body, 'letter' => $letter])
  @endunless

  {{--
    That the wording is the officer's own, and where to read what they did
    with it.

    The letter page says "The wording was edited on this letter"; this
    screen said nothing at all, which is the wrong way round - the officer
    who edited it already knows, and the reviewer deciding whether to put
    the Chief Inspector's name to it is the one who needs telling. Said
    here rather than in letter-cautions because it is not a caution: an
    officer editing the wording is allowed, expected, and the whole reason
    the approval chain exists.
  --}}
  @if($hasDiff)
    <div class="note no-print">
      <strong>The wording is this officer&rsquo;s own</strong>
      These paragraphs were edited rather than taken from
      {{ \App\Services\LetterTemplates::hasFor($letter)
          ? 'the approved form'
          : 'the unit\'s standard clauses' }}.
      Read <button type="button" class="wd-jump" data-pane="pane-changes">what
      changed</button> before approving it.
    </div>
  @endif

  {{-- A pending letter has no wording to approve, and an imported one is a
       file the platform did not write, so there is no assembly to render.
       An imported letter's own wording is read out of the file: a reviewer
       must approve the letter that will be served, not the one the
       platform would have written in its place. --}}
  @if($pending)
    @include('partials.letter-pending', ['body' => $body, 'letter' => $letter])
  @elseif($imported)
    @include('partials.letter-imported', ['letter' => $letter])
  @else
    @include('partials.letter-document', ['body' => $body, 'forWord' => false])
  @endif
</section>

{{-- ---------- What changed ---------- ----------

  Beside the letter rather than inside it: the reviewer approves the letter
  as it will be served, and reads the changes to judge it. Putting the marks
  through the letter pane itself would show them a document that does not
  exist.
--}}
@if($hasDiff)
<section id="pane-changes" class="pane" style="display:none">
  @include('partials.letter-wording-diff', ['letter' => $letter])
</section>
@endif

{{-- ---------- Report ---------- --}}
<section id="pane-report" class="pane" style="display:none">
  <div class="verdict {{ $tone }}">
    <div>
      <div class="v-label">Overall compliance</div>
      <div class="v-score">{{ round((float) $inspection->compliance, 1) }}%</div>
    </div>
    <div style="text-align:right">
      <div class="v-label">Deliberation</div>
      <div class="v-verdict">{{ $verdict }}</div>
    </div>
  </div>

  <table style="margin-bottom:22px">
    <tbody>
      <tr><td class="k">Premises</td><td><strong>{{ $e->name }}</strong></td>
          <td class="k">UPI</td><td>{{ $e->upis->first()->upi ?? $e->upi ?? '—' }}</td></tr>
      <tr><td class="k">Owner</td><td>{{ $e->owner ?: '—' }}</td>
          <td class="k">Zoning</td><td>{{ $e->zoning ?: '—' }}</td></tr>
      <tr><td class="k">Location</td><td>{{ collect([$e->district, $e->sector, $e->cell])->filter()->implode(' · ') }}</td>
          <td class="k">Inspector</td><td>{{ $inspection->inspector_name }}</td></tr>
    </tbody>
  </table>

  @if($failed->count())
    <h3 style="margin-bottom:14px">Non-compliant items &mdash; {{ $failed->count() }}</h3>
    <ol class="fail-list">
      @foreach($failed as $l)<li>{{ rtrim($l, '. ') }}</li>@endforeach
    </ol>
  @endif

  {{--
    An inspection may have no checklist template behind it - one recorded
    before the template for its type was published, or an inspection type
    that works from observations rather than a checklist. Reading sections
    off null turned the whole review page into a 500, which stopped the
    letter being reviewed at all over something the reviewer did not need.
  --}}
  @foreach(optional($inspection->template)->sections ?? [] as $section)
    @php
      $earned = 0; $possible = 0;
      foreach ($section->items as $it) {
        $a = $answers->get($it->id);
        if (! $a || ! in_array($a->status, ['yes','no'], true)) continue;
        $possible += (float) $it->max_score;
        if ($a->status === 'yes') $earned += (float) $it->max_score;
      }
      $pct = $possible > 0 ? round(100 * $earned / $possible) : null;
    @endphp
    <div class="sec-head">
      <div><span class="sec-no">{{ $section->section_number }}</span> {{ $section->title }}</div>
      @if($pct !== null)<span class="pill {{ \App\Services\InspectionStats::band((float) $pct) }}">{{ $pct }}%</span>@endif
    </div>
    <table class="chk">
      <tbody>
        @foreach($section->items as $item)
          @php $a = $answers->get($item->id); @endphp
          <tr class="{{ optional($a)->status === 'no' ? 'fail' : '' }}">
            <td>{{ rtrim($item->label, '. ') }}
              @if(optional($a)->comment)<br><span class="cmt">{{ $a->comment }}</span>@endif</td>
            <td style="width:118px;text-align:right">
              @if(optional($a)->status === 'yes')<span class="pill good">Compliant</span>
              @elseif(optional($a)->status === 'no')<span class="pill poor">Not compliant</span>
              @elseif(optional($a)->status === 'na')<span class="pill na">N/A</span>
              @else <span style="color:var(--tertiary)">—</span>@endif
            </td>
          </tr>
        @endforeach
      </tbody>
    </table>
  @endforeach

  @if($inspection->observations)
    <h3 style="margin:24px 0 10px">Observations</h3>
    <div class="prose">{!! nl2br(e($inspection->observations)) !!}</div>
  @endif
  @if($inspection->recommendations)
    <h3 style="margin:24px 0 10px">Recommendations</h3>
    <div class="prose">{!! nl2br(e($inspection->recommendations)) !!}</div>
  @endif

  @if($inspection->photos->count())
    <h3 style="margin:24px 0 10px">Photographs</h3>
    <div class="gallery">
      @foreach($inspection->photos as $p)
        <a href="{{ $p->url() }}" target="_blank"><img src="{{ $p->url() }}" alt=""></a>
      @endforeach
    </div>
  @endif
</section>

{{-- ---------- History ---------- --}}
<section id="pane-history" class="pane" style="display:none">
  <h3>Movement history</h3>
  <div class="desc">Recorded permanently and never altered</div>
  @if($letter->transitionLog->count())
    <div class="tbl-wrap">
      <table>
        <thead><tr><th>When</th><th>Who</th><th>From</th><th>To</th><th>Comment</th></tr></thead>
        <tbody>
          @foreach($letter->transitionLog as $t)
            <tr>
              <td style="white-space:nowrap;font-size:12.5px">{{ $t->created_at->format('j M Y, H:i') }}</td>
              <td>{{ $t->actor?->name }}<br><span class="mini-note">{{ $t->actor_role }}</span></td>
              <td style="font-size:12px">{{ Str::headline($t->from_status ?? '—') }}</td>
              <td><span class="pill fair">{{ Str::headline($t->to_status) }}</span></td>
              <td style="font-size:12.5px">{{ $t->comment ?: '—' }}</td>
            </tr>
          @endforeach
        </tbody>
      </table>
    </div>
  @else
    <div class="empty" style="padding:30px"><b>Not yet submitted</b>
      <span>Movements appear here once the letter enters the approval chain.</span></div>
  @endif

  @include('partials.signatures', ['signatures' => $letter->signatures])
</section>



<script>
(function () {
  /* One way to open a pane, so a link in the body of one pane lands the
     reader on another with its tab lit - rather than switching the pane
     and leaving the tabs claiming they are still on the letter. */
  function show(pane, scroll) {
    var target = document.getElementById(pane);

    if (! target) { return; }

    document.querySelectorAll('.tab').forEach(function (x) { x.classList.remove('on'); });
    document.querySelectorAll('.pane').forEach(function (p) { p.style.display = 'none'; });

    var tab = document.querySelector('.tab[data-pane="' + pane + '"]');
    if (tab) { tab.classList.add('on'); }

    target.style.display = '';

    /* Only for a jump from inside another pane: the tabs sit at the top of
       the page already, so scrolling on a tab click would move the page
       under a reader who asked for nothing of the sort. */
    if (scroll) { target.scrollIntoView({ behavior: 'smooth', block: 'start' }); }
  }

  document.querySelectorAll('.tab').forEach(function (t) {
    t.addEventListener('click', function () { show(t.dataset.pane, false); });
  });

  document.querySelectorAll('.wd-jump').forEach(function (j) {
    j.addEventListener('click', function () { show(j.dataset.pane, true); });
  });

  var rb = document.getElementById('return-btn');
  var rf = document.getElementById('return-form');
  var rc = document.getElementById('return-cancel');
  if (rb && rf) {
    rb.addEventListener('click', function () {
      rf.style.display = '';
      rf.scrollIntoView({ behavior: 'smooth', block: 'center' });
    });
  }
  if (rc) rc.addEventListener('click', function () { rf.style.display = 'none'; });
})();
</script>

@endsection

@push('styles')
{{-- The same skin the dashboards wear - typeface, text colours,
     the white panel and the green topbar. See partials/unit-skin. --}}
@include('partials.unit-skin')

<style>
  .action-panel{display:flex;justify-content:space-between;align-items:center;gap:20px;
    flex-wrap:wrap;border-left:4px solid var(--primary)}
  .ap-stage{font-family:var(--f-head);font-size:16px;font-weight:600;color:var(--ink)}
  .ap-note{font-size:13.5px;color:var(--body-text);margin-top:3px;max-width:520px}
  .ap-right{display:flex;gap:10px;flex-wrap:wrap}

  .tabs{display:flex;gap:0;margin-bottom:22px;border-bottom:2px solid var(--border)}
  .tab{font-family:var(--f-head);font-size:12.5px;font-weight:600;letter-spacing:.8px;
       text-transform:uppercase;padding:13px 22px;border:0;background:transparent;
       color:var(--tertiary);cursor:pointer;border-bottom:3px solid transparent;margin-bottom:-2px;
       transition:all .2s}
  .tab:hover{color:var(--primary)}
  .tab.on{color:var(--primary);border-bottom-color:var(--primary)}

  /* ---- The letter — same A4, two-page structure as letters/{id} (show.blade.php).
         One source of layout as well as one source of content: a reviewer
         sees exactly the pages that will be signed and served. ---- */
  .page {
    width: 210mm;
    min-height: 297mm;
    margin: 0 auto 20px;
    background: #fff;
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
    padding: 0 0 15mm;
    display: flex;
    flex-direction: column;
    font-family: 'Montserrat', Arial, sans-serif;
    font-size: 11pt;
    line-height: 1.65;
    color: #000;
  }
  .page p, .page div, .page td, .page li, .page span {
    font-family: 'Montserrat', Arial, sans-serif;
    font-size: 11pt;
  }
  .page > .letterhead { margin-top: 22px; }
  .letterhead { margin: 0 0 16pt; }
  .letterhead img { display: block; width: 100%; height: auto; }
  .page > *:not(.letterhead) { padding-left: 22mm; padding-right: 22mm; }
  .annex-page .letterhead { margin-left: 0mm; margin-right: 0mm; width: 100%; }

  .l-footer {
    margin-left: 0mm; margin-right: 0mm;
    padding: 5px 22mm 0 22mm;
    width: 100%; box-sizing: border-box;
    border-top: none;
    font-size: 9pt;
    color: #00B0F0;
    text-align: center;
    font-family: 'Montserrat', Arial, sans-serif;
    white-space: nowrap;
    background: #fff;
    margin-top: auto;
  }

  .l-ref{margin-bottom:22px}
  .l-date{text-align:right;margin-bottom:26px}
  .l-to{margin-bottom:22px;line-height:1.6}
  .l-subject{margin-bottom:20px}
  .l-salut{margin-bottom:18px}
  .l-body{text-align:justify;margin-bottom:16px}
  .l-reqs{margin:0 0 16px 20px;line-height:1.8}
  .l-reqs li{margin-bottom:6px}
  .l-closing{margin:22px 0 40px}
  .l-sig{margin-bottom:34px;line-height:1.5}
  .sig-img{display:block;height:56px;margin-bottom:4px}
  .l-copies div{margin-top:5px}
  .letter-header{display:flex;justify-content:space-between;align-items:center;width:100%}
  .l-ref,.l-date{display:inline-block}
  .u-bold{font-weight:bold;text-decoration:underline}
  .signed{font-family:var(--f-head);font-size:11px;color:var(--success);
          margin-top:8px;font-weight:600;letter-spacing:.5px;text-transform:uppercase}

  .verdict{display:flex;justify-content:space-between;align-items:center;
           padding:18px 22px;margin-bottom:22px;color:#fff}
  .verdict.good{background:var(--success)} .verdict.fair{background:#8BC34A}
  .verdict.weak{background:var(--warning)} .verdict.poor{background:var(--danger)}
  .v-label{font-family:var(--f-head);font-size:10px;letter-spacing:1.2px;text-transform:uppercase;
           opacity:.9;font-weight:600}
  .v-score{font-family:var(--f-head);font-size:38px;font-weight:800;line-height:1.05}
  .v-verdict{font-family:var(--f-head);font-size:19px;font-weight:700}

  td.k{color:var(--tertiary);width:17%;font-size:12px;font-family:var(--f-head);
       text-transform:uppercase;letter-spacing:.5px}
  ol.fail-list{margin:0 0 24px 24px;line-height:2;font-size:14px}
  ol.fail-list li{color:var(--danger);font-weight:600}

  .sec-head{display:flex;justify-content:space-between;align-items:center;gap:12px;
    background:#E8F4FA;color:var(--primary);padding:10px 15px;margin:16px 0 0;
    font-family:var(--f-head);font-size:13px;font-weight:600}
  .sec-no{display:inline-flex;align-items:center;justify-content:center;width:22px;height:22px;
    background:var(--primary);color:#fff;font-size:11px;margin-right:8px}
  table.chk td{font-size:13px;padding:8px 10px}
  table.chk tr.fail td{background:#FDECEA}
  .cmt{color:var(--body-text);font-size:11.5px;font-style:italic}
  .prose{font-size:14px;line-height:1.75}
  .gallery{display:flex;gap:12px;flex-wrap:wrap}
  .gallery img{width:190px;height:132px;object-fit:cover;border:1px solid var(--border)}
  .mini-note{font-size:11px;color:var(--tertiary)}

  textarea{width:100%;padding:12px;border:1px solid var(--border);font-family:var(--f-body);font-size:14px}

  @media print{
    .no-print,.tabs,.topbar,.sidebar,.backdrop,.page-head{display:none!important}
    .pane{display:block!important}
    #pane-history,#pane-report{display:none!important}
    .content{padding:0}
    .page{
      box-shadow:none; margin:0; padding:0 0 20mm; width:100%;
      min-height:100vh; page-break-after:always; display:block;
    }
    .page:last-child{page-break-after:auto}
    .l-footer{
      position:fixed; bottom:0; left:0; width:100%; margin:0;
      padding:5px 22mm; background:#fff; z-index:1000;
      border-top:none; box-sizing:border-box;
    }
    .annex-page .letterhead{margin-left:0;margin-right:0;width:100%}
  }
  @media(max-width:760px){
    .page{padding:24px 18px;font-size:14px}
    .tab{padding:11px 13px;font-size:11px}
  }
</style>
@endpush