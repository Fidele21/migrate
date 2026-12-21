<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
{{-- For the few things a script posts without a form of its own - the
     dashboard panels' own exports, which send up the rows the reader
     has narrowed to. Laravel refuses a POST without it. --}}
<meta name="csrf-token" content="{{ csrf_token() }}">
{{-- Set before the stylesheet below ever paints anything, so a saved
     dark preference never flashes light first on the next page this
     account opens - this is a fresh request every navigation, not a
     single-page app that could just leave the attribute as it was. --}}
<script>
(function(){
  try{
    var t=localStorage.getItem('theme');
    if(!t){t=matchMedia('(prefers-color-scheme: dark)').matches?'dark':'light';}
    document.documentElement.setAttribute('data-theme',t);
  }catch(e){}
})();
</script>
<title>@yield('title', 'Dashboard') &mdash; CoK Inspection Data Management System</title>
<link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='100' height='100' fill='%2334A8DB'/><text x='50' y='68' font-size='40' font-family='sans-serif' font-weight='800' fill='%23FFFFFF' text-anchor='middle'>CoK</text></svg>">
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
{{-- Inter, for every page.
     Montserrat and Merriweather were loaded here and three skins then
     replaced both with Inter for their own screens, so the platform
     read in a serif on fifteen pages and in Inter on thirty - the same
     table, the same figure, two typefaces depending which way in you
     came. Inter is the one that stayed: it was drawn for screen
     interfaces, its figures are tabular by design (a column of francs
     or parcel numbers lines up), and it carries every machine the unit
     uses. Loaded here rather than pushed per page, which asked for it
     three times on some screens and not at all on others. --}}
<link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800;900&display=swap" rel="stylesheet">
<style>
  /* ==========================================================
     City of Kigali design system
     Sky blue primary, yellow and green accents, a green header.
     Inter throughout. Square corners.
     ========================================================== */
  :root{
    --primary:#34A8DB;
    --primary-dark:#2980B9;
    --primary-hover:#248FC2;
    --secondary:#FFEB3B;
    --secondary-hover:#E5D22B;
    --success:#4CAF50;
    --success-hover:#388E3C;
    --warning:#F39C12;
    --danger:#E74C3C;
    /* Deepened from the original #CDB896 (same ~37° gold hue, same
       family the "tan labels" brand note above describes) - the old
       value read as 1.9:1 against white, well under the 4.5:1 WCAG
       floor for normal text, so every label/caption that used it as
       colour (not just a border or a tint) was close to unreadable.
       This shade clears 6:1 against both white and canvas. */
    /* Near-black for what is read, a step up for the body of it, and a
       readable grey for what supports it - the set the operations
       screens were already written in, now the platform's.

       It had been three sets: this one (#333 ink, #555 body, the
       brand's tan #7A5C2E for labels, on a pale blue #F7F9FB ground),
       the operations greys below on a neutral #eef0ee, and the
       inspector's dashboard on pure white with black ink. The same
       table was a different colour on each, and a reader moving
       between them read it as three systems.

       The tan goes with the rest. It was the brand's label colour and
       is still --muted below for the screens that name it, but a label
       cannot be warm on one page and grey on the next. */
    --tertiary:#5b645f;

    --ink:#141916;
    --body-text:#3a423e;
    --canvas:#eef0ee;
    --white:#FFFFFF;
    --border:#d7ddd9;
    --disabled:#9E9E9E;

    /* ----------------------------------------------------------
       The short names the inspection screens are written against.

       The inspection form, the inspection record and the inspector's
       dashboard were all styled against --blue, --gold, --red, --green,
       --muted, --line and --sh. Nothing defined them. On the inspection
       form that was fifty-six declarations referring to a palette that
       did not exist, and an undefined custom property is not ignored -
       it is invalid at computed-value time, so the declaration becomes
       "unset": inherited for colour, initial for background. So

           .step-bar{background:var(--blue);color:#fff}

       painted no background and kept the white text, and every section
       heading on the form was white letters on a white card. Defined
       here, once, rather than bridged per page.

       The values are the brand's, deepened where the brand tint cannot
       carry text. White on the brand sky blue #34A8DB is 2.70:1, far
       under the 4.5:1 WCAG floor; --blue below is the same hue taken
       dark enough to read, at 7.17:1 under white and 6.39:1 on the pale
       section band. tests/Browser/contrast.mjs has the numbers and will
       fail if any of this slips.
       ---------------------------------------------------------- */
    --blue:#0F5C8C;          /* white on it 7.17:1, on white 7.17:1 */
    --gold:#FFEB3B;          /* --blue on it 5.87:1 */
    --red:#C0362C;           /* on white 5.52:1 */
    --green:#00843D;         /* on white 4.81:1 */
    --muted:#5b645f;         /* = --tertiary, on white 6.04:1 */
    /* The same reasoning applied to the warning amber. --warning
       #F39C12 is 2.19:1 on white: fine as a border or a band, and
       unreadable as text - the registry's own stage counts were drawn
       in it, so the one number on the screen that says there is work
       waiting was the hardest thing on it to read. This is that hue
       taken dark enough: 4.92:1 on white, 4.66:1 on the canvas. */
    --amber:#8A6D00;         /* on white 4.92:1 */
    --line:#d7ddd9;          /* = --border; a rule, never text */
    --sh:0 2px 8px rgb(0 0 0 / 6%);

    /* One face, two names, because every screen is written against the
       pair: --f-head for a heading, a label, a figure; --f-body for
       what is read in sentences. They were Montserrat and Merriweather
       and the skins each swapped both for Inter, which is what is left
       standing. Keeping the two names means a screen that wants the
       distinction back has somewhere to put it. */
    --f-head:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;
    --f-body:'Inter','Segoe UI Variable','Segoe UI',Helvetica,Arial,sans-serif;

    /* ----------------------------------------------------------
       One type scale and one set of spacings.

       Every screen here was sized by hand - font-size:12.5px on this
       cell, 13.5px on that one, 11px on a label, inline on the element -
       so the same kind of thing was a different size on each page and
       nothing could be adjusted in one place. These are the sizes
       already in use, named: a screen picks the step that fits what it
       is showing rather than inventing a number.

       --fs-fig and --fs-head-fig are the two figure sizes: a tile's own
       number, and the one headline number a page is allowed.
       ---------------------------------------------------------- */
    --fs-micro:10.5px;   /* the uppercase label under a figure */
    --fs-cap:11.5px;     /* caption, meta line, table head */
    --fs-sm:12.5px;      /* a dense table cell */
    --fs-base:13.5px;    /* the body of a list or table */
    --fs-md:15px;        /* a form field, a paragraph */
    --fs-lg:17px;        /* a panel heading */
    --fs-fig:22px;       /* a figure */
    --fs-head-fig:30px;  /* the headline figure */

    /* Spacing. --pad is a panel's own padding, --gap the space between
       two of them; the -tight pair is for a screen that is read rather
       than filled in, where the roomier pair wastes a third of it. */
    --pad:18px;
    --pad-tight:14px;
    --gap:14px;
    --gap-tight:10px;

    --shadow:0.5084rem 1.1419rem 2.5rem 0 rgb(0 0 0 / 8%);
    --shadow-sm:0 2px 8px rgb(0 0 0 / 6%);

    --sidebar-w:262px;
    /* 48, not the 64 this header used to stand at. Three screens had
       already taken it down to 48 for themselves - sixteen pixels is a
       sixteenth of a map's height on a laptop, which is what bought it -
       and a bar that is 64 on one page and 48 on the next is not one
       bar. It drives the sidebar's offset and the backdrop's too, so
       all three move together. */
    --topbar-h:48px;

    /* The header's own green - white type on it, every page.
       ----------------------------------------------------------
       Its own name rather than one of the greens above because the
       skins each define their own (--esri-green on the portal pages,
       --head-green on the inspector's dashboard) and a header reading
       either would be a different green per skin, which is the drift
       this token exists to end. Nothing redefines this one. */
    --topbar-bg:#2E7D32;
  }

  /* Every screen in this system is built on the tokens above rather
     than a literal hex buried in its own markup - --canvas for the
     page, --white for a panel, --ink/--body-text for what is written
     on either, --border/--line for the rule between them. Because of
     that this one override carries dark mode across all of it: the
     screens never see a class named "dark," only the variables they
     already read changing underneath them. --primary and the status
     hues are left exactly as they stand - all of them were already
     deepened to read as text (see --blue, --green, --amber, --red
     above), and a colour that holds up on white generally holds up
     on near-black too; retuning each for a second background was a
     distinct piece of work this does not attempt. */
  :root[data-theme="dark"]{
    --ink:#E8E8E8;
    --body-text:#C7C7C7;
    --canvas:#14181D;
    --white:#1E242B;
    --border:#333B44;
    --line:#333B44;
    --disabled:#6B7278;
    --tertiary:#D9B36C;
    --muted:#D9B36C;
    --shadow:0.5084rem 1.1419rem 2.5rem 0 rgb(0 0 0 / 35%);
    --shadow-sm:0 2px 8px rgb(0 0 0 / 30%);
  }

  *{box-sizing:border-box;margin:0;padding:0}
  /* 14px, not 15: Merriweather is a serif and sits lower in its line,
     so the size that suited it reads large in Inter - which is why
     every skin that switched the face also took the size down. And
     tabular figures once, here, rather than remembered at each of the
     dozen places a figure is drawn: without them a column of numbers
     steps left and right by a pixel a row and stops reading as a
     column. */
  body{font-family:var(--f-body);font-size:14px;font-weight:400;line-height:1.55;
       color:var(--body-text);background:var(--canvas);
       font-variant-numeric:tabular-nums;-webkit-font-smoothing:antialiased}
  a{color:inherit}
  h1,h2,h3,h4,h5{font-family:var(--f-head);color:var(--ink)}

  /* ---------- Topbar ----------
     One header, on every page.
     ----------------------------------------------------------------
     White on green, the title and the subtitle on one line. It had been
     four headers: this one in white with the brand in blue, and three
     copies of the green one - ops-skin for the executive dashboard and
     the One Stop Center portal, unit-skin for the two dozen screens
     that include it, and the inspector's dashboard with its own green
     and its own sizes. Byte-for-byte copies drift, and these had: the
     same bar was 12px, 14px and 22px of padding, its title 14px, 16px
     and 17px, and its green two different greens.

     So it lives here, once, and the skins override nothing about it.
     A page that wants a different header now has to change the header
     every page wears, which is the point.

     The menu toggle stays on it, so the sidebar - and every other
     screen - is one click away. --topbar-h drives the sidebar's own
     offset, so the two stay in step. */
  .topbar{background:var(--topbar-bg);height:var(--topbar-h);padding:0 14px;display:flex;
          align-items:center;justify-content:space-between;gap:14px;position:sticky;top:0;
          z-index:200;box-shadow:none;border-bottom:0}
  .tb-left{display:flex;align-items:center;gap:16px}
  .brand{display:flex;align-items:center;gap:12px;text-decoration:none}
  .brand>div{display:flex;align-items:baseline;gap:10px;flex-wrap:wrap}
  .mark{width:26px;height:26px;background:rgb(255 255 255 / 20%);display:flex;
        align-items:center;justify-content:center;font-family:var(--f-head);font-weight:800;
        font-size:10px;color:var(--white);flex-shrink:0}
  .mark-img{width:28px;height:28px;object-fit:contain;flex-shrink:0;display:block}
  .brand h1{font-family:var(--f-head);font-size:16px;font-weight:700;color:#fff;
            letter-spacing:0;line-height:1.2}
  .brand p{font-family:var(--f-head);font-size:11.5px;color:rgb(255 255 255 / 88%);
           text-transform:uppercase;letter-spacing:.6px;font-weight:600}

  .menu-toggle{display:inline-flex;align-items:center;gap:10px;background:transparent;
    border:1px solid rgb(255 255 255 / 55%);color:#fff;padding:6px 10px;cursor:pointer;
    font-family:var(--f-head);font-size:12px;font-weight:600;letter-spacing:1px;
    text-transform:uppercase;transition:all .2s}
  .menu-toggle:hover{background:rgb(255 255 255 / 18%);color:#fff}
  .menu-toggle .lbl{display:none}
  .bars{display:flex;flex-direction:column;gap:3.5px;width:15px}
  .bars i{height:2px;background:#fff;transition:transform .22s,opacity .16s,background .2s}
  body.nav-open .bars i:nth-child(1){transform:translateY(5.5px) rotate(45deg)}
  body.nav-open .bars i:nth-child(2){opacity:0}
  body.nav-open .bars i:nth-child(3){transform:translateY(-5.5px) rotate(-45deg)}

  .tb-right{display:flex;align-items:center;gap:12px}
  .profile-menu{position:relative}
  .who-link{display:flex;align-items:center;gap:10px;background:none;border:none;padding:0;
    font:inherit;text-align:inherit;cursor:pointer}
  /* On the green bar, so the avatar is white-on-translucent rather
     than the platform's blue on a white disc, which on green read as
     neither readable nor the same platform. The pop-up it opens is a
     white panel, and .avatar-lg inside it is restyled back below. */
  .avatar{width:32px;height:32px;border-radius:50%;background:rgb(255 255 255 / 20%);
    flex-shrink:0;display:flex;align-items:center;justify-content:center;
    font-family:var(--f-head);font-size:12px;font-weight:700;color:#fff;
    border:1px solid rgb(255 255 255 / 45%);transition:background .2s}
  .who-link:hover .avatar{background:rgb(255 255 255 / 34%);color:#fff}
  .who-link:focus-visible{outline:2px solid var(--primary);outline-offset:2px}

  /* ---------- Profile pop-up ----------
     Name, post and email to identify the account, and the one action
     that belongs to the account rather than to any screen - signing
     out. Everything else this header offers (My Box, Accounts) stays
     a direct button; this is the one place reached by first opening
     a menu, because unlike those it is not something reached often. */
  .profile-pop{display:none;position:absolute;top:calc(100% + 10px);right:0;min-width:240px;
    background:var(--white);border:1px solid var(--border);box-shadow:var(--shadow);
    padding:16px;z-index:250}
  .profile-menu.open .profile-pop{display:block}
  .pp-id{display:flex;align-items:center;gap:12px;padding-bottom:14px;margin-bottom:14px;
    border-bottom:1px solid var(--border)}
  /* Inside the pop-up, which is a white panel: the brand colours
     again, not the header's white-on-translucent. */
  .avatar-lg{width:42px;height:42px;font-size:15px;background:var(--canvas);
    color:var(--primary);border-color:var(--border)}
  .pp-id-text{display:flex;flex-direction:column;gap:3px;min-width:0}
  /* The name, which is the link to the account page. Styled as the
     heading it replaced rather than as a link, with the underline kept
     for the hover - a pop-up of four lines does not need a blue one
     shouting among them. */
  .pp-id-text .pp-name{font-family:var(--f-head);font-size:14px;font-weight:700;
    color:var(--ink);text-decoration:none}
  .pp-id-text .pp-name:hover{color:var(--primary);text-decoration:underline}
  .pp-id-text .pp-name:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
  .pp-id-text span{font-family:var(--f-head);font-size:10.5px;color:var(--tertiary);
    text-transform:uppercase;letter-spacing:.6px;font-weight:600}
  .pp-id-text .pp-email{text-transform:none;letter-spacing:0;color:var(--body-text);
    font-weight:500;word-break:break-all}
  .pp-logout{width:100%;font-family:var(--f-head);font-size:12px;font-weight:700;
    letter-spacing:.8px;text-transform:uppercase;background:transparent;
    border:1px solid var(--danger);color:var(--danger);padding:9px 12px;cursor:pointer;
    transition:all .2s}
  .pp-logout:hover{background:var(--danger);color:var(--white)}

  .tb-btn{display:inline-flex;align-items:center;font-family:var(--f-head);font-size:11.5px;
          font-weight:600;letter-spacing:1px;text-transform:uppercase;
          border:1px solid rgb(255 255 255 / 55%);
          background:transparent;color:#fff;padding:7px 12px;cursor:pointer;
          text-decoration:none;white-space:nowrap;transition:all .2s}
  .tb-btn:hover{background:rgb(255 255 255 / 18%);border-color:#fff;color:#fff}

  /* Sun shows while dark is in force - tapping it is "go back to
     light" - and the two never both show at once. */
  .tb-theme{padding:9px 10px}
  .theme-icon{width:17px;height:17px}
  .theme-icon-sun{display:none}
  :root[data-theme="dark"] .theme-icon-sun{display:block}
  :root[data-theme="dark"] .theme-icon-moon{display:none}

  /* My Box is the one button on the bar that is somebody's own work
     waiting, so it stands a shade brighter than Accounts beside it -
     on green that is a solid white edge rather than the platform's
     blue, which this bar no longer carries. */
  .tb-btn.tb-box{border-color:#fff;font-weight:700}
  .tb-btn.tb-box:hover,.tb-btn.tb-box.on{background:#fff;color:var(--topbar-bg)}

  /* ---------- Sidebar ----------
     A flex column rather than one scrolling block: the nav list grows
     as long as the groups above add up to, and scrolls on its own
     inside sidebar-nav, while sidebar-footer stays pinned to the
     bottom of the viewport underneath it - a settings link an officer
     can always reach without scrolling past whichever group happens
     to be open. */
  .sidebar{width:var(--sidebar-w);background:var(--white);position:fixed;
           left:0;top:var(--topbar-h);bottom:0;z-index:210;
           display:flex;flex-direction:column;
           transform:translateX(-100%);transition:transform .3s cubic-bezier(.645,.045,.355,1)}
  body.nav-open .sidebar{transform:translateX(0);box-shadow:var(--shadow)}
  .sidebar-nav{flex:1 1 auto;overflow-y:auto;padding:6px 0 10px}
  .sidebar-footer{flex:0 0 auto;border-top:1px solid var(--border);padding:8px 10px;
    background:var(--white)}
  .sidebar-footer a{display:flex;align-items:center;gap:10px;padding:9px 10px;
    font-family:var(--f-head);font-size:13px;font-weight:600;color:var(--ink);
    text-decoration:none;border-radius:4px;transition:all .2s}
  .sidebar-footer a:hover{background:var(--canvas);color:var(--primary)}
  .sidebar-footer svg{width:18px;height:18px;flex-shrink:0}
  .nav-group{border-bottom:1px solid var(--border)}
  .nav-group:last-of-type{border-bottom:none}
  .nav-group>summary{list-style:none;cursor:pointer;padding:14px 20px;font-family:var(--f-head);
    font-size:11px;font-weight:600;letter-spacing:1px;text-transform:uppercase;color:var(--tertiary);
    display:flex;align-items:center;justify-content:space-between;user-select:none;transition:color .2s}
  .nav-group>summary::-webkit-details-marker{display:none}
  .nav-group>summary::after{content:'';width:6px;height:6px;border-right:1.5px solid currentColor;
    border-bottom:1.5px solid currentColor;transform:rotate(45deg);margin-bottom:2px;transition:transform .2s}
  .nav-group>summary:hover,.nav-group[open]>summary{color:var(--primary)}
  .nav-group[open]>summary::after{transform:rotate(-135deg);margin-bottom:-2px}
  .nav-body{padding-bottom:10px}
  .nav-group .nav-group{border-bottom:none}
  .nav-group .nav-group>summary{padding-left:32px}
  .nav-group .nav-group .nav-link{padding-left:32px}
  .nav-link{display:flex;align-items:center;gap:10px;padding:9px 20px;font-family:var(--f-head);
    font-size:13px;font-weight:500;color:var(--ink);text-decoration:none;
    border-left:3px solid transparent;transition:all .2s}
  .nav-link:hover{background:var(--canvas);color:var(--primary)}
  .nav-link.active{background:var(--canvas);color:var(--primary);font-weight:700;border-left-color:var(--primary)}
  .nav-link::before{content:'';width:0px;height:0px;background:var(--success);flex-shrink:0}
  .nav-link.planned{color:var(--disabled)}
  .nav-link.planned::before{background:var(--border)}
  .backdrop{display:none;position:fixed;inset:var(--topbar-h) 0 0 0;background:rgba(51,51,51,.4);z-index:205}
  body.nav-open .backdrop{display:block}

  /* ---------- Content ---------- */
  .content{padding:22px 26px 40px}
  .container{max-width:2400px;margin:0 auto}

  .crumb{font-family:var(--f-head);font-size:11px;font-weight:600;letter-spacing:1px;
         text-transform:uppercase;color:var(--tertiary);margin-bottom:6px}
  .page-head{display:flex;justify-content:space-between;align-items:flex-start;gap:18px;
             flex-wrap:wrap;margin-bottom:26px}
  .page-head h2{font-family:var(--f-head);font-size:28px;font-weight:700;color:var(--ink);
                line-height:1.25;margin-bottom:4px}
  .page-head p{font-size:15px;color:var(--body-text);max-width:660px}
  /* A head with no paragraph under it needs less room beneath it than
     one that explains the screen. */
  .page-head.ph-tight{margin-bottom:var(--gap)}
  .head-actions{display:flex;gap:10px;flex-wrap:wrap;align-items:flex-start}

  /* ---------- Buttons ---------- */
  .btn{font-family:var(--f-head);font-size:12px;font-weight:600;letter-spacing:1px;
       text-transform:uppercase;text-align:center;text-decoration:none;display:inline-flex;
       align-items:center;justify-content:center;gap:8px;cursor:pointer;border:0;
       padding:.75rem 1.4rem;transition:all .25s;white-space:nowrap}
  .btn:active{transform:translateY(1px)}
  .btn-primary{background:var(--primary);color:var(--white)}
  .btn-primary:hover{background:var(--primary-hover)}
  .btn-secondary{background:var(--secondary);color:var(--ink)}
  .btn-secondary:hover{background:var(--secondary-hover)}
  .btn-success{background:var(--success);color:var(--white)}
  .btn-success:hover{background:var(--success-hover)}
  .btn-ghost{background:transparent;color:var(--primary);border:1px solid var(--primary)}
  .btn-ghost:hover{background:var(--primary);color:var(--white)}
  .btn-sm{padding:.5rem .9rem;font-size:11px;letter-spacing:.6px}

  /* ==========================================================
     Filter bar — shared by every screen that filters
     ========================================================== */
  .fbar{background:var(--white);box-shadow:var(--shadow-sm);
        border-top:3px solid var(--primary);padding:14px 18px;margin-bottom:16px;
        display:flex;align-items:flex-end;gap:20px;flex-wrap:wrap}
  .fbar.fp-busy{opacity:.45;pointer-events:none;transition:opacity .15s}

  .fb-id{display:flex;flex-direction:column;min-width:170px;padding-bottom:2px}
  .fb-crumb{font-family:var(--f-head);font-size:9.5px;font-weight:600;letter-spacing:1.1px;
            text-transform:uppercase;color:var(--tertiary)}
  .fb-name{font-family:var(--f-head);font-size:18px;font-weight:700;color:var(--ink);
           line-height:1.2;letter-spacing:-.2px}
  .fb-scope{font-size:11.5px;color:var(--body-text);margin-top:2px}

  .fb-fields{display:flex;gap:12px;align-items:flex-end;flex-wrap:wrap;flex:1;
             justify-content:flex-end}
  .fb-group{display:flex;flex-direction:column;min-width:132px}
  .fb-group.fb-end{min-width:0}
  .fb-group label{font-family:var(--f-head);font-size:9px;font-weight:600;letter-spacing:.9px;
                  text-transform:uppercase;color:var(--tertiary);margin-bottom:5px;white-space:nowrap}
  .fb-group select{width:100%;padding:8px 11px;border:1px solid var(--border);
                   font-family:var(--f-body);font-size:13px;background:var(--white);
                   color:var(--ink);height:35px}
  .fb-group select:focus{outline:none;border-color:var(--primary)}
  .fb-group select:disabled{background:var(--canvas);color:var(--body-text)}

  .fb-reset{display:inline-flex;align-items:center;gap:7px;height:35px;padding:0 14px;
            border:1px solid var(--border);font-family:var(--f-head);font-size:10.5px;
            font-weight:600;letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);
            text-decoration:none;transition:all .2s;white-space:nowrap}
  .fb-reset:hover,.fb-reset.live{border-color:var(--primary);color:var(--primary)}
  .fb-reset i{display:inline-flex;align-items:center;justify-content:center;min-width:17px;
              height:17px;background:var(--primary);color:#fff;font-style:normal;
              font-size:10px;font-weight:700}
  .fb-actions{display:flex;gap:8px}
  .fb-actions .btn{height:35px;padding:0 15px;display:inline-flex;align-items:center}

  .date-field{position:relative}
  .date-btn{display:flex;align-items:center;justify-content:space-between;gap:9px;
            width:100%;min-width:158px;height:35px;padding:0 11px;border:1px solid var(--border);
            background:var(--white);font-family:var(--f-body);font-size:13px;color:var(--ink);
            cursor:pointer;text-align:left}
  .date-btn:hover{border-color:var(--primary)}
  .date-btn span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .date-btn i{font-style:normal;color:var(--tertiary);font-size:10px;flex-shrink:0}
  .date-pop{display:none;position:absolute;z-index:150;top:100%;right:0;width:290px;
            background:var(--white);border:1px solid var(--border);box-shadow:var(--shadow);
            margin-top:4px;max-height:380px;overflow-y:auto}
  .date-pop.on{display:block}
  .dp-group{font-family:var(--f-head);font-size:9px;font-weight:600;letter-spacing:1px;
            text-transform:uppercase;color:var(--tertiary);padding:10px 15px 4px}
  .dp-item{display:block;width:100%;text-align:left;padding:7px 15px;border:0;background:none;
           font-family:var(--f-body);font-size:13px;color:var(--ink);cursor:pointer}
  .dp-item:hover{background:var(--canvas)}
  .dp-item.on{background:var(--primary);color:#fff;font-weight:600}
  .dp-custom{border-top:1px solid var(--border);padding:6px 15px 15px}
  .dp-row{margin-bottom:9px}
  .dp-row label{display:block;font-family:var(--f-head);font-size:9px;font-weight:600;
                letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-bottom:4px}
  .dp-row input[type=date]{width:100%;padding:8px 10px;border:1px solid var(--border);
                           font-family:var(--f-body);font-size:13px;color:var(--ink)}
  .dp-row input[type=date]:focus{outline:none;border-color:var(--primary)}
  .dp-apply{width:100%}

  @media(max-width:900px){
    .fbar{flex-direction:column;align-items:stretch;gap:14px}
    .fb-fields{justify-content:stretch}
    .fb-group{flex:1;min-width:118px}
    .fb-group.fb-end{flex:0}
  }
  @media(max-width:560px){
    .fb-fields{display:grid;grid-template-columns:1fr 1fr;gap:10px}
    .fb-group{min-width:0}
    .fb-group.fb-end{grid-column:span 2}
    .fb-reset,.fb-actions .btn{width:100%;justify-content:center}
    .date-pop{right:auto;left:0;width:100%;min-width:250px}
    .fb-name{font-size:16px}
  }

  /* ==========================================================
     Maps — MapLibre on the activity dashboards, Leaflet elsewhere
     ========================================================== */
  .mk{width:16px;height:16px;border:2.5px solid #fff;cursor:pointer;
      box-shadow:0 1px 4px rgb(0 0 0 / 35%);transition:transform .15s}
  .mk:hover{transform:scale(1.15)}

  .maplibregl-popup-content{border-radius:0;padding:12px 14px;
                            font-family:var(--f-body);font-size:12.5px;
                            box-shadow:var(--shadow)}
  .maplibregl-popup-content b{font-family:var(--f-head);display:block;
                              font-size:13.5px;color:var(--ink);margin-bottom:2px}
  .maplibregl-popup-content a{color:var(--primary);font-weight:600}
  .maplibregl-ctrl-group{border-radius:0!important;box-shadow:var(--shadow-sm)!important}
  .maplibregl-ctrl-group button{border-radius:0!important}

  .leaflet-popup-content-wrapper{border-radius:0}
  .leaflet-popup-content{font-family:var(--f-body);font-size:12.5px}
  .leaflet-popup-content b{font-family:var(--f-head);display:block;font-size:13.5px;color:var(--ink)}

  /* ---------- Legacy filter panel, still used by older screens ---------- */
  .filters{background:var(--primary);padding:18px 20px;margin-bottom:22px;
           display:flex;gap:14px;align-items:flex-end;flex-wrap:wrap}
  .filters label{display:block;font-family:var(--f-head);font-size:11px;font-weight:600;
                 letter-spacing:.8px;text-transform:uppercase;color:rgba(255,255,255,.9);margin-bottom:6px}
  .filters .f{flex:1;min-width:140px}
  .filters select,.filters input{width:100%;padding:9px 11px;border:0;font-family:var(--f-body);
                 font-size:14px;background:var(--white);color:var(--ink)}
  .filters .acts{display:flex;gap:9px}

  /* ---------- Stats ---------- */
  .stats{display:grid;gap:16px;grid-template-columns:repeat(auto-fit,minmax(165px,1fr));margin-bottom:24px}
  .stat{background:var(--white);padding:20px 22px;box-shadow:var(--shadow-sm);
        border-top:3px solid var(--primary);transition:all .3s}
  .stat:hover{box-shadow:var(--shadow)}
  /* A tile that is a link keeps the tile's appearance exactly, so the row
     stays one row; only the cursor and the lift say it can be opened. */
  a.stat{display:block;text-decoration:none;color:inherit}
  a.stat:hover{transform:translateY(-2px);box-shadow:var(--shadow)}
  a.stat:focus-visible{outline:2px solid var(--primary);outline-offset:2px}
  .stat.g{border-top-color:var(--success)} .stat.r{border-top-color:var(--danger)}
  .stat.y{border-top-color:var(--secondary)} .stat.t{border-top-color:var(--tertiary)}
  .stat b{display:block;font-family:var(--f-head);font-size:30px;font-weight:800;
          color:var(--primary);line-height:1.1;letter-spacing:-.5px}
  .stat.g b{color:var(--success)} .stat.r b{color:var(--danger)}
  .stat.y b{color:#B8940F}       .stat.t b{color:#A08B68}
  .stat span{display:block;font-family:var(--f-head);font-size:11px;font-weight:600;
             letter-spacing:.8px;text-transform:uppercase;color:var(--tertiary);margin-top:5px}

  /* ---------- The registry pipeline ----------
     Five stages as one strip, shared by the Secretary's dashboard and
     the registry desk itself - see resources/views/secretary/partials/
     pipeline.blade.php. It lived in the registry's own style block,
     which is why the dashboard grew a different-looking set of tiles
     for the same five numbers. */
  .flow{display:flex;align-items:stretch;background:var(--white);
        box-shadow:var(--shadow-sm);overflow-x:auto;margin-bottom:var(--gap)}
  .flow-step{flex:1;min-width:118px;padding:var(--pad-tight);text-align:center;
             text-decoration:none;color:var(--tertiary);border-bottom:3px solid transparent;
             transition:background .15s}
  .flow-step:hover{background:var(--canvas)}
  .flow-step:focus-visible{outline:2px solid var(--primary);outline-offset:-2px}
  .flow-step b{display:block;font-family:var(--f-head);font-size:var(--fs-head-fig);
               font-weight:800;color:var(--ink);line-height:1.1}
  .flow-step span{display:block;font-family:var(--f-head);font-size:var(--fs-micro);
                  font-weight:600;letter-spacing:.4px;text-transform:uppercase;
                  margin-top:4px;line-height:1.3}
  /* The border keeps the brand amber - a 3px rule carries no text - and
     the count takes the readable one. See --amber in the palette. */
  .flow-step.due{border-bottom-color:var(--warning)}
  .flow-step.due b{color:var(--amber)}
  .flow-step.done{border-bottom-color:var(--success)}
  .flow-step.done b{color:var(--success)}
  /* The stage being read: filled, so there is no doubt which panel
     below belongs to which step. Overrides the two above. */
  .flow-step.on,.flow-step.on:hover{background:var(--blue);border-bottom-color:var(--blue)}
  .flow-step.on b,.flow-step.on span{color:#fff}
  .flow-arrow{display:flex;align-items:center;color:var(--border);
              font-size:var(--fs-fig);flex-shrink:0;padding:0 2px}
  @media(max-width:760px){.flow{flex-wrap:wrap}.flow-arrow{display:none}.flow-step{flex:1 1 45%}}

  /* ---------- Cards ---------- */
  section{background:var(--white);padding:26px 28px;margin-bottom:22px;box-shadow:var(--shadow-sm)}
  /* A panel on a screen that is read at a glance rather than filled in.
     The roomy default is right for a form and wastes a third of a
     dashboard, which is then scrolled to see figures that would all
     have fitted. .tbl-wrap's negative margin has to follow the padding
     it was cancelling, or a table inside a dense panel overhangs it. */
  section.dense{padding:var(--pad);margin-bottom:var(--gap)}
  /* A dense panel has no explaining paragraph under its heading, so the
     heading carries the gap the paragraph used to. */
  section.dense h3{font-size:var(--fs-lg);margin-bottom:var(--gap-tight)}
  section.dense .tbl-wrap{margin:0 calc(-1 * var(--pad));padding:0 var(--pad)}
  h3{font-family:var(--f-head);font-size:16px;font-weight:600;color:var(--ink);margin-bottom:4px}
  .desc{font-size:13.5px;color:var(--body-text);margin-bottom:20px}
  .grid2{display:grid;gap:22px;grid-template-columns:1fr 1fr}
  .grid2>section{margin-bottom:0}
  @media(max-width:920px){.grid2{grid-template-columns:1fr}}

  .chart-box{position:relative;height:260px}
  .chart-box.tall{height:320px}

  /* ---------- Bars ---------- */
  .row{display:grid;grid-template-columns:minmax(120px,210px) 1fr 56px;gap:13px;
       align-items:center;padding:9px 0}
  .row+.row{border-top:1px solid var(--border)}
  .row .nm{font-family:var(--f-head);font-size:13.5px;font-weight:600;color:var(--ink);
           overflow:hidden;text-overflow:ellipsis;white-space:nowrap}
  .row .nm small{display:block;font-family:var(--f-body);font-weight:400;
                 color:var(--body-text);font-size:11.5px}
  .track{background:var(--canvas);height:22px;overflow:hidden}
  .fill{height:100%;transition:width .6s cubic-bezier(.645,.045,.355,1)}
  .fill.good{background:var(--success)} .fill.fair{background:#8BC34A}
  .fill.weak{background:var(--warning)} .fill.poor{background:var(--danger)}
  .row .v{text-align:right;font-family:var(--f-head);font-weight:700;font-size:13.5px;
          color:var(--ink);font-variant-numeric:tabular-nums}

  /* ---------- Table ---------- */
  .tbl-wrap{overflow-x:auto;margin:0 -28px;padding:0 28px}
  table{width:100%;border-collapse:collapse;font-size:13.5px}
  th{text-align:left;padding:11px 12px;background:var(--canvas);font-family:var(--f-head);
     font-size:11px;font-weight:600;letter-spacing:.8px;text-transform:uppercase;
     color:var(--tertiary);border-bottom:2px solid var(--border);white-space:nowrap}
  td{padding:12px;border-bottom:1px solid var(--border);color:var(--body-text)}
  td strong{font-family:var(--f-head);color:var(--ink);font-weight:600}
  tbody tr:hover{background:var(--canvas)}
  /* A numeric column's heading lines up with its figures. th was left
     out, so every such column had its values right and its label left. */
  th.num{text-align:right}
  td.num{text-align:right;font-family:var(--f-head);font-weight:700;color:var(--ink);
         font-variant-numeric:tabular-nums;white-space:nowrap}

  .pill{display:inline-block;padding:3px 11px;font-family:var(--f-head);font-size:11px;
        font-weight:600;letter-spacing:.4px}
  .pill.good{background:#E8F5E9;color:#2E7D32} .pill.fair{background:#F1F8E9;color:#558B2F}
  .pill.weak{background:#FFF3E0;color:#E65100} .pill.poor{background:#FDECEA;color:#C62828}
  .pill.na{background:var(--canvas);color:var(--disabled)}

  .tb-counts{display:inline-flex;align-items:center;gap:3px;margin-left:7px}
  .tb-count{display:inline-flex;align-items:center;justify-content:center;min-width:18px;
            height:18px;padding:0 4px;background:var(--danger);color:#fff;
            font-style:normal;font-size:10.5px;font-weight:700;border-radius:9px}
  /* One colour per reason, so several at once read as several things
     rather than one number repeated - assigned work still open, a
     signature owed, a letter sent back. */
  .tb-count-assign{background:#1565C0}
  .tb-count-sign{background:#E65100}
  .tb-count-letter{background:#00695C}
  .tb-count-revise{background:var(--danger)}
  .tb-count-appeal{background:#6A1B9A}

  /* ---------- Callouts ---------- */
  .callout{background:#FDECEA;border-left:4px solid var(--danger);padding:20px 22px;margin-bottom:22px}
  .callout b{display:block;font-family:var(--f-head);font-size:11px;letter-spacing:1px;
             text-transform:uppercase;color:var(--danger);margin-bottom:8px;font-weight:600}
  .callout p{font-family:var(--f-head);font-size:16px;font-weight:600;color:var(--ink);line-height:1.45}
  .callout small{display:block;margin-top:8px;color:var(--body-text);font-size:13px;font-family:var(--f-body)}
  .note{background:#E8F4FA;border-left:4px solid var(--primary);padding:18px 22px;
        margin-bottom:22px;font-size:14px;line-height:1.65}
  .note strong{display:block;font-family:var(--f-head);color:var(--primary);margin-bottom:5px;font-weight:600}
  /* The same three tones .flash carries, so a note that is a warning
     looks like one on every screen rather than on whichever screen
     restyled .note for itself. */
  .note.warn{border-left-color:var(--warning);background:#FFF8E5;color:#6B4A00}
  .note.warn strong{color:var(--amber)}
  .note.bad{border-left-color:var(--danger);background:#FDECEA;color:#8B2A20}
  .note.bad strong{color:var(--red)}
  .note.ok{border-left-color:var(--success);background:#E9F5EE;color:#1F5C23}
  .note.ok strong{color:var(--green)}

  .split{display:grid;gap:18px;grid-template-columns:repeat(auto-fit,minmax(240px,1fr));margin-bottom:22px}
  .pcard{background:var(--white);padding:24px;text-align:center;box-shadow:var(--shadow-sm)}
  .pcard .big{font-family:var(--f-head);font-size:44px;font-weight:800;line-height:1;letter-spacing:-1px}
  .pcard .cap{font-family:var(--f-head);font-size:13px;color:var(--ink);font-weight:600;margin-top:8px}
  .pcard .exp{font-size:12.5px;color:var(--body-text);margin-top:9px;line-height:1.5}
  .pcard.a .big{color:var(--success)} .pcard.b .big{color:var(--danger)}

  .flash{padding:15px 18px;margin-bottom:18px;font-size:14px;line-height:1.65;
         border-left:4px solid var(--primary);background:#E8F4FA;max-width:900px}
  .flash strong{display:block;font-family:var(--f-head);font-size:11px;font-weight:600;
                letter-spacing:.9px;text-transform:uppercase;margin-bottom:5px;
                color:var(--primary)}
  .flash.warn{border-left-color:var(--warning);background:#FFF8E5;color:#6B4A00}
  .flash.warn strong{color:#8A6D00}
  .flash.ok{border-left-color:var(--success);background:#E9F5EE;color:#1F5C23}
  .flash.ok strong{color:#00612B}
  .flash.bad{border-left-color:var(--danger);background:#FDECEA;color:#8B2A20}
  .flash.bad strong{color:#C62828}

  .empty{text-align:center;padding:52px 20px;color:var(--body-text)}
  .empty b{display:block;font-family:var(--f-head);font-size:17px;color:var(--ink);
           margin-bottom:7px;font-weight:600}

  /* ---------- Forms ---------- */
  label,.cok-label{font-family:var(--f-head);font-size:12px;font-weight:600;letter-spacing:.5px;
                   display:block;color:var(--tertiary);text-transform:uppercase;margin-bottom:8px}
  input[type=text],input[type=email],input[type=date],input[type=password],input[type=number],
  select,textarea{font-family:var(--f-body);font-size:15px;padding:11px 13px;
    border:1px solid var(--border);background:var(--white);color:var(--ink);width:100%}
  input:focus,select:focus,textarea:focus{outline:none;border-color:var(--primary)}

  footer{text-align:center;color:var(--tertiary);font-family:var(--f-head);font-size:11.5px;
         letter-spacing:.5px;margin-top:36px;padding-top:22px;border-top:1px solid var(--border)}

  @media(max-width:860px){
    .sidebar{width:min(85vw,300px)}
    .content{padding:18px 15px 40px}
    .brand p{display:none}
    .page-head h2{font-size:22px}
    section{padding:20px 16px}
    .tbl-wrap{margin:0 -16px;padding:0 16px}
    .row{grid-template-columns:1fr 50px;grid-template-areas:"n v" "t t";gap:6px}
    .row .nm{grid-area:n} .row .v{grid-area:v} .track{grid-area:t;height:10px}
  }
</style>

@stack('styles')

</head>
<body>

@php
  $routeName = Route::currentRouteName();
  /* A planned type still carries its code as the 'code' route
     parameter of type.show; a live one now opens the dashboard route
     instead, carrying it as a ?type= query string. Either way, this
     is what lights up the matching sidebar link and opens the group
     it sits in - see partials/nav-type-group.blade.php. */
  $activeType = request()->route('code') ?? request()->query('type');
  /* The initials shown in the topbar's profile avatar - the first
     letter of the first two words of the account's name, so "Mukamana
     Alice" reads MA and a single-word name still reads as one letter
     rather than turning up blank. */
  $initials = collect(preg_split('/\s+/', trim(auth()->user()->name ?? '')))
      ->filter()
      ->take(2)
      ->map(fn ($w) => mb_strtoupper(mb_substr($w, 0, 1)))
      ->implode('');
@endphp

<header class="topbar">
  <div class="tb-left">
    <button class="menu-toggle" id="menu-toggle" aria-label="Toggle navigation" aria-expanded="false">
      <span class="bars"><i></i><i></i><i></i></span><span class="lbl">Menu</span>
    </button>
    <a href="{{ route('dashboard') }}" class="brand">
      {{-- The City's own mark where it is available, and the lettered square
           as a fallback, so an installation without the artwork still has a
           brand rather than a gap. --}}
      @if($cokLogo = \App\Services\Branding::url())
        <img src="{{ $cokLogo }}" alt="City of Kigali" class="mark-img">
      @else
        <div class="mark">CoK</div>
      @endif
      <div><h1>Inspection Data Management System</h1><p>City of Kigali</p></div>
    </a>
  </div>
  <div class="tb-right">
    @auth
      {{-- My profile: the avatar, and nothing beside it.
           ----------------------------------------------------------
           The name and post used to stand in the bar as well, and then
           again at the top of the pop-up the bar opens - the same two
           lines twice, two centimetres apart, and on the ops screens a
           third variant of them in white. The pop-up is where an
           account identifies itself; the bar only needs the way in.

           Clicking the avatar opens that pop-up rather than going
           straight to the account page, because signing out lives
           there too. The name inside it is the link to the page. --}}
      <div class="profile-menu" id="profile-menu">
        <button type="button" class="who-link" id="profile-toggle"
                aria-haspopup="true" aria-expanded="false"
                title="My profile" aria-label="My profile">
          <span class="avatar">{{ $initials }}</span>
        </button>
        <div class="profile-pop" id="profile-pop">
          <div class="pp-id">
            <span class="avatar avatar-lg">{{ $initials }}</span>
            <div class="pp-id-text">
              {{-- The name is the way to the account's own page. It had
                   been plain text, and this pop-up offered no way there
                   at all: the only route to /account was to already know
                   the address. --}}
              <a class="pp-name" href="{{ route('profile.edit') }}">{{ auth()->user()->name }}</a>
              {{-- The job post an officer actually holds, not the system role
                   that governs what they may do - the two often differ (an
                   Inspector's own post might read "Environmental Officer"),
                   and a name is introduced by who someone is at work, not by
                   the permission tier the platform happens to file them
                   under. Falls back to the role only where no position has
                   been set yet, so the line is never left blank. --}}
              <span>{{ auth()->user()->position ?: (auth()->user()->roles->pluck('name')->first() ?? 'User') }}</span>
              <span class="pp-email">{{ auth()->user()->email }}</span>
            </div>
          </div>
          <form method="post" action="{{ route('logout') }}">
            @csrf
            <button type="submit" class="pp-logout">Sign out</button>
          </form>
        </div>
      </div>
      @can('user.manage')
        <a href="{{ route('users.index') }}" class="tb-btn">Accounts</a>
      @endcan
      <a href="{{ route('mybox') }}" class="tb-btn tb-box {{ $routeName === 'mybox' ? 'on' : '' }}">
        My Box
        {{-- One badge per reason, every one of them read off the same
             summary the dashboard's Inbox button and My Box itself
             read - App\Services\Workload. They disagreed before: this
             counted reports owed a signature and nothing else, so a
             Director with a dozen letters to verify was told 20 here
             and 42 on the dashboard, and found thirty-three rows when
             they opened the page. A badge that disagrees with what it
             opens teaches the reader not to trust it.

             Still one pill per reason rather than one total. A number
             that says only "something is waiting" does not say whether
             it is worth opening; these say what, and together they add
             up to the dashboard's figure. --}}
        @if((($assignmentsDue ?? 0) + ($toReviewOrSign ?? 0) + ($lettersToWrite ?? 0) + ($lettersToRevise ?? 0) + ($appealsToRespond ?? 0)) > 0)
          <span class="tb-counts">
            @if(($assignmentsDue ?? 0) > 0)
              <i class="tb-count tb-count-assign" title="{{ $assignmentsDue }} {{ Str::plural('assignment', $assignmentsDue) }} not yet done">{{ $assignmentsDue }}</i>
            @endif
            @if(($toReviewOrSign ?? 0) > 0)
              <i class="tb-count tb-count-sign" title="{{ $toReviewOrSign }} {{ Str::plural('document', $toReviewOrSign) }} to review or sign">{{ $toReviewOrSign }}</i>
            @endif
            @if(($lettersToWrite ?? 0) > 0)
              <i class="tb-count tb-count-letter" title="{{ $lettersToWrite }} {{ Str::plural('report', $lettersToWrite) }} waiting on a letter you have to write">{{ $lettersToWrite }}</i>
            @endif
            @if(($lettersToRevise ?? 0) > 0)
              <i class="tb-count tb-count-revise" title="{{ $lettersToRevise }} {{ Str::plural('letter', $lettersToRevise) }} returned for revision">{{ $lettersToRevise }}</i>
            @endif
            @if(($appealsToRespond ?? 0) > 0)
              <i class="tb-count tb-count-appeal" title="{{ $appealsToRespond }} {{ Str::plural('appeal', $appealsToRespond) }} awaiting your response">{{ $appealsToRespond }}</i>
            @endif
          </span>
        @endif
      </a>
      {{-- Where "Sign out" used to sit as its own button - that
           action lives in the profile pop-up now, and this is a
           direct one again in its place: light and dark read every
           screen off the same tokens (see :root[data-theme="dark"]
           above), so one button here reaches the whole system. --}}
      <button type="button" class="tb-btn tb-theme js-theme-toggle" title="Switch theme" aria-label="Switch theme">
        <svg class="theme-icon theme-icon-sun" viewBox="0 0 24 24" fill="none" stroke="currentColor"
             stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <circle cx="12" cy="12" r="5"></circle>
          <line x1="12" y1="1" x2="12" y2="3"></line>
          <line x1="12" y1="21" x2="12" y2="23"></line>
          <line x1="4.22" y1="4.22" x2="5.64" y2="5.64"></line>
          <line x1="18.36" y1="18.36" x2="19.78" y2="19.78"></line>
          <line x1="1" y1="12" x2="3" y2="12"></line>
          <line x1="21" y1="12" x2="23" y2="12"></line>
          <line x1="4.22" y1="19.78" x2="5.64" y2="18.36"></line>
          <line x1="18.36" y1="5.64" x2="19.78" y2="4.22"></line>
        </svg>
        <svg class="theme-icon theme-icon-moon" viewBox="0 0 24 24" fill="none" stroke="currentColor"
             stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
          <path d="M21 12.79A9 9 0 1 1 11.21 3 7 7 0 0 0 21 12.79z"></path>
        </svg>
      </button>
    @endauth
  </div>
</header>

<nav class="sidebar" id="sidebar">
<div class="sidebar-nav">

  <details class="nav-group" {{ (in_array($routeName, ['dashboard','mybox','showcase','entity.search','inspection.drafts','archive.index','archive.case','profile.edit','secretary.desk','workplan'])
      || Str::startsWith($routeName, ['assignment.', 'appeal.'])) ? 'open' : '' }}>
    <summary>Overview</summary>
    <div class="nav-body">
      <a class="nav-link {{ $routeName === 'dashboard' ? 'active' : '' }}" href="{{ route('dashboard') }}">Dashboard</a>
      {{-- Search reaches the whole platform - cases, premises, letters
           and fines - so it belongs to the offices that work those, and
           entity.search is the permission that says which. The One Stop
           Center holds none of it: the portal is sealed off from the
           Unit's work by design, and a global search was the one door
           in it that had been left on the latch. Gated at the route as
           well, because hiding a link is not closing a door. --}}
      @can('entity.search')
        <a class="nav-link {{ $routeName === 'entity.search' ? 'active' : '' }}" href="{{ route('entity.search') }}">Search</a>
      @endcan
      {{-- The E-Archive and the inspection-type screens below both gate
           on inspection.view.own - see ArchiveController::index() and
           InspectionTypeController::show() - so an account without it
           was being offered a menu of links that answered 403. The
           Secretary is the one role that holds inspection.view.all
           without .own, so it was the one role for which most of this
           menu did nothing.

           Hidden rather than widened: whether a Secretary should read
           the inspection record is a question about authority, and the
           answer to it belongs in the role's permissions, not in a
           menu. --}}
      @can('inspection.view.own')
        <a class="nav-link {{ Str::startsWith($routeName, 'archive.') ? 'active' : '' }}" href="{{ route('archive.index') }}">E-Archive</a>
      @endcan
      @can('letter.reference')
        <a class="nav-link {{ $routeName === 'secretary.desk' ? 'active' : '' }}" href="{{ route('secretary.desk') }}">Registry</a>
      @endcan
      {{-- What is waiting on this account, queues first: both of
           these carry a count, and a count is only worth printing
           where a reader will see it before they go looking. --}}
      {{-- Desk reviews still waiting on a finding from this office: one
           sealed with no decision recorded, and a refused file the One
           Stop Center has since answered and needs a second reading of.
           Offered only where something is actually waiting - this is a
           queue, and an empty queue is not a menu entry worth a line.
           The count comes from the view composer, beside $leaveRequests.
           See App\Services\DeskReviewDecisions. --}}
      @if(($reviewsToDecide ?? 0) > 0)
        <a class="nav-link {{ str_starts_with($routeName ?? '', 'review.decide') || $routeName === 'review.decisions' ? 'active' : '' }}"
           href="{{ route('review.decisions') }}">
          To Decide ({{ $reviewsToDecide }})
        </a>
      @endif
      {{-- Off the Lord Mayor's and the Vice Mayor's own menu: the two
           city elected offices must match each other, not the Chief
           Inspector, who keeps this link. Both still hold fine.view -
           see User::isCityMayor(). --}}
      @if(auth()->user()->can('fine.view') && ! auth()->user()->isCityMayor())
        <a class="nav-link {{ str_starts_with($routeName, 'appeal.') ? 'active' : '' }}" href="{{ route('appeal.index') }}">Appeals</a>
      @endif
      {{-- A report over many premises for a period. Open to any officer who
           inspects: the rule about who may draw one up is about whose work it
           covers, not about rank, so it is enforced when one is created
           rather than by hiding the screen. --}}
      {{-- A report over many premises for a period, drawn up by an
           officer who inspected at least one of them. Gated on the same
           permission the E-Archive above uses, for the same reason: an
           account that does not read the inspection record has nothing
           to draw a combined report from, and was being offered a link
           to a screen that could only ever be empty for it. The One
           Stop Center and the Administrator both lose it by that rule,
           and neither has ever had a part in one. --}}
      {{-- Same trim as Appeals above, and for the same reason -
           see User::isCityMayor(). --}}
      @if(auth()->user()->can('inspection.view.own') && ! auth()->user()->isCityMayor())
        <a class="nav-link {{ Str::startsWith($routeName, 'combined.') ? 'active' : '' }}" href="{{ route('combined.index') }}">Combined Reports</a>
      @endif

      {{-- Who is doing what, and when. None of it is waiting on
           the reader, so it sits under the queues that are. --}}
      {{-- Shown only to an officer who can actually assign work
           (AssignmentController::MAY_ASSIGN_TO) - an Inspector never
           gives work out, only receives it, reaching their own plan
           from My Box instead; Secretary, Recovery Officer,
           Administrator and the oversight roles have no part in the
           assignment chain at all, and found only an empty list here.
           The office rather than the role, so that an Inspector
           covering for their Director gives out that work for the days
           of the handover - see User::holdsOffice(). --}}
      @if(auth()->user()->mayAssignWork())
        <a class="nav-link {{ str_starts_with($routeName, 'assignment.') ? 'active' : '' }}" href="{{ route('assignment.index') }}">Assign</a>
      @endif
      {{-- The plan the assignments add up to, read by period. Open to
           everyone with a part in field work, which is wider than who
           may assign it: the Mayors, the Vice Mayor and the DEA read it
           without ever giving work out, and an Inspector reads their own
           share of it. See User::workPlanScope(). --}}
      {{-- Same trim as Appeals above, and for the same reason -
           see User::isCityMayor(). --}}
      @if(auth()->user()->maySeeWorkPlan() && ! auth()->user()->isCityMayor())
        <a class="nav-link {{ $routeName === 'workplan' ? 'active' : '' }}" href="{{ route('workplan') }}">Work Plan</a>
      @endif
      {{-- Offered to whoever may request cover, to whoever is holding an
           office for somebody else, and to anyone with a request waiting -
           the last so an inspector asked to cover for their Director can
           find the request without the email. --}}
      @if(auth()->user()->mayDelegateOffice() || auth()->user()->isActing() || ($leaveRequests ?? 0) > 0)
        <a class="nav-link {{ str_starts_with($routeName ?? '', 'delegation.') ? 'active' : '' }}"
           href="{{ route('delegation.index') }}">
          Leave
          @if(($leaveRequests ?? 0) > 0) ({{ $leaveRequests }}) @endif
        </a>
      @endif
      <a class="nav-link {{ $routeName === 'profile.edit' ? 'active' : '' }}" href="{{ route('profile.edit') }}">My Account</a>

    </div>
  </details>

  {{-- The One Stop Center: the office that grants the permit, reading
       what the Inspection Unit made of the file afterwards. Its own
       group rather than links scattered through Overview, because for
       the Center's four offices this is the whole application - they
       hold no inspection, letter or fine permission at all, so every
       other group here is correctly empty for them. --}}
  {{-- Shown in full to everybody who holds the portal, which is the
       Center's four offices and the two inspector offices that read it
       alongside their own work.

       It was the Center's four alone for a release, on the reasoning
       that the portal's screens carry their own tab strip and a second
       copy of it here would be four links saying what one says. The
       Chief Inspector and the Senior Inspector had the cross-link under
       Enforcement and nothing else, and what that actually gave them
       was one way in and no sight of what was behind it. The office
       asked for the whole thing. The cross-link stays as well, because
       it is where those two are standing when the question comes up.

       Not offered in this form to the Lord Mayor or the Vice Mayor,
       who also hold osc.portal: both get one link instead, beside
       Inspection below, because neither loads a permit or answers for
       a refused file and so has no use for the other three tabs. See
       User::isCityMayor(). --}}
  @can('osc.portal')
    @unless(auth()->user()->isCityMayor())
    <details class="nav-group" {{ Str::startsWith($routeName, 'osc.') ? 'open' : '' }}>
      <summary>One Stop Center</summary>
      <div class="nav-body">
        <a class="nav-link {{ $routeName === 'osc.index' ? 'active' : '' }}" href="{{ route('osc.index') }}">OSC Portal</a>
        <a class="nav-link {{ Str::startsWith($routeName, 'osc.permit') ? 'active' : '' }}" href="{{ route('osc.permits') }}">Permits</a>
        <a class="nav-link {{ Str::startsWith($routeName, ['osc.reviews', 'osc.report', 'osc.action']) ? 'active' : '' }}" href="{{ route('osc.reviews') }}">Desk Reviews</a>
        <a class="nav-link {{ $routeName === 'osc.issues' ? 'active' : '' }}" href="{{ route('osc.issues') }}">UPIs with Issues</a>
        {{-- The parcel page has no menu entry of its own: it is only
             ever reached by searching a UPI, which every screen above
             carries at the top. --}}
      </div>
    </details>
    @endunless
  @endcan

  {{-- Enforcement is its own work, not an overview of anything: money owed,
       the register it was loaded from, and the premises ordered demolished.
       Grouped so an officer collecting fines is not hunting through the
       dashboard's menu for them.

       Not offered to the Lord Mayor or the Vice Mayor: both hold
       fine.view only for the Fines/To Remove screens this group is
       otherwise built from, never fine.confirm or document.draft, and
       read what they need of it instead from the Fine Recovery link
       beside Inspection below. See User::isCityMayor(). --}}
  @if((auth()->user()->can('fine.view') || auth()->user()->can('fine.confirm') || auth()->user()->can('document.draft'))
      && ! auth()->user()->isCityMayor())
    <details class="nav-group" {{ Str::startsWith($routeName, 'fine.') || Str::startsWith($routeName, 'letter.') ? 'open' : '' }}>
      <summary>Enforcement</summary>
      <div class="nav-body">
        {{-- Which letters the unit can write, by inspection type. An
             officer about to draft one needs to know before starting, and
             the unit needs to see what wording it still owes. --}}
        @can('document.draft')
          <a class="nav-link {{ $routeName === 'letter.templates' ? 'active' : '' }}" href="{{ route('letter.templates') }}">Letter Templates</a>
        @endcan
        @can('fine.view')
          <a class="nav-link {{ Str::startsWith($routeName, 'fine.') && ! Str::startsWith($routeName, 'fine.import.') ? 'active' : '' }}" href="{{ route('fine.index') }}">Fines</a>
        @endcan
        {{-- Loading the paper register is confirming fines, so it sits behind
             the same permission the Secretary and Senior Inspector already
             hold for confirming them. --}}
        @can('fine.confirm')
          <a class="nav-link {{ Str::startsWith($routeName, 'fine.import.') && $routeName !== 'fine.import.removals' ? 'active' : '' }}" href="{{ route('fine.import.index') }}">Load Fines</a>
        @endcan
        @can('fine.view')
          <a class="nav-link {{ $routeName === 'fine.import.removals' ? 'active' : '' }}" href="{{ route('fine.import.removals') }}">To Remove</a>
        @endcan

        {{-- What premises owners have said back about an inspection -
             the Premises Owner Portal's own side of the building. See
             OwnerInvitationController.

             Under Enforcement rather than under Inspection, because an
             owner's response is answered from the same desk as the
             letter and the fine it arrived alongside: the officer
             reading "we replaced the tank, here is the receipt" is
             deciding what happens to an improvement notice.

             Offered to anybody who may read an inspection at all, which
             is wider than the three offices that may issue an
             invitation. The inspector who conducted the visit reads and
             decides the responses to it - they are the person who can
             say whether the photograph shows the wall that was cracked -
             so a link gated on owner.invite would hide the queue from
             the officers who work it. The controller narrows the list
             itself by district the ordinary way. --}}
        @if(auth()->user()->can('inspection.view.own')
            || auth()->user()->can('inspection.view.district')
            || auth()->user()->can('inspection.view.all'))
          <a class="nav-link {{ Str::startsWith($routeName, 'owner.') ? 'active' : '' }}"
             href="{{ route('owner.invitations') }}">Owner Responses</a>
        @endif

        {{-- Across to the One Stop Center's portal, for the two offices
             that hold it alongside their own work - the Chief Inspector
             and the Senior Inspector. One link and not a group: the
             portal's screens carry their own tab strip, so this is the
             way in and the Center's own four tabs do the rest.

             It sits under Enforcement because that is where these two
             offices already are when the question comes up: a fine, a
             letter, and the permit the Center granted that the file was
             supposed to answer to. --}}
        @can('osc.portal')
          <a class="nav-link {{ Str::startsWith($routeName, 'osc.') ? 'active' : '' }}" href="{{ route('osc.index') }}">One Stop Center &rarr;</a>
        @endcan
      </div>
    </details>
  @endif

  {{-- Fire Prevention, Building Inspection, Hygiene Inspection and
       Roads & Utilities nested under one "Inspection" button, rather
       than four separate top-level groups taking up the sidebar.
       Enforcement (below) was never one of the four and keeps its own
       entry.

       Roads & Utilities had been skipped here entirely - "not offered
       for now" - but folding it in under its own still-collapsed
       sub-group costs nothing: its planned types render exactly like
       the other planned types elsewhere in this menu rather than
       opening anything that isn't ready. The Road Register among them
       is built and open - it carries 'screen' in config, so its link
       goes to the register itself. --}}
  @can('inspection.view.own')
    @php
      $inspectionKeys = ['fire', 'building', 'environment', 'road'];

      /* Whether a type standing on a screen of its own is the screen in
         view. The road register is recorded rather than scored, so it
         is not a live type and no ?type= names it - the route decides
         which link is lit and which group opens. */
      $onScreen = fn (array $t) => isset($t['screen'])
          && Str::startsWith((string) $routeName, Str::before($t['screen'], '.') . '.');

      $inspectionOpen = collect($inspectionKeys)->contains(
          fn ($key) => array_key_exists($activeType ?? '', config("inspection_types.groups.$key.types", []))
              || collect(config("inspection_types.groups.$key.types", []))->contains($onScreen)
      );
    @endphp
    <details class="nav-group" {{ $inspectionOpen ? 'open' : '' }}>
      <summary>Inspection</summary>
      <div class="nav-body">
        @foreach($inspectionKeys as $key)
          @include('partials.nav-type-group', [
              'group'    => config("inspection_types.groups.$key"),
              'onScreen' => $onScreen,
          ])
        @endforeach
      </div>
    </details>

    {{-- config('inspection_types.groups') carries one group beyond the
         four folded in above: 'enforcement', a single placeholder type
         (Fines, live => false) that has never had a working screen
         behind it. Rendering it used to put a second "Enforcement" in
         this menu, lookalike but unrelated to the real one below (gated
         on fine.view/fine.confirm/document.draft) - confusing on any
         account that holds inspection.view.own but not that group,
         since removing the real one for the Lord Mayor and the Vice
         Mayor still left this one standing with the same name. Left
         out entirely rather than folded in, since it is not inspection
         work and has nothing live to show. --}}
  @endcan

  {{-- The Lord Mayor and the Vice Mayor read the Center's portal and
       the recovery desk beside the inspection record, each as a single
       entry point rather than the groups those screens otherwise live
       under: neither office loads a permit, answers for a refused
       file, or confirms a payment, so there is nothing behind either
       link but a read. One group, not two - a divider after each
       single-link section read as two fragments of the same thing
       rather than one. Fine Recovery opens the Blade desk, not the
       Vue pilot - see User::isCityMayor(),
       DashboardController::recoveryDesk(). --}}
  @if(auth()->user()->isCityMayor() && (auth()->user()->can('osc.portal') || auth()->user()->can('fine.view')))
    <details class="nav-group" open>
      <summary>City Oversight</summary>
      <div class="nav-body">
        @can('osc.portal')
          <a class="nav-link {{ Str::startsWith($routeName, 'osc.') ? 'active' : '' }}" href="{{ route('osc.index') }}">OSC Portal</a>
        @endcan
        @can('fine.view')
          <a class="nav-link {{ $routeName === 'recovery.desk' ? 'active' : '' }}" href="{{ route('recovery.desk') }}">Fine Recovery</a>
        @endcan
      </div>
    </details>
  @endif

</div>
{{-- Pinned under the scrolling list above rather than inside it, so
     it stays reachable whatever group happens to be open and however
     long the list under it grows. Settings is this account's own
     page - the same one "My Account" in Overview opens - offered a
     second time here because an officer three groups deep should not
     have to scroll back up to find it. --}}
<div class="sidebar-footer">
  <a href="{{ route('profile.edit') }}">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"
         stroke-linecap="round" stroke-linejoin="round">
      <circle cx="12" cy="12" r="3"></circle>
      <path d="M19.4 15a1.65 1.65 0 0 0 .33 1.82l.06.06a2 2 0 1 1-2.83 2.83l-.06-.06a1.65 1.65 0 0 0-1.82-.33 1.65 1.65 0 0 0-1 1.51V21a2 2 0 0 1-4 0v-.09A1.65 1.65 0 0 0 9 19.4a1.65 1.65 0 0 0-1.82.33l-.06.06a2 2 0 1 1-2.83-2.83l.06-.06a1.65 1.65 0 0 0 .33-1.82 1.65 1.65 0 0 0-1.51-1H3a2 2 0 0 1 0-4h.09A1.65 1.65 0 0 0 4.6 9a1.65 1.65 0 0 0-.33-1.82l-.06-.06a2 2 0 1 1 2.83-2.83l.06.06a1.65 1.65 0 0 0 1.82.33H9a1.65 1.65 0 0 0 1-1.51V3a2 2 0 0 1 4 0v.09a1.65 1.65 0 0 0 1 1.51 1.65 1.65 0 0 0 1.82-.33l.06-.06a2 2 0 1 1 2.83 2.83l-.06.06a1.65 1.65 0 0 0-.33 1.82V9a1.65 1.65 0 0 0 1.51 1H21a2 2 0 0 1 0 4h-.09a1.65 1.65 0 0 0-1.51 1z"></path>
    </svg>
    Settings
  </a>
</div>

</nav>

<div class="backdrop" id="backdrop"></div>

<main class="content"><div class="container">

  {{-- Covering for an absent officer.
       On every page rather than on the Leave screen alone, and not
       dismissible. An officer carrying somebody else's authority is
       signing and approving in that office's name, and has to know it
       without having gone looking - a borrowed signature given in the
       belief it was one's own is the failure this exists to prevent.
       See User::actingDelegation(). --}}
  @if(auth()->check() && ($actingAs = auth()->user()->actingDelegation()))
    <div class="flash warn">
      <strong>Acting {{ $actingAs->office }}</strong>
      For {{ $actingAs->delegator?->name ?? 'a colleague' }} until
      {{ $actingAs->ends_on->format('j M Y') }}.
      <a href="{{ route('delegation.index') }}">Leave</a>
    </div>
  @endif

  @if(session('warning'))
    <div class="flash warn">
      <strong>Already recorded</strong>
      {{ session('warning') }}
    </div>
  @endif

  @if(session('status'))
    <div class="flash ok"><strong>Done</strong>{{ session('status') }}</div>
  @endif

  @if(session('error'))
    <div class="flash bad"><strong>Could not proceed</strong>{{ session('error') }}</div>
  @endif

  @yield('content')
</div></main>

{{-- Libraries load at the end of the body so the page renders first.
     Chart.js must not be deferred: the chart code in each view is inline
     and would otherwise run before the library exists. --}}
<script src="https://cdnjs.cloudflare.com/ajax/libs/Chart.js/4.4.1/chart.umd.min.js"></script>

{{-- Leaflet: the Overview and any flat map still use it. --}}
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css">
<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js"></script>

{{-- MapLibre: the activity dashboards, where the map can be tilted into
     3D. Heavier than Leaflet, so it loads last and only matters on the
     pages that use it. --}}
<link rel="stylesheet" href="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.css">
<script src="https://unpkg.com/maplibre-gl@4.7.1/dist/maplibre-gl.js"></script>

{{-- The administrative structure, used by every cascading location selector --}}
<script>window.KIGALI = @json(config('kigali'));</script>

<script>
/* ---------- Navigation ---------- */
(function(){
  var t=document.getElementById('menu-toggle'), b=document.getElementById('backdrop');
  if (!t || !b) return;
  function set(o){document.body.classList.toggle('nav-open',o);t.setAttribute('aria-expanded',o);}
  t.addEventListener('click',function(){set(!document.body.classList.contains('nav-open'));});
  b.addEventListener('click',function(){set(false);});
  document.addEventListener('keydown',function(e){if(e.key==='Escape')set(false);});
})();

/* ---------- Theme ----------
   A class rather than an id: the executive dashboard draws its own
   copy of this button in its own toolbar (see ops-stats-toggle's old
   spot in dashboard/executive.blade.php), and two elements cannot
   share one id. Either one flips the same attribute, so they can
   never show two different answers to "which theme is this." */
(function(){
  var btns=document.querySelectorAll('.js-theme-toggle');
  if (!btns.length) return;

  /* A chart's canvas text is set once, from Chart.defaults.color, at
     the moment Chart.js builds it - toggling the attribute here does
     not reach a chart already on the page, which is how a chart
     built under one theme was left showing that theme's text colour
     under the other: correct on the load it was drawn for, inverted
     on whichever theme a reader switched to afterwards without
     reloading. Every chart on these screens leaves options.color
     unset, relying entirely on Chart.defaults.color for its text -
     see dashboard/partials/chart-base.blade.php and this file's own
     Chart.defaults block - so setting it directly on each live
     instance overrides that stale default without having to know
     which chart carries a legend, which carries axes, or which
     variable name the page it is on happens to read. */
  function recolorCharts(){
    if (!window.Chart) return;

    var body = document.body;
    var text = getComputedStyle(body).getPropertyValue('--esri-text').trim()
            || getComputedStyle(body).getPropertyValue('--body-text').trim()
            || '#555555';

    Chart.defaults.color = text;

    Object.values(Chart.instances || {}).forEach(function (chart) {
      chart.options.color = text;
      chart.update('none');
    });
  }

  function toggle(){
    var html=document.documentElement;
    var next=html.getAttribute('data-theme')==='dark'?'light':'dark';
    html.setAttribute('data-theme',next);
    try{localStorage.setItem('theme',next);}catch(e){}
    recolorCharts();
  }
  btns.forEach(function(btn){btn.addEventListener('click',toggle);});
})();

/* ---------- Profile pop-up ---------- */
(function(){
  var toggle=document.getElementById('profile-toggle'), menu=document.getElementById('profile-menu');
  if (!toggle || !menu) return;
  function set(o){menu.classList.toggle('open',o);toggle.setAttribute('aria-expanded',o);}
  toggle.addEventListener('click',function(e){e.stopPropagation();set(!menu.classList.contains('open'));});
  document.addEventListener('click',function(e){if (!menu.contains(e.target)) set(false);});
  document.addEventListener('keydown',function(e){if(e.key==='Escape')set(false);});
})();

/* ---------- Chart defaults ---------- */
window.CoK = { primary:'#34A8DB', primaryDark:'#2980B9', secondary:'#FFEB3B',
               success:'#4CAF50', warning:'#F39C12', danger:'#E74C3C',
               tertiary:'#CDB896', grid:'#E0E0E0',
               blue:'#34A8DB', green:'#4CAF50', gold:'#F39C12', red:'#E74C3C', teal:'#2980B9' };

/* ---------- Map basemaps ----------
   Esri's public "World" tile services, not CARTO's - CARTO now requires
   a registered key and stamps an "API KEY REQUIRED" watermark over
   unauthenticated tiles. Esri's need no key at all. Gray matches the
   muted look this app used CARTO for; Streets and Satellite give a
   switchable view CARTO never offered here. Shared by every Leaflet
   map in the app so each one only has to call it, not rebuild it. */
if (window.L) {
  window.CoK.addBasemaps = function (map, defaultLayer) {
    var ESRI = 'https://server.arcgisonline.com/ArcGIS/rest/services/';
    var ATTR = 'Tiles &copy; Esri';

    /* The gray and satellite base layers carry no place names of their
       own - each is paired with Esri's matching reference overlay so a
       premises marker still lands somewhere recognisable. */
    var gray = L.layerGroup([
      L.tileLayer(ESRI + 'Canvas/World_Light_Gray_Base/MapServer/tile/{z}/{y}/{x}',
        { maxZoom: 16, attribution: ATTR }),
      L.tileLayer(ESRI + 'Canvas/World_Light_Gray_Reference/MapServer/tile/{z}/{y}/{x}',
        { maxZoom: 16, attribution: ATTR }),
    ]);

    var streets = L.tileLayer(ESRI + 'World_Street_Map/MapServer/tile/{z}/{y}/{x}',
      { maxZoom: 19, attribution: ATTR });

    var satellite = L.layerGroup([
      L.tileLayer(ESRI + 'World_Imagery/MapServer/tile/{z}/{y}/{x}',
        { maxZoom: 19, attribution: ATTR }),
      L.tileLayer(ESRI + 'Reference/World_Boundaries_and_Places/MapServer/tile/{z}/{y}/{x}',
        { maxZoom: 19, attribution: ATTR }),
    ]);

    var layers = { Gray: gray, Streets: streets, Satellite: satellite };
    (layers[defaultLayer] || gray).addTo(map);
    L.control.layers(layers, null, { position: 'topright' }).addTo(map);

    return layers;
  };
}

if (window.Chart) {
  Chart.defaults.font.family = "'Montserrat', sans-serif";
  Chart.defaults.font.size = 11.5;
  /* Read live rather than fixed, for the same reason
     dashboard/partials/chart-base.blade.php now does: a chart's
     canvas text is set once, at the moment Chart.js builds it, and
     never answers to --body-text turning light under dark mode the
     way every other piece of text on the page already does. */
  Chart.defaults.color = getComputedStyle(document.body)
    .getPropertyValue('--body-text').trim() || '#555555';
  Chart.defaults.plugins.legend.labels.boxWidth = 10;
  Chart.defaults.plugins.legend.labels.boxHeight = 10;
  Chart.defaults.plugins.legend.labels.usePointStyle = true;
  Chart.defaults.plugins.legend.labels.padding = 15;
  Chart.defaults.plugins.tooltip.backgroundColor = '#333333';
  Chart.defaults.plugins.tooltip.padding = 11;
  Chart.defaults.plugins.tooltip.cornerRadius = 0;
  Chart.defaults.plugins.tooltip.titleFont = {family:"'Montserrat', sans-serif", weight:'700'};
}

/* ==========================================================
   Filter bar — shared by every screen that filters.

   Each part is guarded and wrapped separately: a control that is absent
   on one screen must not stop the others from binding. That fault cost
   an evening once — the date button silently never attached because a
   selector above it was missing.
   ========================================================== */
(function () {
  var panel = document.getElementById('fpanel');
  if (!panel) return;

  function apply() {
    panel.classList.add('fp-busy');
    panel.submit();
  }

  /* ---- Cascading district, sector, cell ---- */
  try {
    var dEl = document.getElementById('district');
    var sEl = document.getElementById('sector');
    var cEl = document.getElementById('cell');

    if (dEl && sEl && cEl && window.KIGALI) {
      var savedSector = panel.dataset.sector || '';
      var savedCell   = panel.dataset.cell || '';

      var key = function () {
        var opt = dEl.options[dEl.selectedIndex];
        return dEl.value || (opt ? opt.textContent.trim() : '');
      };

      var fill = function (select, values, selected, placeholder) {
        select.innerHTML = '<option value="">' + placeholder + '</option>';
        values.forEach(function (v) {
          var o = document.createElement('option');
          o.value = v; o.textContent = v;
          if (v === selected) o.selected = true;
          select.appendChild(o);
        });
        select.disabled = values.length === 0;
      };

      var onSector = function (keep) {
        var cells = (KIGALI[key()] && KIGALI[key()][sEl.value]) || [];
        fill(cEl, cells, keep ? savedCell : '', 'All cells');
      };

      var onDistrict = function (keep) {
        var sectors = KIGALI[key()] ? Object.keys(KIGALI[key()]) : [];
        fill(sEl, sectors, keep ? savedSector : '', 'All sectors');
        onSector(keep);
      };

      onDistrict(true);

      dEl.addEventListener('change', function () { onDistrict(false); apply(); });
      sEl.addEventListener('change', function () { onSector(false); apply(); });
      cEl.addEventListener('change', apply);
    }
  } catch (e) { console.warn('location selectors:', e); }

  /* ---- Period ---- */
  try {
    var btn    = document.getElementById('date-btn');
    var pop    = document.getElementById('date-pop');
    var period = document.getElementById('period');
    var fromEl = document.getElementById('from');
    var toEl   = document.getElementById('to');

    if (btn && pop) {
      btn.addEventListener('click', function (e) {
        e.stopPropagation();
        btn.setAttribute('aria-expanded', pop.classList.toggle('on'));
      });

      pop.addEventListener('click', function (e) { e.stopPropagation(); });

      /* The browser's date picker is drawn outside the popover, so a
         click in it would otherwise close the panel before a date could
         be chosen. */
      pop.querySelectorAll('input[type=date]').forEach(function (el) {
        ['click', 'mousedown', 'focus'].forEach(function (ev) {
          el.addEventListener(ev, function (e) { e.stopPropagation(); });
        });
      });

      document.addEventListener('click', function () { pop.classList.remove('on'); });
      document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') pop.classList.remove('on');
      });

      /* Choosing a preset clears any typed dates, so the heading and the
         figures cannot disagree about which window is in force. */
      pop.querySelectorAll('.dp-item').forEach(function (item) {
        item.addEventListener('click', function () {
          if (period) period.value = item.dataset.period;
          if (fromEl) fromEl.value = '';
          if (toEl) toEl.value = '';
          apply();
        });
      });

      var applyBtn = document.getElementById('date-apply');
      if (applyBtn) {
        applyBtn.addEventListener('click', function () {
          if (!fromEl.value && !toEl.value) { pop.classList.remove('on'); return; }
          if (period) period.value = 'custom';
          apply();
        });
      }
    }
  } catch (e) { console.warn('period control:', e); }

  /* ---- Anything else on the bar ---- */
  try {
    var handled = ['district', 'sector', 'cell', 'period', 'from', 'to'];

    panel.querySelectorAll('select').forEach(function (el) {
      if (handled.indexOf(el.id) !== -1) return;
      el.addEventListener('change', apply);
    });

    panel.querySelectorAll('input[type=text], input[type=search]').forEach(function (el) {
      if (el.closest('.date-pop')) return;
      var was = el.value;
      el.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); apply(); }
      });
      el.addEventListener('blur', function () {
        if (el.value.trim() !== was.trim()) apply();
      });
    });

    /* A screen with the date-button/popover above gets its from/to
       submit from that block instead - this only picks up a screen
       that put plain date inputs directly on the bar, which otherwise
       bind to nothing and sit there doing nothing when changed. */
    panel.querySelectorAll('input[type=date]').forEach(function (el) {
      if (el.closest('.date-pop')) return;
      el.addEventListener('change', apply);
    });
  } catch (e) { console.warn('other filters:', e); }
})();
</script>

@yield('scripts')
@stack('scripts')
</body>
</html>