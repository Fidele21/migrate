{{--
  One shared frame for a chart at full size.

  A chart s own canvas is moved into it rather than redrawn there, so
  the full view can never show different numbers from the small one - it
  is the same chart, only bigger. Shared by the executive dashboard and
  the One Stop Center portal; the script that drives it is in
  full-view-script.blade.php, and it expects a page to register its
  charts on window.__charts so a moved canvas can be resized.
--}}
<div class="chart-modal" id="chart-modal">
  <div class="chart-modal-card">
    <div class="chart-modal-head">
      <span id="chart-modal-title"></span>
      <button type="button" id="chart-modal-close" aria-label="Close full view">&times;</button>
    </div>
    <div class="chart-modal-body" id="chart-modal-body"></div>
  </div>
