{{--
  The city panel the three sign-in screens open with.

  One copy, because there are three of these pages - sign in, forgot
  password, reset password - and an officer walks between them in one
  sitting: the photograph cannot change, or appear on one and not the
  next. They stand outside layouts/app (nobody is signed in yet, and a
  sign-in page that depended on the signed-in chrome would be a circular
  piece of work), so the styles travel with the markup rather than
  living in that layout.

  Takes, from the page that includes it:

    $heading   the line in large type. Defaults to the system's name.
    $sub       the sentence under it. Defaults to what the system is for.
    $points    an array of three short lines, or null for none - shown on
               the sign-in page, where a reader has a moment, and left
               off the two that interrupt somebody mid-task.
--}}
@php
  /* The City's own photograph, if one has been put in public/images -
     see App\Services\Branding::cityscape(), which lists the names it
     answers to. Nothing in this repository chooses a picture of Kigali
     on the City's behalf. */
  $cityPhoto = \App\Services\Branding::cityscape();

  $heading = $heading ?? 'Inspection Data Management System';
  $sub     = $sub ?? "The Inspection Team records site visits, issues enforcement
                      correspondence and keeps the City's inspection record in one place.";
  $points  = $points ?? null;
@endphp

<style>
  /* ---------- Layout ----------
     The city on the left, the business of signing in on the right. 56/44
     rather than half and half: the form needs a column it can centre a
     400px field in and no more, and every pixel past that is a pixel the
     photograph is not using. */
  .wrap{display:grid;grid-template-columns:56fr 44fr;min-height:100vh}
  @media(max-width:980px){.wrap{grid-template-columns:1fr;min-height:0}}

  /* ---------- Left: the city ----------
     A photograph if the City has put one there (see
     App\Services\Branding::cityscape()), and this page's own artwork
     until then - never an empty frame or a broken one.

     Whichever it is, the type sits on a scrim rather than straight on
     the picture. A photograph's own brightness is not something a
     stylesheet can know, and white lettering laid over an unknown
     image is a gamble taken on every reader: the gradient below is
     what makes the heading legible over a bright sky as well as a
     dark hillside. */
  .city{position:relative;overflow:hidden;background:var(--city-greenDark);
        display:flex;flex-direction:column;justify-content:space-between;
        padding:46px 54px;color:#fff;isolation:isolate}
  @media(max-width:980px){
    .city{padding:30px 24px 34px;min-height:340px}
  }

  .city-img{position:absolute;inset:0;width:100%;height:100%;object-fit:cover;
            z-index:-2;display:block}
  .city-art{position:absolute;inset:0;width:100%;height:100%;z-index:-2;display:block}

  /* Dark at the foot and along the left, where the lettering is, and
     clear through the middle right, where the picture is. */
  .city::before{content:'';position:absolute;inset:0;z-index:-1;
    background:
      linear-gradient(180deg, rgb(10 26 14 / 72%) 0%, rgb(10 26 14 / 28%) 42%, rgb(8 22 12 / 88%) 100%),
      linear-gradient(95deg, rgb(8 22 12 / 62%) 0%, rgb(8 22 12 / 10%) 68%)}

  /* ---------- The lockup ---------- */
  .brand{display:flex;align-items:center;gap:15px;position:relative}
  .brand .mark-img{width:54px;height:54px;object-fit:contain;flex-shrink:0;display:block;
                   background:#fff;padding:5px}
  .brand .mark{width:54px;height:54px;background:#fff;display:flex;align-items:center;
               justify-content:center;font-family:var(--f-head);font-weight:800;font-size:16px;
               color:var(--city-green);flex-shrink:0}
  .brand .rep{font-family:var(--f-head);font-size:9.5px;font-weight:700;letter-spacing:2.2px;
              text-transform:uppercase;color:rgb(255 255 255 / 82%)}
  .brand .name{font-family:var(--f-head);font-size:20px;font-weight:800;line-height:1.15;
               letter-spacing:-.2px}

  /* ---------- What the system is ---------- */
  .city-mid{position:relative;padding:44px 0 0}
  @media(max-width:980px){.city-mid{padding:26px 0 0}}

  .city-mid h1{font-family:var(--f-head);font-size:40px;font-weight:800;color:#fff;
               line-height:1.14;letter-spacing:-1px;margin-bottom:16px;max-width:13ch;
               text-wrap:balance}
  @media(max-width:1200px){.city-mid h1{font-size:33px}}
  @media(max-width:980px){.city-mid h1{font-size:28px;max-width:none}}

  .city-mid .sub{font-size:15.5px;line-height:1.7;color:rgb(255 255 255 / 92%);max-width:44ch}
  @media(max-width:980px){.city-mid .sub{font-size:14.5px}}

  .points{list-style:none;margin-top:30px;display:grid;gap:11px;max-width:46ch}
  @media(max-width:980px){.points{display:none}}
  .points li{display:flex;gap:12px;align-items:flex-start;font-size:14px;
             color:rgb(255 255 255 / 90%)}
  /* A tick rather than a bullet: these are what the system does, not a
     list of parts. */
  .points svg{width:17px;height:17px;flex-shrink:0;margin-top:2px;
              fill:none;stroke:var(--secondary);stroke-width:2.4;
              stroke-linecap:round;stroke-linejoin:round}

  /* ---------- The foot of the picture ---------- */
  .city-foot{position:relative;display:flex;justify-content:space-between;
             align-items:flex-end;gap:18px;font-family:var(--f-head);font-size:10.5px;
             letter-spacing:.9px;color:rgb(255 255 255 / 72%);text-transform:uppercase}
  @media(max-width:980px){.city-foot{display:none}}
  /* Where a photograph's credit goes, when there is a photograph to
     credit. A city's own picture usually belongs to somebody. */
  .city-foot .credit{text-transform:none;letter-spacing:0;font-size:10px;
                     color:rgb(255 255 255 / 55%);text-align:right}
</style>

  <aside class="city">

    @php
      /* The City's own photograph, if one has been put in public/images
         - see App\Services\Branding::cityscape(), which lists the names
         it answers to. Nothing in this repository chooses a picture of
         Kigali on the City's behalf. */
      $cityPhoto = \App\Services\Branding::cityscape();
    @endphp

    @if($cityPhoto)
      <img src="{{ $cityPhoto }}" alt="" aria-hidden="true" class="city-img">
    @else
      {{-- Until there is a photograph: this page's own artwork, not a
           photograph and not pretending to be one - hills, a skyline on
           them and a morning sky, drawn in the City's own green. Kigali
           is a city built across hills and that is what the drawing is
           of; it is an illustration, and the moment a real photograph is
           dropped in it gives way to it. --}}
      <svg class="city-art" viewBox="0 0 1200 900" preserveAspectRatio="xMidYMax slice"
           aria-hidden="true" focusable="false">
        <defs>
          <linearGradient id="sky" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%"   stop-color="#0B3B5C"/>
            <stop offset="38%"  stop-color="#1E6E8C"/>
            <stop offset="70%"  stop-color="#4FA3B8"/>
            <stop offset="100%" stop-color="#F2C56B"/>
          </linearGradient>
          <linearGradient id="hillFar" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="#2E7D32" stop-opacity=".55"/>
            <stop offset="100%" stop-color="#1B5E20" stop-opacity=".85"/>
          </linearGradient>
          <linearGradient id="hillMid" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="#256B2A"/>
            <stop offset="100%" stop-color="#14451A"/>
          </linearGradient>
          <linearGradient id="hillNear" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="#14451A"/>
            <stop offset="100%" stop-color="#0A2A10"/>
          </linearGradient>
        </defs>

        <rect width="1200" height="900" fill="url(#sky)"/>

        {{-- The morning sun, low, where the sky turns. --}}
        <circle cx="905" cy="470" r="58" fill="#FFEB3B" opacity=".92"/>
        <circle cx="905" cy="470" r="104" fill="#FFEB3B" opacity=".13"/>

        {{-- The far ridge. --}}
        <path fill="url(#hillFar)"
              d="M0 468 L132 430 L268 462 L402 408 L545 452 L690 404 L832 448 L970 414 L1104 452 L1200 428 L1200 900 L0 900 Z"/>

        {{-- The skyline standing on the middle hill: towers of a few
             heights, and one round-roofed hall among them. --}}
        <g fill="#0E3A16" opacity=".92">
          <rect x="196" y="516" width="30" height="98"/>
          <rect x="234" y="488" width="22" height="126"/>
          <rect x="266" y="532" width="34" height="82"/>
          <rect x="318" y="500" width="26" height="114"/>
          <rect x="352" y="540" width="20" height="74"/>
          <rect x="392" y="474" width="34" height="140"/>
          <rect x="434" y="520" width="24" height="94"/>
          <rect x="468" y="546" width="30" height="68"/>
          <rect x="556" y="508" width="28" height="106"/>
          <rect x="592" y="536" width="22" height="78"/>
          <rect x="628" y="492" width="32" height="122"/>
          <path d="M700 614 a56 56 0 0 1 112 0 Z"/>
          <rect x="700" y="606" width="112" height="10"/>
          <rect x="836" y="524" width="26" height="90"/>
          <rect x="870" y="548" width="22" height="66"/>
          <rect x="912" y="512" width="30" height="102"/>
          <rect x="950" y="542" width="24" height="72"/>
          <rect x="1004" y="520" width="28" height="94"/>
          <rect x="1042" y="552" width="20" height="62"/>
        </g>

        {{-- Lit windows, sparse - a city at dawn, not at midnight. --}}
        <g fill="#FFEB3B" opacity=".55">
          <rect x="240" y="500" width="4" height="7"/><rect x="248" y="516" width="4" height="7"/>
          <rect x="398" y="488" width="4" height="7"/><rect x="408" y="506" width="4" height="7"/>
          <rect x="414" y="532" width="4" height="7"/><rect x="634" y="506" width="4" height="7"/>
          <rect x="644" y="528" width="4" height="7"/><rect x="918" y="526" width="4" height="7"/>
          <rect x="926" y="548" width="4" height="7"/><rect x="1010" y="534" width="4" height="7"/>
        </g>

        {{-- The hill they stand on, and the one in front of it. --}}
        <path fill="url(#hillMid)"
              d="M0 614 L148 586 L300 616 L452 580 L612 618 L768 584 L920 614 L1076 588 L1200 612 L1200 900 L0 900 Z"/>
        <path fill="url(#hillNear)"
              d="M0 724 L170 686 L356 730 L540 684 L730 732 L910 690 L1080 730 L1200 706 L1200 900 L0 900 Z"/>
      </svg>
    @endif

    {{-- ---------- The lockup ---------- --}}
    <div class="brand">
      @if($cokLogo = \App\Services\Branding::url())
        <img src="{{ $cokLogo }}" alt="City of Kigali" class="mark-img">
      @else
        <div class="mark">CoK</div>
      @endif
      <div>
        <div class="rep">Republic of Rwanda</div>
        <div class="name">City of Kigali</div>
      </div>
    </div>

    {{-- ---------- What the system is ---------- --}}
    <div class="city-mid">
      <h1>{{ $heading }}</h1>
      <p class="sub">{{ $sub }}</p>

      @if($points)
        <ul class="points">
          @foreach($points as $point)
            <li>
              <svg viewBox="0 0 24 24" aria-hidden="true"><path d="m4 12.5 5 5L20 6.5"/></svg>
              <span>{{ $point }}</span>
            </li>
          @endforeach
        </ul>
      @endif
    </div>

    <div class="city-foot">
      <span>CoK Inspection Unit &middot; {{ date('Y') }}</span>
      @if($cityPhoto && config('branding.photo_credit'))
        <span class="credit">{{ config('branding.photo_credit') }}</span>
      @endif
    </div>
  </aside>
