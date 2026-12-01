const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const source = fs.readFileSync(__dirname + '/../modules/projects/shows/_tab_order.php', 'utf8');
const totalsSource = source.slice(source.indexOf('    function totals() {'), source.indexOf('    function render(lines) {'));
const labelSource = source.slice(source.indexOf('    const quantityLabel ='), source.indexOf('\n', source.indexOf('    const quantityLabel =')));
function row(id, required, spare, included = true) {
    const fields = {
        '[data-field=include]': {checked: included},
        '[data-field=required_quantity]': {value: String(required)},
        '[data-field=spare_quantity]': {value: String(spare)},
        '[data-field=rental_price]': {value: '10'},
        '[data-delta="required_quantity"]': {textContent: ''},
        '[data-delta="spare_quantity"]': {textContent: ''},
        '[data-total]': {textContent: ''}, '[data-rental]': {textContent: ''},
        '[data-removed]': {hidden: true},
    };
    return {dataset: {id: String(id), available: '100'}, fields, querySelector(selector) {
        assert(fields[selector], 'Unexpected selector ' + selector);
        return fields[selector];
    }};
}
const rows = [row(1, 8, 1), row(2, 0, 0, false), row(3, 4, 0), row(4, 2, 3)];
const comparison = {revision_number: 1, lines: [
    {asset_type_id: 1, required_quantity: 5, spare_quantity: 2},
    {asset_type_id: 2, required_quantity: 3, spare_quantity: 1},
    {asset_type_id: 3, required_quantity: 4, spare_quantity: 0},
]};
const total = {};
const context = vm.createContext({comparison, historical: true, canPrice: true,
    body: {querySelectorAll: () => rows}, document: {getElementById: () => total}});
vm.runInContext(labelSource + totalsSource + '\nthis.totals = totals;', context);
context.totals();
assert.strictEqual(rows[0].fields['[data-total]'].textContent, '9 (+2)');
assert.strictEqual(rows[0].fields['[data-delta="required_quantity"]'].textContent, ' (+3)');
assert.strictEqual(rows[0].fields['[data-delta="spare_quantity"]'].textContent, ' (-1)');
assert.strictEqual(rows[1].fields['[data-total]'].textContent, '0 (-4)');
assert.strictEqual(rows[1].dataset.removed, '1');
assert.strictEqual(rows[1].fields['[data-removed]'].hidden, false);
assert.strictEqual(rows[1].fields['[data-rental]'].textContent, '—', 'removed rows never imply a current rental price');
assert.strictEqual(rows[2].fields['[data-total]'].textContent, '4');
assert.strictEqual(rows[3].fields['[data-total]'].textContent, '5 (+5)');
assert.strictEqual(total.textContent, 'Order rental total: 180.00', 'removals do not affect rental totals');
context.historical = false;
context.totals();
assert.strictEqual(rows[1].fields['[data-total]'].textContent, '0 (-4)', 'draft uses frozen comparison, not autosave');
context.comparison = null;
context.totals();
assert.strictEqual(rows[0].fields['[data-total]'].textContent, '9', 'first revision has no delta');
assert.strictEqual(rows[0].fields['[data-delta="required_quantity"]'].textContent, '');
assert.strictEqual(rows[1].dataset.removed, '0');
console.log('Order revision quantity UI tests passed.');
