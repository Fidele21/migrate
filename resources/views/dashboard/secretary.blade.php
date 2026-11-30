@extends('layouts.app')
@section('title', 'Registry')

@section('content')

{{--
  The Secretary's desk, at a glance.

  Three things, in this order: where every letter in the city stands, the
  four figures the office is measured on, and the two lists worth reading
  — what has waited longest, and what went out last.

  What it no longer carries. A greeting and a sentence restating the
  figure beside it; a second copy of the queue, as five blocks each with
  its own explanatory note, directly under the strip that already counts
  them; three buttons into the same screen; and an E-Archive button that
  answered 403 for this role (see the sidebar's own note). The page was
  mostly prose about its own numbers, and the numbers were a scroll away.

  Sizes and spacings come from the scale in layouts/app.blade.php. No
  font-size is written on this page.
--}}

<div class="page-head ph-tight">
  <div>
    <div class="crumb">Secretary</div>
    <h2>Letter Registry</h2>
  </div>
  <div class="head-actions">
    {{-- The two screens this office works in, and nothing else. --}}
    <a href="{{ route('secretary.desk') }}" class="btn btn-primary">Registry</a>
    <a href="{{ route('secretary.entities') }}" class="btn btn-ghost">Entities</a>
  </div>
</div>

{{-- Where everything stands, and the way into each queue. No stage is
     marked current: this screen is not one of them. --}}
@include('secretary.partials.pipeline', ['stages' => $stages, 'counts' => $counts])

<div class="stats dense">
  <a class="stat {{ $pending ? 'r' : 'g' }}" href="{{ route('secretary.desk') }}">
    <b>{{ $pending }}</b><span>In hand</span>
  </a>
  <div class="stat">
    <b>{{ $nextRef ?: '—' }}</b><span>Last number, {{ now()->format('Y') }}</span>
  </div>
  <a class="stat" href="{{ route('secretary.desk', ['stage' => 'issued']) }}">
    <b>{{ $issuedMonth }}</b><span>Issued, {{ now()->format('M') }}</span>
  </a>
  <a class="stat g" href="{{ route('secretary.desk', ['stage' => 'issued']) }}">
    <b>{{ $issuedYear }}</b><span>Issued, {{ now()->format('Y') }}</span>
  </a>
</div>

<div class="grid2">

  <section class="dense">
    <h3>Longest waiting</h3>
    @if($waiting->count())
      <div class="tbl-wrap">
        <table>
          <thead><tr><th>Premises</th><th>Stage</th><th class="num">Days</th></tr></thead>
          <tbody>
            @foreach($waiting as $l)
              <tr>
                <td>
                  <a href="{{ route('letter.show', $l) }}">{{ $l->inspection?->entity?->owner ?: $l->title }}</a>
                  <small>{{ $l->reference_number ?: $l->title }}</small>
                </td>
                <td><span class="sp">{{ $l->registryStageLabel() }}</span></td>
                {{-- The number alone. "3 days ago" in every row is six
                     repetitions of the word to read three digits. --}}
                {{-- Whole days, counted midnight to midnight. Carbon 3
                     answers diffInDays() as a float, so this column read
                     "10.000009235729" against a letter approved ten days
                     ago - the clock inside the figure, to twelve decimal
                     places. How long a letter has waited is a number of
                     days, not a duration. --}}
                <td class="num nm-fig">{{ (int) $l->approved_at->startOfDay()->diffInDays(now()->startOfDay()) }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @else
      <div class="empty tight"><b>Clear</b></div>
    @endif
  </section>

  <section class="dense">
    <h3>Last issued</h3>
    @if($recent->count())
      <div class="tbl-wrap">
        <table>
          <thead><tr><th>Reference</th><th>Premises</th><th class="num">Sent</th></tr></thead>
          <tbody>
            @foreach($recent as $l)
              <tr>
                <td>
                  {{-- The stamped copy itself - the proof it was sent -
                       not the letter's working page. --}}
                  @if($l->scan_path)
                    <a href="{{ route('letter.scan', $l) }}" target="_blank"><strong>{{ $l->reference_number }}</strong></a>
                  @else
                    <strong>{{ $l->reference_number }}</strong>
                  @endif
                </td>
                <td>
                  {{ $l->inspection?->entity?->owner ?: $l->title }}
                  {{-- Blank for a letter issued by the reviewer rather
                       than dispatched from this desk: nobody recorded an
                       address because the registry never handled it. --}}
                  <small>{{ $l->dispatched_to ?: 'Issued outside the registry' }}</small>
                </td>
                {{-- wentOutAt(), not dispatched_at - see Document. --}}
                <td class="num nowrap">{{ $l->wentOutAt()?->timezone(\App\Support\Kigali::ZONE)->format('j M') ?: '—' }}</td>
              </tr>
            @endforeach
          </tbody>
        </table>
      </div>
    @else
      <div class="empty tight"><b>None yet</b></div>
    @endif
  </section>

</div>

@endsection

@push('styles')
<style>
  /* The four figures, at reading density. The roomy default is sized
     for one headline number; four of them want the smaller step.

     The colours are the palette's readable shades, not its brand tints.
     A tile's number is normally the brand sky blue #34A8DB, which is
     2.70:1 on white - under the 3:1 floor even for large text, and the
     reason --blue, --green and --red exist in the first place (see the
     palette note in layouts/app.blade.php). These are the same hues
     taken dark enough to read: 7.17:1, 4.81:1 and 5.52:1. */
  .stats.dense{gap:var(--gap-tight);margin-bottom:var(--gap)}
  .stats.dense .stat{padding:var(--pad-tight) var(--pad)}
  .stats.dense .stat b{font-size:var(--fs-fig);color:var(--blue)}
  .stats.dense .stat span{font-size:var(--fs-micro);margin-top:3px}
  .stats.dense .stat.g b{color:var(--green)}
  .stats.dense .stat.r b{color:var(--red)}

  .grid2{gap:var(--gap)}

  /* Which step a waiting letter is stuck at. One tone for all five:
     every row in this list is overdue by definition, so colouring them
     differently would be five colours carrying no information. */
  .sp{display:inline-block;padding:2px 8px;background:#FFF8E1;color:var(--amber);
      font-family:var(--f-head);font-size:var(--fs-micro);font-weight:700;
      letter-spacing:.5px;text-transform:uppercase;white-space:nowrap}

  /* A second line under the cell's own value - the reference under an
     owner, the address a letter went to under the premises. */
  td small{display:block;font-family:var(--f-body);font-size:var(--fs-cap);
           color:var(--tertiary);margin-top:2px}
  .nm-fig{font-family:var(--f-head);font-weight:700;font-size:var(--fs-base);
          color:var(--ink);font-variant-numeric:tabular-nums}
  .nowrap{white-space:nowrap;font-size:var(--fs-sm)}
  .empty.tight{padding:var(--pad) 0}
  .empty.tight b{margin-bottom:0}
</style>
@endpush
