{{--
  One typeface for the whole One Stop Center.

  The portal's dashboard wears Inter, because it took its skin from the
  executive dashboard and that page is almost entirely numbers: Inter was
  drawn for screen interfaces and its figures are all one width, which is
  what makes a column of them line up.

  The Center's other four screens kept the platform's own pair -
  Montserrat for headings, Merriweather for text - so the typeface
  changed every time an officer moved along the tab strip, and the tab
  strip is on all five of them. One band of chrome rendering in two
  faces depending on which tab is lit is the kind of thing that reads as
  a broken page rather than as a choice.

  So this sets the same two variables the dashboard's skin sets, and
  nothing else: no colours, no panel chrome, no layout. Those belong to
  the dashboard, which is read at a glance; the registers are worked in,
  and they keep the platform's own white-and-blue.

  Included by every OSC screen except the dashboard, which gets the
  whole skin - and therefore these two variables - from
  dashboard/partials/ops-skin. Included there as well and the Inter
  stylesheet would be requested twice.
--}}
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  body{
    --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;

    /* Inter's own text figures are proportional; a register is read down
       its columns, and without the tabular set a column of parcel
       numbers steps left and right by a pixel a row and stops reading as
       a column. */
    font-variant-numeric:tabular-nums;
  }

  /* Merriweather is a serif and sits lower in its line than Inter does,
     so the body size that was right for it reads slightly large here.
     A hair down, and the line height with it. */
  body{font-size:14px;line-height:1.55}
</style>
