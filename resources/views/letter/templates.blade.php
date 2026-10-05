@extends('layouts.app')
@section('title', 'Letter Templates')

@section('content')

@php use App\Services\LetterTemplates as LT; @endphp

<div class="page-head">
  <div>
    <div class="crumb">Enforcement correspondence</div>
    <h2>Letter Templates</h2>
    <p>
      The four letters that escalate an enforcement action, and whether the
      City has approved wording for each inspection type.
    </p>
  </div>
  <div class="head-actions">
    <a href="{{ route('mybox') }}" class="btn btn-ghost">My Box</a>
  </div>
</div>

<div class="note">
  <strong>Why each inspection type needs its own</strong>
  A notice to a petrol station cites the RURA regulation on fuel retail; one
  to an occupied building does not; one to a wastewater plant cites neither.
  The letter also imposes a different obligation in each case. So the
  approved form is chosen by the inspection the letter arises from as well as
  by the kind of letter it is — one file per letter type was never enough.
</div>

{{-- ══════════ Where the unit stands ══════════ --}}
<section>
  <h3>Coverage</h3>
  <div class="desc">{{ $ready }} of {{ $expected }} approved forms in place</div>

  <div class="stat-row">
    <div class="stat">
      <b>{{ count($rows) }}</b>
      <span>Inspection types in service</span>
    </div>
    <div class="stat">
      <b>{{ $ready }}</b>
      <span>Approved forms ready</span>
    </div>
    <div class="stat {{ count($withGaps) ? 'warn' : '' }}">
      <b>{{ count($withGaps) }}</b>
      <span>Types with letters outstanding</span>
    </div>
  </div>

  @if($withGaps)
    <div class="note" style="border-left-color:var(--warning);background:#FFF8E1;margin-top:18px">
      <strong style="color:#8D6E63">Outstanding</strong>
      No approved wording has been supplied yet for
      {{ collect($withGaps)->join(', ', ' or ') }}.
      A letter can still be drafted and read for those inspections, and it
      exports as a plain Word document — but it has no City stationery to
      print on until the Inspection Unit provides the form.
    </div>
  @endif
</section>

{{-- ══════════ The matrix ══════════ --}}
<section>
  <h3>By inspection type</h3>
  <div class="desc">Each inspection type against the four letters it is expected to carry</div>

  <div class="tbl-wrap">
    <table class="matrix">
      <thead>
        <tr>
          <th>Inspection type</th>
          @foreach($required as $t)
            <th>{{ $names[$t] }}</th>
          @endforeach
        </tr>
      </thead>
      <tbody>
        @php $group = null; @endphp
        @foreach($rows as $row)
          @if($row['group'] !== $group)
            @php $group = $row['group']; @endphp
            <tr class="grp"><td colspan="{{ count($required) + 1 }}">{{ $group }}</td></tr>
          @endif
          <tr>
            <td class="k">
              {{ $row['name'] }}
              <br><span class="mini">{{ $row['ready'] }} of {{ count($required) }} ready</span>
            </td>
            @foreach($required as $t)
              @php $cell = $row['letters'][$t]; @endphp
              <td class="cell">
                @switch($cell['state'])
                  @case(LT::READY)
                    <span class="pill good">Ready</span>
                    <div class="mini">{{ $cell['file'] }}</div>
                    @break
                  @case(LT::RENDERED)
                    {{-- Not a lesser state: the wording is in the platform
                         and what is read on screen is what prints. --}}
                    <span class="pill good">Ready</span>
                    <div class="mini">Set out by the platform</div>
                    @break
                  @case(LT::FILE_MISSING)
                    <span class="pill bad">File missing</span>
                    <div class="mini">{{ $cell['file'] }} is not on this server</div>
                    @break
                  @default
                    <span class="pill">Not provided</span>
                    <div class="mini">Awaiting approved wording</div>
                @endswitch
              </td>
            @endforeach
          </tr>
        @endforeach
      </tbody>
    </table>
  </div>
</section>

{{-- ══════════ Who signs what ══════════ --}}
<section>
  <h3>Who signs</h3>
  <div class="desc">A letter's signature follows what it orders, not who drafted it</div>

  <div class="tbl-wrap">
    <table>
      <thead><tr><th>Letter</th><th>Signed by</th><th>Why</th></tr></thead>
      <tbody>
        <tr>
          <td class="k">{{ $names['enforcement'] ?? 'Enforcement Notice' }}</td>
          <td>Chief Inspector</td>
          <td>Correspondence under the Inspection Unit's own authority.</td>
        </tr>
        <tr>
          <td class="k">{{ $names['fine'] ?? 'Notice of Fine' }}</td>
          <td>Chief Inspector</td>
          <td>A penalty imposed under the instrument the letter cites.</td>
        </tr>
        <tr>
          <td class="k">{{ $names['closure_temporary'] ?? 'Notice of Closure (Temporary)' }}</td>
          <td>Vice Mayor</td>
          <td>Suspending a business for a season is the Vice Mayor's decision.</td>
        </tr>
        <tr>
          <td class="k">{{ $names['closure_permanent'] ?? 'Notice of Closure (Permanent)' }}</td>
          <td>Lord Mayor</td>
          <td>Shutting a business for good is the Lord Mayor's decision.</td>
        </tr>
      </tbody>
    </table>
  </div>
</section>

{{-- ══════════ Adding one ══════════ --}}
<section>
  <h3>Supplying a missing form</h3>
  <div class="desc">What the unit provides, and where it goes</div>

  <ol class="steps">
    <li>The Inspection Unit agrees the wording and produces the letter as a
      Word document on City stationery, with the fields left as markers —
      <code>${ref}</code>, <code>${date}</code>, <code>${owner}</code>,
      <code>${premises}</code>, <code>${sector}</code>, <code>${upi}</code>,
      <code>${deadline}</code>, <code>${signatory}</code> and
      <code>${recommendations}</code> for the annex.</li>
    <li>The file is placed in <code>storage/app/templates/</code> on the server.</li>
    <li>Its name is recorded against the inspection type and letter type in
      <code>config/letters.php</code>, under <code>templates</code>.</li>
    <li>It appears here as ready, and the letter exports on City stationery
      from that moment.</li>
  </ol>
</section>

@endsection

@push('styles')
<style>
  .stat-row{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(170px,1fr))}
  .stat{border:1px solid var(--border);padding:18px 20px;background:var(--white)}
  .stat b{display:block;font-family:var(--f-head);font-size:30px;font-weight:700;color:var(--primary);
          line-height:1.1}
  .stat.warn b{color:#8D6E63}
  .stat span{display:block;margin-top:5px;font-size:12.5px;color:var(--body-text)}

  table.matrix th{font-size:12px;vertical-align:bottom}
  table.matrix tr.grp td{background:var(--canvas);font-family:var(--f-head);font-size:11.5px;
                         font-weight:700;letter-spacing:.6px;text-transform:uppercase;
                         color:var(--tertiary);padding:7px 12px}
  table.matrix td.cell{text-align:center;white-space:nowrap}
  table.matrix td.cell .mini{margin-top:4px}
  .mini{font-size:11px;color:var(--tertiary)}

  ol.steps{margin:0 0 0 20px;font-size:14px;line-height:1.95}
  ol.steps code{background:var(--canvas);padding:1px 5px;font-size:12.5px}
</style>
@endpush
