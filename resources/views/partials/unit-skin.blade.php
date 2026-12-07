{{--
  How a worked-in screen is drawn: one skin, wherever it is included.

  The dashboards take their whole skin from the executive dashboard - see
  dashboard/partials/ops-skin - because they are read the same way and by
  some of the same people. This is the same decision carried across the
  screens that are registers and forms rather than dashboards: they are
  worked in rather than glanced at, so they keep their own shape, and
  what they take from that skin is the typeface, the text colours, the
  white panel and the topbar.

  It began as the One Stop Center's own and is filed here rather than
  under osc/ because it is no longer: the appeal and letter screens wear
  it too, which is what "the same as the dashboard" means when it is
  asked of a screen that is not one. Include it from anywhere; include it
  once.

  THE TYPEFACE. Inter, as on the dashboard. These screens kept the
  platform's Montserrat and Merriweather, so the face changed every time
  an officer moved between them and a dashboard. One band of chrome
  rendering in two faces depending on which screen is open reads as a
  broken page rather than as a choice.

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

  THE TOPBAR. Green, and the signed-in name hidden - the same rules
  dashboard/partials/ops-skin carries, copied rather than shared by
  include: that partial also sets the page's own height and overflow for
  its one-screen chart grid, which a register with an ordinary scrolling
  table, or a form with a Submit at the foot of it, must not inherit. The
  dashboards' own chrome still comes from ops-skin directly - this is
  only the part every other screen needs, so the topbar reads as one
  platform wherever an officer is. The avatar stays: it is the way back
  to this account's own page, and only the name beside it goes.

  Included by every screen that wants it except the dashboards, which
  have all of this from ops-skin already - and a second include would
  ask for the Inter stylesheet twice.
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

    /* And the bar's own height, which the base layout puts at 64px and
       the dashboards at 48. The colour alone was not enough to make it
       one topbar: the contents below are sized the dashboard's way -
       16px title, 26px mark - so at 64px the same bar carried sixteen
       pixels of air the dashboard's does not, and the bar visibly
       changed height as an officer moved between the two.
       --topbar-h drives the sidebar's own offset and the backdrop's
       too, so setting it here keeps all three in step. What is NOT
       taken from ops-skin is its .content height and overflow: those
       size a one-screen chart grid, and a register with a long table,
       or a form with a Submit at the foot of it, must scroll the page
       rather than a box inside it. */
    --topbar-h:48px;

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
  /* The name goes; what is navigation stays.

     ops-skin hides My Box and Accounts along with the name, which is
     right on a dashboard - it carries its own Inbox button in the page
     and counts every reason something is waiting. A screen that is
     worked in carries no such button, and an officer halfway through a
     letter needs the way back to their own desk. So only the name is
     hidden here, for the clear header; the avatar beside it still opens
     the profile, and the badge on My Box still says what is waiting.

     Recoloured rather than left as they were: these are drawn in the
     platform's blue, which on the green bar is neither readable nor
     the same platform. White on green, with the badge keeping its own
     red so a count still reads as a count. */
  .tb-right .who{display:none}
  .tb-right .tb-btn{border-color:rgb(255 255 255 / 55%);color:#fff}
  .tb-right .tb-btn:hover{background:rgb(255 255 255 / 18%);
      border-color:#fff;color:#fff}
  .tb-right .tb-btn.tb-box{border-color:rgb(255 255 255 / 70%);color:#fff;font-weight:700}
  .tb-right .tb-btn.tb-box:hover,.tb-right .tb-btn.tb-box.on{background:#fff;color:var(--esri-greenDark)}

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
