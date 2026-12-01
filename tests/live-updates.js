// Live updates: relevance + unsaved-input detection from assets/js/app.js.  Usage: node tests/live-updates.js
const fs = require('fs');
const vm = require('vm');
const assert = require('assert');

const source = fs.readFileSync(__dirname + '/../assets/js/app.js', 'utf8');
const pure = source.slice(source.indexOf('/* live:pure:start */'), source.indexOf('/* live:pure:end */'));
assert(pure.includes('function liveRelevant(') && pure.includes('function liveDirty('));
const context = vm.createContext({Map});
vm.runInContext(pure + '\nthis.api = {liveRelevant, liveEditable, liveSnapshot, liveDirty, liveNextPath};', context);
const {liveRelevant, liveSnapshot, liveDirty, liveNextPath, liveEditable} = context.api;

const change = (action, module, id = null) => ({action, module, entity_id: id, entity_type: null, self: false});
const show = {module: 'projects', page: 'shows', ids: [5], user: 3};
const list = {module: 'projects', page: 'shows', ids: [], user: 3};
const home = {module: null, page: 'home', ids: [], user: 3};
const account = {module: null, page: 'account', ids: [], user: 3};

// global / settings / roles affect every page
for (const ctx of [show, list, home, account]) {
    assert.strictEqual(liveRelevant(change('system.migrations', 'global'), ctx), true);
    assert.strictEqual(liveRelevant(change('settings.update', 'admin'), ctx), true);
    assert.strictEqual(liveRelevant(change('setting.update', 'admin'), ctx), true);
    assert.strictEqual(liveRelevant(change('role.update', 'admin', 2), ctx), true);
}
// changes to the current user's own account
assert.strictEqual(liveRelevant(change('user.update', 'admin', 3), account), true);
assert.strictEqual(liveRelevant(change('user.update', 'admin', 4), account), false);
// detail pages: only their own ids
assert.strictEqual(liveRelevant(change('project.update', 'projects', 5), show), true);
assert.strictEqual(liveRelevant(change('project.update', 'projects', 6), show), false);
assert.strictEqual(liveRelevant(change('project.operation', 'projects', 5), show), true);
assert.strictEqual(liveRelevant(change('asset.update', 'assets', 5), show), false);
// list pages: any change in the module except scans
assert.strictEqual(liveRelevant(change('project.update', 'projects', 9), list), true);
assert.strictEqual(liveRelevant(change('project.operation', 'projects', 9), list), false);
assert.strictEqual(liveRelevant(change('maintenance.update', 'maintenance', 9), list), false);
// home: projects + maintenance, no scans; other system pages ignore module changes
assert.strictEqual(liveRelevant(change('project.update', 'projects', 1), home), true);
assert.strictEqual(liveRelevant(change('maintenance.message', 'maintenance', 1), home), true);
assert.strictEqual(liveRelevant(change('asset.update', 'assets', 1), home), false);
assert.strictEqual(liveRelevant(change('project.operation', 'projects', 1), home), false);
assert.strictEqual(liveRelevant(change('project.update', 'projects', 1), account), false);

// unsaved-input detection
const option = (value, selected) => ({value, selected, defaultSelected: selected});
const el = (tagName, props = {}) => Object.assign({tagName, hasAttribute: name => !!(props.attrs || {})[name]}, props);
const text = el('INPUT', {type: 'text', value: 'a', defaultValue: 'a'});
const hidden = el('INPUT', {type: 'hidden', value: 'x'});
const box = el('INPUT', {type: 'checkbox', checked: false, defaultChecked: false});
const area = el('TEXTAREA', {value: '', defaultValue: ''});
const select = el('SELECT', {options: [option('1', true), option('2', false)]});
const pw = el('INPUT', {type: 'password', value: ''});
const editable = el('DIV', {isContentEditable: true, innerHTML: '<p>x</p>'});
const ignored = el('INPUT', {type: 'text', value: '', attrs: {'data-live-ignore': true}});
const all = [text, hidden, box, area, select, pw, editable, ignored];
assert.strictEqual(liveEditable(hidden), false);
assert.strictEqual(liveEditable(ignored), false);
const snap = liveSnapshot(all);
assert.strictEqual(snap.size, 6);
assert.strictEqual(liveDirty(snap, all), false);
hidden.value = 'changed by script';
ignored.value = 'typed';
assert.strictEqual(liveDirty(snap, all), false, 'hidden/ignored controls never count');
for (const [mutate, undo] of [
    [() => { text.value = 'b'; }, () => { text.value = 'a'; }],
    [() => { box.checked = true; }, () => { box.checked = false; }],
    [() => { area.value = 'hello'; }, () => { area.value = ''; }],
    [() => { select.options[0].selected = false; select.options[1].selected = true; }, () => { select.options[0].selected = true; select.options[1].selected = false; }],
    [() => { pw.value = 'secret'; }, () => { pw.value = ''; }],
    [() => { editable.innerHTML = '<p>y</p>'; }, () => { editable.innerHTML = '<p>x</p>'; }],
]) {
    mutate();
    assert.strictEqual(liveDirty(snap, all), true);
    undo();
    assert.strictEqual(liveDirty(snap, all), false);
}
// a value set by a widget before the snapshot is clean; controls added later compare with their default
const widget = el('INPUT', {type: 'text', value: '2026-01-01', defaultValue: ''});
const snap2 = liveSnapshot([widget]);
assert.strictEqual(liveDirty(snap2, [widget]), false);
const added = el('INPUT', {type: 'text', value: '', defaultValue: ''});
assert.strictEqual(liveDirty(snap2, [widget, added]), false);
added.value = 'typed';
assert.strictEqual(liveDirty(snap2, [widget, added]), true);

// sign-in redirect target
assert.strictEqual(liveNextPath('/rms/projects/shows/5', '/rms'), '/projects/shows/5');
assert.strictEqual(liveNextPath('/assets/', ''), '/assets');
assert.strictEqual(liveNextPath('/', ''), null);
assert.strictEqual(liveNextPath('//evil.example/x', ''), null);

// Neither native nor fallback fullscreen may be interrupted by automatic reload.
const overlay = source.match(/function overlayOpen\(\) \{[\s\S]*?\n    \}/)[0];
const doc = {fullscreenElement: null, querySelector: () => null};
const overlayContext = vm.createContext({doc});
vm.runInContext(overlay + '\nthis.overlayOpen = overlayOpen;', overlayContext);
assert.strictEqual(overlayContext.overlayOpen(), false);
doc.fullscreenElement = {};
assert.strictEqual(overlayContext.overlayOpen(), true);
doc.fullscreenElement = null;
for (const selector of ['.availability-fullscreen-fallback', '#availability-panel[aria-busy="true"]']) {
    doc.querySelector = query => query.split(', ').includes(selector) ? {} : null;
    assert.strictEqual(overlayContext.overlayOpen(), true, selector + ' blocks automatic reload');
}

console.log('live updates: ok');
