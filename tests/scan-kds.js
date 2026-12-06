// Run with: node tests/scan-kds.js
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const source = fs.readFileSync(__dirname + '/../modules/projects/shows/_tab_scan.php', 'utf8');
const renderSource = source.slice(source.indexOf('    function barcodeGraphic(code, className) {'), source.indexOf('    const receiptIds ='));
assert(renderSource.includes('function renderKds(') && renderSource.includes('function kdsTick()') && renderSource.includes('function kdsKeydown('));

class Element {
    constructor(tag) {
        this.tag = tag; this.children = []; this.textContent = ''; this.className = ''; this.dataset = {}; this.listeners = {};
        this.classList = {
            add: name => { this.className += ' ' + name; },
            toggle: (name, on) => { const names = this.className.split(' ').filter(n => n && n !== name); if (on) names.push(name); this.className = names.join(' '); },
            contains: name => this.className.split(' ').includes(name),
        };
        this.style = {setProperty() {}};
    }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    setAttribute(name, value) { (this.attrs ||= {})[name] = value; }
    addEventListener(name, callback) { this.listeners[name] = callback; }
    querySelector(selector) { return all(this).find(node => node.classList.contains(selector.slice(1))) || null; }
    scrollIntoView() {}
    get text() { return this.textContent + this.children.map(child => child.text).join(' '); }
}
const all = node => [node, ...node.children.flatMap(all)];
const elements = Object.fromEntries(['scanProductCards', 'scanSingleProduct', 'scanClearWarnings', 'scanKds', 'scanKdsTickets'].map(id => [id, new Element('div')]));
const kdsMarkup = source.slice(source.indexOf('id="scanKds"')).split('<?php endif;')[0];
assert(kdsMarkup.includes('id="scanKdsTickets"'), 'tickets have a dedicated mount in the KDS template');
const legendMarkup = kdsMarkup.split('id="scanKdsTickets"')[1];
for (const key of ['←', '→', 'F2', 'F3', 'F4', 'Esc']) assert(legendMarkup.includes(key), 'static bottom legend lists ' + key);
const legend = new Element('footer');
elements.scanKds.append(elements.scanKdsTickets, legend);
const storage = {};
const sessionStorage = {getItem: key => storage[key] ?? null, setItem: (key, value) => { storage[key] = value; }};
const panel = new Element('div'); panel.className = 'scan-view-kds';
const document = {
    fullscreenElement: panel,
    getElementById: id => elements[id], createElement: tag => new Element(tag), createElementNS: (ns, tag) => new Element(tag),
    createTextNode: text => { const node = new Element('#text'); node.textContent = text; return node; },
    querySelectorAll(selector) {
        const attribute = selector.includes('data-kds-since') ? 'kdsSince' : 'kdsStart';
        return all(elements.scanKds).filter(node => node.dataset[attribute] !== undefined);
    },
};
let now = 1_000_000;
const DateMock = {now: () => now};
const product = (id, name, category, expected, picked) => ({asset_type_id: id, name, category, expected, identifier: null, state: {picked_quantity: picked}});
const products = new Map([
    [1, product(1, 'QL5', 'Console', 1, 0)],
    [2, product(2, 'XLR 25\'', 'Signal-XLR', 10, 4)],
    [3, product(3, 'UPJunior', 'Speaker', 2, 2)],
]);
const warnings = new Map();
const box = {value: ''};
function load() {
    elements.scanKdsTickets.replaceChildren();
    const context = vm.createContext({document, panel, box, products, warnings, sessionStorage, sessionStorageKey: 'k', Date: DateMock, JSON, Math, Number, String, fields: {pick: 'picked_quantity'}, operation: () => 'pick', form: {}, allComplete: false, finishedComplete: false, focus() {},
        setScanView(mode) { panel.className = 'scan-view-' + mode; }});
    vm.runInContext(renderSource + '\nthis.setLast = id => { lastScanned = id; };', context);
    context.renderProducts();
    return context;
}
let context = load();
function activeRail() {
    assert.strictEqual(elements.scanKds.children.at(-1), legend, 'render leaves the bottom legend in place');
    assert(elements.scanKds.children.includes(elements.scanKdsTickets));
    const [rail] = elements.scanKdsTickets.children;
    assert.strictEqual(elements.scanKdsTickets.children.length, 1);
    assert(rail.classList.contains('kds-rail'));
    return rail;
}
function press(key, options = {}) {
    const event = {key, target: box, preventDefault() { this.defaultPrevented = true; }, ...options};
    context.kdsKeydown(event);
    return !!event.defaultPrevented;
}
const selected = () => activeRail().children.filter(card => card.classList.contains('kds-ticket-current'));
const snapshot = () => JSON.stringify([[...products], [...warnings], context.allComplete, context.finishedComplete]);

const rail = activeRail();
assert.strictEqual(rail.children.length, 2);
assert.match(rail.children[0].className, /kds-ticket-fresh/);
assert.match(rail.children[0].className, /kds-ticket-current/);
assert.match(rail.children[0].text, /#101/);
assert.match(rail.children[0].text, /Console/);
assert.match(rail.children[1].text, /XLR 25'/);
assert.match(rail.children[1].text, /4\/10/);
assert(!all(elements.scanKds).some(node => /<|innerHTML/.test(node.className)));

now += 6 * 60 * 1000;
context.kdsTick();
assert.match(rail.children[0].className, /kds-ticket-aging/, 'timers escalate to amber after five minutes');
assert.strictEqual(rail.children[0].children[0].children[1].textContent, '06:00');
now += 5 * 60 * 1000;
context.kdsTick();
assert.match(rail.children[0].className, /kds-ticket-late/, 'timers escalate to red after ten minutes');

warnings.set(2, 'Not on this order');
context.renderProducts();
const xlr = activeRail().children[1];
assert.match(xlr.text, /Not on this order/, 'scan warnings show on the ticket line');
assert(all(xlr).some(node => /kds-line-warn/.test(node.className)));
const before = snapshot();
function ignore(key, options) {
    const prior = activeRail().text, selection = selected().map(card => card.text);
    assert.strictEqual(press(key, options), false, key + ' should pass through');
    assert.strictEqual(activeRail().text, prior);
    assert.deepStrictEqual(selected().map(card => card.text), selection);
}
document.fullscreenElement = null;
ignore('F2');
document.fullscreenElement = panel;
panel.className = 'scan-view-single';
ignore('F3');
panel.className = 'scan-view-kds';
for (const flag of ['shiftKey', 'ctrlKey', 'altKey', 'metaKey', 'isComposing']) ignore('F2', {[flag]: true});
press('F2', {repeat: true});
assert.strictEqual(activeRail().children.length, 2, 'holding F2 must not bump more tickets');
box.value = 'barcode';
ignore('ArrowRight');
assert.strictEqual(box.value, 'barcode');
box.value = '';
ignore('Escape');
assert.strictEqual(panel.className, 'scan-view-kds');

assert(press('ArrowRight'));
assert.strictEqual(selected().length, 1);
assert.match(selected()[0].text, /XLR/);
assert(press('ArrowLeft'));
assert.match(selected()[0].text, /Console/);
press('ArrowRight');
assert(press('F2'));
assert.strictEqual(activeRail().children.length, 1);
assert.match(activeRail().text, /Console/, 'F2 bumps the selected category, not the first one');
now += 1000;
press('F2');
assert.strictEqual(activeRail().children.length, 0, 'all bumped leaves the rail empty');
context = load();
assert.strictEqual(activeRail().children.length, 0, 'manual bumps survive a same-tab reload');
assert(press('F3'));
assert.strictEqual(activeRail().children.length, 1);
assert.match(activeRail().text, /Console/, 'F3 returns the latest bump to the active rail');
press('F3');
assert.match(activeRail().text, /XLR/);
press('F3');
assert.match(activeRail().text, /Speaker/, 'F3 can also recall an automatically completed ticket');
assert.strictEqual(snapshot(), before, 'controls leave picked counts, targets, warnings and completion unchanged');
context = load();
assert.match(activeRail().text, /Speaker/, 'a manually recalled completed ticket stays active after reload');

products.get(1).state.picked_quantity = 1;
context.setLast(1);
context.renderProducts();
assert.doesNotMatch(activeRail().text, /Console/, 'completing a category bumps it automatically');
assert.match(activeRail().text, /Speaker/, 'a different category changing does not cancel manual recall');
press('F3');
assert(all(activeRail()).some(node => node.classList.contains('kds-line-last')), 'last scanned line is highlighted');

// An unfinished, manually hidden ticket reappears on each kind of line change.
function bumpXlr() {
    for (let i = 0; i < activeRail().children.length && !selected()[0].text.includes('XLR'); i++) press('ArrowLeft');
    for (let i = 0; i < activeRail().children.length && !selected()[0].text.includes('XLR'); i++) press('ArrowRight');
    assert.match(selected()[0].text, /XLR/);
    press('F2');
    assert.doesNotMatch(activeRail().text, /XLR/);
}
for (const change of [() => warnings.clear(), () => products.get(2).expected++, () => products.get(2).state.picked_quantity++]) {
    bumpXlr();
    change();
    context.renderProducts();
    assert.match(activeRail().text, /XLR/);
}
assert(press('F4'));
assert.strictEqual(panel.className, 'scan-view-single');
assert.strictEqual(document.fullscreenElement, panel);

assert(source.includes("$scanOperation === 'pick' && projects_operation_kds_enabled()"), 'KDS is only offered on Pick when enabled');
assert(!source.includes('innerHTML'));
console.log('KDS view checks passed');
