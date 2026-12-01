<?php
declare(strict_types=1);
// Checks the visual template editor: page structure (pinned preview, palette, tabs, show picker, CSP nonces)
// and the pure DocumentEditorCore / preview queue logic from modules/reports/editor.js running in Node.
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
$root = dirname(__DIR__);
$command = [PHP_BINARY, $root . '/modules/reports/_documents_test.php', '--editor-html'];
$valuesDisabled = in_array('--values-disabled', $argv, true);
if ($valuesDisabled) $command[] = '--values-disabled';
$process = proc_open($command, [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
fclose($pipes[0]);
$html = stream_get_contents($pipes[1]);
$error = stream_get_contents($pipes[2]);
fclose($pipes[1]);
fclose($pipes[2]);
if (proc_close($process) !== 0 || !preg_match('/id="document-editor-data">(.*?)<\/script>/s', $html, $match)) {
    throw new RuntimeException('Could not render editor fixture: ' . $error);
}
$failures = 0;
$checks = 0;
$check = function (bool $ok, string $label) use (&$failures, &$checks): void {
    $checks++;
    if (!$ok) {
        $failures++;
        fwrite(STDERR, "FAIL: $label\n");
    }
};
$css = file_get_contents($root . '/modules/reports/documents.css');
$check(str_contains($css, '.doc-editor-grid{display:grid;') && str_contains($css, 'position:sticky;top:.5rem;height:calc(100vh - 1rem)'), 'desktop editor grid is pinned to the viewport');
$check((bool) preg_match('/\.doc-editor-palette,\.doc-editor-inspector\{overflow:auto/', $css), 'palette and inspector scroll independently');
$check(str_contains($css, '.doc-editor-stage{order:-1;position:sticky;top:0;z-index:20;height:45vh'), 'small screens pin the preview above the settings');
foreach (['id="document-editor"', 'data-preview-url=', 'id="document-palette"', 'data-add-block="text"', 'data-add-block="logo"', 'data-add-block="spacer"',
    'id="document-live-preview"', 'id="document-stage"', 'id="document-preview-status"', 'role="status"', 'id="document-sample-show"', '>Example data (with changes',
    'data-tab="page"', 'data-tab="header"', 'data-tab="table"', 'data-tab="changes"', 'data-tab="selected"', 'role="tablist"',
    'data-header-style="band"', 'data-header-style="split"', 'data-style="show_logo"', 'data-style="show_notes"', 'data-style="notes_column"', 'data-style="highlight_changes"',
    'data-appearance-preset="ocean"', 'data-appearance-preset="paper"',
    'aria-label="Sheet layouts"', 'doc-layout-thumbnail', 'data-style="show_required"', 'data-style="show_spare"', 'data-style="show_quantity"', 'id="document-column-order"',
    'id="document-report-source"', 'value="standard:asset-utilisation"', 'id="document-report-filters"',
    'data-style="table_header_mode"', 'data-style-array="reference_labels"', 'data-block-action="up"', 'data-block-action="delete"', 'id="document-definition"'] as $needle) {
    $check(str_contains($html, $needle), 'editor page contains ' . $needle);
}
$check(str_contains($html, 'data-block-index="0"') && str_contains($html, 'data-block-type="heading"'), 'initial preview is the server render in editor mode');
$check(!preg_match('/\son[a-z]+="/i', $html), 'no inline event handlers');
$check(preg_match_all('/<script(?![^>]*nonce=)/', $html) === 0, 'every inline script carries the CSP nonce');
$check(!str_contains($html, '<script>'), 'no bare script tags');
$editorSource = file_get_contents($root . '/modules/reports/editor.js');
$check(str_contains($editorSource, "direction: 'horizontal'") && str_contains($editorSource, "filter: '[data-column-id],[data-element-key]")
    && str_contains($editorSource, "table.querySelectorAll('tr,colgroup').forEach(reorder)")
    && str_contains($editorSource, "core.reorderColumns(table.dataset.columnKind, keys)")
    && str_contains($editorSource, 'if (!root.confirm('), 'horizontal header drags, nested drag isolation, aligned optimistic updates and layout confirmation are wired');
$check(str_contains($editorSource, "report_source: reportSelect ? reportSelect.value")
    && str_contains($editorSource, "report_filters_json: reportFilters ? reportFilters.value")
    && str_contains($editorSource, "reportSelect.addEventListener('change'")
    && str_contains($editorSource, "reportFilters.value = '{}'"), 'actual report source and linked filter context are sent to previews; changing source resets unrelated filters');
if ($valuesDisabled) {
    $preview = preg_match('/id="document-live-preview".*?<\/section>/s', $html, $p) ? $p[0] : '';
    $check($preview !== '' && !str_contains($preview, '>Unit cost<') && !str_contains($preview, '>Item Cost<') && !preg_match('/\d\.\d\d</', $preview), 'values-disabled preview hides money columns and prices');
}
$initial = $match[1];
$javascript = <<<'JS'
const assert = require('node:assert/strict');
const api = require(process.argv[2]);
const initial = JSON.parse(process.argv[3]);
let checks = 0;
const ok = (fn, label) => { try { fn(); checks++; } catch (e) { console.error('FAIL: ' + label + ': ' + e.message); process.exitCode = 1; } };
const core = api.createCore(initial);
const blocks = () => core.definition().blocks.map(b => b.type);
const start = blocks();
ok(() => {
    const layouts = new Set();
    assert.equal(Object.keys(initial.presets).length, 10);
    for (const key of Object.keys(initial.presets)) {
        const c = api.createCore(initial);
        const custom = c.addBlock('text');
        c.setBlockText(custom, 'Customer-specific <message>');
        c.setLayout(custom, true);
        c.updateElement(custom, 'text', {x: 17, w: 60});
        c.setStyle('show_logo', true);
        c.setStyle('logo_position', 'right');
        const text = JSON.stringify(c.definition().blocks[custom]);
        const before = c.serialize();
        assert.throws(() => c.applyPreset(key));
        assert.equal(c.serialize(), before);
        c.applyPreset(key, true);
        assert.equal(JSON.stringify(c.definition().blocks.find(b => b.text === 'Customer-specific <message>')), text);
        assert.equal(c.definition().styles.show_logo, true);
        assert.equal(c.definition().styles.logo_position, 'right');
        assert.equal(c.definition().blocks.length, initial.definition.blocks.length + 1);
        assert.equal(c.validate(), '');
        layouts.add(JSON.stringify([c.definition().blocks.map(b => b.type), c.definition().blocks.find(b => b.type === 'heading').layout]));
    }
    assert.equal(layouts.size, 10);
    assert.throws(() => core.applyPreset('missing', true));
}, 'ten structural layouts require consent and preserve custom blocks, free text and logo settings');
ok(() => {
    core.reorderColumns('equipment', ['notes', 'quantity', 'item']);
    assert.deepEqual(core.definition().styles.equipment_column_order, ['notes', 'quantity', 'item']);
    core.reorderColumns('equipment', ['item', 'quantity']);
    assert.deepEqual(core.definition().styles.equipment_column_order, ['item', 'quantity', 'notes']);
    core.reorderColumns('report', ['project', 'status']);
    assert.throws(() => core.reorderColumns('equipment', ['fake']));
    assert.throws(() => core.reorderColumns('report', ['status', 'status']));
    assert.throws(() => core.reorderColumns('report', ['name; DROP TABLE']));
    assert.throws(() => core.reorderColumns('report', ['x'.repeat(65)]));
    core.setStyle('show_required', true); core.setStyle('show_spare', true); core.setStyle('show_quantity', false);
    assert.equal(JSON.parse(core.serialize()).styles.show_quantity, false);
}, 'stable allowlisted column orders and independent quantity toggles serialize');
ok(() => assert.ok(start.includes('items') && start.includes('heading')), 'default template has heading and items');
ok(() => { const at = core.addBlock('logo', 0); assert.equal(at, 0); assert.equal(blocks()[0], 'logo'); }, 'palette adds a logo block at the top');
ok(() => { const at = core.addBlock('spacer'); assert.equal(blocks()[at], 'spacer'); assert.equal(core.definition().blocks[at].sizing.min_height, 32); }, 'spacer gets a default height');
ok(() => assert.throws(() => core.addBlock('items')), 'second items table refused');
ok(() => assert.throws(() => core.addBlock('script')), 'unknown block type refused');
ok(() => { const h = blocks().indexOf('heading'); const to = core.moveBlock(h, blocks().length - 1); assert.equal(blocks()[to], 'heading'); assert.equal(to, blocks().length - 1); }, 'header can be moved below the table');
ok(() => { const i = blocks().indexOf('items'); assert.throws(() => core.removeBlock(i)); assert.throws(() => core.duplicateBlock(i)); }, 'items block cannot be removed or duplicated');
ok(() => { const n = blocks().length; const at = core.duplicateBlock(0); assert.equal(at, 1); assert.equal(blocks().length, n + 1); core.removeBlock(at); assert.equal(blocks().length, n); }, 'duplicate and delete');
ok(() => { const h = blocks().indexOf('heading'); core.setLayout(h, true); const b = core.definition().blocks[h]; assert.ok(b.layout.elements.some(e => e.key === 'logo')); assert.ok(b.layout.elements.some(e => e.key === 'business')); }, 'heading free layout includes logo element');
ok(() => { const h = blocks().indexOf('heading'); const el = core.updateElement(h, 'business', {x: 95, w: 30}); assert.equal(el.x + el.w <= 100, true); assert.equal(el.x, 70); }, 'element clamped inside the page');
ok(() => { const h = blocks().indexOf('heading'); core.updateElement(h, 'business', {x: 0, y: 0, w: 30}); core.nudge(h, 'business', 5, 3); const el = core.element(h, 'business'); assert.deepEqual([el.x, el.y], [5, 3]); core.nudge(h, 'business', -50, -50); assert.deepEqual([core.element(h, 'business').x, core.element(h, 'business').y], [0, 0]); }, 'arrow nudge moves and clamps');
ok(() => { const h = blocks().indexOf('heading'); core.resize(h, 'business', 10); assert.equal(core.element(h, 'business').w, 40); }, 'resize element');
ok(() => { const h = blocks().indexOf('heading'); assert.throws(() => core.updateElement(h, 'business', {size: 3})); core.updateElement(h, 'business', {bold: 1, align: 'bogus', hidden: 0}); const el = core.element(h, 'business'); assert.equal(el.bold, true); assert.equal(el.align, 'left'); }, 'element field coercion');
ok(() => { const h = blocks().indexOf('heading'); core.setLayout(h, false); assert.equal(core.definition().blocks[h].layout, undefined); }, 'free layout can be turned off');
ok(() => { const i = blocks().indexOf('text') >= 0 ? blocks().indexOf('text') : core.addBlock('text'); core.setSizing(i, 'min_height', 40); assert.throws(() => core.setSizing(i, 'max_height', 10)); assert.throws(() => core.setSizing(i, 'text_size', 3)); assert.throws(() => core.setSizing(i, 'width', 2)); }, 'block sizing bounds');
ok(() => { assert.equal(core.setStyle('header_style', 'band'), 'band'); assert.equal(core.setStyle('show_logo', true), true); assert.equal(core.setStyle('logo_height', '64'), 64); assert.throws(() => core.setStyle('logo_height', '300')); }, 'header style, logo settings');
ok(() => { assert.equal(core.setStyle('increase_color', '#ABCDEF'), '#abcdef'); assert.throws(() => core.setStyle('note_color', 'red')); assert.throws(() => core.setStyle('nonsense', 1)); }, 'colour validation');
ok(() => { assert.equal(core.setStyle('show_deltas', false), false); assert.equal(core.setStyle('show_notes', true), true); assert.equal(core.setStyle('notes_column', true), true); assert.equal(core.setStyle('table_header_mode', 'top'), 'top'); assert.equal(JSON.parse(core.serialize()).styles.notes_column, true); }, 'change/notes/table toggles');
ok(() => { assert.equal(core.setStyleArray('column_labels', 0, 'Gear\u0007'), 'Gear'); assert.equal(core.setStyleArray('reference_labels', 2, 'x'.repeat(60)).length, 40); assert.throws(() => core.setStyleArray('column_widths', 0, 90)); }, 'label and width arrays');
ok(() => { core.setStyleArray('column_widths', 0, initial.definition.styles.column_widths[0] === 40 ? 45 : 40); assert.match(core.validate(), /total/); core.setStyleArray('column_widths', 0, initial.definition.styles.column_widths[0]); assert.equal(core.validate(), ''); }, 'validate column width totals');
ok(() => { const parsed = JSON.parse(core.serialize()); assert.equal(parsed.styles.header_style, 'band'); assert.equal(parsed.blocks.length, core.definition().blocks.length); }, 'serialize round-trips');
ok(() => assert.notEqual(initial.definition.blocks.length, core.definition().blocks.length), 'initial definition not mutated');
(async () => {
    const timers = [];
    const results = [];
    let calls = 0;
    const resolvers = [];
    const queue = api.createPreviewQueue({
        delay: 200, setTimer: fn => { timers.push(fn); return timers.length; }, clearTimer: id => { timers[id - 1] = null; },
        payload: () => ({n: ++calls}), fetch: (payload) => new Promise(resolve => resolvers.push(() => resolve({ok: true, html: 'h' + payload.n}))),
        onResult: r => results.push(r.html), onError: e => results.push('E:' + e),
    });
    queue.schedule(); queue.schedule(); queue.schedule();
    ok(() => assert.equal(timers.filter(Boolean).length, 1), 'debounce keeps only the last timer');
    timers.filter(Boolean)[0]();
    const first = queue.run();
    resolvers[1](); resolvers[0]();
    await first;
    await new Promise(r => setTimeout(r, 0));
    ok(() => assert.deepEqual(results, ['h2']), 'stale preview responses are ignored');
    const errs = [];
    const q2 = api.createPreviewQueue({payload: () => ({}), fetch: async () => ({ok: false, error: 'Bad widths'}), onResult: () => errs.push('ok'), onError: e => errs.push(e), setTimer: fn => fn()});
    await q2.run();
    ok(() => assert.deepEqual(errs, ['Bad widths']), 'validation error reported, preview kept');
    let resolveStale;
    const staleResults = [];
    const q3 = api.createPreviewQueue({payload: () => ({}), fetch: () => new Promise(resolve => { resolveStale = resolve; }),
        onResult: result => staleResults.push(result), onError: error => staleResults.push(error), setTimer: () => 1, clearTimer: () => {}});
    const pending = q3.run();
    q3.schedule();
    resolveStale({ok: true, html: 'old definition'});
    await pending;
    ok(() => assert.equal(staleResults.length, 0), 'editing invalidates stale requests before the debounce timer fires');
    console.log(checks + ' editor core checks passed');
})();
JS;
$script = $root . '/tests/.documents-editor-check.js';
file_put_contents($script, $javascript);
try {
    $process = proc_open(['node', $script, $root . '/modules/reports/editor.js', html_entity_decode($initial, ENT_QUOTES)], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $code = proc_close($process);
} finally {
    @unlink($script);
}
echo $out;
$check($code === 0 && $err === '', 'node editor core checks' . ($err !== '' ? ":\n" . $err : ''));
echo $checks . ' editor page checks, ' . $failures . " failures\n";
exit($failures ? 1 : 0);
