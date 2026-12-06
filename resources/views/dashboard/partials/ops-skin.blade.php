{{--
  The operations skin: what the executive dashboard and the One Stop
  Center portal both wear.

  Lifted out of dashboard/executive.blade.php unchanged, in the order it
  stood there, and included by both pages so there is one answer to what
  these screens look like. They are read the same way and by some of the
  same people - the Chief Inspector and the Senior Inspector open both -
  and a reader should not have to change how they look at a screen
  between them.

  Three things in it:

    THE SKIN     the ArcGIS light theme retuned to be read rather than
                 admired, the green header, and the one-screen content box
    THE PANELS   outlined cards, indicator tiles, chart boxes, full view
    THE MAP      its chrome, its docked panels, and Leaflet squared off

  Expects, from the page that includes it:

    the Inter stylesheet link, outside the style block
    an element with id "cok-map" for the map - the id is in these
      selectors, so a page naming its map something else gets none of
      the map chrome
    --scope-h, where the page wants the stylesheet to size its own grid.
      The portal sets its grid height from script instead, because its
      chrome is three strips rather than one and a wrong guess at the
      arithmetic clips a chart rather than scrolling it.
--}}
  /* ═══════ The page's own skin ═══════
     The ArcGIS light theme this layout was modelled on, retuned so
     that it is read rather than admired:

       panels are white - properly white, not the reference's grey-green
       #f3f6f3, which on a bright screen made every panel look slightly
       switched off and left the figures on it looking grey too

       the ground behind them is a light neutral grey, one clear step
       down from the panels, so a panel's edge is read as an edge
       without needing a shadow

       the text is near-black and the figures themselves are solid
       black - see --esri-figure, which every number on this page wears

       the green is the City's own, taken down to a weight that white
       type can actually sit on: the reference's #7bb974 carried white
       at 2.2:1, which is below any legibility floor there is

     All of it scoped to this page by living in its own pushed block -
     no other screen moves with it. */
  body{
    --esri-page:#e8ebe9; --esri-el:#ffffff; --esri-line:#ccd3cf;
    --esri-text:#141916; --esri-green:#2E7D32; --esri-greenDark:#1B5E20;

    /* The figures. Solid black, and only ever on a number - a label in
       black too would leave nothing for the number to stand out
       against. */
    --esri-figure:#000000;

    /* A tint of the green, for a hovered or chosen control. Three
       steps of the one hue rather than the yellow-green tints that
       belonged to the lighter green above. */
    --esri-tint:#e7f1e8; --esri-tintOn:#d6e8d8; --esri-tintDeep:#dceadd;

    --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;

    --ink:var(--esri-text); --body-text:#3a423e; --tertiary:#5b645f;
    --canvas:#eef0ee; --white:var(--esri-el); --border:var(--esri-line);

    /* --scope-h is the filter's own height: one 28px line, its 4px
       padding top and bottom, and its 1px border. The grid below
       subtracts it from the viewport, so the two are changed
       together or not at all. */
    --topbar-h:48px; --scope-h:32px;

    font-size:14px; background:var(--esri-page);

    /* Inter's own text figures are proportional; a dashboard needs the
       tabular set, or a column of numbers steps left and right by a
       pixel a row and stops reading as a column. Set once here rather
       than remembered at each of the dozen places a figure is drawn. */
    font-variant-numeric:tabular-nums;
    -webkit-font-smoothing:antialiased;
  }
  .content{background:var(--esri-page)}

  /* This skin pins its own --ink/--canvas/--white etc. on body above,
     which is why the layout's own [data-theme="dark"] override on
     :root never reached this page or the One Stop Center's - a value
     a descendant declares for itself always wins over one inherited
     from an ancestor, whatever either rule's specificity. Carried
     here as the same tokens, retuned the same way, rather than
     leaving these two screens as the ones dark mode skips. The green
     header and the figures' black are left as they are, for the same
     reason the base layout leaves --primary and the status hues alone. */
  :root[data-theme="dark"] body{
    --esri-page:#14181D; --esri-el:#1E242B; --esri-line:#333B44;
    --esri-text:#E8E8E8; --esri-figure:#F2F2F2;
    --esri-tint:#1C2B20; --esri-tintOn:#24352A; --esri-tintDeep:#1F3024;

    --ink:var(--esri-text); --body-text:#C7C7C7; --tertiary:#D9B36C;
    --canvas:#14181D; --white:var(--esri-el); --border:var(--esri-line);
  }

  /* ═══════ Header ═══════
     The reference's header, which the app's own topbar becomes here
     rather than a second bar being stacked under it: white on green,
     title and subtitle on one line (the reference calls that
     subtitlePlacement "sameLine"). The menu toggle stays, so the real
     sidebar - and every other screen - is still one click away.
     --topbar-h drives the sidebar's own offset too, so setting it
     here keeps both in step. */
  .topbar{background:var(--esri-green);padding:0 14px;box-shadow:none;border-bottom:0}
  .topbar .brand>div{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
  .topbar .brand h1{font-size:16px;font-weight:700;letter-spacing:0;color:#fff}
  .topbar .brand p{font-size:11.5px;font-weight:600;letter-spacing:.6px;
                   color:rgba(255,255,255,.88)}
  .topbar .mark{width:26px;height:26px;background:rgba(255,255,255,.2);font-size:10px}
  .topbar .mark-img{width:28px;height:28px}
  .menu-toggle{border-color:rgba(255,255,255,.55);color:#fff;padding:6px 10px}
  .menu-toggle:hover{background:rgba(255,255,255,.18);color:#fff}
  .menu-toggle .bars i{background:#fff}
  .menu-toggle .lbl{display:none}
  .tb-right .who,.tb-right .tb-box,.tb-right a.tb-btn{display:none}

  /* overflow-y:auto rather than hidden - the sizing below is tuned to
     need no scrollbar on a normal desktop screen, but a scrollbar
     that only sometimes appears beats data silently clipped away on
     a shorter one. */
  .content{padding:7px 9px;height:calc(100vh - var(--topbar-h));overflow-y:auto}

  /* ═══════ Cards ═══════
     The reference's panels: the element fill, a 1px outline in the
     outline colour, no shadow, and the tight padding a one-screen
     layout needs. Captions are the reference's own 18px bold. */
  .card{position:relative;background:var(--esri-el);padding:7px 10px;margin:0 0 8px;
        border:1px solid var(--esri-line);box-shadow:none}
  .card>h3,.card-head h3{font-size:18px;font-weight:700;line-height:1.25;color:var(--esri-text)}
  .card>h3{margin:0 0 6px;padding-right:28px}
  .card-head{display:flex;justify-content:space-between;align-items:flex-start;gap:14px;
             flex-wrap:wrap;margin-bottom:16px}
  .card-head h3{margin-bottom:2px}
  .card-head .desc{margin-bottom:0;max-width:62ch}

  /* ═══════ Stat tiles ═══════ */
  .stats{display:grid;gap:14px;grid-template-columns:repeat(auto-fit,minmax(170px,1fr));margin-bottom:18px}
  .stat{background:var(--white);padding:18px 20px;box-shadow:var(--shadow-sm);
        border-left:4px solid var(--border)}
  .stat.t{border-left-color:var(--primary)} .stat.g{border-left-color:var(--success)}
  .stat.y{border-left-color:var(--warning)} .stat.r{border-left-color:var(--danger)}
  .stat b{display:block;font-family:var(--f-head);font-size:27px;font-weight:800;color:var(--esri-figure);
          line-height:1.1;font-variant-numeric:tabular-nums}
  .stat span{display:block;font-family:var(--f-head);font-size:10px;font-weight:600;letter-spacing:.6px;
             text-transform:uppercase;color:var(--tertiary);margin-top:6px;line-height:1.5}
  .card .stats .stat{box-shadow:none;background:var(--canvas)}

  .mini-stats{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(120px,1fr))}
  .mini-stat{background:var(--canvas);padding:14px 16px;border-left:3px solid var(--border);text-align:center}
  .mini-stat.r{border-left-color:var(--danger)}
  .mini-stat b{display:block;font-family:var(--f-head);font-size:23px;font-weight:800;color:var(--ink)}
  .mini-stat span{display:block;font-family:var(--f-head);font-size:9.5px;font-weight:600;letter-spacing:.6px;
                  text-transform:uppercase;color:var(--tertiary);margin-top:4px}

  /* ═══════ Charts ═══════ */
  .chart-grid{display:grid;gap:18px;grid-template-columns:1fr}
  @media(min-width:900px){.chart-grid{grid-template-columns:repeat(2,1fr)}}
  .chart-box{position:relative;height:250px}
  .donut-wrap{position:relative}

  /* ═══════ Full view ═══════ */
  /* The card's own corner, not the chart's: inside the chart box it
     stood over the first bar or the top of the pie, and sat at a
     different height on every card depending on how tall that card's
     chart happened to be. */
  .chart-expand{position:absolute;top:5px;right:5px;z-index:5;width:24px;height:24px;
                display:flex;align-items:center;justify-content:center;padding:0;
                border:1px solid var(--esri-line);background:var(--esri-el);color:var(--tertiary);
                cursor:pointer;transition:all .15s}
  .chart-expand svg{width:12px;height:12px;fill:currentColor;display:block}
  .chart-expand:hover{border-color:var(--esri-green);color:var(--esri-greenDark);background:var(--esri-tint)}

  /* Above Leaflet, whose controls sit at 1000 - see .map-wrap below
     for why that number matters here at all. */
  /* The full view fills the window. A chart opened "full" into a
     card two thirds the size of the screen was never full, and a
     twelve-column table in one was worse - it is the one place on
     this page where space is not scarce, so it takes all of it. */
  .chart-modal{display:none;position:fixed;inset:0;z-index:1200;background:rgba(20,24,28,.72);
               padding:0}
  .chart-modal.on{display:flex;align-items:stretch;justify-content:stretch}
  .chart-modal-card{background:var(--esri-el);width:100%;max-width:none;height:100vh;
                     display:flex;flex-direction:column;box-shadow:none}
  .chart-modal-head{display:flex;align-items:center;justify-content:space-between;gap:14px;
                     padding:8px 14px;background:var(--esri-green);flex-shrink:0}
  .chart-modal-head span{font-family:var(--f-head);font-size:14px;font-weight:700;color:#fff}
  .chart-modal-head button{border:0;background:none;font-size:24px;line-height:1;
                            color:#fff;cursor:pointer;padding:0 6px;opacity:.9}
  .chart-modal-head button:hover{opacity:1}
  .chart-modal-body{flex:1;position:relative;padding:14px 16px;min-height:0;overflow:auto}
  .chart-modal-body canvas{max-height:100%}

  /* ═══════ Snapshot grid ═══════
     The same arrangement ArcGIS Dashboards' own reference examples
     use, kept to roughly the same proportions: indicators and a mix
     chart across the top, a category breakdown beside the map, the
     map's own summary beneath it, a trend and the day's worst catches
     stacked to the right. A plain stack below 900px, since 8 widgets
     this way cannot both fit one screen and stay readable at phone
     width - the reference dashboard's own mobile view gives up on
     that too. The real arrangement, one screen, no scroll, from
     900px up: with no filter bar and a thin topbar there is little
     chrome left to account for. */
  /* Tight gaps throughout: every pixel between two cards is a pixel
     the map does not have, and the map is the one thing on this page
     that is worth more the bigger it is. */
  .ops-grid{display:flex;flex-direction:column;gap:8px}
  .ops-left,.ops-lower,.ops-mapcol,.ops-right{display:flex;flex-direction:column;gap:8px;min-width:0}
  .ops-indicators{display:grid;gap:8px;grid-template-columns:repeat(auto-fit,minmax(140px,1fr))}

  /* ═══════ Indicators ═══════
     The reference's indicator widget: its caption at the top in the
     same 18px bold every other panel uses, and the figure itself
     centred and large underneath. Plain text colour, not a band
     colour - the reference keeps its colour for the map, the one pie
     and the category bars, and so does this. */
  .ops-indicators .stat{display:flex;flex-direction:column;background:var(--esri-el);
        border:1px solid var(--esri-line);box-shadow:none;padding:7px 12px 10px;min-height:0}
  .ops-indicators .stat span{order:-1;font-family:var(--f-head);font-size:14.5px;font-weight:700;
        letter-spacing:0;text-transform:none;color:var(--esri-text);margin:0;line-height:1.25}
  /* The figure itself. Heavier and tighter than the reference drew it:
     at 40px, Inter's semibold on white read as grey from a metre away
     - which is the distance this page is actually looked at from. */
  .ops-indicators .stat b{flex:1;display:flex;align-items:center;justify-content:center;
        font-size:42px;font-weight:800;letter-spacing:-1px;
        color:var(--esri-figure);line-height:1}

  /* Every chart card fills its own card, rather than holding a fixed
     chart height with whatever is left over showing as white space.
     The right column is two cards now, not three, so this is what
     keeps both of them squared off against the map column beside
     them. */
  .geo-card,.ops-mix,.ops-trend{display:flex;flex-direction:column}
  .geo-card .chart-box{flex:1;min-height:220px}
  .ops-mix .chart-box,.ops-trend .chart-box{flex:1;height:auto;min-height:200px}

  /* The donut wrapper is the mix's own chart box; it has to be able
     to shrink with it, or the canvas inside keeps a height the card
     no longer has. */
  .donut-wrap{min-height:0}

  @media(min-width:900px){
    /* One screen: the viewport less the header, the content padding,
       and the scope strip with its own gap. */
    .ops-grid{flex-direction:row;align-items:stretch;
              height:calc(100vh - var(--topbar-h) - 14px - var(--scope-h) - 7px);
              min-height:480px}
    .ops-left{flex:0 0 67.5%;max-width:67.5%}
    .ops-right{flex:1;min-width:260px}

    /* The headline figures stay on one row, whatever the scope puts in
       it.

       Four tiles for most of the page, five once an activity is chosen
       and its mean can be taken - and six for the two activities that
       carry a figure of their own: a petrol station's "For closure" and
       an occupied building's "Follow-ups made". Six would not fit at
       auto-fit's 140px floor in a column two thirds of a 1280px screen,
       so the sixth wrapped onto a second row, and that row came out of
       the map's height rather than out of white space.

       A column per tile instead, each free to shrink - the figure and
       the caption scale with the width so six read as comfortably as
       four, down to a floor at the narrow end. Below 900px the page is
       a plain stack and the grid above goes on wrapping, which is right
       there: six of these at phone width is not one row anybody can
       read. */
    .ops-indicators{flex:0 0 auto;grid-template-columns:none;
                    grid-auto-flow:column;grid-auto-columns:minmax(0,1fr)}
    .ops-indicators .stat{padding:7px 10px 9px}
    .ops-indicators .stat span{font-size:clamp(11.5px,0.95vw,14.5px)}
    .ops-indicators .stat b{font-size:clamp(26px,2.6vw,42px);letter-spacing:-0.5px}
    .ops-lower{flex-direction:row;align-items:stretch;flex:1;min-height:0}
    .ops-lower .geo-card{flex:0 0 25%;max-width:25%}
    .geo-card,.geo-card .chart-box,.ops-mapcol{min-height:0}
    .ops-mapcol{flex:1;gap:4px}
    .map-card{display:flex;flex-direction:column;flex:0 0 80%;min-height:0}
    .map-card .map-wrap{flex:1;min-height:0}
    .map-card .map-wrap #cok-map{height:100%}
    /* Under the map there is money and nothing else. */
    .ops-fines{flex:1;min-height:0}
    .ops-fines .card{min-height:0;overflow-y:auto}
    /* The share the danger panel held is given back to these two
       rather than left as a gap at the foot of the column. The trend
       takes the larger half: it carries two axes, six labels and a
       legend, where the mix is one pie and its own legend. */
    .ops-mix{flex:45;min-height:0}
    .ops-trend{flex:55;min-height:0}
    /* Narrowed to petrol the right column holds three cards, not
       two. The siting pair is four numbers and a line of reading, so
       it takes its own height and leaves the rest to the pie above
       and the trend below - which are the two that use room. */
    .ops-right .petrol-right{flex:0 0 auto}

    /* One screen means the column's height is fixed and the cards
       divide it, so every chart box here has to be free to shrink -
       a floor of its own would push the card past its share, and the
       whole page would gain a scrollbar on a shorter screen. The
       floors above stay for the stacked layout under 900px, where
       nothing constrains the height and a chart would otherwise
       collapse to nothing. */
    .geo-card .chart-box,.ops-mix .chart-box,.ops-trend .chart-box{min-height:0}
  }

  /* ═══════ Map ═══════ */
  /* z-index:0 rather than nothing: it makes the map's own box a
     stacking context, which keeps everything Leaflet draws inside it
     inside it. Leaflet gives its controls z-index 1000 and its
     attribution the same, and a plain position:relative parent is
     not a stacking context - so without this those controls are
     stacked against the whole page and paint over whatever sits
     above the map, the full-view frame included. */
  .map-wrap{position:relative;z-index:0}
  #cok-map{height:430px;width:100%;background:var(--canvas)}

  /* ═══════ Map tools ═══════
     The reference's legend and its selector, docked in the map's own
     corner the way its map tools are, rather than printed as a strip
     underneath it. */
  .map-tools{position:absolute;top:110px;right:8px;z-index:450;width:188px;
             max-height:62vh;overflow-y:auto;font-family:var(--f-head)}
  /* Handed to Leaflet as one of the map's own controls (see the
     script), which positions and stacks it itself and carries it
     along when the map is moved into the full view. The absolute
     placement above is what holds it in the corner until then - and
     if Leaflet never loaded at all. */
  .map-tools.leaflet-control{position:static;z-index:auto;margin:6px 10px 0;clear:both;
                             max-height:calc(100% - 140px)}
  /* Leaflet's corner holds no height of its own, so a panel taller
     than the map was cut off at its edge rather than scrolling
     inside it - the max-height above has nothing to measure against
     until the corner has one. The corner ignores pointer events
     (Leaflet's own rule); only the control inside it takes them, so
     filling the height costs the map no clicks. */
  #cok-map .leaflet-top.leaflet-right{height:100%}
  /* ---- The panel ----
     One panel now, with a section each for what is drawn and what
     the colours mean, instead of a stack of two that each needed
     their own header and their own fold. */
  .map-tools{background:var(--esri-el);border:1px solid var(--esri-line);
             box-shadow:0 1px 4px rgb(0 0 0 / 14%);padding:7px 9px 8px}
  .mt-sec+.mt-sec{margin-top:7px;padding-top:7px;border-top:1px solid var(--esri-line)}
  .mt-sec h4{font-family:var(--f-head);font-size:10.5px;font-weight:700;letter-spacing:.9px;
             text-transform:uppercase;color:var(--esri-text);margin:0 0 3px}
  .mt-row{display:flex;align-items:center;gap:7px;padding:4px 0;cursor:pointer;
          font-size:12px;font-weight:600;color:var(--esri-text);line-height:1.3}
  .mt-row.mt-static{cursor:default;color:var(--body-text)}
  .mt-row input{margin:0;accent-color:var(--esri-greenDark);flex-shrink:0;cursor:pointer}
  .mt-row i{display:inline-block;width:11px;height:11px;border-radius:50%;flex-shrink:0;
            box-shadow:0 0 0 1.5px #fff,0 0 0 2px rgb(0 0 0 / 12%)}
  .mt-row span{flex:1;min-width:0;overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mt-row b{font-size:11px;font-weight:700;color:var(--tertiary);font-variant-numeric:tabular-nums}
  .mt-every{border-bottom:1px solid var(--esri-line);margin-bottom:3px;padding-bottom:5px}
  .mt-link{display:block;margin-top:6px;padding-top:6px;border-top:1px solid var(--esri-line);
           font-size:11px;font-weight:700;color:var(--esri-greenDark);text-decoration:none;
           line-height:1.35}
  .mt-link:hover{text-decoration:underline}

  /* ---- The buttons ----
     Square, symbol only, stacked as one bar in the map's corner -
     the shape Leaflet gives its own zoom control, so the basemap
     switcher that Leaflet adds between them belongs to the same run
     of buttons rather than looking like a stray. */
  .map-btns{position:absolute;top:8px;right:8px;z-index:450;
            display:flex;flex-direction:column;background:var(--esri-el);
            border:1px solid var(--esri-line);box-shadow:0 1px 4px rgb(0 0 0 / 14%)}
  .map-btns.leaflet-control{position:static;z-index:auto;margin:10px 10px 0;clear:both}
  .map-btns button{width:30px;height:30px;display:flex;align-items:center;justify-content:center;
                   padding:0;border:0;background:none;cursor:pointer;color:var(--esri-text);
                   transition:background .15s,color .15s}
  .map-btns button+button{border-top:1px solid var(--esri-line)}
  .map-btns button svg{width:15px;height:15px;fill:currentColor;display:block}
  .map-btns button:hover{background:var(--esri-tint);color:var(--esri-greenDark)}
  .map-btns button.on{background:var(--esri-green);color:#fff}
  .map-btns button.busy{background:var(--esri-tint);color:var(--esri-greenDark);opacity:.7}
  .map-btns button.failed{background:#f8e3e7;color:#8E1B2F}
  .map-btns button:disabled{opacity:.45;cursor:not-allowed}

  /* Leaflet's basemap switcher, squared off to match the buttons it
     now sits among. */
  #cok-map .leaflet-control-layers{background:var(--esri-el);border:1px solid var(--esri-line);
                                   border-radius:0;box-shadow:0 1px 4px rgb(0 0 0 / 14%);
                                   margin:6px 10px 0}
  #cok-map .leaflet-control-layers-toggle{width:28px;height:28px;background-size:17px 17px}

  /* Leaflet's zoom control, the same. */
  #cok-map .leaflet-bar{border:1px solid var(--esri-line);border-radius:0;
                        box-shadow:0 1px 4px rgb(0 0 0 / 14%)}
  #cok-map .leaflet-bar a{border-radius:0;color:var(--esri-text);background:var(--esri-el);
                          width:28px;height:28px;line-height:28px}
  #cok-map .leaflet-bar a:hover{background:var(--esri-tint);color:var(--esri-greenDark)}

  /* ---- Find a premises ----
     The legend's own panel, in the same corner and the same skin, so
     the map carries one kind of panel rather than two. */
  .map-find{position:absolute;top:110px;right:8px;z-index:451;width:216px;
            font-family:var(--f-head);background:var(--esri-el);
            border:1px solid var(--esri-line);box-shadow:0 1px 4px rgb(0 0 0 / 14%);
            padding:7px 9px 8px}
  .map-find.leaflet-control{position:static;z-index:auto;margin:6px 10px 0;clear:both}
  .mf-lab{display:block;font-size:10.5px;font-weight:700;letter-spacing:.9px;
          text-transform:uppercase;color:var(--esri-text);margin-bottom:4px}
  {{-- background was a fixed #fff paired with the dynamic
       --esri-text above it - exactly backwards for dark mode, where
       that text turns light and the field stays the one white
       surface on the page it now reads as invisible against. --}}
  #map-find-q{width:100%;height:26px;padding:0 7px;font-family:var(--f-body);font-size:12px;
              color:var(--esri-text);background:var(--esri-el);border:1px solid var(--esri-line)}
  #map-find-q:focus{outline:none;border-color:var(--esri-green)}
  .mf-hits{max-height:40vh;overflow-y:auto;margin-top:5px}
  .mf-hit{display:block;width:100%;text-align:left;border:0;background:none;cursor:pointer;
          padding:5px 6px;border-top:1px solid var(--esri-line);line-height:1.3}
  .mf-hit:first-child{border-top:0}
  .mf-hit:hover{background:var(--esri-tint)}
  .mf-hit b{display:block;font-size:11.5px;font-weight:700;color:var(--esri-text);
            overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mf-hit span{display:block;font-size:10.5px;font-weight:600;color:var(--tertiary);
               overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .mf-note{font-size:10.5px;font-weight:600;color:var(--tertiary);padding:5px 6px;margin:0}

  @media(max-width:699px){.map-tools{width:150px}.map-find{width:176px}}

  /* The map card carries the map and nothing else, so it gives up
     its own padding: the map runs to the card's outline, the way the
     reference's map widget does. The branch with no coordinates to
     draw keeps the padding, having words in it rather than a map. */
  .map-card{padding:0}
  .map-blank{padding:9px 12px}
  .map-btns .chart-expand{position:static;width:30px;height:30px;border:0;background:none;
                          color:var(--esri-text)}
  .map-btns .chart-expand svg{width:15px;height:15px}
  .map-btns .chart-expand:hover{background:var(--esri-tint);color:var(--esri-greenDark)}

  /* In the full view the map is already as big as it goes. */
  .chart-modal-body #cok-map{height:100%}
  .chart-modal-body .map-expand{display:none}

