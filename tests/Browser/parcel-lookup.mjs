/**
 * When does the parcel lookup actually run, and what does it say?
 *
 * Typing a UPI on the inspection form searches it by itself: what
 * stands on that parcel is offered before the officer describes a
 * building, which is what stops a second record of a building that
 * already exists and what stops a neighbour being taken for it.
 *
 * "Finished typing" is the part that needs proving. The last group of a
 * parcel number runs from one digit to six, so 1/02/13/02/7 is already
 * a whole UPI on the way to 1/02/13/02/762 - a lookup that answered the
 * moment the pattern matched would announce "nothing is recorded on this
 * parcel" three times before it was right. Waiting out a pause in the
 * typing is what tells a finished number from a half-typed one, and
 * timing is exactly what PHP tests cannot see: PHPUnit proves the
 * endpoint answers and the field is on the page, and nothing more.
 *
 *   node tests/Browser/parcel-lookup.mjs      # or: npm run parcel
 *
 * No browser needed, and no network: the script lifts the lookup block
 * out of the Blade template, stubs the handful of DOM calls it makes,
 * and counts the fetches.
 */
import { readFileSync } from 'node:fs';

const FORM = 'resources/views/inspection/form.blade.php';

/* ---------- Lift the lookup block out of the template ---------- */

const blade = readFileSync(FORM, 'utf8');

const from = blade.indexOf('/* ---------- Which building on the parcel ----------');
const to   = blade.indexOf('/* ---------- Photos ---------- */');

if (from === -1 || to === -1 || to < from) {
    console.error('Could not find the parcel lookup block in ' + FORM + '.');
    console.error('If it was renamed, update the markers this script looks for.');
    process.exit(2);
}

const source = blade.slice(from, to)
    /* The two Blade expressions the block carries. */
    .replace(/\{\{ route\('parcel\.lookup'\) \}\}/g, '/parcel/lookup')
    .replace(/@json\(\$type\['code'\] \?\? null\)/g, '"building"');

if (/\{\{|@json|@if|@endif/.test(source)) {
    console.error('The block still carries Blade syntax this script does not know how to stub:');
    console.error(source.match(/.*(\{\{|@json|@if|@endif).*/g).slice(0, 5).join('\n'));
    process.exit(2);
}

/* ---------- Just enough DOM ---------- */

const fetches = [];
const says = [];

function node(tag = 'div', id = '') {
    const self = {
        tagName: tag, id, value: '', hidden: false,
        textContent: '', dataset: {}, children: [],
        _listeners: {}, _inner: '', _parts: {},
        classList: {
            _s: new Set(),
            add(c) { this._s.add(c); },
            remove(c) { this._s.delete(c); },
            contains(c) { return this._s.has(c); },
            toggle(c, on) { on ? this._s.add(c) : this._s.delete(c); },
        },
        addEventListener(type, fn) { (this._listeners[type] ||= []).push(fn); },
        appendChild(c) { this.children.push(c); return c; },
        querySelector(sel) { return this._q(sel)[0] ?? null; },
        querySelectorAll(sel) { return this._q(sel); },
        _q(sel) {
            if (sel === '.upi-input') return upiInputs;
            if (this._parts[sel]) return [this._parts[sel]];
            /* Anything appended as a real child, matched on its class. */
            const byClass = this.children.filter(c => c.classList.contains(sel.replace(/^\./, '')));
            return byClass;
        },
        focus() {}, dispatchEvent() {},
        fire(type, target) {
            (this._listeners[type] ?? []).forEach(fn => fn({
                target: target ?? this, key: target?.key, preventDefault() {},
            }));
        },
    };

    /* Setting innerHTML stands up a child for each tag and class the
       markup names, so querySelector('.parcel-pick') and friends answer
       the way they do in a browser. Only the handful of selectors the
       lookup block uses need to resolve. */
    Object.defineProperty(self, 'innerHTML', {
        get() { return self._inner; },
        set(html) {
            self._inner = html;
            self._parts = {};

            if (html === '') { self.children.length = 0; return; }

            for (const m of html.matchAll(/class="([a-zA-Z0-9_ -]+)"/g)) {
                for (const cls of m[1].split(/\s+/).filter(Boolean)) {
                    const child = node('div');
                    child.classList.add(cls);
                    self._parts['.' + cls] = child;
                }
            }
            for (const m of html.matchAll(/<([a-z]+)(?=[\s>])/g)) {
                self._parts[m[1]] ||= node(m[1]);
            }
        },
    });

    return self;
}

const upiInput = node('input');
upiInput.classList.add('upi-input');
const upiInputs = [upiInput];

const nodes = {
    'parcel-panel':    node('div', 'parcel-panel'),
    'parcel-list':     node('div', 'parcel-list'),
    'parcel-count':    node('b', 'parcel-count'),
    'parcel-sub':      node('span', 'parcel-sub'),
    'parcel-new-note': node('div', 'parcel-new-note'),
    'entity-id':       node('input', 'entity-id'),
    'parcel-new':      node('button', 'parcel-new'),
    'upi-list':        node('div', 'upi-list'),
    'upi-search':      node('button', 'upi-search'),
    'zone-grid':       node('div', 'zone-grid'),
};
nodes['parcel-panel'].hidden = true;
nodes['parcel-new-note'].hidden = true;

/* The form's own fields, kept so what the block writes into them can be
   read back. One node per name, created the first time it is asked for -
   handing out a fresh node per lookup would lose every write. */
const fields = {};
const fieldNamed = (name) => (fields[name] ||= node('input'));

/* Everything the panel is made to say, in order. */
let headline = '';
Object.defineProperty(nodes['parcel-count'], 'textContent', {
    get: () => headline,
    set: (v) => { headline = v; says.push(v); },
});
nodes['parcel-sub'].textContent = '';

/* The zoning checkboxes. A premises may span more than one zoning, so
   the lookup ticks a box per code rather than filling a field, and the
   carry-over has to be read back off them. */
const zoneBoxes = ['C1', 'R2', 'W3', 'I1'].map(code => {
    const box = node('input');
    box.value = code;
    box.type = 'checkbox';
    box.checked = false;
    return box;
});

globalThis.document = {
    getElementById: id => nodes[id] ?? null,
    querySelector: (sel) => {
        if (sel === '.zone-grid') return nodes['zone-grid'];
        const m = /^\[name="(.+)"\]$/.exec(sel);
        return m ? fieldNamed(m[1]) : null;
    },
    querySelectorAll: (sel) =>
        sel.includes('.zone-grid') ? zoneBoxes : [],
    createElement: tag => node(tag),
};
globalThis.Event = class { constructor(type) { this.type = type; } };

/* What the lookup is told to find. Set per test. */
let answer = [];

globalThis.fetch = (url) => {
    fetches.push(url);
    return Promise.resolve({ ok: true, json: () => Promise.resolve({ buildings: answer }) });
};

eval(source);

/* ---------- What an officer does ---------- */

const upiList = nodes['upi-list'];
const type = (v) => { upiInput.value = v; upiList.fire('input', upiInput); };
const leave = () => upiList.fire('blur', upiInput);
const wait = (ms) => new Promise(r => setTimeout(r, ms));

const results = [];
const check = (what, pass, detail = '') =>
    results.push({ what, pass, detail });

/* The pause the block waits out, with room to spare on a slow machine. */
const SETTLED = 700;

const run = async () => {
    /* Typing toward a parcel number must not fetch or announce. The
       third keystroke here is already a whole UPI by the pattern. */
    fetches.length = 0; says.length = 0;
    type('1');              await wait(50);
    type('1/0');            await wait(50);
    type('1/02/13/02/7');   await wait(50);
    type('1/02/13/02/76');  await wait(50);
    type('1/02/13/02/762'); await wait(100);

    check('nothing is fetched while still typing',
          fetches.length === 0, fetches.length + ' fetches');
    check('nothing is announced while still typing',
          says.length === 0, JSON.stringify(says));

    /* Then it searches by itself, and says so either way. */
    await wait(SETTLED);
    check('it searches once the typing settles',
          fetches.length === 1, fetches.length + ' fetches');
    check('it searches the finished number, not a partial',
          fetches[0]?.includes('1%2F02%2F13%2F02%2F762'), fetches[0]);
    check('it carries the inspection type',
          fetches[0]?.includes('type=building'), fetches[0]);
    check('it says it is searching',
          says.some(s => /Searching parcel/.test(s)), JSON.stringify(says));
    check('it reports an empty parcel out loud',
          says.some(s => /Nothing is recorded on this parcel yet/.test(s)),
          JSON.stringify(says));

    /* A parcel already answered for is not fetched again. */
    fetches.length = 0;
    await wait(SETTLED);
    check('a settled parcel is not fetched twice',
          fetches.length === 0, fetches.length + ' fetches');

    /* Editing it hides the stale answer rather than leaving buildings on
       screen that no longer belong to what is in the field. */
    fetches.length = 0;
    type('1/02/13/02/76');
    check('a stale answer is cleared the moment the parcel is edited',
          nodes['parcel-panel'].hidden === true);
    type('1/02/13/02/999');
    await wait(SETTLED);
    check('the edited parcel is searched',
          fetches.length === 1, fetches.length + ' fetches');

    /* Leaving the field is as plain a "done" as a pause. */
    fetches.length = 0;
    type('1/03/05/02/414');
    leave();
    await wait(30);
    check('leaving the field searches at once',
          fetches.length === 1, fetches.length + ' fetches');

    /* A half-typed number is called out, but only once they stop. */
    fetches.length = 0; says.length = 0;
    type('1/02/13');
    leave();
    await wait(30);
    check('a half-typed parcel is never fetched',
          fetches.length === 0, fetches.length + ' fetches');
    check('a half-typed parcel is called out on leaving',
          says.some(s => /not a whole parcel number/.test(s)), JSON.stringify(says));

    /* An empty field is not a mistake. */
    says.length = 0;
    type('');
    leave();
    await wait(30);
    check('an empty field says nothing', says.length === 0, JSON.stringify(says));

    /* The button searches a parcel already on screen. Pressed
       deliberately, so it goes past the "not twice" rule: the register
       may have changed since the automatic search ran. */
    type('1/01/09/03/000');
    await wait(SETTLED);
    fetches.length = 0;
    nodes['upi-search'].fire('click');
    await wait(30);
    check('the button re-searches a parcel already answered for',
          fetches.length === 1, fetches.length + ' fetches');

    /* ---- A new building on a parcel already known ----

       Everything the parcel can say is carried across; the two or three
       things only this building can answer are cleared and asked for. */
    answer = [{
        id: 135, full_name: 'S.B.K House', name: 'S.B.K House',
        unit_label: null, owner: 'BISAMAZA Private', telephone: '0788000001',
        email: 'sbk@example.rw', use_type: 'Commercial Building', zoning: 'C2',
        district: 'Gasabo', sector: 'Gatsata', cell: 'Nyamugari',
        zonings: ['C1', 'W3'],
        type_code: 'building', same_type: true, inspections: 1,
        last_seen: '3 Sep 2026', upis: ['1/01/09/03/000'],
    }, {
        id: 146, full_name: 'BH Blessed House', name: 'BH Blessed House',
        unit_label: null, owner: 'NYIRAMANA Anne', telephone: '0788000002',
        use_type: 'Mixed Use', zoning: 'C2', district: 'Gasabo',
        type_code: 'building', same_type: true, inspections: 1,
        upis: ['1/01/09/03/000'],
    }];

    for (const k of Object.keys(fields)) delete fields[k];
    type('1/01/09/03/001');
    await wait(SETTLED);
    check('the buildings found are offered',
          nodes['parcel-panel'].hidden === false);

    /* The officer says none of them is the one visited. */
    fieldNamed('name').value = '';
    fieldNamed('latitude').value = '-1.9000';
    nodes['parcel-new'].fire('click');

    check('the parcel owner is carried over',
          fieldNamed('owner').value === 'BISAMAZA Private', fieldNamed('owner').value);
    check('the telephone is carried over',
          fieldNamed('telephone').value === '0788000001', fieldNamed('telephone').value);
    /* Zoning is checked further down, off the boxes. It stopped being a
       single field when a premises was allowed more than one. */
    check('the location is carried over',
          fieldNamed('district').value === 'Gasabo'
          && fieldNamed('sector').value === 'Gatsata', fieldNamed('district').value);
    check('the premises name is left for this building to answer',
          fieldNamed('name').value === '', JSON.stringify(fieldNamed('name').value));
    check('the unit is left for this building to answer',
          fieldNamed('unit_label').value === '', JSON.stringify(fieldNamed('unit_label').value));
    check("a neighbour's coordinates are cleared, not inherited",
          fieldNamed('latitude').value === '', JSON.stringify(fieldNamed('latitude').value));
    check('no building is attached, so a new record is made',
          nodes['entity-id'].value === '', JSON.stringify(nodes['entity-id'].value));
    check('the names already taken on the parcel are named',
          /S\.B\.K House/.test(nodes['parcel-new-note'].innerHTML)
          || nodes['parcel-new-note'].children.some(c => /S\.B\.K House/.test(c.textContent)),
          'note was: ' + nodes['parcel-new-note'].children.map(c => c.textContent).join(' | '));
    check('the note is shown', nodes['parcel-new-note'].hidden === false);

    /* The zoning of the parcel is the zoning of anything built on it, so
       it carries across to a new building there. */
    check("the parcel's zonings are carried over",
          zoneBoxes.filter(b => b.checked).map(b => b.value).join(',') === 'C1,W3',
          'ticked: ' + zoneBoxes.filter(b => b.checked).map(b => b.value).join(',') || 'none');

    /* Unless the officer has already ticked something, which they meant. */
    zoneBoxes.forEach(b => { b.checked = b.value === 'I1'; });
    nodes['parcel-new'].fire('click');
    check('a zoning the officer ticked is left alone',
          zoneBoxes.filter(b => b.checked).map(b => b.value).join(',') === 'I1',
          'ticked: ' + zoneBoxes.filter(b => b.checked).map(b => b.value).join(','));

    /* What the officer has already typed is never written over. */
    for (const k of Object.keys(fields)) delete fields[k];
    fieldNamed('owner').value = 'A DIFFERENT OWNER';
    nodes['parcel-new'].fire('click');
    check('an owner the officer typed is left alone',
          fieldNamed('owner').value === 'A DIFFERENT OWNER', fieldNamed('owner').value);

    /* Picking a building afterwards fills everything and attaches it. */
    for (const k of Object.keys(fields)) delete fields[k];
    nodes['upi-search'].fire('click');
    await wait(30);
    const row = nodes['parcel-list'].children[0];
    row?.querySelector('.parcel-pick')?.fire('click');
    check('picking a building attaches it and fills its name',
          String(nodes['entity-id'].value) === '135'
          && fieldNamed('name').value === 'S.B.K House',
          'id=' + nodes['entity-id'].value + ' name=' + fieldNamed('name').value);
    check('the new-building note is put away once a building is picked',
          nodes['parcel-new-note'].hidden === true);
};

run().then(() => {
    for (const r of results) {
        console.log((r.pass ? '  ✓ ' : '  ✗ ') + r.what
                    + (r.pass || !r.detail ? '' : '  — ' + r.detail));
    }

    const passed = results.filter(r => r.pass).length;
    console.log('\n' + passed + '/' + results.length + ' passed');

    process.exit(passed === results.length ? 0 : 1);
}).catch(err => {
    console.error(err);
    process.exit(2);
});
