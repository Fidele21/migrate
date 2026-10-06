{{--
  The combined report as a Word document, landscape.

  Word, because a unit that has to add a paragraph or correct a name before
  sending the report to a Director should not have to ask for the document to
  be regenerated. This is the working copy; the sealed PDF is the record.

  Every photograph appears here, not one per premises as the table in the PDF
  shows: a working copy is where the evidence is reviewed, and a photograph
  left out of it is a photograph nobody looks at.

  Word ignores max-width on an image, so each one carries real width and
  height attributes worked out from its own dimensions - without them a
  1600px photograph arrives at about 1200pt against a printable width of
  760pt and pushes the table off the paper.
--}}
@php
  $inspections = $report->inspections;
  $mark        = \App\Services\Branding::embedded();
  $letterhead  = \App\Services\Branding::letterhead();
  $signatures  = $report->signatures->keyBy('signer_id');

  /* Read from disk and embedded: a Word file opened on another machine
     cannot reach an image on this server. */
  $embed = function (?string $path, int $limit = 12_000_000): ?array {
      if (! $path) { return null; }

      /* Whichever disk holds it: the letterhead and the signatures are
         public, an inspection photograph is private, and a photograph
         taken before that change is still on the public disk. */
      $disk = \App\Services\StoredImage::diskFor($path);

      if (! $disk->exists($path) || $disk->size($path) > $limit) { return null; }

      $bytes = $disk->get($path);
      $size  = @getimagesizefromstring($bytes);

      return [
          'src' => 'data:' . ($disk->mimeType($path) ?: 'image/jpeg')
                 . ';base64,' . base64_encode($bytes),
          'w'   => $size[0] ?? null,
          'h'   => $size[1] ?? null,
      ];
  };

  /* Fitted to a box in points, so Word lays it out instead of overflowing. */
  $fit = function (?array $image, int $boxW, int $boxH): ?array {
      if (! $image) { return null; }

      if (! $image['w'] || ! $image['h']) {
          return $image + ['fw' => $boxW, 'fh' => $boxH];
      }

      $scale = min($boxW / $image['w'], $boxH / $image['h'], 1);

      return $image + [
          'fw' => (int) round($image['w'] * $scale),
          'fh' => (int) round($image['h'] * $scale),
      ];
  };
@endphp
<html xmlns:o="urn:schemas-microsoft-com:office:office"
      xmlns:w="urn:schemas-microsoft-com:office:word"
      xmlns="http://www.w3.org/TR/REC-html40">
<head>
<meta charset="utf-8">
<title>{{ $report->title ?: 'Combined inspection report' }}</title>
<!--[if gte mso 9]><xml>
  <w:WordDocument><w:View>Print</w:View><w:Zoom>100</w:Zoom></w:WordDocument>
</xml><![endif]-->
<style>
  @page { size: A4 landscape; margin: 1.4cm 1.2cm; }
  body { font-family: "Merriweather", Georgia, serif; font-size: 9pt; color: #1a1a1a; line-height: 1.35; }

  .rep  { font-size: 8pt; letter-spacing: 2pt; color: #606874; font-weight: bold; }
  .city { font-size: 16pt; font-weight: bold; color: #34A8DB; }
  .unit { font-size: 9pt; color: #606874; }

  h1 { font-size: 14pt; color: #34A8DB; text-align: center; margin: 10pt 0 2pt; }
  .ref { text-align: center; font-size: 8.5pt; color: #606874; margin-bottom: 12pt; }

  h2 { font-size: 11pt; color: #34A8DB; border-bottom: 0.75pt solid #d5d9e0;
       padding-bottom: 3pt; margin: 16pt 0 7pt; }

  table { width: 100%; border-collapse: collapse; font-size: 8.5pt; }
  td, th { border: 0.5pt solid #c9ced6; padding: 4pt 5pt; vertical-align: top; }
  th { background: #f2f4f7; text-align: left; font-size: 8pt; color: #606874; }

  .lbl { color: #606874; font-size: 7.5pt; }
  .small { font-size: 7.5pt; color: #606874; }
  .bad { color: #C62828; }
  .this-visit { font-weight: bold; color: #34A8DB; }

  .signame { font-size: 9pt; font-weight: bold; }
  .sigrole { font-size: 7.5pt; color: #34A8DB; font-weight: bold; text-transform: uppercase; }

  td.photo { width: 25%; padding: 5pt; vertical-align: top; }
  td.photo img { display: block; margin: 0 auto; }
  td.photo p { font-size: 7.5pt; color: #555; margin: 4pt 0 0; text-align: center; }

  .foot { margin-top: 18pt; padding-top: 7pt; border-top: 0.5pt solid #d5d9e0;
          font-size: 8pt; color: #606874; text-align: center; }
</style>
</head>
<body>

@if($letterhead)
  <img src="{{ $letterhead }}" width="740" alt="City of Kigali">
  <div class="unit">Inspection Unit &mdash; {{ $report->subjectLabel() }} Inspection</div>
@else
  <table style="width:100%;border:none">
    <tr>
      <td style="border:none;width:64pt;vertical-align:middle">
        @if($mark)<img src="{{ $mark }}" width="56" height="56" alt="City of Kigali">@endif
      </td>
      <td style="border:none;vertical-align:middle">
        <div class="rep">REPUBLIC OF RWANDA</div>
        <div class="city">CITY OF KIGALI</div>
        <div class="unit">Inspection Unit &mdash; {{ $report->subjectLabel() }} Inspection</div>
      </td>
    </tr>
  </table>
@endif

<h1>{{ mb_strtoupper($report->title ?: 'COMBINED INSPECTION REPORT') }}</h1>

<div class="ref">
  @if($report->reference_number) Ref N<sup>o</sup> {{ $report->reference_number }} &middot; @endif
  {{ $report->periodLabel() }} &middot;
  {{ $inspections->count() }} {{ Str::plural('premises', $inspections->count()) }} inspected
</div>

<table>
  <tr>
    <th style="width:4%">S/N</th>
    <th style="width:26%">Entity name / address</th>
    <th style="width:22%">Photograph (with caption)</th>
    <th style="width:26%">Incompliance findings</th>
    <th style="width:22%">Recommendations</th>
  </tr>

  @foreach($inspections as $inspection)
    @php
      $e     = $inspection->entity;
      $first = $fit($embed($inspection->photos->first()?->path), 150, 110);

      $visits = $e
          ? \App\Models\Inspection::where('entity_id', $e->id)
              ->where('status', 'completed')->orderBy('inspection_date')
              ->get(['id', 'inspection_date'])
          : collect();

      $failures = collect();

      foreach ($inspection->answers as $a) {
          if ($a->status !== 'no') { continue; }
          $failures->push(trim(($a->item?->label ?: 'Requirement not met')
              . ($a->comment ? ' — ' . $a->comment : '')));
      }

      foreach ($inspection->faults as $f) {
          $failures->push(trim(($f->fault?->title ?: 'Fault recorded')
              . ($f->amount ? ' (RWF ' . number_format((float) $f->amount) . ')' : '')));
      }
    @endphp
    <tr>
      <td style="text-align:center">{{ $loop->iteration }}</td>

      <td>
        <strong>{{ $e?->name ?: 'Premises not named' }}</strong><br>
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

      <td style="text-align:center">
        @if($first)
          <img src="{{ $first['src'] }}" width="{{ $first['fw'] }}" height="{{ $first['fh'] }}"
               style="width:{{ $first['fw'] }}pt;height:{{ $first['fh'] }}pt" alt="Photograph">
          <p class="small">{{ $inspection->photos->first()?->caption ?: 'Photograph taken at the inspection' }}</p>
          @if($inspection->photos->count() > 1)
            <p class="small">{{ $inspection->photos->count() }} photographs in all — see the
              photographic record below</p>
          @endif
        @else
          <span class="small">No photograph recorded</span>
        @endif
      </td>

      <td>
        @if($failures->isEmpty())
          <span class="small">No incompliance recorded at this inspection.</span>
        @else
          @foreach($failures as $f)
            <span class="bad">&bull;</span> {{ $f }}<br>
          @endforeach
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

{{-- ---------- Every photograph ---------- --}}
@php $withPhotos = $inspections->filter(fn ($i) => $i->photos->count()); @endphp

@if($withPhotos->count())
  <h2>Photographic record</h2>
  <p class="small">
    {{ $withPhotos->sum(fn ($i) => $i->photos->count()) }} photographs across
    {{ $withPhotos->count() }} {{ Str::plural('premises', $withPhotos->count()) }}. Each is
    numbered against its premises so it can be cited.
  </p>

  @foreach($withPhotos as $inspection)
    <p style="margin:10pt 0 4pt"><strong>{{ $loop->iteration }}.
      {{ $inspection->entity?->name ?: 'Premises not named' }}</strong>
      <span class="small">&middot; inspected {{ $inspection->inspection_date?->format('j F Y') }}</span></p>

    <table style="table-layout:fixed">
      @foreach($inspection->photos->chunk(4) as $row)
        <tr>
          @foreach($row as $photo)
            @php
              $img = $fit($embed($photo->path), 160, 120);
              /* One string: split across markup lines the number and "of N"
                 arrive separated by a newline and the label reads oddly. */
              $label = ($loop->parent->index * 4 + $loop->iteration)
                     . ' of ' . $inspection->photos->count();
            @endphp
            <td class="photo">
              @if($img)
                <img src="{{ $img['src'] }}" width="{{ $img['fw'] }}" height="{{ $img['fh'] }}"
                     style="width:{{ $img['fw'] }}pt;height:{{ $img['fh'] }}pt"
                     alt="Photograph {{ $label }}">
              @else
                <p class="small">[ this photograph could not be included ]</p>
              @endif
              <p>
                <strong>{{ $label }}</strong>
                @if($photo->caption)<br>{{ $photo->caption }}@endif
              </p>
            </td>
          @endforeach
          @for($i = $row->count(); $i < 4; $i++)<td class="photo"></td>@endfor
        </tr>
      @endforeach
    </table>
  @endforeach
@endif

{{-- ---------- Signatures ---------- --}}
@php $inspectors = $report->inspectors(); @endphp

<h2>Prepared by</h2>
<p class="small">The officers below each inspected at least one of the premises in this report.</p>

<table>
  <tr>
    <th style="width:28%">Name and role</th>
    <th style="width:22%">Institution</th>
    <th style="width:28%">Signature</th>
    <th style="width:22%">Signed</th>
  </tr>
  @foreach($inspectors as $officer)
    @php
      $s   = $signatures->get($officer->id);
      $ink = $s ? $fit($embed($s->signature_path ?: $officer->signature_path, 500_000), 110, 40) : null;
    @endphp
    <tr>
      <td><span class="signame">{{ $officer->name }}</span><br>
          <span class="sigrole">{{ $officer->position ?: 'Inspector' }}</span></td>
      <td class="small">City of Kigali</td>
      <td style="text-align:center">
        @if($ink)
          <img src="{{ $ink['src'] }}" width="{{ $ink['fw'] }}" height="{{ $ink['fh'] }}"
               style="width:{{ $ink['fw'] }}pt;height:{{ $ink['fh'] }}pt" alt="Signature">
        @elseif($s)
          <span class="small">Signed without a signature image</span>
        @else
          &nbsp;
        @endif
      </td>
      <td class="small">
        @if($s)
          {{ $s->signed_at?->format('j M Y, H:i') }}
          @if($s->signature_method === 'certificate')<br>with a digital certificate @endif
        @else
          Not signed
        @endif
      </td>
    </tr>
  @endforeach
</table>

@php $approvals = $report->signatures->where('stage', 'director')->values(); @endphp

<h2>Verified and approved by</h2>
<p class="small">District Inspection Director.</p>

<table>
  <tr>
    <th style="width:28%">Name and role</th>
    <th style="width:22%">District</th>
    <th style="width:28%">Signature</th>
    <th style="width:22%">Signed</th>
  </tr>
  @if($approvals->isEmpty())
    <tr>
      <td style="height:38pt">&nbsp;</td>
      <td class="small">{{ $report->district?->name ?? '—' }}</td>
      <td>&nbsp;</td>
      <td class="small">Not yet approved</td>
    </tr>
  @else
    @foreach($approvals as $s)
      @php
        $person = \App\Models\User::find($s->signer_id);
        $ink    = $fit($embed($s->signature_path ?: $person?->signature_path, 500_000), 110, 40);
      @endphp
      <tr>
        <td><span class="signame">{{ $s->signer_name }}</span><br>
            <span class="sigrole">{{ $s->signer_role ?: 'Director of Inspection' }}</span></td>
        <td class="small">{{ $report->district?->name ?? '—' }}</td>
        <td style="text-align:center">
          @if($ink)
            <img src="{{ $ink['src'] }}" width="{{ $ink['fw'] }}" height="{{ $ink['fh'] }}"
                 style="width:{{ $ink['fw'] }}pt;height:{{ $ink['fh'] }}pt" alt="Signature">
          @else
            &nbsp;
          @endif
        </td>
        <td class="small">
          {{ $s->signed_at?->format('j M Y, H:i') }}
          @if($s->signature_method === 'certificate')<br>with a digital certificate @endif
        </td>
      </tr>
    @endforeach
  @endif
</table>

<div class="foot">
  @if($report->sealed_at && $report->verify_token)
    Signed and sealed on {{ $report->sealed_at->format('j F Y \a\t H:i') }}.<br>
    Verify at {{ url('/verify/' . $report->verify_token) }}<br>
    This Word copy is a working copy. The sealed PDF is the record.
  @else
    Draft — this report is not signed. It becomes final when signed by every inspector whose
    work it covers and approved by the District Inspection Director.
  @endif
</div>

</body>
</html>
