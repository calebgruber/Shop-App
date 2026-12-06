const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const source = fs.readFileSync(__dirname + '/../modules/projects/shows/_tab_scan.php', 'utf8');
const renderSource = source.slice(source.indexOf('    function barcodeGraphic(code, className) {'), source.indexOf('    const receiptIds ='));
const keySource = source.slice(source.indexOf("    box?.addEventListener('keydown'"), source.indexOf("    retry.addEventListener"));
const viewSource = source.slice(source.indexOf('    function setScanView(mode, remember = true)'), source.indexOf("    document.getElementById('scanFinish')?.addEventListener"));
assert(renderSource.includes('function barcodeGraphic(') && renderSource.includes('function renderProducts()') && keySource.includes("addEventListener('keydown'"));

class Element {
    constructor() {
        this.children = []; this.textContent = ''; this.className = '';
        this.classList = {add: name => { this.className += ' ' + name; }};
        this.style = {setProperty() {}};
    }
    append(...children) { this.children.push(...children); }
    replaceChildren(...children) { this.children = children; }
    setAttribute(name, value) { (this.attrs ||= {})[name] = value; }
}
const elements = Object.fromEntries(['scanProductCards', 'scanSingleProduct', 'scanClearWarnings'].map(id => [id, new Element()]));
elements.scanClearWarnings.addEventListener = function (name, callback) { this.callback = callback; };
let finishClicks = 0, keyHandler;
elements.scanFinish = {click() { finishClicks++; }};
const box = {value: '', setAttribute(name, value) { this[name] = value; }, removeAttribute(name) { delete this[name]; }, addEventListener(name, handler) { keyHandler = handler; }};
const panel = {classList: {contains(name) { return name === 'scan-view-single'; }}};
const document = {fullscreenElement: panel, getElementById(id) { return elements[id]; }, createElement() { return new Element(); }, createElementNS() { return new Element(); }, createTextNode(text) { const node = new Element(); node.textContent = text; return node; }};
const product = (id, name, actual) => ({asset_type_id: id, name, category: 'Audio', expected: 2, identifier: id === 1 ? {label: 'SKU', value: '<123>'} : {label: 'Example stock tag (verify stock)', value: 'TAG-2'}, state: {picked_quantity: actual}});
const products = new Map([[2, product(2, 'Beta', 0)], [1, product(1, 'Alpha', 1)]]);
const warnings = new Map(), fields = {pick: 'picked_quantity'}, operation = () => 'pick', form = {};
const localStorageWrites = [];
const localStorage = {getItem() { return null; }, setItem(key, value) { localStorageWrites.push(value); }};
const context = vm.createContext({document, panel, box, products, warnings, fields, operation, form, localStorage, localStorageWrites, allComplete: false, finishedComplete: false});
context.focus = () => {};
vm.runInContext(renderSource + '\nthis.renderProducts = renderProducts;', context);
vm.runInContext(keySource, context);
const clearListener = source.match(/    document\.getElementById\('scanClearWarnings'\)\.addEventListener[^\n]+/);
assert(clearListener);
vm.runInContext(clearListener[0], context);

const stageMain = () => elements.scanSingleProduct.children[0].children[1].children[0];
const stageProgress = () => elements.scanSingleProduct.children[0].children[1].children[1];
context.renderProducts();
assert.strictEqual(elements.scanSingleProduct.children[0].className, 'scan-single-stage scan-product-yellow');
assert.match(stageMain().children[2].textContent, /Alpha/);
assert.strictEqual(stageMain().children[3].children[1].textContent, '<123>');
assert.strictEqual(stageProgress().children[1].textContent, '1 / 2');
assert.strictEqual(stageProgress().children[0].textContent, 'Scanned / required');
assert.match(elements.scanProductCards.children[0].children[0].children[0].children[0].textContent, /Beta/);
assert.strictEqual(elements.scanProductCards.children[0].children[0].children[2].textContent, 'Example stock tag (verify stock): TAG-2');
products.get(2).barcode = {value: 'TAG-2', width: 120, height: 84, bars: [[10, 8, 2, 20]]};
context.renderProducts();
const heading = elements.scanProductCards.children[0].children[0].children[0];
assert.match(heading.children[0].textContent, /Beta/);
assert.match(heading.children[1].className, /scan-card-barcode/);
assert.match(heading.children[1].attrs['aria-label'], /Focus to enlarge/);
delete products.get(2).barcode;
assert(!source.includes('scanGiantFeedback'), 'no persistent warning icon in the scanner');
assert(source.includes('html[data-bs-theme="dark"] #showScanPanel:fullscreen'), 'fullscreen stage has explicit dark-theme surfaces');
assert(source.includes('var(--tblr-bg-surface'), 'stage surfaces use theme-aware Tabler variables');
products.get(1).state.picked_quantity = 2;
context.renderProducts();
assert.match(stageMain().children[2].textContent, /Beta/);
products.get(2).state.picked_quantity = 2;
context.renderProducts();
assert.match(elements.scanSingleProduct.children[0].children[0].textContent, /All items are ready/);
const event = {key: 'Enter', preventDefault() { this.prevented = true; }};
keyHandler(event);
assert.strictEqual(event.prevented, true);
assert.strictEqual(finishClicks, 1);
context.finishedComplete = true;
context.renderProducts();
assert.match(elements.scanSingleProduct.children[0].children[0].textContent, /Session complete/);
keyHandler({key: 'Enter', preventDefault() { throw new Error('finished session was repeated'); }});
assert.strictEqual(finishClicks, 1);
context.finishedComplete = false;
box.value = 'ITEM-123';
keyHandler({key: 'Enter', preventDefault() { throw new Error('barcode was intercepted'); }});
assert.strictEqual(finishClicks, 1);
box.value = '';
warnings.set(2, 'Scan warning');
context.renderProducts();
assert.strictEqual(elements.scanClearWarnings.hidden, false);
keyHandler({key: 'Enter', preventDefault() { throw new Error('warning was ignored'); }});
assert.match(stageMain().children[2].textContent, /Beta/);
document.fullscreenElement = null;
elements.scanClearWarnings.callback();
assert.strictEqual(warnings.size, 0);
assert.strictEqual(elements.scanClearWarnings.hidden, true);
keyHandler({key: 'Enter', preventDefault() { throw new Error('non-fullscreen Enter was intercepted'); }});
assert.strictEqual(finishClicks, 1);
let singleView = true;
panel.classList = {
    contains(name) { return name === 'scan-view-single' && singleView; },
    toggle(name, enabled) { if (name === 'scan-view-single') singleView = enabled; },
};
for (const id of ['scanViewSingle', 'scanViewCards']) {
    elements[id] = {attributes: {}, classList: {toggle() {}}, setAttribute(name, value) { this.attributes[name] = value; }, addEventListener(name, callback) { this.callback = callback; }};
}
context.focus = () => {};
vm.runInContext(viewSource, context);
elements.scanViewCards.callback();
assert.strictEqual(context.localStorageWrites.at(-1), 'cards', 'chosen view is remembered');
const writes = localStorageWrites.length;
vm.runInContext("setScanView('kds', false); setScanView('kds');", context);
assert.strictEqual(localStorageWrites.length, writes, 'a saved KDS choice survives screens without the KDS button');
assert.strictEqual(singleView, true);
elements.scanViewCards.callback();
assert.strictEqual(singleView, false);
assert.strictEqual(elements.scanViewCards.attributes['aria-pressed'], 'true');
document.fullscreenElement = panel;
keyHandler({key: 'Enter', preventDefault() { throw new Error('card view Enter was intercepted'); }});
assert.strictEqual(finishClicks, 1);
elements.scanViewSingle.callback();
assert.strictEqual(singleView, true);
assert.strictEqual(elements.scanViewSingle.attributes['aria-pressed'], 'true');
keyHandler({key: 'Enter', repeat: true, preventDefault() { throw new Error('repeated key was intercepted'); }});
products.clear();
context.renderProducts();
keyHandler({key: 'Enter', preventDefault() { throw new Error('empty order was treated as complete'); }});
assert.strictEqual(finishClicks, 1);
products.set(1, product(1, 'Alpha', 1));
products.get(1).barcode = {value: 'TAG-1', width: 10, height: 4, bars: [[0, 0, 1, 4], [2, 0, 1, 4]]};
context.renderProducts();
const alphaCard = elements.scanProductCards.children.map(column => column.children[0]).find(card => card.children[0].children[0].textContent === 'Alpha');
const barcode = alphaCard.children[0].children[1].children[0];
assert(barcode, 'operation card shows the item barcode');
assert.strictEqual(barcode.attrs.viewBox, '0 0 10 4');
assert.strictEqual(barcode.children.length, 3, 'title plus one rect per bar');
delete products.get(1).barcode;
context.renderProducts();
assert.strictEqual(elements.scanProductCards.children[0].children[0].children[0].children.length, 1, 'no barcode when none is supplied');
const stableStage = elements.scanSingleProduct.children[0], stableCard = elements.scanProductCards.children[0];
context.renderProducts();
assert.strictEqual(elements.scanSingleProduct.children[0], stableStage, 'unchanged live polls keep the single-item stage (no flicker)');
assert.strictEqual(elements.scanProductCards.children[0], stableCard, 'unchanged live polls keep the cards');
products.get(1).state.picked_quantity = 0;
context.renderProducts();
assert.notStrictEqual(elements.scanSingleProduct.children[0], stableStage, 'count changes re-render');
assert(!/scan-stage-in|scan-single-stage::after/.test(source), 'no replayed entrance animation or decorative overlay');

// A remembered KDS preference must not steal focus on the ordinary scanner page.
elements.scanKds = new Element();
const events = {};
panel.addEventListener = (name, callback) => { events['panel:' + name] = callback; };
panel.classList.contains = name => name === 'scan-view-kds';
document.addEventListener = () => {};
box.addEventListener = (name, callback) => { events['box:' + name] = callback; };
box.focus = options => { assert(options.preventScroll); document.activeElement = box; };
const focusSource = source.slice(source.indexOf('    function keepScannerFocused()'), source.indexOf('    function unlockAudio()'));
context.window = {addEventListener(name, callback) { events['window:' + name] = callback; }};
context.requestAnimationFrame = callback => callback();
vm.runInContext(focusSource, context);
for (const event of ['window:focus', 'panel:click', 'box:blur']) {
    document.activeElement = null;
    events[event]();
    assert.strictEqual(document.activeElement, box, event + ' restores scanner focus in KDS');
}
vm.runInContext('syncScannerSuggestions()', context);
assert.strictEqual(box.list, undefined, 'the hidden scan input does not open a datalist popup');
document.fullscreenElement = null;
document.activeElement = null;
events['box:blur']();
assert.strictEqual(document.activeElement, null, 'leaving fullscreen releases the focus lock');
vm.runInContext('syncScannerSuggestions()', context);
assert.strictEqual(box.list, 'scanManualItems', 'ordinary scanner suggestions are restored');
console.log('Fullscreen scanner progression and Enter checks passed');
