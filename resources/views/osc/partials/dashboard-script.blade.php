{{--
  The charts and the map behind osc/partials/dashboard.blade.php.

  The body of one IIFE and not a <script> of its own, so the page that
  draws the panel wraps it in whichever of @section('scripts') or
  @push('scripts') that page already uses - and so it sits beside that
  page's own scripts rather than in a second block after them.

  The caller supplies the same data the markup partial reads, plus:

    gridId   the element whose height is measured against the window
    drill    where a click on each chart goes, keyed as the chart is -
             an empty list leaves that chart unclickable, which is what
             a reader without the Center's own screens gets
    parcel   the parcel page as a url template carrying '__UPI__', or
             null to name a pin's parcel without linking to it

  Wrap it as the portal does: one IIFE that returns early where Chart.js
  did not load, the include inside it.
--}}

@php
  /* The one figure derived rather than counted, and derived the same
     way the markup partial derives it: a refused file this office has
     since answered is one that is no longer owed. */
  $answered = max(0, $figures['incompliant'] - $figures['owed']);
@endphp

  {{-- The palette, the Chart.js defaults, window.__charts and
       clickThrough - shared with the executive dashboard so a chart on
       one page is the same object drawn the same way as on the other. --}}
  @include('dashboard.partials.chart-base')

  var drill = @json($drill);

  /* ---- One screen ----
     The grid takes whatever the window has left under the three strips
     of chrome above it, measured rather than calculated: this page's
     chrome is a search band, a tab strip and a filter bar, and a wrong
     guess at their combined height clips a chart instead of scrolling
     it. Measured again on resize, because two of the three wrap. */
  var grid = document.getElementById(@json($gridId ?? 'osc-grid'));

  function fitGrid() {
    if (! grid) return;

    /* Below 900px the page is a plain stack and scrolls, which is right
       there: four panels and five tiles at phone width is not one
       screen anybody can read. */
    if (window.innerWidth < 900) { grid.style.height = ''; return; }

    /* The top of the grid, measured against the window rather than
       against the document, so a page that has been scrolled still
       reports the room that is actually left. */
    var top  = grid.getBoundingClientRect().top + (window.scrollY || 0);
    var room = window.innerHeight - top - 10;

    /* A floor, because a window can be shorter than the panels can
       usefully shrink to - and below it the page scrolls rather than
       crushing four charts into nothing. 300px is where the map stops
       being a map and the rings stop showing a key, so it is where the
       scrollbar is the lesser fault. */
    grid.style.height = Math.max(300, room) + 'px';
  }

  fitGrid();
  window.addEventListener('resize', fitGrid);

  /* The web font lands after first paint and the chrome above the grid
     changes height when it does, so the measurement is taken again once
     it has settled. Without this the grid keeps the height it had while
     the fallback face was still being used, and the page is a few
     pixels too tall or too short for the window. */
  if (document.fonts && document.fonts.ready) {
    document.fonts.ready.then(fitGrid);
  }

  function clickable(key) {
    var urls = drill[key] || [];
    return urls.length ? { onClick: null, urls: urls } : null;
  }

  function withClick(chart, key) {
    var urls = drill[key] || [];
    if (! urls.length) return;
    chart.canvas.style.cursor = 'pointer';
    chart.canvas.addEventListener('click', clickThrough(chart, urls));
  }

  /* ---- Horizontal bars ----
     Horizontal because the categories have long names and a rotated
     label is a label nobody reads. One series each, so no legend: the
     title names it. */
  function bars(id, key, labels, values, colour) {
    var el = document.getElementById(id);
    if (! el || ! labels.length) return;

    var chart = new Chart(el, {
      type: 'bar',
      data: { labels: labels, datasets: [{
        data: values, backgroundColor: colour, borderWidth: 0,
        borderRadius: { topLeft: 0, bottomLeft: 0, topRight: 3, bottomRight: 3 },
        maxBarThickness: 18,
      }] },
      options: {
        indexAxis: 'y', responsive: true, maintainAspectRatio: false,
        layout: { padding: { right: 8 } },
        plugins: { legend: { display: false },
                   tooltip: { callbacks: { label: function (c) { return ' ' + c.parsed.x; } } } },
        scales: {
          x: { beginAtZero: true, grid: { color: C.grid, drawBorder: false },
               ticks: { precision: 0, font: { size: 10.5 } } },
          y: { grid: { display: false }, ticks: { font: { size: 11 }, autoSkip: false } },
        },
      },
    });

    window.__charts[id] = chart;
    withClick(chart, key);
  }

  /* ---- A ring ----
     A doughnut and never a pie: the hole is where the one figure worth
     reading at a glance goes. Every segment is named and counted in the
     key beside it, so the colours are a convenience and not the
     message. */
  function ring(id, key, labels, values, colours) {
    var el = document.getElementById(id);
    if (! el) return;

    var total = values.reduce(function (a, b) { return a + b; }, 0);

    var chart = new Chart(el, {
      type: 'doughnut',
      data: { labels: labels, datasets: [{
        data: total ? values : [1],
        backgroundColor: total ? colours : ['#EDF1F5'],
        /* A 2px ring of the surface between segments, so two fills
           never touch and the boundary is never a colour judgement. */
        borderColor: '#fff', borderWidth: 2, hoverOffset: 4,
      }] },
      options: {
        responsive: true, maintainAspectRatio: false, cutout: '76%',
        plugins: {
          legend: { display: false },
          tooltip: { enabled: !! total, callbacks: { label: function (c) {
            var pct = total ? Math.round(c.parsed / total * 100) : 0;
            return ' ' + c.label + ': ' + c.parsed + ' (' + pct + '%)';
          } } },
        },
      },
    });

    /* Registered twice, under the canvas and under the block around
       it. The full-view frame moves one element and then resizes
       whatever is registered under that element's id - and what these
       two cards open is the block, so that the figure in the middle of
       the ring and the key with the counts travel into the frame with
       the chart. A ring at full size with no numbers beside it is a
       coloured circle. */
    window.__charts[id] = chart;
    window.__charts[id + 'Block'] = chart;
    withClick(chart, key);
  }

  /* A diagonal hatch in the given colour, as a canvas pattern. The
     secondary encoding that lets red sit beside green at all. */
  function hatch(colour) {
    var tile = document.createElement('canvas');
    tile.width = tile.height = 8;
    var t = tile.getContext('2d');
    t.fillStyle = colour; t.fillRect(0, 0, 8, 8);
    t.strokeStyle = 'rgba(255,255,255,0.45)'; t.lineWidth = 2;
    t.beginPath(); t.moveTo(0, 8); t.lineTo(8, 0); t.stroke();
    return document.createElement('canvas').getContext('2d').createPattern(tile, 'repeat');
  }

  var RED_HATCH = hatch(C.danger);

  {{-- Only where the bars are on the page. bars() returns on a missing
       canvas either way, but a screen that does not draw the issue
       strand at all should not be shipping its data down with the
       page - see the note beside the panel. --}}
  @if($byDistrict->count())
    bars('oscDistrict', 'districts',
      @json($byDistrict->pluck('district')),
      @json($byDistrict->pluck('n')),
      C.danger);
  @endif

  ring('oscOutcome', 'outcome',
    ['Compliant', 'Incompliant'],
    [{{ (int) $outcomes['compliant'] }}, {{ (int) $outcomes['incompliant'] }}],
    [C.success, RED_HATCH]);

  ring('oscAnswer', 'answer',
    ['Answered', 'Still to answer'],
    [{{ (int) $answered }}, {{ (int) $figures['owed'] }}],
    [C.success, RED_HATCH]);

  /* ---- The trend ----
     Two series on one axis, twelve months. A month where the Center
     issued thirty permits and the Unit read four of them is the thing
     this portal exists to make visible, and neither series says it
     alone - so they share a scale and can be compared directly. */
  (function () {
    var el = document.getElementById('oscTrend');
    if (! el) return;

    var chart = new Chart(el, {
      type: 'line',
      data: {
        labels: @json($trend['labels']),
        datasets: [
          { label: 'Permits issued', data: @json($trend['permits']),
            borderColor: C.primary, backgroundColor: 'rgba(31,111,168,0.10)',
            borderWidth: 2, fill: true, tension: 0.3,
            pointRadius: 2.5, pointHoverRadius: 5 },
          { label: 'Reviews completed', data: @json($trend['reviews']),
            borderColor: C.success, backgroundColor: 'rgba(46,125,50,0.10)',
            borderWidth: 2, borderDash: [5, 3], fill: true, tension: 0.3,
            pointRadius: 2.5, pointHoverRadius: 5 },
        ],
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        interaction: { mode: 'index', intersect: false },
        /* No legend: the two series are named in the card's own heading,
           which costs no plot height. The tooltip still names them, so
           a reader hovering a month gets both figures with their
           labels. */
        plugins: { legend: { display: false } },
        scales: {
          x: { grid: { display: false }, ticks: { font: { size: 10 } } },
          y: { beginAtZero: true, grid: { color: C.grid, drawBorder: false },
               ticks: { precision: 0, font: { size: 10.5 } } },
        },
      },
    });

    window.__charts.oscTrend = chart;
    withClick(chart, 'trend');
  })();

  /* ---- The map ----
     Leaflet and the City's basemaps are loaded by the layout for every
     screen, so this only has to place the pins and hang the chrome on
     them. A circle marker rather than a pin graphic: at this size a
     teardrop is mostly point, and what a reader is judging is where the
     colour clusters. */
  (function () {
    var holder = document.getElementById('cok-map');
    if (! holder || ! window.L) return;

    var points = @json($map['points']);
    if (! points.length) return;

    var map = L.map(holder, {
      zoomControl: true,
      /* The panel sits inside a page that can scroll: a wheel that
         zoomed the map would steal the page's scroll. Ctrl and the
         wheel still zooms, and so do the buttons. */
      scrollWheelZoom: false,
      attributionControl: false,
    });

    if (window.CoK && CoK.addBasemaps) {
      CoK.addBasemaps(map, 'Gray');
    } else {
      L.tileLayer('https://server.arcgisonline.com/ArcGIS/rest/services/Canvas/World_Light_Gray_Base/MapServer/tile/{z}/{y}/{x}',
        { maxZoom: 16 }).addTo(map);
    }

    /* One colour per finding, and the same three words the review list
       is counted by - see OscRegister::STANDINGS. A pin and a tab mean
       the same thing, which is the whole reason the page draws them
       from one definition. Compliant reviews carry no pin at all - see
       OscRegister::mapPoints() - so there is no fourth colour here.

       Red and green sitting in the same legend is the one pair a
       red-green reader cannot separate, so the pin is never the only
       thing that says which: the legend names each colour and counts
       it, and the popup spells the finding out in words. */
    var TONE = {
      owed:     C.danger,    // pending - nothing recorded yet
      revoked:  C.gold,      // permit withdrawn
      modified: C.success,   // permit amended
    };

    var WORD = @json($standings);

    /* The parcel page, as a template with the UPI punched into it.
       Null where the reader cannot open the Center's portal - a Mayor
       reading the desk reviews from the executive dashboard holds no
       osc.portal - and the popup then names the parcel without
       offering a link into a 403. */
    var parcel = @json($parcel ?? null);

    var layers = {};
    Object.keys(TONE).forEach(function (k) { layers[k] = L.layerGroup().addTo(map); });

    var marks  = [];
    var bounds = [];

    points.forEach(function (p) {
      bounds.push([p.lat, p.lng]);

      var kind = TONE[p.kind] ? p.kind : 'owed';

      /* The one finding somebody still has to act on is drawn larger and
         more solid than the two already settled, so a glance at a
         street reads the weight before it reads the hue. */
      var pressing = kind === 'owed';

      var marker = L.circleMarker([p.lat, p.lng], {
        radius: pressing ? 6 : 4.5,
        color: '#fff', weight: 1.5,
        fillColor: TONE[kind], fillOpacity: pressing ? 0.92 : 0.78,
      }).addTo(layers[kind]);

      var url = parcel ? parcel.replace('__UPI__', encodeURI(p.upi)) : null;

      marker.bindPopup(
        '<b>' + (p.name || p.upi) + '</b>' +
        (p.owner ? p.owner + '<br>' : '') +
        (p.where ? p.where + '<br>' : '') +
        '<span class="pop-find" style="color:' + TONE[kind] + '">'
          + (WORD[kind] || kind) + '</span>' +
        (p.permit ? ' &middot; ' + p.permit : '') +
        (p.on ? '<br>reviewed ' + p.on : '') +
        (url ? '<br><a href="' + url + '">' + p.upi + '</a>'
             : '<br>' + p.upi)
      );

      marks.push({ kind: kind, marker: marker, point: p });
    });

    /* ---- The buttons standing on the map ---- */
    var home = function () { map.fitBounds(bounds, { padding: [18, 18], maxZoom: 15 }); };
    home();

    var btn = function (id) { return document.getElementById(id); };

    if (btn('osc-map-home')) btn('osc-map-home').addEventListener('click', home);

    /* Geolocation is refused outright on an insecure origin, and the
       button would otherwise look broken. Said on the button itself,
       where the reader is looking. */
    var locate = btn('osc-map-locate');

    if (locate) {
      if (! navigator.geolocation || ! window.isSecureContext) {
        locate.disabled = true;
        locate.title = 'Your location needs a secure (https) connection';
      } else {
        var here = null;

        locate.addEventListener('click', function () {
          locate.classList.remove('failed');
          locate.classList.add('busy');

          navigator.geolocation.getCurrentPosition(function (pos) {
            locate.classList.remove('busy');
            var at = [pos.coords.latitude, pos.coords.longitude];
            if (here) map.removeLayer(here);
            here = L.circleMarker(at, { radius: 6, color: '#fff', weight: 2,
              fillColor: '#1B5E20', fillOpacity: 0.95 })
              .addTo(map).bindPopup('You are here').openPopup();
            map.setView(at, 15);
          }, function () {
            locate.classList.remove('busy');
            locate.classList.add('failed');
            locate.title = 'Your browser would not give your location';
          }, { enableHighAccuracy: false, timeout: 8000, maximumAge: 60000 });
        });
      }
    }

    /* ---- The two docked panels ----
       One opens at a time: they sit in the same corner, and two of them
       open together is one on top of the other. */
    function dock(toggleId, panelId, onOpen) {
      var t = btn(toggleId), p = btn(panelId);
      if (! t || ! p) return;

      t.addEventListener('click', function () {
        var opening = p.hidden;

        ['osc-map-find', 'osc-map-tools'].forEach(function (id) {
          var other = btn(id);
          if (other) other.hidden = true;
        });
        ['osc-map-find-toggle', 'osc-map-tools-toggle'].forEach(function (id) {
          var other = btn(id);
          if (other) { other.classList.remove('on'); other.setAttribute('aria-expanded', 'false'); }
        });

        p.hidden = ! opening;
        t.classList.toggle('on', opening);
        t.setAttribute('aria-expanded', opening ? 'true' : 'false');

        if (opening && onOpen) onOpen();
      });
    }

    dock('osc-map-find-toggle', 'osc-map-find', function () {
      var q = btn('osc-map-find-q');
      if (q) q.focus();
    });

    dock('osc-map-tools-toggle', 'osc-map-tools');

    /* ---- What is drawn ----
       The swatch is the colour that kind wears on the map and the box
       beside it takes that kind off it. No reload: it changes what is
       drawn and nothing else on the page claims to count the same
       thing. */
    Array.prototype.forEach.call(document.querySelectorAll('.osc-kind'), function (box) {
      box.addEventListener('change', function () {
        if (box.checked) { layers[box.value].addTo(map); }
        else { map.removeLayer(layers[box.value]); }
      });
    });

    /* ---- Finding one parcel among several hundred dots ----
       Matched against the rows the map already holds, so typing costs
       no request. */
    var q = btn('osc-map-find-q'), hits = btn('osc-map-find-hits');

    if (q && hits) {
      q.addEventListener('input', function () {
        var term = q.value.trim().toLowerCase();
        hits.innerHTML = '';
        if (term.length < 2) return;

        marks.filter(function (m) {
          return [m.point.upi, m.point.name, m.point.owner]
            .some(function (v) { return v && String(v).toLowerCase().indexOf(term) > -1; });
        }).slice(0, 8).forEach(function (m) {
          var a = document.createElement('button');
          a.type = 'button';
          a.className = 'mf-hit';
          a.innerHTML = '<b>' + (m.point.name || m.point.upi) + '</b><span>' + m.point.upi + '</span>';
          a.addEventListener('click', function () {
            map.setView(m.marker.getLatLng(), 16);
            m.marker.openPopup();
          });
          hits.appendChild(a);
        });
      });
    }

    /* The full-view frame moves this element into itself and asks
       whatever is registered under its id to resize. Leaflet calls that
       invalidateSize(), so it is registered under the same contract
       every chart on the page uses. */
    window.__charts['cok-map'] = { resize: function () { map.invalidateSize(); } };

    /* A map laid out while its panel was still being sized draws its
       tiles against the wrong box. One nudge once the grid has settled,
       and again whenever the panel changes size. */
    setTimeout(function () { map.invalidateSize(); }, 120);

    if (window.ResizeObserver) {
      new ResizeObserver(function () { map.invalidateSize(); }).observe(holder);
    }
  })();

  {{-- The shared full-view frame: a chart's own canvas is moved into it
       rather than redrawn there, so the full view can never show
       different numbers from the small one. --}}
  @include('dashboard.partials.full-view-script')
