<?php
declare(strict_types=1);

$root = dirname(__DIR__);
$source = file_get_contents($root . '/modules/assets/availability/index.php');
if (substr_count($source, 'form_select(') !== substr_count($source, "'data-no-ts' => true")) {
    throw new RuntimeException('Every availability dropdown must opt out of body-mounted Tom Select controls.');
}
// Screen-reader-only labels are absolutely positioned; the grid scroller must contain them or the
// whole page scrolls sideways far past the table.
if (!preg_match('/\.availability-grid > \.table-responsive \{[^}]*position: relative/', $source) || !str_contains($source, '.availability-num { position: relative; }')) {
    throw new RuntimeException('Availability grid must contain its visually-hidden labels so the page cannot over-scroll.');
}
// A month or less fits the width exactly: fixed layout, full width, no per-day minimum width.
if (!str_contains($source, '$fit = count($days) <= 31;') || !preg_match('/\.availability-table\.availability-fit \{ table-layout: fixed; width: 100%;/', $source) || !str_contains($source, '.availability-fit thead th, #availability-panel .availability-fit .availability-cell { min-width: 0; }')) {
    throw new RuntimeException('Ranges up to 31 days must fit the available width.');
}
if (!preg_match('/<script nonce="[^"]*">(.*?)<\/script>/s', $source, $match)) {
    throw new RuntimeException('Availability fullscreen script must use a CSP nonce.');
}
$javascript = <<<'JS'
const assert = require('node:assert/strict');
const vm = require('node:vm');
function fixture(native) {
    const classes = new Set();
    const panel = {events: {}, attributes: {}, dataset: {today: '2026-12-01', login: '/login?next=%2Fassets%2Favailability'},
        setAttribute(name, value) { this.attributes[name] = value; },
        addEventListener(name, handler) { this.events[name] = handler; },
        classList: {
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
    const content = {childNodes: ['original'], replaceChildren(...children) { this.childNodes = children; }};
    const summary = {textContent: 'Original dates', focusCalls: [], focus(options) { this.focusCalls.push(options); }};
    const status = {hidden: true};
    const start = {value: '', reportValidity: () => true}, end = {value: ''};
    const form = {
        id: 'availability-filter-form', action: 'https://shop.example/assets/availability',
        values: {q: 'speaker', category: '3', product: '42', show: '9', tracking: 'bulk', start: '2028-02-29', end: ''},
        elements: {namedItem: name => ({start, end}[name])}
    };
    const elements = {'availability-panel': panel, 'availability-fullscreen': button, 'availability-filter-toggle': filters,
        'availability-content': content, 'availability-summary': summary, 'availability-status': status, 'availability-filter-form': form};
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
    const requests = [], history = [], replies = [], redirects = [];
    let removedScripts = 0;
    const updated = {
        childNodes: ['new filters', 'new grid with pagination'],
        querySelectorAll(selector) {
            assert.equal(selector, 'script');
            return [{remove() { removedScripts++; }}];
        }
    };
    const window = {
        location: {href: form.action + '?page=4', origin: 'https://shop.example', pathname: '/assets/availability',
            assign(url) { redirects.push(url); }},
        history: {replaceState(state, title, url) { history.push(url); }}
    };
    const parsed = {getElementById: id => ({'availability-content': updated, 'availability-summary': {textContent: 'Updated dates'}}[id])};
    class DOMParser {
        parseFromString(text, type) {
            assert.equal(type, 'text/html');
            return text === 'login' ? {getElementById: () => null} : parsed;
        }
    }
    vm.runInNewContext(__SCRIPT__, {document, window, URL, URLSearchParams, Date, Number, DOMParser,
        FormData: class { constructor(f) { return Object.entries(f.values); } },
        fetch: async (url, opts) => {
            requests.push({url, opts});
            const result = await (replies.length ? replies.shift() : {ok: true, text: async () => 'updated'});
            if (result instanceof Error) { throw result; }
            return result;
        }
    });
    const submit = () => {
        const event = {target: form, prevented: false, preventDefault() { this.prevented = true; }};
        panel.events.submit(event);
        return event;
    };
    const clickLink = (href, props = {}) => {
        const link = {href, getAttribute: () => href, closest: () => props.disabled ? {} : null};
        const event = Object.assign({button: 0, target: {closest: selector => selector === '[data-availability-days]' ? null : link},
            prevented: false, preventDefault() { this.prevented = true; }}, props);
        panel.events.click(event);
        return event;
    };
    const preset = days => panel.events.click({target: {closest: () => ({dataset: {availabilityDays: String(days)}})}});
    return {document, window, panel, button, filters, content, summary, status, form, start, end, requests, history, replies, redirects,
        submit, clickLink, preset, removedScripts: () => removedScripts};
}
const settle = () => new Promise(resolve => setImmediate(resolve));
(async () => {
    const native = fixture(true);
    await native.button.events.click();
    assert.equal(native.document.fullscreenElement, native.panel);
    assert.equal(native.button.attributes['aria-pressed'], 'true');
    assert.equal(native.button.querySelector('span').textContent, 'Exit full screen');
    native.filters.events.click();
    assert.equal(native.filters.attributes['aria-expanded'], 'true');
    assert.ok(native.submit().prevented);
    assert.equal(native.panel.attributes['aria-busy'], 'true');
    await settle();
    assert.equal(native.document.fullscreenElement, native.panel, 'Filter replacement must retain native fullscreen element');
    assert.equal(native.panel.attributes['aria-busy'], 'false');
    assert.deepEqual(native.content.childNodes, ['new filters', 'new grid with pagination']);
    assert.equal(native.summary.textContent, 'Updated dates');
    assert.equal(native.summary.focusCalls.length, 1, 'Focus moves out of replaced controls to the persistent summary');
    assert.equal(native.summary.focusCalls[0].preventScroll, true);
    assert.equal(native.filters.attributes['aria-expanded'], 'true');
    assert.equal(native.removedScripts(), 1, 'Fetched scripts must be removed, never executed');
    const query = new URL(native.requests[0].url).searchParams;
    for (const [key, value] of Object.entries(native.form.values)) { assert.equal(query.get(key), value); }
    assert.equal(query.has('page'), false, 'Applying filters resets pagination');
    assert.equal(native.requests[0].opts.credentials, 'same-origin');
    assert.equal(native.requests[0].opts.redirect, 'error');
    assert.equal(native.requests[0].opts.headers.Accept, 'application/json', 'Expired sessions must return 401 rather than an HTML redirect');
    assert.equal(native.history[0], native.requests[0].url);
    native.clickLink('https://shop.example/assets/availability?q=speaker&start=2028-02-29&page=2');
    await settle();
    assert.equal(new URL(native.requests[1].url).searchParams.get('page'), '2');
    assert.equal(native.document.fullscreenElement, native.panel);
    assert.equal(native.summary.focusCalls.length, 2, 'Pagination restores focus to the summary');
    native.clickLink('https://shop.example/assets/availability');
    await settle();
    assert.equal(new URL(native.requests[2].url).search, '', 'Reset stays in fullscreen with blank filters');
    const before = native.requests.length;
    native.clickLink('https://other.example/assets/availability');
    native.clickLink('https://shop.example/login');
    native.clickLink('#', {disabled: true});
    assert.equal(native.clickLink(native.form.action, {ctrlKey: true}).prevented, false);
    assert.equal(native.requests.length, before, 'No external, disabled or modified navigation is fetched');
    for (const [login, destination] of [
        ['/login?next=%2Fassets%2Favailability', 'https://shop.example/login?next=%2Fassets%2Favailability'],
        ['/rms/login?next=%2Fassets%2Favailability', 'https://shop.example/rms/login?next=%2Fassets%2Favailability'],
        ['https://other.example/login', 'https://shop.example/'],
        ['//other.example/login', 'https://shop.example/'],
        ['/\\other.example/login', 'https://shop.example/'],
        ['/\n/other.example/login', 'https://shop.example/'],
    ]) {
        native.panel.dataset.login = login;
        const previous = native.content.childNodes;
        const focusCount = native.summary.focusCalls.length;
        native.replies.push({ok: false, status: 401});
        native.submit();
        await settle();
        assert.equal(native.redirects[native.redirects.length - 1], destination, '401 redirects only to a safe local login');
        assert.equal(native.status.hidden, true, 'An expired session is not shown as a network error');
        assert.equal(native.content.childNodes, previous, '401 must not replace the results');
        assert.equal(native.summary.focusCalls.length, focusCount, '401 must not focus stale results');
        assert.equal(native.panel.attributes['aria-busy'], 'false');
    }
    for (const failure of [new Error('offline'), {ok: false}, {ok: true, text: async () => 'login'}]) {
        const previous = native.content.childNodes;
        native.replies.push(failure);
        native.submit();
        await settle();
        assert.equal(native.status.hidden, false);
        assert.match(native.status.textContent, /previous results are unchanged/);
        assert.equal(native.content.childNodes, previous);
        assert.equal(native.document.fullscreenElement, native.panel);
        assert.equal(native.panel.attributes['aria-busy'], 'false');
    }
    let resolveOlder;
    native.replies.push(new Promise(resolve => { resolveOlder = resolve; }));
    native.submit();
    native.form.values.q = 'latest';
    native.submit();
    await settle();
    const latest = native.history[native.history.length - 1];
    resolveOlder({ok: true, text: async () => 'updated'});
    await settle();
    assert.equal(new URL(latest).searchParams.get('q'), 'latest');
    assert.equal(native.history[native.history.length - 1], latest, 'A stale response must not overwrite newer results');
    assert.equal(native.status.hidden, true, 'A successful retry clears the request error');
    native.preset(90);
    assert.equal(native.start.value, '2026-12-01');
    assert.equal(native.end.value, '2027-02-28');
    native.start.value = '2028-02-29';
    native.preset(365);
    assert.equal(native.end.value, '2029-02-27', 'Presets include the start day');
    for (const days of [30, 60, 90, 180, 365]) {
        native.start.value = '2026-03-01';
        native.preset(days);
        assert.equal((new Date(native.end.value + 'T00:00:00Z') - new Date('2026-03-01T00:00:00Z')) / 86400000 + 1, days);
    }
    native.start.reportValidity = () => false;
    const previousEnd = native.end.value;
    native.preset(30);
    assert.equal(native.end.value, previousEnd, 'Presets must not overwrite an invalid typed start date');
    native.start.reportValidity = () => true;
    native.start.value = '9999-12-31';
    native.preset(30);
    assert.equal(native.status.hidden, false);
    native.window.location.pathname += '/';
    const requestCount = native.requests.length;
    native.submit();
    await settle();
    assert.equal(native.requests.length, requestCount + 1, 'Canonical form actions work on trailing-slash routes');
    await native.button.events.click();
    assert.equal(native.document.fullscreenElement, null);
    assert.equal(native.button.attributes['aria-pressed'], 'false');
    assert.equal(native.button.querySelector('span').textContent, 'Full screen');
    assert.equal(native.submit().prevented, false, 'Normal mode retains ordinary GET navigation');

    const fallback = fixture(false);
    await fallback.button.events.click();
    assert.ok(fallback.panel.classList.contains('availability-fullscreen-fallback'));
    assert.equal(fallback.document.body.style.overflow, 'hidden');
    fallback.submit();
    await settle();
    assert.ok(fallback.panel.classList.contains('availability-fullscreen-fallback'), 'Applying filters must retain fallback fullscreen');
    fallback.clickLink(fallback.form.action + '?page=2');
    await settle();
    assert.ok(fallback.panel.classList.contains('availability-expanded'));
    assert.equal(fallback.requests.length, 2);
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
    console.log('Availability fullscreen: interactions passed');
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
