/**
 * Does the One Stop Center portal actually come up in a browser?
 *
 * PHP tests prove the controller hands over the right rows. They cannot
 * prove that Chart.js drew anything, that the outcome bar's three
 * segments are there, or that a long applicant name has not pushed a
 * table off the page - and every one of those fails with HTTP 200 and a
 * correct response body.
 *
 *   php artisan test --filter=RenderOscPortalTest   # writes the pages
 *   node tests/Browser/osc-portal.mjs               # opens them, screenshots them
 *
 * Six pages, one screenshot each, under storage/app/smoke/shots/. The
 * portal is checked for its two canvases having actually been painted -
 * Chart.js is loaded from a CDN, so a machine with no network draws the
 * page and no charts, which is worth being told about rather than
 * squinting at a screenshot for.
 *
 * Needs Chrome or Edge, which every Windows workstation has.
 */
import { spawnSync } from 'node:child_process';
import { existsSync, mkdirSync } from 'node:fs';
import { resolve } from 'node:path';

const PAGES = [
    'osc-portal', 'osc-permits', 'osc-reviews',
    'osc-issues', 'osc-parcel', 'osc-report',
    'osc-load', 'osc-find',
];

const BROWSERS = [
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
];

const browser = BROWSERS.find((b) => existsSync(b));

if (!browser) {
    console.error('No Chrome or Edge found - skipping the browser check.');
    process.exit(0);
}

const dir = 'storage/app/smoke';

if (!existsSync(`${dir}/osc-portal.html`)) {
    console.error(`No pages to open in ${dir}. Run: php artisan test --filter=RenderOscPortalTest`);
    process.exit(1);
}

mkdirSync(`${dir}/shots`, { recursive: true });

let failed = 0;

for (const page of PAGES) {
    const source = `${dir}/${page}.html`;

    if (!existsSync(source)) {
        console.log(`  - ${page}: not written, skipped`);
        continue;
    }

    const shot = resolve(`${dir}/shots/${page}.png`);

    /* The pages carry no bundle - the whole design system is inline in
       the layout - so they open straight off the disk. Only the fonts
       and Chart.js come over the network. */
    const run = spawnSync(browser, [
        '--headless=new', '--disable-gpu', '--no-sandbox', '--hide-scrollbars',
        '--virtual-time-budget=10000', '--window-size=1500,2400',
        `--user-data-dir=${resolve(`${dir}/profile`)}`,
        `--screenshot=${shot}`,
        '--dump-dom', `file:///${resolve(source).replace(/\\/g, '/')}`,
    ], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });

    const dom = run.stdout ?? '';

    const text = dom
        .slice(dom.indexOf('<body'))
        .replace(/<(script|style)[^>]*>[\s\S]*?<\/\1>/g, ' ')
        .replace(/<[^>]+>/g, ' ')
        .replace(/\s+/g, ' ')
        .trim();

    /* Chart.js writes the painted size onto the canvas it took over, so
       a canvas still carrying no style attribute is one nothing drew
       into - the library did not load, or it threw. */
    const canvases = (dom.match(/<canvas[^>]*>/g) ?? []);
    const painted = canvases.filter((c) => /style="[^"]*width/.test(c)).length;

    const ok = text.length > 400;
    failed += ok ? 0 : 1;

    console.log(`${ok ? '✓' : '✗'} ${page}`);
    console.log(`   ${text.length} characters, ${painted}/${canvases.length} charts drawn`);
    console.log(`   ${shot}`);

    if (canvases.length && painted < canvases.length) {
        console.log('   (charts come from cdnjs - a machine with no network draws none)');
    }
}

process.exit(failed ? 1 : 0);
