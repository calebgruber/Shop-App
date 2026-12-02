const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const source = fs.readFileSync(__dirname + '/../modules/projects/shows/_tab_scan.php', 'utf8');
const start = source.indexOf("    const search = document.getElementById('scanItemSearch')");
const end = source.indexOf("    box?.addEventListener('keydown'", start);
assert(start >= 0 && end > start);
const script = source.slice(start, end).replace(/<\?= json_encode\(\$endpoint,JSON_HEX_TAG\) \?>/, "'/operations/pick?show_id=1'");

class Element {
    constructor() { this.children = []; this.listeners = {}; this.value = ''; this.textContent = ''; this.disabled = false; }
    addEventListener(name, fn) { this.listeners[name] = fn; }
    replaceChildren(...children) { this.children = children; }
    append(child) { this.children.push(child); }
}
const elements = Object.fromEntries(['scanItemSearch','scanItemResults','scanItemSearchStatus'].map(id => [id, new Element()]));
const requests = [], recorded = [];
const context = vm.createContext({
    document: {getElementById: id => elements[id], createElement: () => new Element()},
    fetch: url => new Promise(resolve => requests.push({url, resolve})),
    URLSearchParams, setTimeout, clearTimeout, recordItem: item => recorded.push(item),
});
vm.runInContext(script + '\nthis.searchItems = searchItems;', context);

(async () => {
    elements.scanItemSearch.value = 'washer';
    const first = context.searchItems();
    assert(requests[0].url.includes('operations_api=items') && requests[0].url.includes('q=washer'));
    elements.scanItemSearch.value = 'new';
    const second = context.searchItems();
    requests[1].resolve({ok:true, json:async () => ({items:[{id:7,name:'<unsafe>',tag:'TAG',serial:'SERIAL',tracking_mode:'serial',archived:0}],more:true})});
    await second;
    assert.strictEqual(elements.scanItemResults.children[0].textContent, '<unsafe> · TAG · Serial: SERIAL · serial · Stock #7');
    assert.strictEqual(elements.scanItemResults.children[1].textContent, 'Next results');
    requests[0].resolve({ok:true, json:async () => ({items:[],more:false})});
    await first;
    assert.strictEqual(elements.scanItemResults.children.length, 2, 'stale results do not replace newer search');
    elements.scanItemResults.children[1].listeners.click();
    assert(requests[2].url.includes('offset=50'));
    requests[2].resolve({ok:true, json:async () => ({items:[{id:8,name:'Other',tag:'TAG',serial:'',tracking_mode:'bulk',archived:0}],more:false})});
    await new Promise(resolve => setImmediate(resolve));
    assert.strictEqual(elements.scanItemResults.children[1].textContent, 'Previous results');
    elements.scanItemSearch.value = 'other';
    elements.scanItemResults.children[0].listeners.click();
    assert.strictEqual(recorded.length, 1, 'clicking a search result counts as one scan');
    assert.deepStrictEqual({...recorded[0]}, {asset_id: '8'}, 'search scans send only the stock item, never an order change');
    assert.strictEqual(elements.scanItemSearch.value, '', 'search box clears after a search scan');
    assert.strictEqual(elements.scanItemResults.children.length, 0);
    elements.scanItemSearch.listeners.input();
    assert.strictEqual(recorded.length, 1, 'typing does not record a scan');
    clearTimeout(vm.runInContext('searchTimer', context));
    const failed = context.searchItems();
    requests[3].resolve({ok:false});
    await failed;
    assert.match(elements.scanItemSearchStatus.textContent, /unavailable/);
    console.log('Operation stock search checks passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
