@extends('layouts.app')
@section('title', 'OSC Portal')

@section('content')

{{--
  The One Stop Center at a glance, on one screen.

  Built on the executive dashboard's own parts rather than in imitation
  of them: the skin, the panels, the map's chrome, the full-view frame
  and the chart palette are all shared partials, included by both pages.
  See dashboard/partials/ops-skin.blade.php. The two screens are read
  the same way and by some of the same people - the Chief Inspector and
  the Senior Inspector open both - and a reader should not have to change
  how they look at a screen between them.

  And now it lends as well as borrows. The figures, the charts and the
  map below are themselves three partials - see osc/partials/dashboard,
  dashboard-skin and dashboard-script - because the executive dashboard
  draws this same screen when it is narrowed to Desk Review, where its
  own panels have no premises to score and no mean to take. Two tiles
  there that are not here and one here that is not there; everything
  else is this page, from the same service. What stays with this page is
  its own chrome: the tab band, the parcel search and the Center's
  filter bar, none of which that screen has.

  The layout is that page's: five indicators across the top, then the
  map taking most of the width and height beneath them, with the issues
  bar chart beside it and the trend under it, and the two rings in a
  column on the right. The map is the biggest thing on the page because
  it is the only panel worth more the bigger it is.

  It fits in the window. The grid takes what is left under the two
  strips of chrome and no more, measured rather than calculated - this
  page carries a tab band and a filter bar that the executive dashboard
  does not, and a guess at their height clips a chart instead of
  scrolling it. Below a floor the page scrolls, because a window can be
  shorter than four charts can usefully shrink to.

  The map plots desk reviews and nothing else, coloured by what each
  one found, in the same three words the review list is counted by. The
  issue register answers "what is outstanding" in a list that can be
  worked down; what a map adds is where the Unit's findings are
  falling, and a street of refused files is a thing a reader sees on a
  map and cannot see in a register.

  Four panels and not five. "Permits by type of application" was one,
  and what it answered - what the work is made of - the office does not
  ask at this screen; the permit register answers it one tab away, by
  the same kind, under the same narrowing. Taking it out is what gave
  the trend a home under the map and the two rings half a column each.

  Nothing on the page explains itself in a sentence. A figure with a
  label and a chart with a title are the whole of the writing: the
  reader is an officer at a counter, and every line of prose above a
  number is a line between them and it.
--}}

@php
  $carry = array_filter($filters);

  /* Where a click on each chart goes, built here where the route helper
     lives. Every one carries the narrowing in force, so clicking "Fence
     Permit" on a dashboard already narrowed to Gasabo opens the fence
     permits in Gasabo and not the city's. */
  $drill = [
      'trend' => collect($trend['labels'])->map(function ($label) use ($carry) {
          $month = \Illuminate\Support\Carbon::createFromFormat('M y', $label)->startOfMonth();

          return route('osc.permits', $carry + [
              'from' => $month->toDateString(),
              'to'   => $month->copy()->endOfMonth()->toDateString(),
          ]);
      })->all(),

      'districts' => $byDistrict->map(fn ($row) => route('osc.issues',
          $carry + ['district' => $row['district']]))->all(),

      'outcome' => [
          /* Compliant reviews have no list of their own any more - see
             OscRegister::incompliant() - so that slice goes to the
             register unfiltered rather than to a standing that no
             longer exists. */
          route('osc.reviews', $carry),
          route('osc.reviews', $carry + ['standing' => 'owed']),
      ],

      'answer' => [
          /* Likewise: "answered" split into revoked/modified and is no
             longer one standing a link can point at. */
          route('osc.reviews', $carry),
          route('osc.reviews', $carry + ['standing' => 'owed']),
      ],
  ];

  $kpis = [
      /* The whole of incompliant - the register's own default tab now
         that it no longer carries compliant reviews too - not just the
         "owed" slice of it. */
      ['n' => $figures['incompliant'], 'label' => 'Incompliant Desk Review',
       'tone' => $figures['incompliant'] ? 'warn' : 'good',
       'url' => route('osc.reviews', $carry)],

      ['n' => $figures['owed'], 'label' => 'Pending',
       'tone' => $figures['owed'] ? 'bad' : 'good',
       'url' => route('osc.reviews', $carry + ['standing' => 'owed'])],

      ['n' => $figures['revoked'], 'label' => 'Canceled Permit', 'tone' => '',
       'url' => route('osc.reviews', $carry + ['standing' => 'revoked'])],

      ['n' => $figures['modified'], 'label' => 'Modification Permit', 'tone' => '',
       'url' => route('osc.reviews', $carry + ['standing' => 'modified'])],

      ['n' => $figures['issues'], 'label' => 'Parcels with an issue',
       'tone' => $figures['issues'] ? 'bad' : 'good',
       'url' => route('osc.issues', $carry)],
  ];
@endphp

<div class="osc-ops">

  @include('osc.partials.find')

  @include('osc.partials.filters', [
      'reset'      => route('osc.index'),
      'kinds'      => $kinds,
      'categories' => $categories,
      'zonings'    => $zonings,
      'dates'      => true,
  ])

  {{-- The figures, the charts and the map. Shared with the executive
       dashboard, which draws the same panel when it is narrowed to Desk
       Review - see osc/partials/dashboard.blade.php. --}}
  @include('osc.partials.dashboard', [
      'gridId' => 'osc-grid',
      'issues' => true,
  ])
</div>

@include('dashboard.partials.full-view')

@endsection

@push('styles')
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  {{-- The skin, the panels and the map's chrome, shared with the
       executive dashboard so the two screens are one look. --}}
  @include('dashboard.partials.ops-skin')

  /* ═══════ What this page adds to the shared skin ═══════
     Two strips of chrome the executive dashboard does not carry: the
     band holding the tab strip and the parcel search, and the filter
     bar. Both are outlined like every other panel here rather than
     shadowed, and both are tightened - between them they were taking
     106px off the top of a screen the whole point of which is that it
     fits in one, and every pixel they keep is a pixel off the map. */
  .osc-ops .osc-bar{gap:5px;margin-bottom:5px}
  .osc-ops .osc-tab{padding:0 11px;background:var(--esri-el);box-shadow:none;
        border:1px solid var(--esri-line);font-size:10.5px;letter-spacing:.4px;
        color:var(--esri-text)}
  .osc-ops .osc-tab:hover{background:var(--esri-tint);color:var(--esri-greenDark);
        border-color:var(--esri-green)}
  .osc-ops .osc-tab.on{background:var(--esri-green);border-color:var(--esri-green);
        color:#fff;border-bottom-color:var(--esri-green)}
  .osc-ops .osc-find{background:var(--esri-el);border:1px solid var(--esri-line);
        box-shadow:none;padding:2px}
  .osc-ops .osc-find input{font-size:12px;padding:3px 8px}

  /* The filter strip. Its height is set by the tallest control in it,
     which is the date pair and not the selects - .fb-dates states its
     own 31px, so trimming the selects alone moved nothing. All four
     controls come down together, or none of them does. */
  .osc-ops .fbar{background:var(--esri-el);border:1px solid var(--esri-line);
        box-shadow:none;border-radius:0;margin-bottom:5px;padding:4px 8px}
  .osc-ops .fb-group label{margin-bottom:1px;font-size:9px}
  .osc-ops .fbar select,.osc-ops .fbar input[type=search]{height:25px;font-size:11px}
  .osc-ops .fb-dates{height:25px}
  .osc-ops .fb-dates input[type=date]{height:23px;font-size:11px}
  .osc-ops .fbar .fb-reset{height:25px;padding:0 10px}

  /* A panel's own caption. The shared skin draws it at 18px, which is
     right on a page whose panels are tall and few; here it was the
     single largest thing between the top of a card and the chart in it,
     and four cards paid for it. Thirteen reads as a caption rather than
     a heading, which is what it is - and it is still the size the
     indicator tiles above wear, so a panel heading and a tile caption
     go on reading as the same kind of label.

     The padding-right stays clear of the full-view button, which is
     positioned in the card's own corner and would otherwise be sat
     under a long title. */
  .osc-ops .card>h3{font-size:13px;line-height:1.3;margin:0 0 4px;padding-right:26px}
  .osc-ops .card{padding:6px 9px}

  /* And the space between the panels. Six where the skin says eight:
     every pixel between two cards is a pixel the chart inside them does
     not have, and on this page there is one more strip of chrome above
     the grid than that page has to pay for. */
  .osc-ops .ops-grid{gap:6px}

  {{-- The tiles, the rings, the keys, the trend's own series chips and
       the map's legend - shared with the executive dashboard's Desk
       Review screen, which draws the same panel. --}}
  @include('osc.partials.dashboard-skin')
</style>
@endpush

@push('scripts')
<script>
(function () {
  if (! window.Chart) return;

  {{-- The charts and the map, shared with the executive dashboard's own
       Desk Review screen - see osc/partials/dashboard-script.blade.php.
       The palette, the Chart.js defaults, window.__charts, clickThrough
       and the full-view frame are included inside it. --}}
  @include('osc.partials.dashboard-script', [
      'gridId' => 'osc-grid',
      'parcel' => route('osc.upi', ['upi' => '__UPI__']),
  ])
})();
</script>
@endpush
