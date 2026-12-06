// Run with: node tests/scan-kds.js
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const source = fs.readFileSync(__dirname + '/../modules/projects/shows/_tab_scan.php', 'utf8');
const renderSource = source.slice(source.indexOf('    function barcodeGraphic(code, className) {'), source.indexOf('    const receiptIds ='));
assert(renderSource.includes('function renderKds(') && renderSource.includes('function kdsTick()'));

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
    get text() { return this.textContent + this.children.map(child => child.text).join(' '); }
}
const all = node => [node, ...node.children.flatMap(all)];
const elements = Object.fromEntries(['scanProductCards', 'scanSingleProduct', 'scanClearWarnings', 'scanKds'].map(id => [id, new Element('div')]));
const storage = {};
const sessionStorage = {getItem: key => storage[key] ?? null, setItem: (key, value) => { storage[key] = value; }};
const panel = new Element('div'); panel.className = 'scan-view-kds';
const document = {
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
const context = vm.createContext({document, panel, products, warnings, sessionStorage, sessionStorageKey: 'k', Date: DateMock, JSON, Math, Number, String, fields: {pick: 'picked_quantity'}, operation: () => 'pick', form: {}, allComplete: false, finishedComplete: false, focus() {}});
vm.runInContext(renderSource + '\nthis.renderProducts = renderProducts; this.kdsTick = kdsTick; this.setLast = id => { lastScanned = id; };', context);

context.renderProducts();
const [bar, rail] = elements.scanKds.children;
assert.match(bar.text, /Pick/);
assert.match(bar.text, /Tickets 2/, 'only unfinished categories are on the rail');
assert.match(bar.text, /Items left 7/);
assert.match(bar.text, /Recall \(1\)/, 'finished tickets are bumped into recall');
assert.strictEqual(rail.className, 'kds-rail');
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
const xlr = elements.scanKds.children[1].children[1];
assert.match(xlr.text, /Not on this order/, 'scan warnings show on the ticket line');
assert(all(xlr).some(node => /kds-line-warn/.test(node.className)));
warnings.clear();

products.get(1).state.picked_quantity = 1;
context.setLast(1);
context.renderProducts();
assert.match(elements.scanKds.children[0].text, /Tickets 1/, 'completing a ticket bumps it');
assert.match(elements.scanKds.children[0].text, /Recall \(2\)/);
assert.match(elements.scanKds.children[0].text, /Avg bump/);
const recall = elements.scanKds.children[0].children.at(-1);
recall.listeners.click();
assert.match(elements.scanKds.children[1].text, /Console/, 'recall shows bumped tickets');
assert.match(elements.scanKds.children[1].children[0].className, /kds-ticket-bumped/);
assert(all(elements.scanKds.children[1]).some(node => /kds-line-last/.test(node.className)), 'last scanned line is highlighted');
elements.scanKds.children[0].children.at(-1).listeners.click();

products.get(2).state.picked_quantity = 10;
context.renderProducts();
assert.strictEqual(elements.scanKds.children[1].className, 'kds-empty');
assert.match(elements.scanKds.children[1].text, /All tickets bumped/);
const saved = JSON.parse(storage['k:kds']);
assert(saved.start['t:Console'] && saved.bumped['t:Console'], 'ticket times survive reloads in this browser tab');

products.get(1).state.picked_quantity = 0;
context.renderProducts();
assert.match(elements.scanKds.children[1].text, /Console/, 'a reopened ticket returns to the rail');
assert(!JSON.parse(storage['k:kds']).bumped['t:Console']);

assert(source.includes("$scanOperation === 'pick' && projects_operation_kds_enabled()"), 'KDS is only offered on Pick when enabled');
assert(!source.includes('innerHTML'));
console.log('KDS view checks passed');
