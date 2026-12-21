{{--
  What drives the shared full-view frame. Included inside each page s
  own script block, so it is plain JavaScript and not a module.

  Whatever a button names is moved into the frame as it stands: a chart
  is the common case and is resized once it arrives, a list is markup
  and needs nothing, and a panel with a data-src is fetched once. Either
  way the frame shows the element that was already on the page rather
  than a second copy of it.
--}}
/* ═══════ Full view ═══════
   A chart's own canvas is moved into the shared frame rather than
   redrawn there, so the full view can never show different numbers
   from the small one - it is the same chart, only bigger. */
(function () {
  var modal = document.getElementById('chart-modal');
  if (!modal) return;

  var body     = document.getElementById('chart-modal-body');
  var title    = document.getElementById('chart-modal-title');
  var closeBtn = document.getElementById('chart-modal-close');

  var homeParent = null, homeNext = null, openEl = null, openKey = null;

  function resizeOpenChart() {
    var chart = openKey && window.__charts ? window.__charts[openKey] : null;
    if (chart) chart.resize();
  }

  /* Whatever the button names, not only a chart: the element with
     that id is moved into the frame as it stands. A chart is the
     common case and gets resized once it arrives; a list is just
     markup and needs nothing. Either way the frame shows the one
     that was already on the page rather than a second copy of it. */
  function open(btn) {
    var key = btn.dataset.chart;
    var el  = document.getElementById(key);
    if (!el) return;

    /* A panel can itself carry a button into another one - the
       follow-up card's key rows open the buildings behind each
       outcome - and the frame holds one thing at a time. Whatever is
       in it goes home first, or it would be left in the frame with
       nothing to put it back. */
    if (openEl && openEl !== el) dismiss();

    /* One panel serving several figures: the Summary's numbers each
       name their own rows, and the shell they share is re-pointed
       before it is opened. Re-pointed means re-fetched, so the
       "fetched once" mark comes off with it - otherwise the second
       figure a reader clicked would show the first one's list. The
       numbers sit inside another panel, so this has to run even when
       the shell is already the open one. */
    if (btn.dataset.src && btn.dataset.src !== el.dataset.src) {
      el.dataset.src    = btn.dataset.src;
      el.dataset.loaded = '';
      el.innerHTML      = '';
    }

    title.textContent = btn.dataset.title || '';

    if (openEl === el) { load(el, btn.dataset.preset || ''); return; }

    openEl     = el;
    openKey    = key;
    homeParent = el.parentElement;
    homeNext   = el.nextSibling;

    body.appendChild(el);
    modal.classList.add('on');

    /* A panel that still has to be fetched says so while it is, then
       settles into the same state a page-rendered one opens in. */
    load(el, btn.dataset.preset || '');
    document.documentElement.style.overflow = 'hidden';
    resizeOpenChart();
  }

  /* ---- Fetching a panel ----
     Once per panel per page: the rows are whole lists and the scope
     they were asked for cannot change without the page itself
     reloading, so there is nothing to re-fetch. A failure says so in
     the panel rather than leaving an empty frame. */
  function load(el, preset) {
    function settle() {
      if (typeof el.__preset === 'function') el.__preset(preset);
      resizeOpenChart();
    }

    if (!el.dataset.src || el.dataset.loaded) { settle(); return; }

    el.dataset.loaded = '1';
    el.innerHTML = '<div class="list-loading">Loading…</div>';

    fetch(el.dataset.src, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.ok ? r.text() : Promise.reject(r.status); })
      .then(function (html) {
        el.innerHTML = html;

        /* The rows are new to the page, so everything that reads rows
           has to be told about them: the panel's own filters, and the
           click that opens a row. */
        if (window.__wireListPane) window.__wireListPane(el);
        if (window.__wireRowClicks) window.__wireRowClicks(el);

        /* A fetched panel may itself hold figures that open further
           panels - the Summary's do - and those buttons were not on
           the page when the click handlers were bound. */
        wireExpanders(el);
        if (window.__wireSummary) window.__wireSummary(el);

        settle();
      })
      .catch(function () {
        el.dataset.loaded = '';
        el.innerHTML = '<div class="empty" style="padding:34px 20px">'
                     + '<b>That list could not be loaded</b>'
                     + '<span>Close this and try again.</span></div>';
      });
  }

  function dismiss() {
    if (!openEl) return;
    if (homeNext) homeParent.insertBefore(openEl, homeNext);
    else homeParent.appendChild(openEl);
    modal.classList.remove('on');
    document.documentElement.style.overflow = '';
    resizeOpenChart();
    openEl = null;
    openKey = null;
  }

  /* Bound once per button, wherever it came from: the page's own, and
     any that arrive later inside a fetched panel. The mark is what
     keeps a panel re-fetched three times from binding its figures
     three times over. */
  function wireExpanders(root) {
    (root || document).querySelectorAll('.chart-expand').forEach(function (btn) {
      if (btn.dataset.wired) return;
      btn.dataset.wired = '1';

      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        open(btn);
      });
    });
  }

  wireExpanders(document);
  window.__wireExpanders = wireExpanders;

  /* Replacing a panel's contents in place - the Summary does it on
     every filter change - and rewiring whatever arrived. The panel
     stays where it is, which matters: it is sitting inside the modal
     frame at the time, and re-fetching it through load() would have
     to put it back first. */
  window.__refetchPane = function (pane, url) {
    pane.dataset.src    = url;
    pane.dataset.loaded = '1';
    pane.classList.add('is-busy');

    fetch(url, { headers: { 'X-Requested-With': 'XMLHttpRequest' } })
      .then(function (r) { return r.ok ? r.text() : Promise.reject(r.status); })
      .then(function (html) {
        pane.innerHTML = html;
        pane.classList.remove('is-busy');
        wireExpanders(pane);
        if (window.__wireListPane)  window.__wireListPane(pane);
        if (window.__wireRowClicks) window.__wireRowClicks(pane);
        if (window.__wireSummary)   window.__wireSummary(pane);
      })
      .catch(function () {
        pane.classList.remove('is-busy');
        pane.innerHTML = '<div class="empty" style="padding:34px 20px">'
                       + '<b>That could not be loaded</b>'
                       + '<span>Close this and try again.</span></div>';
      });
  };

  closeBtn.addEventListener('click', dismiss);
  modal.addEventListener('click', function (e) { if (e.target === modal) dismiss(); });
  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && modal.classList.contains('on')) dismiss();
  });

  /* A chart resized while its canvas sits off in the modal would
     otherwise report the modal's own size back to the small card the
     moment it returns - asked again, in its real home, once shown. */
  window.addEventListener('resize', function () {
    if (modal.classList.contains('on')) resizeOpenChart();
  });

  /* ---- Opened by the address, not by a click ----
     ?open=summary lands on the page with the Summary already showing.
     The transmitted report's "Open the Summary" button is such a link,
     and it carries the scope the attachment was built under in the rest
     of the query string - which the page has already read by the time
     this runs, so the panel opens on the same figures the reader was
     sent. See App\Services\SummaryReport::summaryUrl().

     Done by clicking the page's own button rather than by opening the
     frame directly: a panel has filters, expanders and row handlers to
     wire, and open() is where all of that is arranged. A second way in
     would be a second place for that to be got wrong.

     The parameter names the panel in the reader's words - "summary" -
     and is mapped to the shell's id here. A name nothing answers to
     opens nothing and is not an error: a stale bookmark should land on
     the dashboard, not on a message about it. */
  var PANELS = { summary: 'list-summary' };

  var wanted = new URLSearchParams(window.location.search).get('open');
  var target = wanted && PANELS[wanted.toLowerCase()];

  if (target) {
    var opener = document.querySelector('.chart-expand[data-chart="' + target + '"]');

    /* After this tick, so every other block in the page's own script -
       the charts, the filter row, the Summary's wiring - has finished
       binding before a panel is opened on top of them. */
    if (opener) setTimeout(function () { opener.click(); }, 0);
  }
})();
