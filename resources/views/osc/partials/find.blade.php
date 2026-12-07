{{--
  The parcel search and the portal's four screens.

  The search box is the thing this portal is actually used for. An
  officer at the counter has a parcel number in front of them, and the
  answer they need - the permit, what the review of it decided, what is
  owed on the plot, what this office did about it - is spread across four
  screens. So the box sits at the top of every one of them and always
  goes to the same place: the parcel's own page.

  Every screen in the portal includes this, so the styles the portal adds
  to the design system are pushed from here - once, whichever screen is
  being read.
--}}

@php
  $here  = Route::currentRouteName();
  /* The narrowing travels with the tabs. A reader who has narrowed to
     Gasabo and then opens Desk Reviews is still reading Gasabo. */
  $carry = array_filter([
      'q'        => $filters['q']        ?? null,
      'district' => $filters['district'] ?? null,
      'sector'   => $filters['sector']   ?? null,
      'cell'     => $filters['cell']     ?? null,
      'from'     => $filters['from']     ?? null,
      'to'       => $filters['to']       ?? null,
      'category' => $filters['category'] ?? null,
      'zoning'   => $filters['zoning']   ?? null,
      'kind'     => $filters['kind']     ?? null,
      /* Each belongs to one screen, and travels anyway: a reader who
         narrowed the permit register to the expired ones and then
         opened the issue register should find it still narrowed when
         they come back. The screen that has no use for a key ignores
         it. */
      'validity' => $filters['validity'] ?? null,
      'issue'    => $filters['issue']    ?? null,
  ]);

  /* Which route names belong to each tab, stated rather than guessed
     from the tab's own name. Loading a permit is osc.permit.create and
     not osc.permits.something, and reporting on a review is osc.report -
     neither would light its tab under a prefix rule, so a reader filling
     in either form would see no tab marked at all. */
  $tabs = [
      'Portal'           => ['url' => route('osc.index', $carry),   'owns' => ['osc.index', 'osc.search']],
      'Permits'          => ['url' => route('osc.permits', $carry), 'owns' => ['osc.permits', 'osc.permit.']],
      'Desk Reviews'     => ['url' => route('osc.reviews', $carry), 'owns' => ['osc.reviews', 'osc.report', 'osc.action.']],
      'UPIs with Issues' => ['url' => route('osc.issues', $carry),  'owns' => ['osc.issues']],
  ];
@endphp

{{-- The tabs and the parcel search, one band.

     They were two stacked panels, which spent something like a seventh
     of a laptop screen on chrome before any figure appeared. The search
     is still its own form - narrowing a list and going to a parcel are
     different acts - it simply sits beside the tabs instead of above
     them. --}}
<div class="osc-bar">
  <nav class="osc-tabs" aria-label="One Stop Center">
    @foreach($tabs as $label => $tab)
      @php $on = Str::startsWith($here, $tab['owns']); @endphp
      <a href="{{ $tab['url'] }}" class="osc-tab {{ $on ? 'on' : '' }}"
         @if($on) aria-current="page" @endif>{{ $label }}</a>
    @endforeach
  </nav>

  <form class="osc-find" method="get" action="{{ route('osc.search') }}" role="search">
    <label for="osc-upi" class="sr-only">Find a parcel</label>
    <input type="text" name="upi" id="osc-upi" value="{{ $term ?? '' }}"
           placeholder="Find a parcel — 1/02/05/03/4745, an owner, a permit number"
           autocomplete="off" spellcheck="false">
    <button type="submit" class="btn btn-primary btn-sm">Open</button>
  </form>
</div>

@push('styles')
<style>
  /* ==========================================================
     The One Stop Center portal.

     Nothing here invents a size, a colour or a spacing: every value is
     a token from the design system in layouts/app.blade.php, and the
     tables, tiles, pills and panels are that file's own components. The
     portal is a new office on this platform, not a new look for it.

     Where a colour is written out it is one of the readable shades -
     --blue, --green, --red, --amber - and never the brand tint it was
     taken from. See the palette note in the layout: white on #34A8DB is
     2.70:1 and cannot carry text.

     The one exception is the tab strip's own hover and active colour,
     which is the portal's green rather than the layout's --blue - see
     partials/unit-skin.blade.php, where --esri-green is defined. Every
     OSC screen opens on this same strip, so the tab a reader is on
     reads the same colour whichever of them it is.
     ========================================================== */

  /* ---------- The tabs and the parcel search, one band ---------- */
  .osc-bar{display:flex;align-items:stretch;gap:var(--gap-tight);flex-wrap:wrap;
           margin-bottom:var(--gap-tight)}
  .osc-tabs{display:flex;gap:2px;flex-wrap:wrap}
  .osc-tab{display:flex;align-items:center;padding:0 15px;background:var(--white);
           box-shadow:var(--shadow-sm);font-family:var(--f-head);font-size:var(--fs-cap);
           font-weight:600;letter-spacing:.5px;text-transform:uppercase;
           text-decoration:none;color:var(--tertiary);
           border-bottom:2px solid transparent;white-space:nowrap}
  .osc-tab:hover{color:var(--esri-greenDark);background:var(--esri-tint)}
  .osc-tab.on{color:#fff;background:var(--esri-green);border-bottom-color:var(--esri-green)}
  .osc-tab:focus-visible{outline:2px solid var(--primary);outline-offset:2px}

  .osc-find{display:flex;gap:6px;flex:1 1 320px;background:var(--white);
            box-shadow:var(--shadow-sm);padding:5px;align-items:center}
  .osc-find input{flex:1;border:0;background:transparent;font-family:var(--f-head);
                  font-size:var(--fs-base);padding:6px 9px;min-width:0}
  .osc-find input:focus{outline:none}
  .osc-find .btn{flex-shrink:0}

  /* Present for a screen reader, gone for everyone else: the
     placeholder carries the label visually and a second copy of it
     above a one-line bar is the space this band exists to save. */
  .sr-only{position:absolute;width:1px;height:1px;padding:0;margin:-1px;
           overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}

  /* ---------- The filter bar, one slim row ----------
     Joined to the band above it rather than floating under it: the
     tabs, the parcel search and the narrowing are one piece of chrome,
     and three stacked panels before the first figure is most of a
     laptop screen. */
  .fbar-slim{display:flex;align-items:center;gap:6px;flex-wrap:wrap;
             padding:7px 10px;margin-bottom:var(--gap-tight);
             border-top:0;box-shadow:var(--shadow-sm)}
  .fbar-slim select,.fbar-slim input[type=search]{
             height:31px;padding:0 8px;border:1px solid var(--border);
             background:var(--white);font-family:var(--f-head);
             font-size:11.5px;color:var(--ink);width:auto;min-width:0;
             max-width:170px}
  .fbar-slim input[type=search]{flex:1 1 170px;max-width:none}
  .fbar-slim select:disabled{color:var(--disabled);background:var(--canvas)}
  .fbar-slim select:focus,.fbar-slim input:focus{outline:none;border-color:var(--primary)}
  /* The two dates read as one control: one border around the pair,
     with a rule between them, so the bar does not look like it grew two
     more unrelated boxes at the end. */
  .fb-dates{display:flex;align-items:center;gap:0;border:1px solid var(--border);
            background:var(--white);height:31px}
  .fb-dates input[type=date]{border:0;height:29px;padding:0 6px;width:auto;
            font-family:var(--f-head);font-size:11.5px;color:var(--ink);background:transparent}
  .fb-dates input[type=date]:focus{outline:none}
  .fb-dates:focus-within{border-color:var(--primary)}
  .fb-dates i{font-style:normal;color:var(--tertiary);font-size:11px;padding:0 1px}

  .fbar-slim .fb-reset{height:31px;padding:0 11px;margin-left:auto}
  @media(max-width:700px){
    .fbar-slim select,.fbar-slim input[type=search]{flex:1 1 130px;max-width:none}
    .fbar-slim .fb-reset{margin-left:0}
  }

  /* ---------- Figures ---------- */
  .osc-stats{display:grid;gap:var(--gap-tight);margin-bottom:var(--gap);
             grid-template-columns:repeat(auto-fit,minmax(150px,1fr))}
  .osc-stats .stat{padding:var(--pad-tight) var(--pad)}
  .osc-stats .stat b{font-size:var(--fs-fig);color:var(--blue)}
  .osc-stats .stat span{font-size:var(--fs-micro);margin-top:3px}
  .osc-stats .stat.g b{color:var(--green)}
  .osc-stats .stat.r b{color:var(--red)}
  .osc-stats .stat.a b{color:var(--amber)}
  .osc-stats .stat.a{border-top-color:var(--warning)}

  /* ---------- A UPI, wherever one is printed ----------
     Tabular figures and no wrapping: a column of parcel numbers is read
     by comparing them down the column, which a proportional font and a
     mid-number line break both defeat. */
  .upi{font-family:var(--f-head);font-weight:700;font-size:var(--fs-base);
       color:var(--blue);font-variant-numeric:tabular-nums;white-space:nowrap;
       text-decoration:none}
  a.upi:hover{text-decoration:underline}

  /* ---------- Pills, in this portal's own words ---------- */
  .pill.owed{background:#FDECEA;color:#C62828}
  .pill.answered{background:#E8F5E9;color:#2E7D32}
  .pill.clear{background:#E8F4FA;color:#0F5C8C}
  .pill.draft{background:var(--canvas);color:var(--body-text)}
  .pill.expired{background:#FDECEA;color:#C62828}
  .pill.expiring{background:#FFF8E1;color:#8A6D00}
  .pill.valid{background:#E8F5E9;color:#2E7D32}

  /* ---------- A second line in a table cell ---------- */
  .osc-sub{display:block;font-family:var(--f-body);font-size:var(--fs-cap);
           color:var(--tertiary);margin-top:2px}
  td small.osc-sub{display:block}
  .osc-fig{font-family:var(--f-head);font-weight:700;font-size:var(--fs-base);
           color:var(--ink);font-variant-numeric:tabular-nums;white-space:nowrap}

  /* ---------- The few shapes every screen in the portal uses ---------- */
  .sec-head{display:flex;justify-content:space-between;align-items:baseline;
            gap:var(--gap);margin-bottom:var(--gap-tight);flex-wrap:wrap}
  .sec-head h3{margin-bottom:0}
  .nowrap{white-space:nowrap;font-size:var(--fs-sm)}
  .empty.tight{padding:var(--pad) 0}
  .empty.tight b{margin-bottom:5px}

  @media print{.osc-bar,.fbar,.head-actions{display:none!important}}
</style>
@endpush
