<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$source = file_get_contents($root . '/modules/assets/availability/index.php');
if (!preg_match('/<script nonce="[^"]*">(.*?)<\/script>/s', $source, $match)) {
    throw new RuntimeException('Availability fullscreen script must use a CSP nonce.');
}
$javascript = <<<'JS'
const assert = require('node:assert/strict');
const vm = require('node:vm');
function fixture(native) {
    const classes = new Set();
    const panel = {classList: {
        contains: value => classes.has(value),
        toggle(value, enabled = !classes.has(value)) {
            enabled ? classes.add(value) : classes.delete(value);
        }
    }};
    function control() {
        const parts = {span: {}, i: {}};
        return {
            attributes: {}, events: {}, focused: false,
            setAttribute(name, value) { this.attributes[name] = value; },
            querySelector(name) { return parts[name]; },
            addEventListener(name, handler) { this.events[name] = handler; },
            focus() { this.focused = true; }
        };
    }
    const button = control(), filters = control();
    const elements = {'availability-panel': panel, 'availability-fullscreen': button, 'availability-filter-toggle': filters};
    const document = {
        body: {style: {overflow: 'auto'}}, fullscreenElement: null, events: {},
        getElementById: id => elements[id],
        addEventListener(name, handler) { this.events[name] = handler; },
        async exitFullscreen() { this.fullscreenElement = null; this.events.fullscreenchange(); }
    };
    if (native) {
        panel.requestFullscreen = async () => {
            document.fullscreenElement = panel;
            document.events.fullscreenchange();
        };
    }
    vm.runInNewContext(__SCRIPT__, {document});
    return {document, panel, button, filters};
}
(async () => {
    const native = fixture(true);
    await native.button.events.click();
    assert.equal(native.document.fullscreenElement, native.panel);
    assert.equal(native.button.attributes['aria-pressed'], 'true');
    assert.equal(native.button.querySelector('span').textContent, 'Exit full screen');
    native.filters.events.click();
    assert.equal(native.filters.attributes['aria-expanded'], 'true');
    await native.button.events.click();
    assert.equal(native.document.fullscreenElement, null);
    assert.equal(native.button.attributes['aria-pressed'], 'false');
    assert.equal(native.button.querySelector('span').textContent, 'Full screen');

    const fallback = fixture(false);
    await fallback.button.events.click();
    assert.ok(fallback.panel.classList.contains('availability-fullscreen-fallback'));
    assert.equal(fallback.document.body.style.overflow, 'hidden');
    fallback.document.events.keydown({key: 'Escape'});
    assert.ok(!fallback.panel.classList.contains('availability-expanded'));
    assert.equal(fallback.document.body.style.overflow, 'auto');
    assert.ok(fallback.button.focused);
    await fallback.button.events.click();
    await fallback.button.events.click();
    assert.equal(fallback.document.body.style.overflow, 'auto');

    const rejected = fixture(true);
    rejected.panel.requestFullscreen = async () => { throw new Error('Fullscreen forbidden'); };
    await rejected.button.events.click();
    assert.ok(rejected.panel.classList.contains('availability-fullscreen-fallback'));
    console.log('Availability fullscreen: 14 checks passed');
})().catch(error => { console.error(error); process.exitCode = 1; });
JS;
$javascript = str_replace('__SCRIPT__', json_encode($match[1], JSON_THROW_ON_ERROR), $javascript);
$process = proc_open(['node'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
if (!is_resource($process)) {
    throw new RuntimeException('Node is required for fullscreen interaction tests.');
}
fwrite($pipes[0], $javascript);
fclose($pipes[0]);
echo stream_get_contents($pipes[1]);
fclose($pipes[1]);
$error = stream_get_contents($pipes[2]);
fclose($pipes[2]);
if (proc_close($process) !== 0) {
    throw new RuntimeException($error);
}
