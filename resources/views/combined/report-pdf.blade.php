{{--
  The combined report: many premises, one document, landscape.

  The table follows the form the unit already uses on paper — serial, the
  premises and its particulars, a photograph with its caption, what was found
  not to comply, and what was recommended. What the paper form could not do is
  say which visit each line refers to when a premises was inspected more than
  once, so the inspection count is printed with its dates and the visit this
  report speaks for is marked.

  Signed over its own bytes like the single report, so nothing here may vary
  between two renderings: no now(), no random ordering.
--}}
@php
  $inspections = $report->inspections;

  $inline = function (?string $path, int $limit = 2_000_000): ?string {
      if (! $path) { return null; }
      /* Whichever disk holds it: the letterhead and the signatures are
         public, an inspection photograph is private, and a photograph
         taken before that change is still on the public disk. */
      $disk = \App\Services\StoredImage::diskFor($path);
      if (! $disk->exists($path) || $disk->size($path) > $limit) { return null; }
      return 'data:' . ($disk->mimeType($path) ?: 'image/jpeg')
           . ';base64,' . base64_encode($disk->get($path));
  };

  /* Shrunk to what a table cell can show rather than dropped, as in the
     single report: a photograph that vanishes without a trace is evidence
     nobody can account for. */
  $thumbnail = function (?string $path) use ($inline): ?string {
      if (! $path) { return null; }

      /* Whichever disk holds it: the letterhead and the signatures are
         public, an inspection photograph is private, and a photograph
         taken before that change is still on the public disk. */
      $disk = \App\Services\StoredImage::diskFor($path);

      if (! $disk->exists($path)) { return null; }

      $bytes = $disk->get($path);

      if (strlen($bytes) <= 400_000) {
          return 'data:' . ($disk->mimeType($path) ?: 'image/jpeg')
               . ';base64,' . base64_encode($bytes);
      }

      $image = @imagecreatefromstring($bytes);

      if ($image === false) { return null; }

      $scaled = imagescale($image, min(520, imagesx($image)));
      imagedestroy($image);

      if ($scaled === false) { return null; }

      ob_start();
      imagejpeg($scaled, null, 76);
      $small = (string) ob_get_clean();
      imagedestroy($scaled);

      return $small === '' ? null : 'data:image/jpeg;base64,' . base64_encode($small);
  };

  $mark       = \App\Services\Branding::embedded();
  $letterhead = \App\Services\Branding::letterhead();
  $signatures = $report->signatures->keyBy('signer_id');
@endphp

<style>
  h1   { font-size: 13pt; font-weight: bold; color: #34A8DB; text-align: center; }
  .unit{ font-size: 8.5pt; color: #606874; }
  .ref { text-align: center; font-size: 8pt; color: #606874; }
  table{ font-size: 7.5pt; }
  th   { background-color: #f2f4f7; font-weight: bold; font-size: 7.5pt; color: #606874; }
  .sn  { text-align: center; }
  .lbl { color: #606874; font-size: 7pt; }
  .small { font-size: 7pt; color: #606874; }
  .bad { color: #C62828; }
  .this-visit { font-weight: bold; color: #34A8DB; }
  .signame { font-size: 8pt; font-weight: bold; }
  .sigrole { font-size: 7pt; color: #34A8DB; font-weight: bold; }
  .foot { font-size: 7pt; color: #606874; text-align: center; }
</style>

@if($letterhead)
  <img src="{{ $letterhead }}" width="640">
  <div class="unit">Inspection Unit &mdash; {{ $report->subjectLabel() }} Inspection</div>
@else
  <table border="0" cellpadding="0">
    <tr>
      <td width="8%">@if($mark) <img src="{{ $mark }}" width="50"> @endif</td>
      <td width="92%">
        <div style="font-size:7.5pt;color:#606874;font-weight:bold">REPUBLIC OF RWANDA</div>
        <div style="font-size:13pt;font-weight:bold;color:#34A8DB">CITY OF KIGALI</div>
        <div class="unit">Inspection Unit &mdash; {{ $report->subjectLabel() }} Inspection</div>
      </td>
    </tr>
  </table>
@endif

<h1>{{ mb_strtoupper($report->title ?: 'COMBINED INSPECTION REPORT') }}</h1>

<div class="ref">
  @if($report->reference_number)
    Ref N&deg; {{ $report->reference_number }} &middot;
  @endif
  {{ $report->periodLabel() }} &middot;
  {{ $inspections->count() }} {{ \Illuminate\Support\Str::plural('premises', $inspections->count()) }}
  inspected
</div>

<table border="1" cellpadding="3">
  {{-- The listing runs to one row per premises and always spans pages,
       so its columns are named at the top of each of them. --}}
  <thead>
    <tr>
      <th width="4%">S/N</th>
      <th width="26%">Entity name / address</th>
      <th width="22%">Photograph (with caption)</th>
      <th width="26%">Incompliance findings</th>
      <th width="22%">Recommendations</th>
    </tr>
  </thead>

  @foreach($inspections as $inspection)
    @php
      $e     = $inspection->entity;
      $photo = $inspection->photos->first();
      $src   = $photo ? $thumbnail($photo->path) : null;

      /* Every visit to this premises, so the reader can see the history and
         which visit this line reports. */
      $visits = $e
          ? \App\Models\Inspection::where('entity_id', $e->id)
              ->where('status', 'completed')
              ->orderBy('inspection_date')
              ->get(['id', 'inspection_date'])
          : collect();

      /* What did not comply, in the inspector's own words where there are
         any, and by the checklist where there are not. */
      $failures = collect();

      foreach ($inspection->answers as $a) {
          if ($a->status !== 'no') { continue; }
          $item = $a->item ?? null;
          $failures->push(trim(($item?->label ?: 'Requirement not met')
              . ($a->comment ? ' — ' . $a->comment : '')));
      }

      foreach ($inspection->faults as $f) {
          $failures->push(trim(($f->fault?->title ?: 'Fault recorded')
              . ($f->amount ? ' (RWF ' . number_format((float) $f->amount) . ')' : '')));
      }

      if ($inspection->non_compliances) {
          foreach ((array) $inspection->non_compliances as $nc) {
              $failures->push(\App\Models\WastewaterInspection::NON_COMPLIANCES[$nc] ?? $nc);
          }
      }
    @endphp
    <tr>
      <td class="sn">{{ $loop->iteration }}</td>

      <td>
        <b>{{ $e?->name ?: 'Premises not named' }}</b><br>
        <span class="lbl">UPI:</span> {{ $e?->upi ?: '—' }}<br>
        <span class="lbl">Owner:</span> {{ $e?->owner ?: '—' }}<br>
        <span class="lbl">Phone:</span> {{ $e?->telephone ?: '—' }}<br>
        <span class="lbl">District:</span> {{ $e?->district ?: '—' }}<br>
        <span class="lbl">Sector:</span> {{ $e?->sector ?: '—' }}<br>
        <span class="lbl">Cell:</span> {{ $e?->cell ?: '—' }}<br>
        <span class="lbl">Inspections:</span> {{ $visits->count() }}
        @foreach($visits as $v)
          @php $isThis = $v->id === $inspection->id; @endphp
          <br><span class="{{ $isThis ? 'this-visit' : 'small' }}">
            {{ $v->inspection_date?->format('j M Y') }}@if($isThis) — this report @endif
          </span>
        @endforeach
      </td>

      <td align="center">
        @if($src)
          <img src="{{ $src }}" width="150">
          <div class="small">{{ $photo->caption ?: 'Photograph taken at the inspection' }}</div>
        @elseif($photo)
          <span class="small">A photograph was taken but could not be included here.
            Ask the Inspection Unit for it, quoting this report.</span>
        @else
          <span class="small">No photograph recorded</span>
        @endif
      </td>

      <td>
        @if($failures->isEmpty())
          <span class="small">No incompliance recorded at this inspection.</span>
        @else
          @foreach($failures->take(12) as $f)
            <span class="bad">&bull;</span> {{ $f }}<br>
          @endforeach
          @if($failures->count() > 12)
            <span class="small">and {{ $failures->count() - 12 }} more, set out in the
              inspection report for this premises.</span>
          @endif
        @endif
      </td>

      <td>
        @if($inspection->recommendations)
          {!! nl2br(e($inspection->recommendations)) !!}
        @elseif($inspection->owner_recommendations)
          {!! nl2br(e($inspection->owner_recommendations)) !!}
        @else
          <span class="small">None recorded</span>
        @endif
      </td>
    </tr>
  @endforeach
</table>

<br>

@php
  $inspectors = $report->inspectors();
@endphp

{{-- Heading and table as one block, the same as the single-inspection
     report. See PdfHtml. --}}
<div nobr="true">
<b>Prepared by</b>
<div class="small">The officers below each inspected at least one of the premises in this report.</div>

<table border="1" cellpadding="3">
  {{-- No <thead> on a signature table: the block around it travels as
       one, so there is no page for a header to repeat on, and a second
       transaction would commit the block's own. See PdfHtml. --}}
  <tr>
    <th width="28%">Name and role</th>
    <th width="22%">Institution</th>
    <th width="28%">Signature</th>
    <th width="22%">Signed</th>
  </tr>
  @foreach($inspectors as $officer)
    @php
      $s   = $signatures->get($officer->id);
      $ink = $s ? ($inline($s->signature_path, 500_000) ?? $inline($officer->signature_path, 500_000)) : null;
    @endphp
    <tr>
      <td>
        <span class="signame">{{ $officer->name }}</span><br>
        <span class="sigrole">{{ $officer->position ?: 'Inspector' }}</span>
      </td>
      <td class="small">City of Kigali</td>
      <td align="center">
        @if($ink)
          <img src="{{ $ink }}" width="110">
        @elseif($s)
          <span class="small">Signed without a signature image</span>
        @else
          &nbsp;
        @endif
      </td>
      <td class="small">
        @if($s)
          {{ $s->signed_at?->format('j M Y, H:i') }}
          @if($s->signature_method === 'certificate') <br>with a digital certificate @endif
        @else
          Not signed
        @endif
      </td>
    </tr>
  @endforeach
</table>

<br>

@php
  $approvals = $report->signatures->where('stage', 'director')->values();
@endphp

</div>

<div nobr="true">
<b>Verified and approved by</b>
<div class="small">District Inspection Director.</div>

<table border="1" cellpadding="3">
  {{-- No <thead>, as above. --}}
  <tr>
    <th width="28%">Name and role</th>
    <th width="22%">District</th>
    <th width="28%">Signature</th>
    <th width="22%">Signed</th>
  </tr>
  @if($approvals->isEmpty())
    <tr>
      <td>&nbsp;<br>&nbsp;</td>
      <td class="small">{{ $report->district?->name ?? '—' }}</td>
      <td>&nbsp;</td>
      <td class="small">Not yet approved</td>
    </tr>
  @else
    @foreach($approvals as $s)
      @php
        $person = \App\Models\User::find($s->signer_id);
        $ink    = $inline($s->signature_path, 500_000) ?? $inline($person?->signature_path, 500_000);
      @endphp
      <tr>
        <td>
          <span class="signame">{{ $s->signer_name }}</span><br>
          <span class="sigrole">{{ $s->signer_role ?: 'Director of Inspection' }}</span>
        </td>
        <td class="small">{{ $report->district?->name ?? '—' }}</td>
        <td align="center">
          @if($ink) <img src="{{ $ink }}" width="110"> @else &nbsp; @endif
        </td>
        <td class="small">
          {{ $s->signed_at?->format('j M Y, H:i') }}
          @if($s->signature_method === 'certificate') <br>with a digital certificate @endif
        </td>
      </tr>
    @endforeach
  @endif
</table>
</div>

<br>
<hr>
<div class="foot">
  @if(($verifyToken ?? null))
    Signed and sealed on {{ ($sealedAt ?? null)?->format('j F Y \a\t H:i') }}. Its content is fixed.<br>
    <b>Verify at {{ url('/verify/' . $verifyToken) }}</b><br>
    This document also carries its own digital signature: opening it in a PDF reader will show
    who signed it and whether anything has been altered since.
  @else
    Draft — this report is not signed. It becomes final when signed by every inspector whose
    work it covers and approved by the District Inspection Director.
  @endif
</div>
