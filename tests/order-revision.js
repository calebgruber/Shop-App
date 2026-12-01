const fs = require('fs');
const vm = require('vm');
const assert = require('assert');
const source = fs.readFileSync(__dirname + '/../modules/projects/shows/_tab_order.php', 'utf8');
const totalsSource = source.slice(source.indexOf('    function totals() {'), source.indexOf('    function render(lines) {'));
const labelSource = source.slice(source.indexOf('    const quantityLabel ='), source.indexOf('\n', source.indexOf('    const quantityLabel =')));
function row(id, required, spare, included = true, note = '') {
    const classes = new Set();
    const fields = {
        '[data-field=include]': {checked: included},
        '[data-field=required_quantity]': {value: String(required)},
        '[data-field=spare_quantity]': {value: String(spare)},
        '[data-field=rental_price]': {value: '10'},
        '[data-field=notes]': {value: note},
        '[data-total]': {textContent: ''}, '[data-rental]': {textContent: ''},
        '[data-removed]': {hidden: true},
    };
    return {dataset: {id: String(id), available: '100'}, fields, classes,
        classList: {toggle(name, on) { on ? classes.add(name) : classes.delete(name); }}, querySelector(selector) {
        assert(fields[selector], 'Unexpected selector ' + selector);
        return fields[selector];
    }};
}
const rows = [row(1, 8, 1, true, 'Check cable'), row(2, 0, 0, false), row(3, 4, 0, true, '  '), row(4, 2, 3)];
const comparison = {revision_number: 1, lines: [
    {asset_type_id: 1, required_quantity: 5, spare_quantity: 2},
    {asset_type_id: 2, required_quantity: 3, spare_quantity: 1},
    {asset_type_id: 3, required_quantity: 4, spare_quantity: 0},
]};
rows.push(row(5, 3, 2, true, 'Note on unchanged total'));
comparison.lines.push({asset_type_id: 5, required_quantity: 4, spare_quantity: 1});
const total = {};
const context = vm.createContext({comparison, historical: true, canPrice: true,
    body: {querySelectorAll: () => rows}, document: {getElementById: () => total}});
vm.runInContext(labelSource + totalsSource + '\nthis.totals = totals;', context);
context.totals();
assert.strictEqual(rows[0].fields['[data-total]'].textContent, '9 (+2)');
assert(rows[0].classes.has('order-increase'));
assert(rows[0].classes.has('order-note'), 'notes take blue precedence while increase remains marked');
assert.strictEqual(rows[1].fields['[data-total]'].textContent, '0 (-4)');
assert.strictEqual(rows[1].dataset.removed, '1');
assert(rows[1].classes.has('order-decrease'));
assert.strictEqual(rows[1].fields['[data-removed]'].hidden, false);
assert.strictEqual(rows[1].fields['[data-rental]'].textContent, '—', 'removed rows never imply a current rental price');
assert.strictEqual(rows[2].fields['[data-total]'].textContent, '4');
assert.strictEqual(rows[2].classes.size, 0, 'unchanged rows and whitespace-only notes have no highlight');
assert.strictEqual(rows[3].fields['[data-total]'].textContent, '5 (+5)');
assert.strictEqual(rows[4].fields['[data-total]'].textContent, '5', 'offsetting changes show no total delta');
assert(rows[4].classes.has('order-note') && !rows[4].classes.has('order-increase') && !rows[4].classes.has('order-decrease'));
assert.strictEqual(total.textContent, 'Order rental total: 230.00', 'removals do not affect rental totals');
context.historical = false;
context.totals();
assert.strictEqual(rows[1].fields['[data-total]'].textContent, '0 (-4)', 'draft uses frozen comparison, not autosave');
context.comparison = null;
context.totals();
assert.strictEqual(rows[0].fields['[data-total]'].textContent, '9', 'first revision has no delta');
assert(!rows[0].classes.has('order-increase'), 'stale increase highlight clears');
assert(rows[0].classes.has('order-note'), 'notes remain highlighted without a comparison');
assert(!rows[1].classes.has('order-decrease'), 'stale decrease highlight clears');
assert.strictEqual(rows[1].dataset.removed, '0');
rows[0].fields['[data-field=notes]'].value = '';
context.totals();
assert(!rows[0].classes.has('order-note'), 'removing a note clears its highlight');
assert(!source.includes('data-delta'), 'required and spare columns do not render deltas');
assert(source.indexOf('tr.order-note > td') > source.indexOf('tr.order-decrease > td'), 'blue note highlight takes precedence');
console.log('Order revision quantity UI tests passed.');
