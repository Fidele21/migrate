{{--
  What every chart on these two screens is drawn with: the palette, the
  Chart.js defaults, the registry the full-view frame reads, and the
  click-through helper.

  Shared so a chart on the One Stop Center portal and a chart on the
  executive dashboard are the same object drawn the same way. They were
  two palettes for a while, which is how one screen came to answer in
  colours the other did not use.

  Included inside each page s own script block, after Chart.js has
  loaded, and it leaves behind: C, CATS, BANDS, bandColour,
  window.__charts and clickThrough.
--}}
  var C = Object.assign({}, window.CoK, {
    grid: '#e3e7e4',
    primary: '#1F6FA8', primaryDark: '#17567F',
    success: '#2E7D32', warning: '#C77F0A', danger: '#B0233C',
    secondary: '#C9A227', tertiary: '#8A7B5F',
    blue: '#1F6FA8', green: '#2E7D32', gold: '#C77F0A', red: '#B0233C', teal: '#00897B'
  });

  Chart.defaults.font.family = getComputedStyle(document.body)
    .getPropertyValue('--f-head').trim() || 'Arial, sans-serif';
  Chart.defaults.font.size = 13;
  /* Canvas text, unlike every DOM element on the page, answers to
     nothing but what Chart.js was told at the moment a chart was
     built - a fixed hex here read as near-black in light mode and
     stayed exactly that near-black once dark mode's own --esri-text
     turned light, which is what made every legend and axis label on
     this page unreadable against its now-dark card. Read live off
     the body instead, the same way the font-family just above
     already does, so a chart built after the toggle is switched
     reads correctly from the start. */
  Chart.defaults.color = getComputedStyle(document.body)
    .getPropertyValue('--esri-text').trim() || '#141916';
  Chart.defaults.plugins.tooltip.backgroundColor = '#141916';
  Chart.defaults.plugins.tooltip.titleFont = { family: Chart.defaults.font.family, weight: '700' };
  Chart.defaults.plugins.legend.labels.padding = 10;

  /* The categorical ramp: identity, in a fixed order, never cycled
     into a seventh hue. Anchored on the City's green and stepping
     round the wheel from it. */
  var CATS = ['#2E7D32', '#1F6FA8', '#C2541C', '#7A4E9E', '#B0233C', '#00897B'];

  /* A compliance band is a state, not an identity, so it keeps its own
     four tones rather than taking four slots out of CATS above - the
     same green meaning both "Gasabo" and "85% and above" on one screen
     is how a colour stops carrying anything.

     Ordered the way the scale is: two steps of green separated by
     lightness, then amber, then the crimson. The band's own green and
     amber are a pair that deuteranopia brings close, which is why no
     band is ever drawn on this page without its name and its figure
     printed beside it - see the key rows and the pills. */
  var BANDS = { good: '#226B27', fair: '#4CA254', weak: '#C77F0A', poor: '#B0233C' };

  var bandColour = function (v) {
    return v >= 85 ? BANDS.good : v >= 70 ? BANDS.fair : v >= 50 ? BANDS.weak : BANDS.poor;
  };

  /* Every chart registers itself here under its canvas id, so the full
     view below can find and resize whichever one was opened without
     each chart having to know the modal exists. */
  window.__charts = {};

  /* Clicking a bar narrows the page. The link is built server-side so
     the rest of the scope rides along unchanged. */
  function clickThrough(chart, urls) {
    return function (evt) {
      var hit = chart.getElementsAtEventForMode(evt, 'nearest', { intersect: true }, true);
      if (hit.length && urls[hit[0].index]) window.location = urls[hit[0].index];
    };
  }

