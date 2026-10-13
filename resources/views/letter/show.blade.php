@extends('layouts.app')
@section('title', 'Letter — ' . $letter->title)

@section('content')

@php
  $cfg  = config('letters');
  $type = $cfg['types'][$letter->letter_type] ?? $cfg['types']['enforcement'];
  $e    = $inspection?->entity;
  $D    = \App\Models\Document::class;

  $stages = [
    ['key' => $D::DRAFT,            'label' => 'Draft',           'who' => 'Inspector'],
    ['key' => $D::PENDING_DIRECTOR, 'label' => 'District review', 'who' => 'Director of Inspection'],
    ['key' => $D::PENDING_SENIOR,   'label' => 'Central review',  'who' => 'Senior Inspector'],
    ['key' => $D::PENDING_CHIEF,    'label' => 'Signature',       'who' => 'Chief Inspector'],
    ['key' => $D::APPROVED,         'label' => 'Registry',        'who' => 'Secretary'],
    ['key' => $D::ISSUED,           'label' => 'Issued',          'who' => 'Served'],
  ];

  $order = array_column($stages, 'key');
  $now   = array_search($letter->status, $order, true);
  if ($now === false) { $now = 0; }

  $failed = $inspection?->answers->where('status', 'no')
      ->map(fn ($a) => $a->item?->label)->filter()->values() ?? collect();

  $lastMove = $letter->transitionLog->last();

  /* The same values the Word export is filled with, computed once here
     rather than inside the branch below. The annex page reads $f
     regardless of which branch the letter page takes — a letter type
     with no approved template yet takes the content_html branch above,
     and without this, $f would be undefined by the time the annex tries
     to read $f['recommendations']. */
  $f = \App\Http\Controllers\LetterTemplateController::fields($letter);

  /* The letter as one assembly - the same array the print view, the
     review screen and the Word export render from. */
  $body = \App\Services\LetterBody::for($letter);

  /* Whether this letter is a file the officer supplied rather than one
     the platform wrote. An imported letter has no assembly to show, so
     most of what follows reads differently for it. */
  $imported = \App\Services\LetterFile::isImported($letter);

  /* And whether the unit has supplied any wording for it at all. An
     imported letter is never pending: the officer supplied the wording. */
  $pending = ! $imported && \App\Services\LetterTemplates::isPendingFor($letter);
@endphp

{{-- ══════════ Header (UI) ══════════ --}}
<div class="page-head no-print">
  <div>
    <div class="crumb">
      {{ $type['name'] }} &middot; {{ $type['name_rw'] }}
      @if($letter->case_reference) &middot; Case {{ $letter->case_reference }} @endif
    </div>
    <h2>{{ $letter->title }}</h2>
    <p>
      @if($letter->reference_number)
        Ref N<sup>o</sup> {{ $letter->reference_number }}
      @else
        Reference assigned by the registry after signature
      @endif
      &middot; drafted by {{ $letter->creator?->name }}
      @if($letter->deadline_date) &middot; deadline {{ $letter->deadline_date->format('j F Y') }} @endif
    </p>
  </div>

  <div class="head-actions">
    {{-- Straight to the letter's own form. It used to go to the general
         editor, which turned round and redirected here anyway.

         Offered to the reviewer holding the letter as well as to the
         officers who drafted it: a Director who finds a wrong deadline
         should be able to correct it rather than send the whole letter
         back down the chain for one line. --}}
    @if(($letter->isEditable() && auth()->user()->can('update', $letter))
        || $letter->mayBeEditedBy(auth()->user()))
      <a href="{{ route('letter.edit', $letter) }}" class="btn btn-primary">Edit</a>
    @endif

    {{-- Discard a letter that never left draft, freeing the inspection to
         start a fresh one. Narrower than Edit above: open only to the
         drafting officer, not the reviewer currently holding it - see
         LetterController::assertMayDiscard(). --}}
    @if($canEdit)
      <form method="post" action="{{ route('letter.destroy', $letter) }}"
            onsubmit="return confirm('Discard this letter? This cannot be undone, and a new one may then be drafted for this inspection.')"
            style="display:inline">
        @csrf @method('DELETE')
        <button type="submit" class="btn btn-ghost">Discard</button>
      </form>
    @endif

    <a href="{{ route('letter.review', $letter) }}" class="btn btn-primary">Review &amp; Submit</a>

    {{--
      Open in Word, and download.

      The ms-word: scheme hands the file to the desktop application
      instead of the browser's download tray, which is what an officer
      wants when the next step is to print it on headed paper. Word
      cannot save back over it, so this is for reading and printing -
      the wording is edited in the application, where the reviewer sees
      what was changed.
    --}}
    @if($body['template']['ready'] || $imported)
      <a href="ms-word:ofe|u|{{ route('letter.docx', $letter) }}" class="btn btn-success">
        Open in Word
      </a>
    @endif

    {{-- Nothing to download while the wording is pending. --}}
    @unless($pending)
      <a href="{{ route('letter.word', $letter) }}" class="btn btn-success">
        @if($imported)
          Download (imported file)
        @else
          {{ $body['template']['ready'] ? 'Download (official form)' : 'Download Word' }}
        @endif
      </a>
    @endunless
    <button onclick="window.print()" class="btn btn-ghost">Print</button>

    @if($inspection)
      {{-- The report the letter rests on. A letter states findings and the
           signed report is what evidences them, so the reviewer about to
           sign it can read the evidence without going looking for it. --}}
      <a href="{{ route('inspection.preview', $inspection) }}" target="_blank"
         class="btn btn-ghost">Report (PDF)</a>
      <a href="{{ route('inspection.show', $inspection) }}" class="btn btn-ghost">Inspection</a>
    @endif
  </div>
</div>

@if(session('status'))
  <div class="note no-print" style="border-left-color:var(--success);background:#E8F5E9">
    <strong style="color:#2E7D32">Done</strong>{{ session('status') }}
  </div>
@endif

{{-- ══════════ Where it stands ══════════ --}}
@if($letter->isAwaitingReview())
  <div class="note no-print" style="border-left-color:var(--warning);background:#FFF8E5">
    <strong style="color:#8A6D00">With a reviewer</strong>
    Submitted {{ $letter->submitted_at?->diffForHumans() }} and now
    @switch($letter->status)
      @case($D::PENDING_DIRECTOR) with the Director of Inspection. @break
      @case($D::PENDING_SENIOR)   with the Senior Inspector at the CoK office. @break
      @case($D::PENDING_CHIEF)    awaiting the Chief Inspector's approval. @break
    @endswitch
    @if($letter->mayBeEditedBy(auth()->user()))
      It is with you: correct it here if the change is small, or return it
      with a reason if the inspector needs to answer for it.
    @else
      It cannot be edited or resubmitted until it is approved or returned to you.
    @endif
  </div>

@elseif($letter->status === $D::APPROVED)
  <div class="note no-print" style="border-left-color:var(--success);background:#E8F5E9">
    <strong style="color:#2E7D32">Approved</strong>
    Approved by the Chief Inspector on
    {{ $letter->approved_at?->format('j F Y') }}. The content is frozen,
    and is signed by hand once printed.
    It is with the registry for a reference number, printing and dispatch.
  </div>

@elseif($letter->status === $D::ISSUED)
  <div class="note no-print" style="border-left-color:var(--primary)">
    <strong>Issued</strong>
    Served on {{ $letter->dispatched_to ?: 'the owner' }}
    @if($letter->dispatched_at) on {{ $letter->dispatched_at->format('j F Y') }}@endif.
    A letter that has been served cannot be recalled or amended — a correction
    requires a new letter on the same case.
  </div>

@elseif($letter->status === $D::RETURNED)
  <div class="callout no-print">
    <b>Returned to you</b>
    <p style="font-size:14.5px">{{ $lastMove?->comment ?: 'No reason was recorded.' }}</p>
    <small>Returned by {{ $lastMove?->actor?->name }},
      {{ $lastMove?->created_at->diffForHumans() }}. Correct it and submit again.</small>
  </div>

@elseif($letter->status === $D::DRAFT)
  <div class="note no-print">
    <strong>Draft</strong>
    Not yet submitted. Edit it freely, then use <em>Review &amp; Submit</em> to send it,
    with its inspection report, to the Director of Inspection.
  </div>
@endif

@if($letter->is_manual)
  <div class="note no-print" style="border-left-color:var(--tertiary)">
    <strong style="color:#A08B68">Edited manually</strong>
    This letter has been edited and no longer updates from the inspection.
    @if($letter->imported_from) Imported from {{ $letter->imported_from }}. @endif
    Last edited {{ $letter->edited_at?->diffForHumans() }}.
  </div>
@endif

{{-- ══════════ Approval chain ══════════ --}}
<section class="no-print">
  <h3>Approval chain</h3>
  <div class="desc">Only the Chief Inspector signs enforcement correspondence</div>

  <div class="chain">
    @foreach($stages as $i => $s)
      <div class="stg {{ $i < $now ? 'done' : ($i === $now ? 'here' : '') }}">
        <div class="dot">{!! $i < $now ? '&#10003;' : $i + 1 !!}</div>
        <div class="lbl">{{ $s['label'] }}</div>
        <div class="who">{{ $s['who'] }}</div>
      </div>
      @if(! $loop->last)<div class="link {{ $i < $now ? 'done' : '' }}"></div>@endif
    @endforeach
  </div>
</section>

{{-- ══════════ The letter (pages) ══════════ --}}

@php $bodySource = \App\Services\LetterText::sourceOf($letter); @endphp

@unless($pending)
<div class="note">
  <strong>The document served</strong>
  @if($imported)
    This letter is the file an officer imported. The wording below is read
    out of that file, so it is what the premises receives — but the file,
    not this screen, is the document: its layout and anything in it that
    cannot be read back as text live there.
  @else
    This is the letter. These paragraphs are what prints, what is signed and
    what the Word export carries, so what is read here is what the premises
    receives.
    @if($bodySource === \App\Services\LetterText::STORED)
      The wording was edited on this letter.
    @elseif($bodySource === \App\Services\LetterText::FORM)
      The wording is the City's approved form for {{ $body['inspection_type'] }},
      read from the form itself.
    @else
      The wording is the unit's standard clauses; {{ $body['inspection_type'] }} has
      no approved form for this letter yet.
    @endif
  @endif
</div>
@endunless

{{-- ---------- The letter itself ---------- --}}
{{--
  Rendered from partials/letter-document, the one assembly the print
  view, the review screen and the Word export also read. What is on this
  screen is what is printed, what is signed and what is served - before
  this, the body was written out here as a fixed sequence of fire-safety
  paragraphs, so a closure notice read on screen as a request to put
  things right within thirty days.
--}}
{{-- An imported letter has no approved form behind it, so there is nothing
     for a missing form to refuse. --}}
@if(! $imported && $body['template']['refusal'])
  <div class="note no-print" style="border-left-color:var(--warning);background:#FFF8E1">
    <strong style="color:#8D6E63">Not yet printable</strong>
    {{ $body['template']['refusal'] }}
  </div>
@endif

{{-- The cautions describe an assembly. A pending letter has none: there
     is nothing assembled and nothing to be incomplete about. --}}
@unless($pending)
  @include('partials.letter-cautions', ['body' => $body, 'letter' => $letter])
@endunless

@if($pending)
  @include('partials.letter-pending', ['body' => $body, 'letter' => $letter])
@elseif($imported)
  @include('partials.letter-imported', ['letter' => $letter])
@else
  @include('partials.letter-document', ['body' => $body, 'forWord' => false])
@endif

{{-- ══════════ A letter written in Word ══════════ --}}
{{--
  Importing, and giving an import up again.

  The approved forms cover the letters the unit writes often, not every
  letter it has to write. Before this, an officer with such a letter had
  nowhere to put it: it stayed in Word, on a laptop, outside the approval
  chain and outside the registry. Now it can be brought in, and it then
  travels the same chain as any other - the Director, the Senior
  Inspector, the Chief - with the reviewers told plainly whose wording
  they are reading.

  Only while the letter is still editable, and only for the officers who
  conducted the inspection: the same authority that lets them draft it.
--}}
@if($letter->isEditable() && auth()->user()->can('update', $letter))
<section class="no-print">
  <h3>{{ $imported ? 'The imported file' : 'Import a letter written in Word' }}</h3>
  <div class="desc">
    @if($imported)
      This letter is the file below. Replace it, or give it up and go back to
      the wording the platform writes.
    @else
      For a letter the approved forms do not cover. The file becomes the
      letter: nothing regenerates it and the reviewers read it as it stands.
    @endif
  </div>

  @if($errors->any())
    <div class="callout">
      <b>The file was not imported</b>
      <p style="font-size:14px;font-weight:400">{{ $errors->first() }}</p>
    </div>
  @endif

  <form method="POST" action="{{ route('letter.import', $letter) }}"
        enctype="multipart/form-data" style="max-width:620px">
    @csrf

    <label for="letter_file">The Word document (.docx or .doc, up to 20 MB)</label>
    <input type="file" name="letter_file" id="letter_file"
           accept=".docx,.doc" required>

    <label for="import_reason" style="margin-top:14px">
      Why is this letter being imported rather than drafted from the approved form?
    </label>
    <textarea name="import_reason" id="import_reason" rows="3" required
              placeholder="The reviewers read this before they sign."
              >{{ old('import_reason') }}</textarea>

    <div style="margin-top:14px;display:flex;gap:10px;flex-wrap:wrap">
      <button type="submit" class="btn btn-primary">
        {{ $imported ? 'Replace the file' : 'Import this file' }}
      </button>
    </div>
  </form>

  @if($imported)
    <form method="POST" action="{{ route('letter.import.discard', $letter) }}"
          style="margin-top:12px"
          onsubmit="return confirm('Give up the imported file? This letter will be written from the approved wording again, and the file will be deleted.')">
      @csrf
      @method('DELETE')
      <button type="submit" class="btn btn-ghost">Give up the imported file</button>
    </form>
  @endif
</section>
@endif

{{-- ══════════ Registry ══════════
     Read-only, so shown to anyone who may view this letter at all -
     not only the Secretary. A fine's own reference link sends a
     Director, a Chief Inspector, a Recovery Officer, anyone who may
     view the letter, here: gating the whole section behind
     letter.reference (held only by the Secretary) hid the stamped
     copy from every one of them, which is what made the scan look
     missing when the fine said one had been uploaded. Only opening
     the Registry desk itself - an actual action, not a status - stays
     behind that permission. --}}
<section class="no-print">
  <h3>Registry and dispatch</h3>
  <div class="desc">Reference, printing, stamping and delivery to the owner</div>
  <div class="tbl-wrap">
    <table>
      <tbody>
        <tr>
          <td class="k">Reference assigned</td>
          <td>{{ $letter->reference_number ?: 'Not yet assigned' }}
            @if($letter->referenced_at)<br><span class="mini">{{ $letter->referenced_at->format('j M Y, H:i') }}</span>@endif</td>
        </tr>
        <tr>
          <td class="k">Printed</td>
          <td>{{ $letter->printed_at?->format('j M Y, H:i') ?: 'Not yet printed' }}</td>
        </tr>
        <tr>
          <td class="k">Stamped copy</td>
          <td>
            @if($letter->scan_path)
              <a href="{{ route('letter.scan', $letter) }}" target="_blank" class="pill good">View</a>
            @else Not yet uploaded @endif
          </td>
        </tr>
        <tr>
          <td class="k">Dispatched</td>
          <td>{{ $letter->dispatched_at?->format('j M Y, H:i') ?: 'Not yet dispatched' }}
            @if($letter->dispatched_to)<br><span class="mini">{{ $letter->dispatched_to }}</span>@endif</td>
        </tr>
      </tbody>
    </table>
  </div>
  @can('letter.reference')
    @if($letter->status === $D::APPROVED)
      <div style="margin-top:16px">
        <a href="{{ route('secretary.desk') }}" class="btn btn-primary">Open the Registry</a>
      </div>
    @endif
  @endcan
</section>

{{-- ══════════ History ══════════ --}}
@if($letter->transitionLog->count())
<section class="no-print">
  <h3>History</h3>
  <div class="desc">Every movement of this letter, recorded permanently</div>
  <div class="tbl-wrap">
    <table>
      <thead><tr><th>When</th><th>Who</th><th>Action</th><th>Comment</th></tr></thead>
      <tbody>
        @foreach($letter->transitionLog as $t)
          <tr>
            <td style="white-space:nowrap;font-size:12.5px">{{ $t->created_at->format('j M Y, H:i') }}</td>
            <td>{{ $t->actor?->name }}<br><span class="mini">{{ $t->actor_role }}</span></td>
            <td><span class="pill fair">{{ Str::headline($t->to_status) }}</span></td>
            <td style="font-size:12.5px">{{ $t->comment ?: '—' }}</td>
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>

  @include('partials.signatures', ['signatures' => $letter->signatures, 'heading' => 'Signature'])
</section>
@endif

@endsection

@push('styles')
<style>
  /* ---- Page setup (A4) ---- */
  @page {
    size: A4;
    margin: 20mm 20mm 25mm 20mm; /* extra bottom margin for fixed footer */
  }

  /* ---- Chain (UI) ---- */
  .chain{display:flex;align-items:flex-start;flex-wrap:wrap}
  .stg{text-align:center;flex:1;min-width:96px}
  .dot{width:38px;height:38px;margin:0 auto 8px;display:flex;align-items:center;justify-content:center;
       background:var(--canvas);color:var(--tertiary);font-family:var(--f-head);font-weight:700;
       font-size:14px;border:2px solid var(--border)}
  .stg.done .dot{background:var(--success);border-color:var(--success);color:#fff}
  .stg.here .dot{background:var(--primary);border-color:var(--primary);color:#fff;
                 box-shadow:0 0 0 5px rgba(52,168,219,.18)}
  .stg .lbl{font-family:var(--f-head);font-size:12.5px;font-weight:600;color:var(--ink)}
  .stg.here .lbl{color:var(--primary)}
  .stg .who{font-size:11px;color:var(--tertiary);margin-top:2px}
  .link{flex:0 0 26px;height:2px;background:var(--border);margin-top:19px}
  .link.done{background:var(--success)}

  /* ---- Each A4 page ---- */
  .page {
    width: 210mm;
    min-height: 297mm;
    margin: 0 auto 20px;      /* spacing between pages on screen */
    background: #fff;
    box-shadow: 0 2px 8px rgba(0,0,0,0.1);
    padding: 0 0 15mm;       /* bottom padding for content, footer pushes it */
    display: flex;
    flex-direction: column;
    font-family: 'Montserrat', Arial, sans-serif;
    font-size: 11pt;
    line-height: 1.65;
    color: #000;
  }

  /* Shared content styling */
  .page p,
  .page div,
  .page td,
  .page li,
  .page span {
    font-family: 'Montserrat', Arial, sans-serif;
    font-size: 11pt;
  }

  /* ---- Letterhead (full‑width) ---- */
  .page > .letterhead {
    margin-top: 22px;        /* matches annex header top padding */
  }
  .letterhead {
    margin: 0 0 16pt;
  }
  .letterhead img {
    display: block;
    width: 100%;
    height: auto;
  }

  /* Body content indentation (except letterhead) */
  .page > *:not(.letterhead) {
    padding-left: 22mm;
    padding-right: 22mm;
  }

  /* ---- Annex letterhead: also full‑width ---- */
  .annex-page .letterhead {
    margin-left: 0mm;
    margin-right: 0mm;
    width: 100%;
  }

  /* ---- Footer inside each page ---- */
  .l-footer {
    margin-left: 0mm;
    margin-right: 0mm;
    padding: 5px 22mm 0 22mm;
    width: 100%;
    box-sizing: border-box;
    border-top: none;
    font-size: 5pt;
    color: #00B0F0;
    text-align: center;
    font-family: 'Montserrat', Arial, sans-serif;
    white-space: nowrap;
    background: #fff;
    margin-top: auto;        /* pushes footer to bottom of the flex column */
  }

  /* ---- Other letter elements ---- */
  .l-ref{margin-bottom:22px}
  .l-date{text-align:right;margin-bottom:26px}
  .l-to{margin-bottom:22px;line-height:1.6}
  .l-subject{margin-bottom:20px}
  .l-salut{margin-bottom:18px}
  .l-body{text-align:justify;margin-bottom:16px}
  .l-reqs{margin:0 0 16px 20px;line-height:1.8}
  /* The inspector numbers their own lines; nothing is added here. */
  .l-reqs .l-req{margin-bottom:6px}
  .l-closing{margin:22px 0 40px}
  .l-sig{margin-bottom:34px;line-height:1.5}
  .sig-img{display:block;height:56px;margin-bottom:4px}
  .l-copies div{margin-top:5px}
  .letter-header {
    display: flex;
    justify-content: space-between;
    align-items: center;
    width: 100%;
  }
  .l-ref, .l-date { display: inline-block; }
  .u-bold{font-weight:bold;text-decoration:underline}
  .signed{font-family:var(--f-head);font-size:11px;color:var(--success);margin-top:8px;
          font-weight:600;letter-spacing:.5px;text-transform:uppercase}

  td.k{color:var(--tertiary);width:32%;font-family:var(--f-head);font-size:11.5px;
       text-transform:uppercase;letter-spacing:.5px}
  .mini{font-size:11.5px;color:var(--tertiary)}

  /* ---- Print styles ---- */
  @media print {
    .no-print,
    .topbar,
    .sidebar,
    .backdrop {
      display: none !important;
    }
    .content { padding: 0; }
    .page {
      box-shadow: none;
      margin: 0;
      padding: 0 0 20mm;    /* bottom padding to avoid overlap with fixed footer */
      width: 100%;
      min-height: 100vh;    /* ensures each page fills the viewport height */
      page-break-after: always; /* each .page becomes a new printed page */
      display: block;        /* flex might cause issues in some print engines */
    }
    /* Last page shouldn't force a break after */
    .page:last-child {
      page-break-after: auto;
    }

    /* Fixed footer on every printed page */
    .l-footer {
      position: fixed;
      bottom: 0;
      left: 0;
      width: 100%;
      margin: 0;
      padding: 5px 22mm;
      background: #fff;
      z-index: 1000;
      border-top: none;
      box-sizing: border-box;
    }

    /* Ensure annex letterhead stays full‑width in print */
    .annex-page .letterhead {
      margin-left: 0;
      margin-right: 0;
      width: 100%;
    }
  }

  /* ---- Responsive (screen) ---- */
  @media(max-width:760px){
    .page { padding: 24px 18px; font-size: 14px; }
    .link { display: none; }
    .stg { min-width: 80px; margin-bottom: 14px; }
  }
</style>
@endpush