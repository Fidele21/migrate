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

{{-- The parcel search. Its own form, deliberately not part of the filter
     bar: narrowing a list and going to a parcel are different acts, and
     the one screen that matters here is reached by the second. --}}
<form class="osc-find" method="get" action="{{ route('osc.search') }}">
  <label for="osc-upi">Find a parcel</label>
  <div class="osc-find-row">
    <input type="text" name="upi" id="osc-upi" value="{{ $term ?? '' }}"
           placeholder="1/02/05/03/4745 — or an owner, a permit number, a premises"
           autocomplete="off" spellcheck="false">
    <button type="submit" class="btn btn-primary">Open parcel</button>
  </div>
  <small>A whole UPI opens that parcel. Anything else lists the parcels it could mean.</small>
</form>

<nav class="osc-tabs" aria-label="One Stop Center">
  @foreach($tabs as $label => $tab)
    @php $on = Str::startsWith($here, $tab['owns']); @endphp
    <a href="{{ $tab['url'] }}" class="osc-tab {{ $on ? 'on' : '' }}"
       @if($on) aria-current="page" @endif>{{ $label }}</a>
  @endforeach
</nav>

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
     ========================================================== */

  /* ---------- The parcel search ---------- */
  .osc-find{background:var(--white);box-shadow:var(--shadow-sm);
            border-top:3px solid var(--primary);padding:var(--pad-tight) var(--pad);
            margin-bottom:var(--gap-tight)}
  .osc-find label{margin-bottom:6px}
  .osc-find-row{display:flex;gap:10px;flex-wrap:wrap}
  .osc-find-row input{flex:1 1 320px;font-size:var(--fs-md)}
  .osc-find small{display:block;margin-top:7px;font-size:var(--fs-cap);color:var(--tertiary)}

  /* ---------- The four screens ---------- */
  .osc-tabs{display:flex;gap:2px;flex-wrap:wrap;margin-bottom:var(--gap)}
  .osc-tab{padding:10px 16px;background:var(--white);box-shadow:var(--shadow-sm);
           font-family:var(--f-head);font-size:var(--fs-cap);font-weight:600;
           letter-spacing:.6px;text-transform:uppercase;text-decoration:none;
           color:var(--tertiary);border-bottom:3px solid transparent}
  .osc-tab:hover{color:var(--blue);background:var(--canvas)}
  .osc-tab.on{color:#fff;background:var(--blue);border-bottom-color:var(--blue)}
  .osc-tab:focus-visible{outline:2px solid var(--primary);outline-offset:2px}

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

  @media print{.osc-find,.osc-tabs,.fbar,.head-actions{display:none!important}}
</style>
@endpush
