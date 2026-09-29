{{--
  The inspection report as a PDF.

  Separate from report-word.blade.php because TCPDF reads a small subset of
  HTML and none of Word's mso- markup: no flexbox, no grid, no shorthand
  borders on cells, and CSS only from a single <style> block or inline. Trying
  to serve both from one template produced a document that was wrong in both.

  What must stay true of this file: it is the document that gets signed, so
  everything shown here is inside the signature, and nothing here may vary
  between two renderings of the same sealed report - no now(), no random
  ordering, nothing read from the session.
--}}
@php
  $e       = $inspection->entity;
  $faults  = $inspection->faults ?? collect();
  $answers = $answers ?? collect();

  $hasChecklist = $inspection->template && $inspection->template->sections->count();

  $n   = 0;
  $num = function () use (&$n) { return ++$n; };

  $sPremises = $num();
  $sSummary  = $hasChecklist ? $num() : null;
  $sFindings = $hasChecklist ? $num() : null;
  $sFaults   = $faults->count() ? $num() : null;
  $sObs      = $inspection->observations ? $num() : null;
  $sRec      = $inspection->recommendations ? $num() : null;
  $sPhotos   = $inspection->photos->count() ? $num() : null;
  $sSign     = $num();

  $unitName = match ($inspection->type_code) {
      'petrol'       => 'Petrol Station',
      'construction' => 'Ongoing Construction',
      'waste_water'  => 'Wastewater Management',
      default        => 'Building',
  };

  /* Read through the disk, and embedded, because a PDF opened on another
     machine cannot reach a path on this server. */
  $inline = function (?string $path, int $limit = 2_000_000): ?string {
      if (! $path) { return null; }
      $disk = \Illuminate\Support\Facades\Storage::disk('public');
      if (! $disk->exists($path) || $disk->size($path) > $limit) { return null; }
      return 'data:' . ($disk->mimeType($path) ?: 'image/jpeg')
           . ';base64,' . base64_encode($disk->get($path));
  };

  $signatures = collect();
  if ($report = $inspection->report()) {
      $signatures = $report->signatures->keyBy('signer_id');
  }
@endphp

<style>
  h1 { font-size: 15pt; font-weight: bold; text-align: center; }
  h2 { font-size: 10pt; font-weight: bold; color: #0033A0; }
  .lh   { text-align: center; font-size: 9pt; }
  .city { font-size: 12pt; font-weight: bold; }
  .ref  { text-align: center; font-size: 8pt; color: #555555; }
  .k    { font-weight: bold; width: 32%; }
  table { font-size: 8.5pt; }
  th    { background-color: #EEF1F6; font-weight: bold; font-size: 8pt; }
  .small{ font-size: 7.5pt; color: #555555; }
  .sig  { font-size: 8pt; }
  .foot { font-size: 7.5pt; color: #555555; }
</style>

<div class="lh">
  <div>REPUBLIC OF RWANDA</div>
  <div class="city">CITY OF KIGALI</div>
  <div>Directorate of Inspection &mdash; {{ $unitName }} Inspection</div>
</div>

<h1>INSPECTION REPORT</h1>

<div class="ref">
  @if($inspection->case_reference)
    Ref N&deg; {{ $inspection->case_reference }}
  @else
    Reference to be assigned upon issue of the letter
  @endif
  &middot; Visit {{ $inspection->visit_number ?: 1 }}
</div>

<br>

<h2>{{ $sPremises }}. Particulars of the premises</h2>
<table border="0" cellpadding="3">
  <tr><td class="k">Premises</td><td>{{ $e->name ?? '—' }}</td></tr>
  <tr><td class="k">UPI</td><td>{{ $e->upi ?: '—' }}</td></tr>
  <tr><td class="k">Owner</td><td>{{ $e->owner ?: '—' }}</td></tr>
  <tr><td class="k">Telephone</td><td>{{ $e->telephone ?: '—' }}</td></tr>
  <tr><td class="k">Location</td>
      <td>{{ collect([$e->district, $e->sector, $e->cell, $e->village])
              ->filter()->implode(', ') ?: '—' }}</td></tr>
  <tr><td class="k">Date of inspection</td>
      <td>{{ $inspection->inspection_date?->format('j F Y') ?? '—' }}</td></tr>
  @if($inspection->building_category)
    <tr><td class="k">Building category</td><td>{{ $inspection->building_category }}</td></tr>
  @endif
  @if($inspection->permit_number)
    <tr><td class="k">Permit number</td><td>{{ $inspection->permit_number }}</td></tr>
  @endif
</table>

@if($sSummary)
  <br>
  <h2>{{ $sSummary }}. Assessment summary</h2>
  <table border="0" cellpadding="3">
    <tr><td class="k">Score</td>
        <td>{{ $inspection->earned_score }} of {{ $inspection->possible_score }}</td></tr>
    <tr><td class="k">Compliance</td>
        <td>{{ round((float) $inspection->compliance, 1) }}%</td></tr>
    <tr><td class="k">Status</td><td>{{ ucfirst($inspection->status) }}</td></tr>
  </table>
@endif

@if($sFindings)
  <br>
  <h2>{{ $sFindings }}. Detailed findings</h2>
  @foreach($inspection->template->sections as $section)
    <table border="1" cellpadding="3">
      <tr><th colspan="3">{{ $section->title }}</th></tr>
      <tr><th width="52%">Item</th><th width="16%">Result</th><th width="32%">Remark</th></tr>
      @foreach($section->items as $item)
        @php $a = $answers->get($item->id); @endphp
        <tr>
          <td>{{ $item->text }}</td>
          <td>{{ $a?->value ? ucfirst($a->value) : '—' }}</td>
          <td>{{ $a?->remark ?: '' }}</td>
        </tr>
      @endforeach
    </table>
    <br>
  @endforeach
@endif

@if($sFaults)
  <br>
  <h2>{{ $sFaults }}. Faults observed</h2>
  <table border="1" cellpadding="3">
    <tr><th width="46%">Fault</th><th width="30%">Action</th><th width="24%">Amount (RWF)</th></tr>
    @foreach($faults as $f)
      <tr>
        <td>{{ $f->fault?->title ?? 'Recorded fault' }}</td>
        <td>{{ $f->action ?: '—' }}</td>
        <td align="right">{{ $f->amount !== null ? number_format((float) $f->amount) : '—' }}</td>
      </tr>
    @endforeach
    <tr>
      <th colspan="2">Total</th>
      <th align="right">{{ number_format((float) $faults->sum('amount')) }}</th>
    </tr>
  </table>
@endif

@if($sObs)
  <br>
  <h2>{{ $sObs }}. Observations</h2>
  <p>{!! nl2br(e($inspection->observations)) !!}</p>
@endif

@if($sRec)
  <br>
  <h2>{{ $sRec }}. Recommendations</h2>
  <p>{!! nl2br(e($inspection->recommendations)) !!}</p>
@endif

@if($sPhotos)
  <br>
  <h2>{{ $sPhotos }}. Photographic record</h2>
  @foreach($inspection->photos as $photo)
    @php $src = $inline($photo->path); @endphp
    @if($src)
      <table border="0" cellpadding="2">
        <tr><td align="center"><img src="{{ $src }}" width="400"></td></tr>
        <tr><td align="center" class="small">
          {{ $photo->caption ?: 'Photograph ' . $loop->iteration }}
        </td></tr>
      </table>
      <br>
    @endif
  @endforeach
@endif

<br>
<h2>{{ $sSign }}. Signatures</h2>

<p class="small">This inspection was conducted by the officers named below, whose signatures
appear where they have signed.</p>

@php
  $team = $inspection->team->count() ? $inspection->team : collect([(object) [
      'name' => $inspection->inspector_name, 'position' => 'Inspector', 'user_id' => $inspection->inspector_id,
  ]]);
@endphp

<table border="0" cellpadding="4">
  @foreach($team as $m)
    @php
      $person = ($m->user_id ?? null)
          ? \App\Models\User::find($m->user_id)
          : \App\Models\User::where('name', $m->name)->first();

      $signature = $person ? $signatures->get($person->id) : null;
      $ink       = $signature
          ? ($inline($signature->signature_path, 500_000) ?? $inline($person?->signature_path, 500_000))
          : null;
    @endphp
    <tr>
      <td width="34%" class="sig">
        <strong>{{ $m->name }}</strong><br>
        <span class="small">{{ $m->position ?: 'Inspector' }}</span>
      </td>
      <td width="30%">
        @if($ink) <img src="{{ $ink }}" width="90"> @else &nbsp; @endif
      </td>
      <td width="36%" class="small">
        @if($signature)
          Signed {{ $signature->signed_at?->format('j M Y') }}<br>
          @if($signature->signature_method === 'certificate') with a digital certificate @endif
        @else
          Not signed
        @endif
      </td>
    </tr>
  @endforeach

  @php
    $teamIds = $team->pluck('user_id')->filter()
        ->merge($team->pluck('name')->filter()->map(
            fn ($nm) => \App\Models\User::where('name', $nm)->value('id')))
        ->filter()->unique();
    $others = $signatures->reject(fn ($s) => $teamIds->contains($s->signer_id))->values();
  @endphp

  @foreach($others as $s)
    @php
      $person = \App\Models\User::find($s->signer_id);
      $ink    = $inline($s->signature_path, 500_000) ?? $inline($person?->signature_path, 500_000);
    @endphp
    <tr>
      <td class="sig">
        <strong>{{ $s->signer_name }}</strong><br>
        <span class="small">{{ $s->signer_role ?: 'Approving officer' }}</span>
      </td>
      <td>@if($ink) <img src="{{ $ink }}" width="90"> @else &nbsp; @endif</td>
      <td class="small">
        Signed {{ $s->signed_at?->format('j M Y') }}<br>
        @if($s->signature_method === 'certificate') with a digital certificate @endif
      </td>
    </tr>
  @endforeach
</table>

<br>
<hr>
<div class="foot">
  @if(($verifyToken ?? null))
    This report has been signed and sealed on
    {{ ($sealedAt ?? null)?->format('j F Y \a\t H:i') }}. Its content is fixed.<br>
    <strong>Verify at {{ url('/verify/' . $verifyToken) }}</strong><br>
    This document also carries its own digital signature: opening it in a PDF reader will
    show who signed it and whether anything has been altered since. Neither check requires
    access to the City of Kigali's systems.
  @else
    Draft — this report is not signed. It becomes final when signed by the inspecting
    officers and the Director of Inspection.
  @endif
</div>
