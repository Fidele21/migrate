{{--
  How the One Stop Center's screens are drawn.

  The dashboard takes its whole skin from the executive dashboard - see
  dashboard/partials/ops-skin - because the two are read the same way and
  by some of the same people. This is the same decision carried across
  the Center's other five screens, which are registers rather than
  dashboards: they are worked in rather than glanced at, so they keep
  their own shape, and what they take from that skin is the typeface, the
  text colours and the white panel.

  THE TYPEFACE. Inter, as on the dashboard. The Center's screens kept the
  platform's Montserrat and Merriweather, so the face changed every time
  an officer moved along the tab strip - and the tab strip is on all six
  screens. One band of chrome rendering in two faces depending on which
  tab is lit reads as a broken page rather than as a choice.

  THE TEXT. Darker, and neutral. The platform's --tertiary is a brown,
  which it has to be: it is the brand's tan, deepened until it could
  carry text at all. On a register in Inter, beside grey rules and blue
  links, every caption and every second line in a cell came out brown,
  and that is the disorder a reader sees before they read a word of it.
  These are the dashboard's own three steps of near-black to grey.

  THE PANEL. White. section.dense carried no background, so a register
  sat directly on the page tint - and the table's own heading row is
  drawn in that same tint, so the heading did not separate from the
  ground behind it and the whole list read as one flat field. The panel
  is white with a hairline round it now, the way every panel on the
  dashboard is, and the heading row is a step down from the panel rather
  than the same colour as the page.

  THE TOPBAR. Green, and the signed-in name hidden - the same two rules
  dashboard/partials/ops-skin carries for the portal, copied rather than
  shared by include: that partial also sets this page's own height and
  overflow for its one-screen chart grid, which a register with an
  ordinary scrolling table and pagination at the foot of it must not
  inherit. The portal's own chrome still comes from ops-skin directly -
  this is only the two rules needed everywhere else, so the topbar reads
  the same office on every screen the Center opens.

  Included by every OSC screen except the dashboard, which has all of
  this from the shared skin already - and a second include would ask
  for the Inter stylesheet twice.
--}}
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  body{
    --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;

    /* Near-black for what is read, a step up for the body of it, and a
       readable grey for what supports it. The brand's tan stays on the
       screens it was drawn for. */
    --ink:#141916;
    --body-text:#3a423e;
    --tertiary:#5b645f;

    /* The ground, and the tint a heading row and a hovered row wear.
       Neutral rather than the platform's pale blue, so a white panel on
       it reads as white rather than as slightly warm. */
    --canvas:#eef0ee;
    --border:#d7ddd9;

    /* The portal's own green, carried here too so the topbar and the
       tab strip read as one office - see dashboard/partials/ops-skin,
       where these three are first defined. */
    --esri-green:#2E7D32; --esri-greenDark:#1B5E20; --esri-tint:#e7f1e8;

    /* Inter's text figures are proportional; a register is read down its
       columns, and without the tabular set a column of parcel numbers
       steps left and right by a pixel a row and stops being a column. */
    font-variant-numeric:tabular-nums;
  }

  /* Merriweather is a serif and sits lower in its line than Inter, so
     the body size that suited it reads large here. */
  body{font-size:14px;line-height:1.55;background:var(--canvas)}

  /* Same reason as dashboard/partials/ops-skin.blade.php: a value
     body declares for itself always beats one inherited from :root,
     so dark mode needs its own line here too rather than reaching
     this page through the base layout's override. --white is left
     alone - this skin never reassigns it, so a dark panel still
     comes from the layout's own :root[data-theme="dark"]. */
  :root[data-theme="dark"] body{
    --ink:#E8E8E8;
    --body-text:#C7C7C7;
    --tertiary:#D9B36C;
    --canvas:#14181D;
    --border:#333B44;
  }

  /* ---------- The topbar ----------
     White on green, as on the portal - see dashboard/partials/ops-skin,
     the Header section, which this copies rather than includes (that
     partial's own .content height/overflow is tuned for its one-screen
     chart grid and must not reach an ordinary scrolling register). The
     menu toggle stays, so the real sidebar is still one click away; the
     signed-in name is hidden, the same choice the portal already makes. */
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

  /* ---------- The panel ----------
     White, outlined, and no shadow: the ground is a clear step darker,
     so the edge is read as an edge without one. */
  section.dense,.osc-ops section.dense{background:var(--white);
      border:1px solid var(--border);box-shadow:none}

  /* The heading row, a step down from the panel it sits in rather than
     the same colour as the page outside it - and dark enough to read as
     a heading. */
  th{background:#e7ebe8;color:var(--ink);border-bottom:1px solid var(--border)}
  tbody tr:hover{background:#f3f6f4}

  /* The figures and the second lines in a cell. A table is read down its
     columns, so a cell's own second line is held to one line and cut
     rather than allowed to wrap and push every row below it out of
     step. */
  td{color:var(--body-text)}
  td small.osc-sub{overflow:hidden;text-overflow:ellipsis;white-space:nowrap;max-width:28ch}

  /* A parcel number is the thing every one of these screens is searched
     by, so it is never allowed to break across two lines. */
  .upi{white-space:nowrap}
</style>
