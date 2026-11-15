/**
 * Does the page actually come up in a browser?
 *
 * PHP tests prove the server hands over the right props. They cannot
 * prove the bundle boots, and three separate bugs in this pilot - a
 * hand-cut Rollup chunk that tripped the temporal dead zone, a
 * PrimeVue major that demanded a licence, a Vue ref passed to Chart.js
 * unwrapped - all produced the same symptom: HTTP 200, correct JSON,
 * blank screen. Nothing in PHPUnit can see that.
 *
 * jsdom cannot either: the bundle is ES modules and jsdom does not
 * execute them, so it reports "blank" for every page including
 * working ones. Only a real engine will do.
 *
 *   php artisan test --filter=RenderDashboardTest   # writes the HTML
 *   node tests/Browser/smoke.mjs                    # boots it, screenshots it
 *
 * Needs Chrome or Edge, which every Windows workstation has.
 */
import { spawn, spawnSync } from 'node:child_process';
import { existsSync, readFileSync, writeFileSync, mkdirSync, rmSync } from 'node:fs';
import { resolve } from 'node:path';

const SOURCE = process.argv[2] ?? 'storage/app/smoke/recovery.html';
const SHOT = process.argv[3] ?? 'storage/app/smoke/recovery.png';
const PORT = 8129;

const BROWSERS = [
    'C:/Program Files/Google/Chrome/Application/chrome.exe',
    'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe',
    '/usr/bin/google-chrome',
    '/usr/bin/chromium',
];

const browser = BROWSERS.find((b) => existsSync(b));

if (!browser) {
    console.error('No Chrome or Edge found - skipping the browser smoke test.');
    process.exit(0);
}

if (!existsSync(SOURCE)) {
    console.error(`No page to test at ${SOURCE}. Run: php artisan test --filter=RenderDashboardTest`);
    process.exit(1);
}

/* The page asks for its assets by absolute URL. Rewrite them
   root-relative and serve the whole of public/, so the real built
   bundle is what runs - not a test build that could differ. */
const staged = 'public/__smoke.html';
writeFileSync(staged, readFileSync(SOURCE, 'utf8').replace(/https?:\/\/[^"']*?\/build\//g, '/build/'));

const php = process.env.PHP_BINARY ?? 'php';
const server = spawn(php, ['-S', `127.0.0.1:${PORT}`, '-t', 'public'], { stdio: 'ignore' });

const done = (code) => {
    server.kill();
    try { rmSync(staged); } catch {}
    process.exit(code);
};

await new Promise((r) => setTimeout(r, 1200));

mkdirSync(resolve(SHOT, '..'), { recursive: true });

const run = spawnSync(browser, [
    '--headless=new', '--disable-gpu', '--no-sandbox', '--hide-scrollbars',
    '--virtual-time-budget=10000', '--window-size=1600,2400',
    `--user-data-dir=${resolve('storage/app/smoke/profile')}`,
    `--screenshot=${resolve(SHOT)}`,
    '--dump-dom', `http://127.0.0.1:${PORT}/__smoke.html`,
], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });

const dom = run.stdout ?? '';
const mounted = /<div id="app"[^>]*data-v-app/.test(dom);

const text = dom
    .slice(dom.indexOf('<body'))
    .replace(/<(script|style)[^>]*>[\s\S]*?<\/\1>/g, ' ')
    .replace(/<[^>]+>/g, ' ')
    .replace(/\s+/g, ' ')
    .trim();

const complained = (run.stderr ?? '')
    .split('\n')
    .filter((l) => l.includes('CONSOLE') && !l.includes('INFO:CONSOLE:0'))
    .slice(0, 8);

console.log(mounted ? '✓ mounted' : '✗ BLANK - the app did not mount');
console.log(`  ${text.length} characters rendered`);
console.log(`  screenshot: ${SHOT}`);

if (complained.length) {
    console.log('\n  page console:');
    for (const l of complained) console.log('   ', l.replace(/^.*CONSOLE:\d+\]\s*/, '').slice(0, 300));
}

done(mounted && text.length > 400 ? 0 : 1);
