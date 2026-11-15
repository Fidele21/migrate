{{-- The shell every Inertia page is mounted into.

     Deliberately bare: the Blade application's own layout carries a
     sidebar, a topbar and nine hundred lines of inline CSS, none of
     which a Vue page wants - it draws its own. Keeping the two shells
     apart is what lets the pilot run beside the existing screens
     instead of on top of them. --}}
<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title inertia>{{ config('app.name', 'CoK IDMS') }}</title>

  <link rel="icon" href="data:image/svg+xml,<svg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 100 100'><rect width='100' height='100' fill='%2334A8DB'/><text x='50' y='68' font-size='40' font-family='sans-serif' font-weight='800' fill='%23FFFFFF' text-anchor='middle'>CoK</text></svg>">

  {{-- The same two families the Blade screens use, so the pilot does
       not read as a different product bolted on. --}}
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;600;700;800&family=Merriweather:wght@300;400;700&display=swap" rel="stylesheet">

  {{-- The cascade's layer order, pinned before any stylesheet can
       establish one of its own. PrimeVue injects its component CSS at
       runtime rather than into the bundle, so the two cannot be
       ordered by file order alone: whichever layer is declared first
       wins, and this is the first thing in the document. Tailwind's
       utilities come last, so a utility class put on a PrimeVue
       component overrides it - which is the whole reason for pairing
       the two. See resources/css/app.css and the cssLayer option in
       resources/js/app.js; all three must name the same order. --}}
  <style>@layer theme, base, primevue, components, utilities;</style>

  @vite(['resources/css/app.css', 'resources/js/app.js'])
  @inertiaHead
</head>
<body class="h-full antialiased">
  @inertia
</body>
</html>
