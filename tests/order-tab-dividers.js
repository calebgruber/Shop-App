const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const source = fs.readFileSync(__dirname + '/../modules/projects/shows/_tab_order.php', 'utf8');
const filterSource = source.slice(source.indexOf('    function filter() {'), source.indexOf('    function collect() {'));
const collectSource = source.slice(source.indexOf('    function collect() {'), source.indexOf('    function totals() {'));
assert(filterSource.includes("tr[data-divider]") && collectSource.includes("tr[data-id]"));
assert(source.includes('Save as new revision') && source.includes('>Save draft<') && source.includes('Viewing Revision '));
assert(source.includes("'Unsaved changes'") && source.includes("'Saving…'") && source.includes("'Error · not saved'"));

const rows = [];
const divider = (category) => ({dataset: {divider: '1', category}, hidden: false, count: {textContent: ''}, querySelector() { return this.count; }});
const product = (id, category, name, checked) => ({
    dataset: {id: String(id), category, search: name.toLowerCase(), available: '1', untracked: '0'},
    hidden: false, include: {checked}, fields: {required_quantity: checked ? '2' : '0'},
    querySelector(sel) { return sel === '[data-field=include]' ? this.include : null; },
    querySelectorAll() { return checked ? [{dataset: {field: 'include'}}, {dataset: {field: 'required_quantity'}, value: '2'}] : []; },
});
rows.push(divider('Audio'), product(1, 'Audio', 'Speaker', true), product(2, 'Audio', 'Mixer', false),
    divider('Lighting'), product(3, 'Lighting', 'Spot', false));
rows.forEach((row, i) => { row.nextElementSibling = rows[i + 1] || null; });
const body = {querySelectorAll(sel) {
    if (sel === 'tr[data-divider]') return rows.filter(r => r.dataset.divider);
    if (sel === 'tr[data-id]') return rows.filter(r => r.dataset.id);
    throw new Error('Unexpected selector ' + sel);
}};
const inputs = {orderSearch: {value: ''}, orderCategory: {value: ''}, orderScope: {value: 'all'}};
const document = {getElementById(id) { return inputs[id]; }};
const context = vm.createContext({document, body});
vm.runInContext(filterSource + collectSource + '\nthis.filter = filter; this.collect = collect;', context);

context.filter();
assert.strictEqual(rows[0].hidden, false);
assert.strictEqual(rows[0].count.textContent, '2 products · 1 on order');
assert.strictEqual(rows[3].count.textContent, '1 product · 0 on order');

inputs.orderSearch.value = 'speaker';
context.filter();
assert.strictEqual(rows[0].hidden, false, 'divider with a visible product stays');
assert.strictEqual(rows[0].count.textContent, '1 of 2 products · 1 on order');
assert.strictEqual(rows[3].hidden, true, 'empty divider is hidden');

inputs.orderSearch.value = '';
inputs.orderScope.value = 'order';
context.filter();
assert.strictEqual(rows[3].hidden, true);
assert.strictEqual(rows[2].hidden, true);

const lines = context.collect();
assert.strictEqual(lines.length, 1, 'dividers are never collected as lines');
assert.strictEqual(lines[0].asset_type_id, 1);
console.log('Order tab category divider tests passed.');
