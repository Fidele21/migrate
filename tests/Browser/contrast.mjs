/**
 * Is the text on the inspection form actually readable?
 *
 * The form was styled against a palette it never defined. Fifty-six
 * declarations referred to --blue, --muted, --red, --green, --gold,
 * --line and --sh, and none of those existed on that page: the layout
 * defines --primary, --tertiary, --danger and so on, and only
 * inspection/show.blade.php ever mapped the two sets together.
 *
 * An undefined custom property is invalid at computed-value time, which
 * is not the same as being ignored. The declaration becomes "unset" -
 * inherited for colour, initial for background. So
 *
 *   .step-bar{background:var(--blue);color:#fff}
 *
 * painted no background at all and kept the white text, which is how a
 * section heading came to be white letters on a white card. That is the
 * "characters that will not display" this script exists to catch.
 *
 * It reads the palette out of the template, resolves the aliases, and
 * puts every colour pair the form actually renders through the WCAG
 * contrast formula. Run it after touching any colour:
 *
 *   node tests/Browser/contrast.mjs        # or: npm run contrast
 */
import { readFileSync } from 'node:fs';

const FORM   = 'resources/views/inspection/form.blade.php';
const LAYOUT = 'resources/views/layouts/app.blade.php';

/* ---------- WCAG 2.1 relative luminance and contrast ---------- */

const srgb = (hex) => {
    const h = hex.trim().replace('#', '');
    const full = h.length === 3 ? h.split('').map(c => c + c).join('') : h;
    return [0, 2, 4].map(i => parseInt(full.slice(i, i + 2), 16) / 255);
};

const luminance = (hex) => {
    const [r, g, b] = srgb(hex).map(c =>
        c <= 0.03928 ? c / 12.92 : Math.pow((c + 0.055) / 1.055, 2.4));
    return 0.2126 * r + 0.7152 * g + 0.0722 * b;
};

const contrast = (a, b) => {
    const [l1, l2] = [luminance(a), luminance(b)].sort((x, y) => y - x);
    return (l1 + 0.05) / (l2 + 0.05);
};

/* ---------- The palette, read from the templates ---------- */

const palette = {};

for (const file of [LAYOUT, FORM]) {
    const src = readFileSync(file, 'utf8');
    for (const m of src.matchAll(/--([a-z-]+)\s*:\s*(#[0-9A-Fa-f]{3,6}|var\(--[a-z-]+\))\s*;/g)) {
        palette[m[1]] = m[2];
    }
}

/* var(--x) aliases resolved to the hex they end at. */
const hex = (name, seen = new Set()) => {
    let v = palette[name];
    if (!v || seen.has(name)) return null;
    seen.add(name);
    const alias = /^var\(--([a-z-]+)\)$/.exec(v.trim());
    return alias ? hex(alias[1], seen) : v.trim();
};

/* ---------- What the form puts on what ---------- */

const WHITE = '#FFFFFF';

/* A few colours are literals in a single rule rather than palette
   entries. Read them out of the rule instead of repeating them here, so
   this file cannot drift from the stylesheet and quietly pass - or
   quietly fail - on a value that is no longer used. */
const formCss = readFileSync(FORM, 'utf8');

const ruleColour = (selector) => {
    const at = formCss.indexOf(selector + '{');
    if (at === -1) return null;
    const block = formCss.slice(at, formCss.indexOf('}', at));
    const m = /(?:^|[;{\s])color:(#[0-9A-Fa-f]{3,6})/.exec(block);
    return m ? m[1] : null;
};

const CARRIED_TAG = ruleColour('.carried-tag') ?? '#000000';

/* Each row: what it is, the text colour, the background behind it, and
   the WCAG floor it has to clear. 4.5 for body text, 3.0 for large or
   bold display text and for the edges of controls. */
const pairs = [
    ['step bar heading',        WHITE,        'blue',     3.0],
    ['step number on its chip', 'blue',       'gold',     3.0],
    ['section heading',         'blue',       '#EDF2FC',  4.5],
    ['section number chip',     WHITE,        'blue',     3.0],
    ['section count',           'muted',      '#EDF2FC',  4.5],
    ['sub-head',                'blue',       WHITE,      4.5],
    ['sub-note',                'muted',      WHITE,      4.5],
    ['field label',             'muted',      WHITE,      4.5],
    ['required star',           'red',        WHITE,      4.5],
    ['field text',              'ink',        WHITE,      4.5],
    ['hint',                    'muted',      WHITE,      4.5],
    ['checklist item label',    'ink',        WHITE,      4.5],
    ['weight chip',             'blue',       '#EDF2FC',  4.5],
    ['Yes selected',            '#00612B',    '#E4F5EA',  4.5],
    ['No selected',             'red',        '#FDE8E6',  4.5],
    ['N/A selected',            '#4A5361',    '#F1F3F6',  4.5],
    ['answer button, unchosen', 'muted',      WHITE,      4.5],
    ['progress bar text',       'muted',      '#FBFCFE',  4.5],
    ['parcel panel heading',    '#6B5600',    '#FFFBEF',  4.5],
    ['parcel panel note',       '#6B5600',    '#FFFBEF',  4.5],
    ['parcel row facts',        'ink',        WHITE,      4.5],
    ['parcel row, last seen',   'muted',      WHITE,      4.5],
    ['other-type tag',          '#6B5600',    '#FFF4D6',  4.5],
    ['coordinates heading',     'muted',      '#FAFBFC',  4.5],
    ['unanswered item',         'ink',        '#FFF6F5',  4.5],
    ['carried-forward tag',     CARRIED_TAG,  '#FFF4D6',  4.5],
    ['non-Kigali parcel warning', '#8A6D00',  WHITE,      4.5],
];

const rows = [];

for (const [what, fg, bg, floor] of pairs) {
    const f = fg.startsWith('#') ? fg : hex(fg);
    const b = bg.startsWith('#') ? bg : hex(bg);

    if (!f || !b) {
        rows.push({ what, ratio: null, floor,
                    note: 'undefined: ' + (!f ? '--' + fg : '--' + bg) });
        continue;
    }

    rows.push({ what, ratio: contrast(f, b), floor, fg: f, bg: b });
}

/* ---------- Report ---------- */

let failed = 0;

console.log('  Contrast on the inspection form (WCAG 2.1)\n');

for (const r of rows) {
    if (r.ratio === null) {
        failed++;
        console.log('  ✗ ' + r.what.padEnd(26) + '  ' + r.note);
        continue;
    }

    const ok = r.ratio >= r.floor;
    if (!ok) failed++;

    console.log('  ' + (ok ? '✓' : '✗') + ' ' + r.what.padEnd(26)
                + r.ratio.toFixed(2).padStart(6) + ':1'
                + '  (needs ' + r.floor.toFixed(1) + ')'
                + '   ' + r.fg + ' on ' + r.bg);
}

console.log('\n  ' + (rows.length - failed) + '/' + rows.length + ' pass');

if (failed) {
    console.log('\n  A pair reported "undefined" is the dangerous kind: the');
    console.log('  declaration is invalid at computed-value time, so colour');
    console.log('  inherits and background falls back to transparent. That is');
    console.log('  how white text ends up on a white card.');
}

process.exit(failed ? 1 : 0);
