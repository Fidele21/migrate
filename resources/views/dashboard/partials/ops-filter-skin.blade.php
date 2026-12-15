{{--
  The one-line filter, as the operations screens wear it.

  Lifted out of dashboard/executive.blade.php unchanged, for the reason
  ops-skin.blade.php was lifted out of it before: more than one screen
  wears this and each was keeping its own copy, which is how the same
  control came to be 22px and hairlined on the dashboard and 35px with
  a stacked label on the fine register - two answers to the question of
  what a filter looks like here.

  Everything in it is one flex line, 22px high, in the ops palette:
  select, a hairline divider, the date button, a text field, and the
  cluster that closes the line on the right. What a page puts in that
  line is its own business; how it looks is this file's.

  Expects, from the page that includes it:

    ops-skin.blade.php, included before this - every colour here is one
      of its --esri-* tokens, and an undefined custom property is not
      ignored but invalid, which paints nothing at all
    the Inter stylesheet link, outside the style block

  The dashboard's own activity segment (.of-seg, .of-sub), its band chip
  and its Inbox button stay on that page: they are what that screen
  narrows by, not what a filter line is.
--}}
  /* ═══════ The filter ═══════
     One outlined line. On the dashboard it is activity, a hairline,
     then where and when; on the register it is where, when, what state
     and a search. Either way one line, and never two.

     --primary is retuned to the page's own green here so the date
     popover and its Apply button - styled globally in
     layouts/app.blade.php, where --primary is the app's blue - read as
     part of this page rather than as a borrowed component. */
  .ops-filters{--primary:var(--esri-greenDark);
               background:var(--esri-el);border:1px solid var(--esri-line);
               margin:0 0 6px;padding:2px 7px}
  /* nowrap, which is the whole point: a filter that wraps to a second
     line takes height from what the page is actually for. Anything that
     cannot fit scrolls inside its own group instead. */
  .of-bar{display:flex;align-items:center;gap:6px;min-height:26px;flex-wrap:nowrap}
  .of-fixed{font-family:var(--f-head);font-size:11.5px;font-weight:700;color:var(--esri-text);
            white-space:nowrap;flex-shrink:0;padding:0 2px}

  /* A hairline between what is being looked at and where it is being
     looked for - the two halves of the line answer different
     questions. */
  .of-div{width:1px;height:16px;background:var(--esri-line);flex-shrink:0}

  .of-sel{font-family:var(--f-head);font-size:11.5px;font-weight:600;color:var(--esri-text);
          background:var(--esri-page);border:1px solid var(--esri-line);
          height:22px;padding:0 3px;max-width:128px;flex-shrink:0;cursor:pointer}
  .of-sel:hover{border-color:var(--esri-green)}
  .of-sel:focus{outline:none;border-color:var(--esri-green)}
  .of-sel.on{background:var(--esri-green);border-color:var(--esri-green);color:#fff}

  /* A typed field on the same line. It is the one control allowed to
     take the slack the selects do not - a reference or an owner's name
     is longer than a cell's - so it grows and the rest hold still. */
  .of-txt{font-family:var(--f-head);font-size:11.5px;font-weight:600;color:var(--esri-text);
          background:var(--esri-page);border:1px solid var(--esri-line);
          height:22px;padding:0 7px;min-width:120px;flex:1 1 150px}
  .of-txt::placeholder{color:var(--tertiary);font-weight:500}
  .of-txt:hover{border-color:var(--esri-green)}
  .of-txt:focus{outline:none;border-color:var(--esri-green)}
  .of-txt.on{border-color:var(--esri-green)}

  /* The popover keeps the app's own styling; only the button that
     opens it is brought down to this line's height. */
  .of-date{flex-shrink:0}
  .of-datebtn{height:22px;min-width:0;width:auto;padding:0 7px;gap:6px;
              font-family:var(--f-head);font-size:11.5px;font-weight:600;
              background:var(--esri-page);border-color:var(--esri-line);color:var(--esri-text)}
  .of-datebtn:hover{border-color:var(--esri-green)}
  .of-datebtn.on{background:var(--esri-green);border-color:var(--esri-green);color:#fff}
  .of-datebtn.on i{color:#fff}

  /* The popover holds one thing - two dates - so it needs none of the
     height a preset list wanted. */
  .ops-filters .date-pop{width:208px;max-height:none;overflow:visible}
  .dp-clear{display:block;width:100%;margin-top:6px;padding:5px 0;border:0;background:none;
            font-family:var(--f-head);font-size:10px;font-weight:700;letter-spacing:.7px;
            text-transform:uppercase;color:var(--tertiary);cursor:pointer}
  .dp-clear:hover{color:var(--esri-greenDark)}

  .of-right{display:flex;align-items:center;gap:8px;flex-shrink:0;margin-left:auto}

  /* Something to do with what is on screen, rather than a narrowing of
     it - taking the register out as a spreadsheet, say. Square, on the
     line, and quiet: it is not the reason anybody came to the page. */
  .of-act{display:inline-flex;align-items:center;gap:5px;white-space:nowrap;
          font-family:var(--f-head);font-size:10px;font-weight:700;letter-spacing:.7px;
          text-transform:uppercase;text-decoration:none;color:var(--esri-text);
          background:var(--esri-page);border:1px solid var(--esri-line);
          height:22px;padding:0 9px;transition:all .15s}
  .of-act:hover{border-color:var(--esri-green);color:var(--esri-greenDark);
                background:var(--esri-tint)}

  /* The way out of every narrowing at once, with the count of what is
     in force so it says how much it would undo. */
  .of-clear{display:inline-flex;align-items:center;gap:5px;
            font-family:var(--f-head);font-size:10px;font-weight:700;letter-spacing:.7px;
            text-transform:uppercase;color:var(--esri-greenDark);text-decoration:none;
            white-space:nowrap}
  .of-clear:hover{text-decoration:underline}
  .of-clear i{display:inline-flex;align-items:center;justify-content:center;
              min-width:15px;height:15px;padding:0 3px;font-style:normal;font-size:9.5px;
              background:var(--esri-green);color:#fff}
