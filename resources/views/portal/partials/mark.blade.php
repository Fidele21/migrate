{{--
  The compliance mark, as the owner sees it.

  Two figures, side by side, and never one on its own. The left is the
  City's mark from the inspection; the right is what the owner's own
  answers come to. Showing the second without the first would invite a
  business to read its self-assessment as its standing with the City,
  which is the one misunderstanding this module has to avoid.

  So the labelling carries the weight, not a paragraph: each figure is
  captioned with whose it is, and the only sentence under them says the
  owner's is not the City's. The first version argued the point in three
  paragraphs and was skipped.

  Shown only where a score means anything - occupied buildings, petrol
  stations and the hygiene chapters. A desk review and a construction
  inspection are not scored and the panel is simply absent; see
  OwnerSelfAssessment::for(), which returns null.
--}}
@php
  $band     = $assessment['band'];
  $official = $assessment['official'];

  $chipFor = fn (string $tone) => match ($tone) {
      'good'  => 'good',
      'fair'  => 'warn',
      default => 'bad',
  };
@endphp

<div class="card">
  <div class="card-head">
    <span class="h-sm">Compliance mark</span>
    @if($submitted)
      <span class="chip good">Submitted</span>
    @else
      <span class="chip flat">Updates as you answer</span>
    @endif
  </div>

  <div class="card-pad">
    <div class="marks">

      {{-- The City's own. --}}
      <div class="mark mark-official">
        <div class="mark-cap">The City&rsquo;s mark at the inspection</div>
        @if($official)
          <div class="mark-num">
            {{ rtrim(rtrim(number_format($official['percentage'], 2), '0'), '.') }}<span>%</span>
          </div>
          <span class="chip {{ $chipFor($official['band']['tone']) }}">
            {{ $official['band']['label'] }}
          </span>
          @if($official['date'])
            <div class="mark-sub">Inspected {{ $official['date'] }}</div>
          @endif
        @else
          <div class="mark-sub" style="margin-top:10px">No mark was recorded for this visit.</div>
        @endif
        <div class="mark-sub">Official. Changes only when an inspector changes it.</div>
      </div>

      {{-- The owner's own. --}}
      <div class="mark mark-mine" style="--accent:{{ $band['colour'] }}">
        <div class="mark-cap">Your self-assessment</div>
        <div class="mark-num" style="color:{{ $band['colour'] }}">
          {{ rtrim(rtrim(number_format($assessment['percentage'], 2), '0'), '.') }}<span>%</span>
        </div>
        <span class="chip {{ $chipFor($band['tone']) }}">{{ $band['label'] }}</span>
        <div class="mark-sub">
          {{ $assessment['answered'] }} of {{ $assessment['total'] }}
          {{ \Illuminate\Support\Str::plural('requirement', $assessment['total']) }} answered
        </div>
        <div class="mark-sub"><b>This is not the City&rsquo;s mark.</b></div>
      </div>
    </div>

    @unless($representative)
      <div class="note warn" style="margin:16px 0 0">
        <b>Answer more of the checklist for this figure to mean much</b>
        It is a true percentage of the {{ $assessment['answered'] }} you have answered,
        and not yet a picture of the premises.
      </div>
    @endunless

    @if($submitted)
      <div class="note info" style="margin:16px 0 0">
        <b>What happens now</b>
        An officer will read your answers against the findings from the visit. Your
        self-assessment does not change the City&rsquo;s mark or the decision on this
        premises, and an inspector may arrange to come and verify it.
      </div>
    @endif
  </div>
</div>

@once
  @push('styles')
  <style>
    /* One column on a phone, two from 560px. The figures are the point of
       the panel, so they stay large at every width. */
    .marks{display:grid;gap:12px;grid-template-columns:1fr}
    @media (min-width:560px){ .marks{grid-template-columns:1fr 1fr;gap:14px} }

    .mark{border:1.5px solid var(--line);border-radius:var(--r);padding:16px 18px}
    .mark-official{background:var(--canvas)}
    .mark-mine{border-width:2px;border-color:var(--accent,var(--blue))}

    .mark-cap{font-size:11.5px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;
              color:var(--muted);margin-bottom:6px}
    .mark-num{font-size:38px;font-weight:800;line-height:1;letter-spacing:-.02em;
              margin-bottom:10px;font-variant-numeric:tabular-nums}
    .mark-num span{font-size:22px;font-weight:700;margin-left:2px}
    @media (min-width:700px){ .mark-num{font-size:44px} }
    .mark-sub{font-size:12.5px;color:var(--muted);margin-top:8px;line-height:1.5}
    .mark-sub b{color:var(--body)}
  </style>
  @endpush
@endonce
