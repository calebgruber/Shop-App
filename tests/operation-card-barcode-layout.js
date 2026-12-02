// Run with: node tests/operation-card-barcode-layout.js
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const source = fs.readFileSync('modules/projects/shows/_tab_scan.php', 'utf8');
const match = source.match(/    function barcodeGraphic\(code, className\) \{[\s\S]*?\n    \}\n    function renderProducts/);
assert.ok(match, 'barcode renderer exists');

function element(name) {
    return {
        name, attributes: {}, children: [], style: {
            properties: {},
            setProperty(key, value) { this.properties[key] = value; },
        },
        setAttribute(key, value) { this.attributes[key] = value; },
        append(child) { this.children.push(child); },
    };
}
const context = {
    document: {
        createElement: element,
        createElementNS: (_namespace, name) => element(name),
    },
};
vm.createContext(context);
vm.runInContext(match[0].replace(/\n    function renderProducts$/, ''), context);

function render(width, height, matrix, className) {
    const wrapper = context.barcodeGraphic({
        value: 'TEST', width, height, matrix, bars: [[10, 8, 2, 20]],
    }, className);
    assert.equal(wrapper.className, 'scan-barcode-scroll');
    assert.equal(wrapper.tabIndex, 0);
    const svg = wrapper.children[0];
    assert.equal(svg.attributes.viewBox, `0 0 ${width} ${height}`);
    assert.equal(svg.attributes.preserveAspectRatio, 'xMinYMid meet');
    assert.equal(svg.attributes.width, String(width));
    assert.equal(svg.attributes.height, String(height));
    assert.equal(svg.children[1].attributes.x, '10');
    assert.equal(svg.children[1].attributes.y, '8');
    return Number(svg.style.properties['--barcode-modules']);
}

const short = render(120, 84, false, 'scan-barcode');
const dense = render(510, 84, false, 'scan-barcode');
const single = render(510, 84, false, 'scan-barcode scan-single-barcode');
const matrix = render(132, 132, true, 'scan-barcode');
const pdf417 = render(510, 96, false, 'scan-barcode');
assert.equal(Math.max(96, short * 1.5), 96, 'short symbols remain small at a 16px root font');
assert.equal(dense * 1.5, 382.5, '255-module symbols get at least 1.5 CSS pixels per module');
assert.equal(single, dense, 'single-product view uses the same module sizing');
assert.equal(matrix, 33, 'matrix modules use the shared renderer’s four-unit scale');
assert.equal(pdf417, dense, 'PDF417 modules use the shared renderer’s two-unit horizontal scale');
assert.match(source, /overflow-x:\s*auto/);
assert.match(source, /width:\s*max\(6rem,\s*calc\(var\(--barcode-modules\)\s*\*\s*1\.5px\)\)/);
assert.match(source, /width:\s*max\(3\.5rem,\s*calc\(var\(--barcode-modules\)\s*\*\s*1\.5px\)\)/);
assert.match(source, /\.scan-card-barcode\s*\{\s*flex:\s*0 0 4\.5rem;\s*width:\s*4\.5rem;/);
assert.match(source, /\.scan-card-barcode \.scan-barcode\s*\{\s*width:\s*100%/);
assert.match(source, /\.scan-card-barcode:focus-within \.scan-barcode\s*\{\s*width:\s*max\(6rem,\s*calc\(var\(--barcode-modules\)\s*\*\s*1\.5px\)\)/);
assert.match(source, /\.scan-product-heading\s*\{\s*display:\s*flex/);
assert.match(source, /\.scan-product h4\s*\{[^}]*font-size:\s*1\.4rem/);
console.log('Operation card barcode layout checks passed');
