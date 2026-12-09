{{--
  What osc/partials/dashboard.blade.php adds to the shared ops skin.

  CSS, for inclusion inside a page's own <style> block and after
  dashboard/partials/ops-skin.blade.php, which it builds on rather than
  restates. Both pages that draw the panel include it: the One Stop
  Center's portal and the executive dashboard narrowed to Desk Review.

  What stays with each page instead is that page's own chrome - the
  portal's tab band and filter bar, the executive dashboard's activity
  row - because neither screen has the other's.
--}}

  /* The grid takes what the window has left and no more. The shared
     skin floors it at 480px, which is right on a page whose only chrome
     is one filter line and wrong under more of it: with two strips
     above it that floor pushes the page past the bottom of a short
     window, and the office asked for the whole of it to fit. The floor
     moves into the script, which measures instead - see fitGrid().
     This is the one rule here that is about the page and not the panel,
     and it is here because the script that replaces the floor is. */
  @media(min-width:900px){
    .ops-grid{min-height:0}
  }

  /* The indicator tiles are the shared ones; these are the two things
     the panel's differ in. They are links, because every figure here
     opens the rows behind it. And the tone survives as a 3px rule along
     the top rather than colouring the figure - the colour on these
     screens is kept for the map, the rings and the bars. */
  .ops-indicators .stat{text-decoration:none;border-top-width:3px;
        border-top-style:solid;border-top-color:var(--esri-green)}
  .ops-indicators .stat:hover{background:var(--esri-tint)}
  .ops-indicators .stat:focus-visible{outline:2px solid var(--esri-greenDark);outline-offset:1px}
  .ops-indicators .stat.tone-good{border-top-color:#2E7D32}
  .ops-indicators .stat.tone-warn{border-top-color:#C77F0A}
  .ops-indicators .stat.tone-bad{border-top-color:#B0233C}

  /* ═══════ A tile that opens the frame rather than a page ═══════
     The whole tile is the control, as it is for the tiles beside it
     that are links. .chart-expand is a 24px button in a card's corner
     everywhere else on these screens, so its position, size and the
     centring that goes with it are taken back here - the same thing
     the map's own button row does to it a few hundred lines down.

     Specificity is why this reads as three classes: .chart-expand sets
     position and width at one class, and .ops-indicators .stat sets
     the tile's own box at two, so an override has to beat both.

     A button, so it answers the keyboard - and font and text
     alignment are reset because a button inherits neither. */
  .ops-indicators .stat.chart-expand{position:relative;top:auto;right:auto;
        width:auto;height:auto;z-index:auto;
        align-items:stretch;justify-content:flex-start;
        font:inherit;text-align:left;color:var(--esri-text);
        transition:background .15s}
  .ops-indicators .stat.chart-expand:hover{background:var(--esri-tint);
        border-color:var(--esri-line)}
  .ops-indicators .stat.chart-expand:focus-visible{outline:2px solid var(--esri-greenDark);
        outline-offset:1px}

  /* The frame's own mark, in the tile's corner. Decoration and not a
     control - the tile around it is the button - and the caption keeps
     clear of it rather than running underneath on a narrow tile.

     Written here and not only in the executive dashboard's own sheet,
     where the same mark sits on that page's tiles: this panel is drawn
     on two screens and may not depend on the stylesheet of one. */
  .ops-indicators .stat .stat-open{position:absolute;top:4px;right:4px;
        width:20px;height:20px;display:flex;align-items:center;justify-content:center;
        border:1px solid var(--esri-line);background:var(--esri-el);
        color:var(--tertiary);pointer-events:none}
  .ops-indicators .stat .stat-open svg{width:10px;height:10px;fill:currentColor;display:block}
  .ops-indicators .stat.chart-expand:hover .stat-open{border-color:var(--esri-green);
        color:var(--esri-greenDark);background:var(--esri-tint)}
  .ops-indicators .has-open span{padding-right:22px}
  .ops-indicators .has-open .stat-open{padding:0}

  /* The column widths and the gaps are the shared skin's, inherited
     rather than restated - that is the point of sharing it, and a second
     set of numbers here is how the two screens drifted apart the first
     time. Two things this page does set for itself, and both are about
     what sits under the map.

     The map's share of its column comes down from the skin's 80% to
     70%. That 20% band holds three money figures on the executive
     dashboard, and it is not enough for what is under it here: a line
     chart with two series carries an axis, twelve labels and a legend,
     and squeezed into a fifth of the column the plot was shorter than
     its own legend. The map is still much the largest panel on the
     screen, which is what it is for.

     And the right-hand column is two cards rather than three. The
     permits-by-type bars have gone and the trend has moved under the
     map, which leaves the two rings a clean half of the column each -
     room their keys did not have when three cards shared it. */
  @media(min-width:900px){
    .map-card{flex:0 0 70%}
    .trend-card{flex:1;min-height:0;display:flex;flex-direction:column}
    .trend-card .chart-box{flex:1;min-height:96px}

    /* The indicator row is the one band on this page that takes its
       height and gives none back - it sits at flex:0 0 auto above a
       grid that divides what is left. Trimmed a little here: the
       figures are still the largest thing on the screen and read from
       a metre away, and what comes off the band goes straight into the
       map and the charts under it. */
    .ops-indicators .stat{padding:5px 10px 6px}
    .ops-indicators .stat b{font-size:clamp(24px,2.2vw,36px)}
    .ops-indicators .stat span{font-size:clamp(11px,0.9vw,13px)}
  }

  /* ═══════ A ring and the key that names it ═══════
     The ring above its key, not beside it: side by side the labels were
     squeezed between a canvas Chart.js sizes for itself and the card's
     edge, and ellipsised to "C." and "I..." depending on the window. */
  /* The box the ring is drawn in, and the one rule in this file that
     has to be got right.

     A canvas told to fill its box needs an ancestor with a definite
     height. Give it flex:1 inside a box whose own height is decided by
     its content and Chart.js grows the canvas, the grown canvas grows
     the box, the bigger box grows the canvas - and the ring walks off
     the bottom of its card and down the page. Which is what it did:
     flex:1 here replaced the stated height .chart-box carries in the
     shared skin, and below 900px - where the grid above has no measured
     height for anything to divide - there was nothing left to bound it.

     So a stated height by default, at every width. The ring divides a
     share of its column only inside the one-screen layout, where the
     grid has a measured height and the chain from it down to here is
     unbroken: see the media query below, which also makes the two cards
     flex columns so the share can actually reach this element. */
  .ring{display:flex;flex-direction:column;gap:5px;min-height:0}
  .plot-ring{position:relative;flex:0 0 auto;height:200px;min-height:0}
  .ops-mix .chart-box,.ops-answer .chart-box{height:200px;min-height:0}

  /* And the one-screen layout, which trades that height for a share of
     the column. It has to come after the rules above and not with the
     rest of the layout block further up: a media query adds no
     specificity, so between two rules of equal weight the later one
     wins - and written first, this was being overridden by the stated
     height it exists to replace. The rings would have been 200px tall
     on a tall screen with a band of white under them.

     Each card is a flex column too, or the share it is given stops at
     the card and never reaches the ring inside it. overflow:hidden is
     the backstop: if this chain is broken again the ring is clipped to
     its card rather than drawn down the page. */
  @media(min-width:900px){
    .ops-mix,.ops-answer{flex:1;min-height:0;display:flex;flex-direction:column;overflow:hidden}
    .ops-mix .ring,.ops-answer .ring{flex:1;min-height:0}
    .ops-mix .chart-box,.ops-answer .chart-box,.plot-ring{flex:1 1 0;height:auto;min-height:60px}
  }

  /* And the same guard for the bars, for the same reason. The shared
     skin gives .geo-card .chart-box flex:1 with a min-height and no
     height, which is right inside a one-screen grid and is a growth
     loop waiting to happen outside one - below 900px the card is a
     plain block and there is no share for flex:1 to take. A stated
     height there and the loop cannot start. */
  @media(max-width:899px){
    .geo-card .chart-box{height:240px}
    .trend-card .chart-box{height:220px}
  }
  .ring-mid{position:absolute;inset:0;display:flex;flex-direction:column;
            align-items:center;justify-content:center;pointer-events:none}
  .ring-mid b{font-family:var(--f-head);font-size:19px;font-weight:800;line-height:1;
              color:var(--esri-figure)}
  .ring-mid span{font-family:var(--f-head);font-size:9px;font-weight:600;letter-spacing:.5px;
                 text-transform:uppercase;color:var(--tertiary);margin-top:1px}

  .key{list-style:none;display:flex;flex-direction:column;gap:2px;flex-shrink:0}
  .key li{display:flex;align-items:center;gap:6px;font-family:var(--f-head);
          font-size:11px;color:var(--esri-text)}
  .key li span{flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .key li em{font-style:normal;font-weight:700;font-variant-numeric:tabular-nums}
  .key li small{font-size:9.5px;color:var(--tertiary);margin-left:4px}
  .sw{width:9px;height:9px;flex-shrink:0;display:inline-block}
  .sw-good{background:#2E7D32}
  .sw-blue{background:#1F6FA8}

  /* ═══════ A ring at full size ═══════
     What the frame takes in is the whole block - the ring, the figure
     in its middle and the key with the counts - so the numbers are
     there at full size and not only in the small card. The key turns
     along the bottom, where there is width to spare and no height. */
  .chart-modal-body .ring{height:100%;gap:18px}
  /* The frame is a definite height, so here the ring takes a share of
     it rather than the stated 200px it wears in its card - which would
     otherwise follow the block into the frame and leave a full-size
     view no bigger than the small one. Two classes beat one, so this
     wins wherever it is written. */
  .chart-modal-body .plot-ring{flex:1 1 0;height:auto;min-height:0}
  .chart-modal-body .ring-mid b{font-size:52px;letter-spacing:-1.5px}
  .chart-modal-body .ring-mid span{font-size:13px;letter-spacing:1px;margin-top:4px}
  .chart-modal-body .key{flex-direction:row;justify-content:center;gap:34px;flex-wrap:wrap}
  .chart-modal-body .key li{font-size:15px;gap:9px}
  .chart-modal-body .key li span{flex:0 0 auto}
  .chart-modal-body .key li em{font-size:17px}
  .chart-modal-body .key .sw{width:13px;height:13px}
  .chart-modal-body .key li small{font-size:12px}

  /* The series named beside a card's title. The trend's two lines wear
     these instead of a legend under the plot - see the note beside the
     panel. Set on the heading's own line so they cost no plot height,
     and kept at every width: two chips are a hundred pixels, the map
     column has them to spare, and a two-line chart with no key at all
     is worse than the legend this replaced. */
  .series{display:inline-flex;align-items:center;gap:9px;margin-left:9px;
          vertical-align:middle;white-space:nowrap}
  .tkey{display:inline-flex;align-items:center;gap:4px;font-family:var(--f-head);
        font-size:9.5px;font-weight:600;letter-spacing:.3px;text-transform:uppercase;
        color:var(--tertiary);white-space:nowrap}
  .tkey .sw{width:8px;height:8px}
  /* The same hatch the ring is drawn with, so the key and the chart are
     unmistakably the same thing - and so identity never rests on the
     one colour pair a red-green reader cannot separate. */
  .sw-bad{background:#B0233C;
          background-image:repeating-linear-gradient(135deg,
            rgb(255 255 255 / 45%) 0 2px, transparent 2px 4px)}

  /* The map's own empty state, in the map's own box. */
  .map-none{position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;
            justify-content:center;gap:3px;background:var(--canvas);text-align:center;padding:0 14px}
  .map-none b{font-family:var(--f-head);font-size:12.5px;color:var(--esri-text)}
  .map-none span{font-family:var(--f-head);font-size:11px;color:var(--tertiary);
                 line-height:1.4;max-width:36ch}

  /* A swatch inside the map's own legend, one per finding, in the same
     three colours the pins wear. Size and shape are the shared skin's -
     .mt-row i is a round swatch with a white ring, which is what a pin
     on the map looks like, so the key and the ground are unmistakably
     the same thing. Only the fills are this page's, and they are the
     Center's three words: see OscRegister::STANDINGS. Compliant reviews
     carry no pin at all - see OscRegister::mapPoints(). */
  .mt-owed{background:#B0233C}
  .mt-revoked{background:#C77F0A}
  .mt-modified{background:#2E7D32}
  /* How many of each is drawn, against the control that takes it off
     the map. This is where "N parcels plotted" went: beside the number
     it refers to rather than in a caption above the panel. */
  .mt-row em{font-style:normal;font-weight:700;font-variant-numeric:tabular-nums;
             flex-shrink:0;color:var(--esri-figure)}

  /* What the map cannot show, under the legend that says what it can. */
  .mt-note{margin:7px 0 0;font-family:var(--f-head);font-size:9.5px;line-height:1.45;
           color:var(--tertiary)}

  /* The finding, named in the pin's own popup. Green against red is the
     one pair a red-green reader cannot separate, so the colour is never
     the only thing that says which one this is. */
  .pop-find{font-family:var(--f-head);font-weight:700;font-size:10px;
            letter-spacing:.4px;text-transform:uppercase}

  .plot-map .leaflet-popup-content{margin:9px 11px;font-size:11px}
  .plot-map .leaflet-popup-content b{font-size:12px}
  #cok-map .leaflet-container,#cok-map{font-family:var(--f-head)}
