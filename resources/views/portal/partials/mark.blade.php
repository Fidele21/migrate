{{--
  The compliance mark, as the owner sees it.

  Two figures, side by side, and never one on its own. The left is the
  City's mark from the inspection; the right is what the owner's own
  answers come to. Showing the second without the first would invite a
  business to read its self-assessment as its standing with the City,
  which is the one misunderstanding this whole module has to avoid.

  So the wording is laboured on purpose. "Your self-assessment" and "not
  the City's mark" appear in the panel itself rather than in a footnote,
  and the official figure is given equal weight on the page.

  It says how much of the checklist the mark rests on. A percentage earned
  on four of seventy requirements is a true percentage and a misleading
  one - see OwnerSelfAssessment::isRepresentative(), which decides whether
  the warning below appears.

  Shown only where a score means anything: occupied buildings, petrol
  stations and the hygiene chapters. A desk review and a construction
  inspection are not scored, and the panel is simply absent for them -
  see OwnerSelfAssessment::for(), which returns null.
--}}
@php
  $band     = $assessment['band'];
  $official = $assessment['official'];

  $tone = match ($band['tone']) {
      'good'  => 'ok',
      'fair'  => 'info',
      default => 'warn',
  };
@endphp

<div class="card">
  <h2>Compliance mark</h2>

  <div style="display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(220px,1fr))">

    {{-- The City's own mark. --}}
    <div style="border:1px solid var(--line);border-radius:9px;padding:16px 18px;
                background:#f7f9fb">
      <div class="muted" style="font-size:11.5px;text-transform:uppercase;
                                letter-spacing:.06em;font-weight:700">
        The City&rsquo;s mark at the inspection
      </div>
      @if($official)
        <div style="font-size:30px;font-weight:800;margin-top:6px;line-height:1.1">
          {{ rtrim(rtrim(number_format($official['percentage'], 2), '0'), '.') }}%
        </div>
        <div style="margin-top:6px">
          <span class="pill {{ $official['band']['tone'] === 'good' ? 'good'
                              : ($official['band']['tone'] === 'fair' ? 'fair' : 'weak') }}">
            {{ $official['band']['label'] }}
          </span>
        </div>
        @if($official['date'])
          <div class="muted" style="font-size:12.5px;margin-top:7px">
            Inspected {{ $official['date'] }}
          </div>
        @endif
      @else
        <div class="muted" style="margin-top:8px;font-size:14px">
          No mark was recorded for this visit.
        </div>
      @endif
      <div class="muted" style="font-size:12.5px;margin-top:9px">
        This is the official figure. It changes only when an inspector changes it.
      </div>
    </div>

    {{-- The owner's own. --}}
    <div style="border:2px solid {{ $band['colour'] }};border-radius:9px;padding:16px 18px">
      <div class="muted" style="font-size:11.5px;text-transform:uppercase;
                                letter-spacing:.06em;font-weight:700">
        Your self-assessment
      </div>
      <div style="font-size:30px;font-weight:800;margin-top:6px;line-height:1.1;
                  color:{{ $band['colour'] }}">
        {{ rtrim(rtrim(number_format($assessment['percentage'], 2), '0'), '.') }}%
      </div>
      <div style="margin-top:6px">
        <span class="pill {{ $band['tone'] === 'good' ? 'good'
                            : ($band['tone'] === 'fair' ? 'fair' : 'weak') }}">
          {{ $band['label'] }}
        </span>
      </div>
      <div class="muted" style="font-size:12.5px;margin-top:7px">
        {{ $assessment['answered'] }} of {{ $assessment['total'] }}
        {{ \Illuminate\Support\Str::plural('requirement', $assessment['total']) }} answered
        @if($assessment['possible'] > 0)
          &middot; {{ rtrim(rtrim(number_format($assessment['earned'], 2), '0'), '.') }}
          of {{ rtrim(rtrim(number_format($assessment['possible'], 2), '0'), '.') }} marks
        @endif
      </div>
      <div class="muted" style="font-size:12.5px;margin-top:9px">
        <b>This is not the City&rsquo;s mark.</b> It is what your own answers come to,
        calculated the same way.
      </div>
    </div>
  </div>

  @unless($representative)
    <div class="note warn" style="margin:16px 0 0">
      <b>You have not answered enough of the checklist for this figure to mean much yet.</b>
      A mark earned on {{ $assessment['answered'] }} of {{ $assessment['total'] }}
      {{ \Illuminate\Support\Str::plural('requirement', $assessment['total']) }} is a true
      percentage of what you answered, and not a picture of the premises. Work through the
      rest and it will settle.
    </div>
  @endunless

  @if($submitted)
    <div class="note info" style="margin:16px 0 0">
      <b>What happens now</b>
      An officer of the Inspection Unit will read your answers against the findings from the
      visit. Your self-assessment does not change the City&rsquo;s mark or the decision on
      this premises &mdash; it tells the Unit where you believe you now stand, and an
      inspector may arrange to come and verify it.
    </div>
  @else
    <div class="muted" style="font-size:13px;margin-top:14px">
      This figure updates every time you save. It is calculated exactly as an inspector&rsquo;s
      is: the weight of every requirement you answered <b>Yes</b> to, over the weight of
      everything you answered <b>Yes</b> or <b>No</b> to. Requirements marked
      <b>N/A</b> count towards neither.
    </div>
  @endif
</div>
