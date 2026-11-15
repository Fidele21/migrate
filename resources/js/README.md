# The Vue front end

A pilot, not a migration. One screen — the recovery desk — rebuilt on
Vue 3 + Inertia + PrimeVue + Tailwind, running **beside** the Blade
application rather than over it, so it can be judged against the thing
it would replace.

| | Blade | Vue pilot |
|---|---|---|
| URL | `/` (via `DashboardController::index`) | `/recovery` |
| Controller | `DashboardController::recovery()` | `RecoveryPilotController::index()` |
| View | `resources/views/dashboard/recovery.blade.php` | `resources/js/Pages/Recovery/Dashboard.vue` |
| Figures | `App\Services\RecoveryDashboard` | **the same service** |

That last row is the whole design. Both screens are handed one array
built in one place, so they can differ in layout and in nothing else.
`RecoveryPilotTest::test_the_pilot_and_the_blade_dashboard_agree_on_every_figure`
fails the build if that ever stops being true.

## Does it actually come up?

```bash
php artisan test --filter=RenderDashboardTest   # writes the page to storage/app/smoke
npm run smoke                                   # boots it in headless Chrome, screenshots it
```

PHPUnit proves the server hands over the right props. It cannot prove
the bundle boots, and three bugs in this pilot all looked identical
from PHP's side — HTTP 200, correct JSON, blank screen:

- a hand-cut `manualChunks` split that tripped PrimeVue's circular
  imports (`Cannot access 'Dt' before initialization`)
- **PrimeVue 5 requires a paid licence** and silently refuses to
  render — hence `primevue@^4`, which is MIT. Do not upgrade the major
  without a licence.
- a Vue `computed` passed to Chart.js without `.value`, which drew
  every bar at zero thickness

jsdom is no help here: the bundle is ES modules and jsdom does not run
them, so it reports "blank" for working pages too. Only a real engine
will do, and `smoke.mjs` finds Chrome or Edge on its own.

## Running it

```bash
npm install          # once
npm run dev          # while working: hot reload, no build step
npm run build        # before deploying: writes public/build
```

The Blade screens need neither — they load no bundled asset at all.
Only `resources/views/inertia.blade.php` calls `@vite`, and only
Inertia routes render it. If `npm run build` has never run on a
server, every Blade page still works and `/recovery` is the only thing
that breaks.

## How it is put together

```
resources/js/
  app.js            createInertiaApp + PrimeVue registration
  theme.js          the City's palette as a PrimeVue preset, and TOKENS
  charts.js         shared Chart.js grammar: axes, tooltip, value labels
  Layouts/          the page frame (topbar, toasts)
  Pages/            one file per Inertia component name
  Components/       the parts a page is assembled from
  composables/      formatting, so a figure reads the same everywhere
```

**Three places name the cascade's layer order** and all three must
agree, or Tailwind utilities silently stop overriding PrimeVue:

1. `resources/views/inertia.blade.php` — an inline `<style>` in the
   head, which is the declaration that actually counts
2. `resources/css/app.css` — the same statement, for the bundle
3. `resources/js/app.js` — PrimeVue's own `cssLayer` option

PrimeVue injects component CSS at runtime rather than into the
stylesheet, so file order cannot settle this on its own.

## The composition

Two rules decide the layout.

**One figure, one place.** The command band holds the money summary —
the ratio, the three parts, the case counts — and nothing below it
restates any of them. What was removed, and why:

| Removed | Because |
|---|---|
| KPI strip (5 tiles) | repeated collected / pending / overdue from the band |
| Arrears footer | repeated its own bars, and the overdue total |
| Debtors header chip | repeated the outstanding total |
| "Recovered" table column | a third way of saying owed-vs-fined |
| Register-by-state card | its case counts now sit under the band's own figures |

A reader who sees a number twice has to check the two agree. That is
work the screen made for itself.

**No scrolling for the essentials.** Band, filters, then two rows of
four columns, sized so a 1080p window holds all of it. The only thing
that scrolls is the inside of the worklist, which is a list and is
meant to.

| Panel | What it answers, that nothing else can |
|---|---|
| Command band | How are we doing, and what is the money doing |
| Arrears by age | How bad — late and hopeless are not the same debt |
| Fine over time | Direction, by the day each letter went out |
| Awaiting confirmation | The only panel that is work rather than information |
| Who to chase | The worklist the rest of the screen argues for |
| Recovery rate | Where — the one geographic cut |

Four colours carry the whole page: blue for structure, green for money
in, gold for attention, red for arrears.

## Adding a page

1. A controller returning `Inertia::render('Area/Name', [...])`
2. `resources/js/Pages/Area/Name.vue`
3. A route inside the `auth` group

`resources/js/app.js` resolves pages with an **eager** glob — every
page is in the main chunk. That is right for one page and wrong for
ten; drop `{ eager: true }` when this directory has real weight and
Vite will split per page automatically.

## What is deliberately not here

- **No Ziggy.** URLs the page needs are built server-side and passed
  as props, the same ones the Blade screen uses. One place decides
  what a link points at.
- **No dark mode.** The Blade application has one look; a half-dark
  pilot beside it reads as a bug. The selector (`.cok-dark`) is
  already named in `app.js`, so it is one class on `<html>` later.
- **No SSR.** This is an internal dashboard behind a login. Nothing
  crawls it.
