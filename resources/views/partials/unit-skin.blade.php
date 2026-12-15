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

  NOT THE TOPBAR, and no longer the typeface or the palette. This file
  used to carry a copy of ops-skin's green header and a copy of its
  Inter-and-greys palette, because the base layout had neither. The
  layout has both now - one header, one face, one ground, on every page
  - so what is left here is this skin's own panels and tab strip, and
  the few names those are written against.

  Included by every screen that wants that chrome except the dashboards,
  which have it from ops-skin already.
--}}
<style>
  body{
    /* The green this skin's own tab strip and chips are drawn in, and
       the tint a chosen one wears. The rest of what stood here - Inter,
       the inks, the ground, the hairline, the body size, the tabular
       figures - is the platform's own now and is set once in
       layouts/app.blade.php. It was declared here because the layout
       said Merriweather on a pale blue ground; it no longer does. */
    --esri-green:var(--topbar-bg); --esri-greenDark:#1B5E20; --esri-tint:#e7f1e8;

    /* The two the skin's panels are written against, pointed at the
       platform's tokens so one ground and one hairline serve both. */
    --esri-el:var(--white); --esri-line:var(--border); --esri-text:var(--ink);
  }

  /* ---------- The topbar ----------
     Not here any more. This was a copy of ops-skin's copy of the
     white-on-green header, and the two had already drifted apart in
     what they hid. The header is in layouts/app.blade.php now, one of
     it, worn by every page - including this skin's two dozen - and the
     name that both copies went to the trouble of hiding is no longer
     in the bar at all. My Box's own brighter edge went into that one
     too, so these two last rules are gone with the rest - left here
     they would make this skin's My Box a shade different from every
     other page's, which is the whole thing being undone. See the
     Topbar section there. */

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
