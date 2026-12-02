/* Visual document template editor.
 * DocumentEditorCore holds the template definition and every edit operation (pure, testable in Node).
 * The DOM layer renders nothing itself: the preview is rendered by the server (document_render) so it
 * shares their content and styles; screen pagination is approximate. Drags update it optimistically. */
(function (root) {
    'use strict';

    const clone = value => JSON.parse(JSON.stringify(value));
    const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
    const HEX = /^#[0-9a-f]{6}$/i;
    const COLUMN_IDS = ['line', 'item', 'description', 'quantity', 'unit_cost', 'line_total', 'required', 'spare', 'notes'];
    const COLUMN_KEY = /^[a-zA-Z_][a-zA-Z0-9_]{0,63}$/;
    const DEFAULT_TEXT = {heading: 'Document', text: 'Add your text. Tokens such as {{show}} and {{dates}} are replaced.', details: '', barcode: 'Show barcode',
        totals: '', signature: 'Received by / signature', logo: '', spacer: '', items: 'Equipment'};
    const NUMBER_FIELDS = {size: [9, 20], cell_padding: [0, 24], cell_spacing: [0, 16], row_height: [0, 100], logo_height: [16, 160],
        item_min_height: [0, 600], item_max_height: [0, 600], table_header_min_height: [0, 600], table_header_max_height: [0, 600],
        category_min_height: [0, 600], category_max_height: [0, 600], heading_min_height: [0, 600], heading_max_height: [0, 600]};
    const SIZING_FIELDS = {width: [5, 100], min_height: [0, 2400], max_height: [0, 2400], padding: [0, 100], text_size: [0, 48], spacing: [0, 200]};
    const WIDTH_MIN = 5, WIDTH_MAX = 85, WIDTH_TOTAL = 100;

    /**
     * Sets widths[index] to value and rebalances the other widths so the set totals exactly 100 (whole percents).
     * The other columns keep their relative proportions and stay within min–max; the edited value is clamped to what
     * the other columns can absorb. `adjustable` limits which columns absorb the change (e.g. only visible inputs);
     * when they cannot, every other column is used. Pure: returns a new array.
     */
    function balanceWidths(widths, index, value, options) {
        const opts = options || {};
        const min = opts.min ?? WIDTH_MIN, max = opts.max ?? WIDTH_MAX, total = opts.total ?? WIDTH_TOTAL;
        const n = Array.isArray(widths) ? widths.length : 0;
        if (n < 2 || !Number.isInteger(index) || index < 0 || index >= n) throw new RangeError('Unknown column width.');
        const base = widths.map(w => clamp(Math.round(Number(w)) || min, min, max));
        const others = base.map((_, i) => i).filter(i => i !== index);
        const requested = Number(value);
        if (value === '' || value === null || !Number.isFinite(requested)) throw new RangeError('Enter a width from ' + min + ' to ' + max + '%.');
        const attemptWith = (set, strict) => {
            if (!set.length) return null;
            const fixed = others.filter(i => !set.includes(i));
            const fixedSum = fixed.reduce((sum, i) => sum + base[i], 0);
            const lo = Math.max(min, total - fixedSum - max * set.length), hi = Math.min(max, total - fixedSum - min * set.length);
            if (lo > hi) return null;
            const own = clamp(Math.round(requested), lo, hi);
            if (strict && own !== clamp(Math.round(requested), min, max)) return null;
            const remaining = total - fixedSum - own;
            // Proportional water-fill: clamp columns that hit a bound, share the rest among the remainder.
            const target = {};
            let free = set.slice(), pool = remaining;
            for (let guard = 0; guard <= set.length && free.length; guard++) {
                const weight = free.reduce((sum, i) => sum + base[i], 0);
                let clamped = false;
                free.forEach(i => { target[i] = pool * base[i] / weight; });
                for (const i of free.slice()) {
                    const bound = target[i] < min ? min : (target[i] > max ? max : null);
                    if (bound !== null) {
                        target[i] = bound;
                        pool -= bound;
                        free = free.filter(j => j !== i);
                        clamped = true;
                    }
                }
                if (!clamped) break;
            }
            // Largest-remainder rounding to whole percents without leaving the bounds.
            const rounded = {};
            set.forEach(i => { rounded[i] = clamp(Math.floor(target[i] + 1e-9), min, max); });
            let deficit = remaining - set.reduce((sum, i) => sum + rounded[i], 0);
            const order = set.slice().sort((a, b) => (target[b] - Math.floor(target[b] + 1e-9)) - (target[a] - Math.floor(target[a] + 1e-9)) || a - b);
            for (let pass = 0; deficit !== 0 && pass < total; pass++) {
                let progressed = false;
                for (const i of order) {
                    if (deficit > 0 && rounded[i] < max) { rounded[i]++; deficit--; progressed = true; }
                    else if (deficit < 0 && rounded[i] > min) { rounded[i]--; deficit++; progressed = true; }
                    if (deficit === 0) break;
                }
                if (!progressed) return null;
            }
            const next = base.slice();
            next[index] = own;
            set.forEach(i => { next[i] = rounded[i]; });
            return next;
        };
        const preferred = Array.isArray(opts.adjustable)
            ? Array.from(new Set(opts.adjustable.map(Number))).filter(i => Number.isInteger(i) && i !== index && i >= 0 && i < n) : others;
        const result = attemptWith(preferred, true) || attemptWith(others, false);
        if (!result) throw new RangeError('These column widths cannot total 100%.');
        return result;
    }

    const layoutSignature = layout => layout ? JSON.stringify([Number(layout.height), (layout.elements || [])
        .map(e => [e.key, Number(e.x), Number(e.y), Number(e.w), e.align, Number(e.size) || 0, !!e.bold, !!e.hidden])]) : '';

    function createCore(initial) {
        let definition = clone(initial.definition);
        definition.styles = Object.assign({show_required: false, show_spare: false, show_quantity: true, equipment_column_order: [], report_column_order: []}, definition.styles);
        const elementKeys = initial.elementKeys || {};
        const elementDefaults = initial.elementDefaults || {};
        const blockDefaults = initial.blockDefaults || {width: 100, min_height: 0, max_height: 0, padding: 0, text_size: 0, spacing: 0};
        const blockTypes = initial.blockTypes || {};
        const block = index => {
            const found = definition.blocks[index];
            if (!found) throw new RangeError('No block at ' + index);
            return found;
        };
        const core = {
            definition: () => definition,
            serialize: () => JSON.stringify(definition),
            blockLabel: index => (blockTypes[block(index).type] || block(index).type),
            elementLabel: (index, key) => ((elementKeys[block(index).type] || {})[key] || key),
            supportsLayout: index => !!elementDefaults[block(index).type],
            addBlock(type, index) {
                if (!blockTypes[type] || type === 'items') throw new Error('Unsupported block type.');
                if (definition.blocks.length >= 30) throw new Error('Templates are limited to 30 blocks.');
                const fresh = {type, text: DEFAULT_TEXT[type] ?? ''};
                if (type === 'spacer') fresh.sizing = Object.assign({}, blockDefaults, {min_height: 32});
                const at = index === undefined || index === null ? definition.blocks.length : clamp(index, 0, definition.blocks.length);
                definition.blocks.splice(at, 0, fresh);
                return at;
            },
            moveBlock(from, to) {
                block(from);
                to = clamp(to, 0, definition.blocks.length - 1);
                if (from === to) return to;
                const [moved] = definition.blocks.splice(from, 1);
                definition.blocks.splice(to, 0, moved);
                return to;
            },
            removeBlock(index) {
                if (block(index).type === 'items') throw new Error('Keep the equipment table; every document needs it.');
                if (definition.blocks.length <= 1) throw new Error('Keep at least one block.');
                definition.blocks.splice(index, 1);
                return Math.min(index, definition.blocks.length - 1);
            },
            duplicateBlock(index) {
                if (block(index).type === 'items') throw new Error('Only one equipment table is allowed.');
                if (definition.blocks.length >= 30) throw new Error('Templates are limited to 30 blocks.');
                definition.blocks.splice(index + 1, 0, clone(block(index)));
                return index + 1;
            },
            setBlockText(index, text) {
                block(index).text = String(text).slice(0, 4000);
            },
            setSizing(index, field, value) {
                const range = SIZING_FIELDS[field];
                const number = Number(value);
                if (!range || !Number.isInteger(number) || number < range[0] || number > range[1]) throw new RangeError('Use a whole number from ' + (range ? range[0] + ' to ' + range[1] : '?') + '.');
                if (field === 'text_size' && number > 0 && number < 6) throw new RangeError('Text size is 0 (automatic) or 6–48 pt.');
                const target = block(index);
                const sizing = Object.assign({}, blockDefaults, target.sizing || {}, {[field]: number});
                if (sizing.max_height && sizing.max_height < sizing.min_height) throw new RangeError('Maximum height must be 0 or at least the minimum.');
                target.sizing = sizing;
            },
            resetSizing(index) {
                delete block(index).sizing;
            },
            setLayout(index, enabled) {
                const target = block(index);
                if (!enabled) {
                    delete target.layout;
                    return;
                }
                if (!elementDefaults[target.type]) throw new Error('This block has no individually positioned text.');
                if (!target.layout) target.layout = clone(elementDefaults[target.type]);
            },
            setLayoutHeight(index, value) {
                const number = Number(value);
                if (!Number.isInteger(number) || number < 20 || number > 1200) throw new RangeError('Area height is 20–1200 px.');
                block(index).layout.height = number;
            },
            element(index, key) {
                const layout = block(index).layout;
                return layout ? layout.elements.find(el => el.key === key) || null : null;
            },
            updateElement(index, key, patch) {
                const layout = block(index).layout;
                if (!layout) throw new Error('Turn on free text positioning first.');
                let el = layout.elements.find(item => item.key === key);
                if (!el) {
                    if (!(elementKeys[block(index).type] || {})[key]) throw new Error('Unknown element.');
                    el = {key, x: 0, y: 0, w: 30, align: 'left', size: 0, bold: false, hidden: false};
                    layout.elements.push(el);
                }
                const next = Object.assign({}, el, patch);
                next.w = clamp(Math.round(Number(next.w)) || 1, 1, 100);
                next.x = clamp(Math.round(Number(next.x)) || 0, 0, Math.min(99, 100 - next.w));
                next.y = clamp(Math.round(Number(next.y)) || 0, 0, 99);
                next.size = Math.round(Number(next.size)) || 0;
                if (next.size !== 0 && (next.size < 6 || next.size > 48)) throw new RangeError('Text size is 0 (automatic) or 6–48 pt.');
                if (!['left', 'center', 'right'].includes(next.align)) next.align = 'left';
                next.bold = !!next.bold;
                next.hidden = !!next.hidden;
                Object.assign(el, next);
                return el;
            },
            nudge(index, key, dx, dy) {
                const el = core.element(index, key);
                return core.updateElement(index, key, {x: el.x + dx, y: el.y + dy});
            },
            resize(index, key, dw) {
                const el = core.element(index, key);
                return core.updateElement(index, key, {w: clamp(el.w + dw, 1, 100 - el.x)});
            },
            setStyle(field, value) {
                const styles = definition.styles;
                if (!(field in styles) && !['font', 'size', 'accent', 'align'].includes(field)) throw new Error('Unknown setting ' + field);
                const current = styles[field];
                if (typeof current === 'boolean') {
                    styles[field] = !!value;
                } else if (NUMBER_FIELDS[field]) {
                    const number = Number(value);
                    const [min, max] = NUMBER_FIELDS[field];
                    if (value === '' || !Number.isInteger(number) || number < min || number > max) throw new RangeError('Use a whole number from ' + min + ' to ' + max + '.');
                    styles[field] = number;
                    const pair = field.match(/^(.*)_(min|max)_height$/);
                    if (pair) {
                        const min = styles[pair[1] + '_min_height'], max = styles[pair[1] + '_max_height'];
                        if (max && max < min) throw new RangeError('Maximum height must be 0 (automatic) or at least the minimum height.');
                    }
                } else if (typeof current === 'string' && HEX.test(current)) {
                    if (!HEX.test(String(value))) throw new RangeError('Choose a six-digit colour.');
                    styles[field] = String(value).toLowerCase();
                } else {
                    styles[field] = String(value);
                }
                return styles[field];
            },
            /**
             * Applies a sheet layout immediately and deterministically: every style in the recipe, the full header
             * layout, summary widths and block order are replaced, so re-applying or switching back always gives
             * the same result. Custom blocks and their text, logo settings and other blocks' layouts are untouched.
             * All-or-nothing: on any error the previous definition is restored.
             */
            applyPreset(key) {
                const preset = (initial.presets || {})[key];
                if (!preset) throw new Error('Unknown layout.');
                const backup = clone(definition);
                try {
                    Object.entries(preset.styles).forEach(([field, value]) => core.setStyle(field, value));
                    if (preset.composition) {
                        const recipe = preset.composition;
                        const heading = definition.blocks.find(b => b.type === 'heading');
                        if (heading) heading.layout = clone(recipe.heading);
                        Object.entries(recipe.widths).forEach(([type, width]) => {
                            definition.blocks.filter(b => b.type === type).forEach(target => {
                                target.sizing = Object.assign({}, blockDefaults, target.sizing || {}, {width});
                            });
                        });
                        const rank = b => recipe.order.includes(b.type) ? recipe.order.indexOf(b.type) : recipe.order.length;
                        definition.blocks = definition.blocks.map((b, i) => [b, i]).sort((a, b) => rank(a[0]) - rank(b[0]) || a[1] - b[1]).map(pair => pair[0]);
                    }
                } catch (error) {
                    definition = backup;
                    throw error;
                }
                return key;
            },
            /** Key of the layout the current definition matches exactly, or '' once anything diverges. */
            activePreset() {
                const styles = definition.styles;
                for (const [key, preset] of Object.entries(initial.presets || {})) {
                    if (!Object.entries(preset.styles).every(([field, value]) => styles[field] === value)) continue;
                    const recipe = preset.composition;
                    if (recipe) {
                        const heading = definition.blocks.find(b => b.type === 'heading');
                        if (heading && layoutSignature(heading.layout) !== layoutSignature(recipe.heading)) continue;
                        if (!Object.entries(recipe.widths).every(([type, width]) => definition.blocks.filter(b => b.type === type)
                            .every(b => ((b.sizing || {}).width ?? blockDefaults.width) === width))) continue;
                        const ranks = definition.blocks.filter(b => recipe.order.includes(b.type)).map(b => recipe.order.indexOf(b.type));
                        if (ranks.some((rank, i) => i && rank < ranks[i - 1])) continue;
                    }
                    return key;
                }
                return '';
            },
            reorderColumns(kind, visibleOrder) {
                if (!['equipment', 'report'].includes(kind) || !Array.isArray(visibleOrder) || visibleOrder.length > 80
                    || new Set(visibleOrder).size !== visibleOrder.length
                    || visibleOrder.some(key => typeof key !== 'string' || !COLUMN_KEY.test(key) || (kind === 'equipment' && !COLUMN_IDS.includes(key)))) {
                    throw new Error('Unsupported column order.');
                }
                const field = kind + '_column_order';
                definition.styles[field] = visibleOrder.concat(definition.styles[field].filter(key => !visibleOrder.includes(key)));
                return definition.styles[field];
            },
            /** Sets one column width and rebalances the rest of the set to total exactly 100%. Returns the new set. */
            setWidth(field, index, value, adjustable, base) {
                if (!['column_widths', 'reference_widths'].includes(field) || !Array.isArray(definition.styles[field])) throw new Error('Unknown setting ' + field);
                const source = Array.isArray(base) && base.length === definition.styles[field].length ? base : definition.styles[field];
                definition.styles[field] = balanceWidths(source, Number(index), value, {adjustable});
                return definition.styles[field].slice();
            },
            setStyleArray(field, index, value) {
                const list = definition.styles[field];
                if (!Array.isArray(list) || index < 0 || index >= list.length) throw new Error('Unknown setting ' + field);
                if (field.endsWith('_widths')) {
                    const number = Number(value);
                    if (!Number.isInteger(number) || number < 5 || number > 85) throw new RangeError('Column widths are 5–85%.');
                    list[index] = number;
                } else {
                    list[index] = String(value).replace(/[\u0000-\u001f\u007f]/g, '').slice(0, 40);
                }
                return list[index];
            },
            /** Client-side summary of the server rules; the server remains authoritative. */
            validate() {
                const styles = definition.styles;
                for (const field of ['column_widths', 'reference_widths']) {
                    const sum = styles[field].reduce((a, b) => a + b, 0);
                    if (sum !== 100) return (field === 'column_widths' ? 'Classic' : 'Compact') + ' column widths total ' + sum + '%; they must total 100%.';
                }
                if (definition.blocks.filter(b => b.type === 'items').length !== 1) return 'Keep exactly one equipment table.';
                return '';
            },
        };
        return core;
    }

    /** Debounced, abortable, latest-request-wins preview fetcher. */
    function createPreviewQueue(options) {
        const delay = options.delay ?? 200;
        const setTimer = options.setTimer || ((fn, ms) => setTimeout(fn, ms));
        const clearTimer = options.clearTimer || (id => clearTimeout(id));
        let timer = null, controller = null, sequence = 0;
        const queue = {
            schedule(immediate) {
                // Invalidate in-flight responses as soon as the definition changes, not after debounce.
                sequence++;
                if (controller) controller.abort();
                if (timer !== null) clearTimer(timer);
                timer = setTimer(() => { timer = null; queue.run(); }, immediate ? 0 : delay);
            },
            async run() {
                if (controller) controller.abort();
                controller = typeof AbortController === 'function' ? new AbortController() : null;
                const id = ++sequence;
                if (options.onStart) options.onStart();
                try {
                    const response = await options.fetch(options.payload(), controller ? controller.signal : undefined);
                    if (id !== sequence) return;
                    if (response && response.ok) options.onResult(response);
                    else options.onError((response && response.error) || 'Preview could not be updated.');
                } catch (error) {
                    if (id !== sequence || (error && error.name === 'AbortError')) return;
                    options.onError('Preview could not be updated. Check your connection.');
                }
            },
            pending: () => timer !== null,
        };
        return queue;
    }

    const api = {createCore, createPreviewQueue, balanceWidths, clamp};
    root.DocumentEditorCore = api;
    if (typeof module === 'object' && module.exports) module.exports = api;

    function init() {
        const form = document.getElementById('document-editor');
        const dataNode = document.getElementById('document-editor-data');
        if (!form || !dataNode) return;
        const initial = JSON.parse(dataNode.textContent);
        const core = createCore(initial);
        const preview = document.getElementById('document-live-preview');
        const stage = document.getElementById('document-stage');
        const status = document.getElementById('document-preview-status');
        const hidden = document.getElementById('document-definition');
        const selectionLabel = document.getElementById('document-selection-label');
        const selectedPanel = document.getElementById('document-selected-panel');
        const kindSelect = document.getElementById('template-kind');
        const showSelect = document.getElementById('document-sample-show');
        const reportSelect = document.getElementById('document-report-source');
        const reportFilters = document.getElementById('document-report-filters');
        const csrf = (form.querySelector('input[name="_csrf"]') || {}).value || '';
        const Sortable = root.Sortable;
        let selected = {block: null, element: null};
        let blockSortable = null;
        const columnSortables = new WeakSet();
        let previewError = '';
        let info = '';

        const setStatus = (message, isError, isInfo) => {
            status.textContent = message || '';
            status.classList.toggle('is-error', !!isError);
            status.classList.toggle('is-info', !isError && !!isInfo);
        };
        const sync = () => { hidden.value = core.serialize(); };
        const queue = createPreviewQueue({
            delay: 120,
            payload: () => ({definition_json: core.serialize(), kind: kindSelect.value, show_id: showSelect ? showSelect.value : '0',
                report_source: reportSelect ? reportSelect.value : '', report_filters_json: reportFilters ? reportFilters.value : '{}'}),
            fetch: async (payload, signal) => {
                const body = new URLSearchParams(Object.assign({_csrf: csrf}, payload));
                const response = await fetch(form.dataset.previewUrl, {method: 'POST', body, signal, credentials: 'same-origin',
                    headers: {'Accept': 'application/json', 'X-CSRF-Token': csrf, 'X-Requested-With': 'fetch'}});
                try {
                    return await response.json();
                } catch (error) {
                    return {ok: false, error: 'Preview could not be updated (HTTP ' + response.status + ').'};
                }
            },
            onStart: () => preview.classList.add('is-loading'),
            onResult: result => {
                preview.classList.remove('is-loading', 'is-stale');
                previewError = '';
                showPreview(result.html);
                const problem = result.notice || core.validate();
                setStatus(problem || info, false, !problem && !!info);
            },
            onError: message => {
                // The page shown no longer matches the settings: mark it as out of date until a preview succeeds.
                preview.classList.remove('is-loading');
                preview.classList.add('is-stale');
                previewError = message;
                setStatus(message + ' The preview above is out of date until this is fixed.', true);
            },
        });
        // Every edit goes through here: update the saved definition, layout buttons and request a fresh preview.
        const changed = (immediate, notice) => {
            info = notice || '';
            sync();
            updatePresetState();
            queue.schedule(immediate);
        };
        const attempt = fn => {
            try {
                const result = fn();
                return result === undefined ? true : result;
            } catch (error) {
                setStatus(error.message, true);
                return false;
            }
        };

        // ---- Preview decoration, selection and focus restore -------------------------------------------
        const article = () => preview.querySelector('.document-paper');
        const blockNodes = () => Array.from(preview.querySelectorAll('[data-block-index]'));
        const blockNode = index => preview.querySelector('[data-block-index="' + index + '"]');
        const elementNode = (index, key) => {
            const node = blockNode(index);
            return node ? node.querySelector('[data-element-key="' + key + '"]') : null;
        };
        function decorate() {
            const total = core.definition().blocks.length;
            blockNodes().forEach(node => {
                const index = Number(node.dataset.blockIndex);
                node.tabIndex = 0;
                node.setAttribute('role', 'group');
                node.setAttribute('aria-label', core.blockLabel(index) + ' block, ' + (index + 1) + ' of ' + total + '. Drag to reorder.');
                node.classList.toggle('is-selected', selected.block === index && !selected.element);
                node.querySelectorAll('[data-element-key]').forEach(el => {
                    el.tabIndex = 0;
                    el.setAttribute('role', 'button');
                    el.setAttribute('aria-label', core.elementLabel(index, el.dataset.elementKey) + ' text. Drag or use arrow keys to move.');
                    const active = selected.block === index && selected.element === el.dataset.elementKey;
                    el.classList.toggle('is-selected', active);
                    const handle = el.querySelector('.doc-resize-handle');
                    if (active && !handle) {
                        const grip = document.createElement('span');
                        grip.className = 'doc-resize-handle';
                        grip.setAttribute('aria-hidden', 'true');
                        el.appendChild(grip);
                    } else if (!active && handle) {
                        handle.remove();
                    }
                });
            });
            bindSortable();
            bindColumnHeaders();
        }
        function showPreview(html) {
            const focused = document.activeElement;
            let restore = null;
            if (focused && preview.contains(focused)) {
                const holder = focused.closest('[data-block-index]');
                restore = {block: holder ? holder.dataset.blockIndex : null, element: focused.dataset ? focused.dataset.elementKey || null : null};
            }
            const scroll = stage.scrollTop, scrollLeft = stage.scrollLeft;
            preview.innerHTML = html;
            preview.dispatchEvent(new Event('document-preview-refresh'));
            stage.scrollTop = scroll;
            stage.scrollLeft = scrollLeft;
            decorate();
            renderColumns();
            if (restore && restore.block !== null) {
                const target = restore.element ? elementNode(restore.block, restore.element) : blockNode(restore.block);
                if (target) target.focus({preventScroll: true});
            }
        }
        function select(blockIndex, elementKey) {
            selected = {block: blockIndex, element: elementKey || null};
            decorate();
            renderSelectedPanel();
            if (blockIndex === null) {
                selectionLabel.textContent = 'Click a block or a piece of text on the page to edit it.';
            } else {
                selectionLabel.textContent = 'Selected: ' + core.blockLabel(blockIndex) + (elementKey ? ' › ' + core.elementLabel(blockIndex, elementKey) : '')
                    + ' (block ' + (blockIndex + 1) + ' of ' + core.definition().blocks.length + ')';
            }
            const type = blockIndex === null ? null : core.definition().blocks[blockIndex].type;
            form.querySelectorAll('[data-block-action]').forEach(button => {
                const action = button.dataset.blockAction;
                button.disabled = blockIndex === null || (type === 'items' && ['delete', 'duplicate', 'layout'].includes(action))
                    || (action === 'layout' && !core.supportsLayout(blockIndex));
                if (action === 'layout') button.setAttribute('aria-pressed', blockIndex !== null && core.definition().blocks[blockIndex].layout ? 'true' : 'false');
            });
        }

        // ---- Block drag and drop (SortableJS) ---------------------------------------------------------
        function bindSortable() {
            const paper = article();
            if (!Sortable || !paper) return;
            if (blockSortable && blockSortable.el === paper) return;
            if (blockSortable) blockSortable.destroy();
            blockSortable = Sortable.create(paper, {
                draggable: '[data-block-index]', animation: 150, filter: '[data-column-id],[data-element-key],.doc-resize-handle,a', preventOnFilter: false,
                group: {name: 'document-blocks', pull: false, put: ['document-palette']}, ghostClass: 'sortable-ghost',
                onEnd(event) {
                    const from = event.oldDraggableIndex ?? event.oldIndex, to = event.newDraggableIndex ?? event.newIndex;
                    if (event.from !== event.to || from === to) return;
                    const at = core.moveBlock(from, to);
                    renumber();
                    select(at, null);
                    changed(true);
                },
                onAdd(event) {
                    const type = event.item.dataset.addBlock;
                    const at = event.newDraggableIndex ?? event.newIndex;
                    event.item.remove();
                    addBlock(type, at);
                },
            });
        }
        function reorderTable(table, keys, movedHeader) {
            const labels = JSON.parse(table.dataset.columns || '{}');
            const old = Object.keys(labels);
            if (keys.length !== old.length || keys.some(key => !old.includes(key))
                || attempt(() => core.reorderColumns(table.dataset.columnKind, keys)) === false) {
                // The DOM may already have been rearranged by the drag: re-render from the definition.
                changed(true);
                return;
            }
            const reorder = node => {
                if (node === movedHeader || node.children.length !== old.length || Array.from(node.children).some(cell => cell.colSpan > 1)) return;
                const cells = Array.from(node.children);
                keys.forEach(key => node.appendChild(cells[old.indexOf(key)]));
            };
            table.querySelectorAll('tr,colgroup').forEach(reorder);
            table.dataset.columns = JSON.stringify(Object.fromEntries(keys.map(key => [key, labels[key]])));
            renderColumns();
            changed(true);
        }
        function bindColumnHeaders() {
            preview.querySelectorAll('[data-column-kind] .document-column-header').forEach(row => {
                if (!Sortable || columnSortables.has(row) || !row.querySelector('[data-column-id]')) return;
                columnSortables.add(row);
                Sortable.create(row, {
                    draggable: '[data-column-id]', direction: 'horizontal', animation: 150,
                    bubbleScroll: false, dragoverBubble: false,
                    onEnd: () => reorderTable(row.closest('table'), Array.from(row.children).map(cell => cell.dataset.columnId), row),
                });
            });
        }
        function renderColumns() {
            const list = document.getElementById('document-column-order');
            if (!list) return;
            const table = preview.querySelector('[data-column-kind]');
            list.replaceChildren();
            if (!table) return;
            const labels = JSON.parse(table.dataset.columns || '{}');
            const keys = Object.keys(labels);
            if (keys.some(key => !COLUMN_KEY.test(key))) return;
            keys.forEach((key, index) => {
                const row = el('div', {'data-column-id': key, class: 'doc-column-order-row'});
                row.appendChild(el('span', {text: '⠿ ' + labels[key]}));
                [-1, 1].forEach(direction => {
                    const button = el('button', {type: 'button', class: 'btn btn-sm', text: direction < 0 ? '←' : '→',
                        'aria-label': 'Move ' + labels[key] + (direction < 0 ? ' left' : ' right')});
                    button.disabled = index + direction < 0 || index + direction >= keys.length;
                    button.addEventListener('click', () => {
                        const next = keys.slice();
                        [next[index], next[index + direction]] = [next[index + direction], next[index]];
                        reorderTable(table, next, null);
                        const focus = list.querySelector('[data-column-id="' + key + '"] button' + (direction > 0 ? ':last-child' : ''));
                        if (focus) focus.focus();
                    });
                    row.appendChild(button);
                });
                list.appendChild(row);
            });
            if (list._columnSortable) list._columnSortable.destroy();
            if (Sortable) list._columnSortable = Sortable.create(list, {draggable: '[data-column-id]', animation: 150,
                onEnd: () => reorderTable(table, Array.from(list.children).map(row => row.dataset.columnId), null)});
            form.querySelectorAll('[data-equipment-only]').forEach(node => { node.hidden = table.dataset.columnKind === 'report'; });
        }
        // Keep the optimistic DOM consistent with the definition until the server preview arrives.
        function renumber() {
            blockNodes().forEach((node, i) => { node.dataset.blockIndex = String(i); });
        }
        function addBlock(type, at) {
            attempt(() => {
                const index = core.addBlock(type, at);
                select(index, null);
                changed(true);
                activateTab('selected');
            });
        }
        const palette = document.getElementById('document-palette');
        if (palette) {
            if (Sortable) {
                Sortable.create(palette, {group: {name: 'document-palette', pull: 'clone', put: false}, sort: false, draggable: '[data-add-block]'});
            }
            palette.addEventListener('click', event => {
                const button = event.target.closest('[data-add-block]');
                if (button) addBlock(button.dataset.addBlock, selected.block === null ? null : selected.block + 1);
            });
        }

        // ---- Element dragging (pointer events) --------------------------------------------------------
        let drag = null;
        preview.addEventListener('pointerdown', event => {
            if (event.button !== 0) return;
            if (event.target.closest('[data-column-id]')) return;
            const elementEl = event.target.closest('[data-element-key]');
            const holder = event.target.closest('[data-block-index]');
            if (!holder) return;
            const index = Number(holder.dataset.blockIndex);
            if (!elementEl) {
                if (!event.target.closest('a')) select(index, null);
                return;
            }
            const key = elementEl.dataset.elementKey;
            const el = core.element(index, key);
            const area = elementEl.closest('.document-element-layout');
            if (!el || !area) return;
            event.preventDefault();
            event.stopPropagation();
            select(index, key);
            const node = elementNode(index, key);
            const areaStyle = getComputedStyle(area), paper = article(), paperStyle = getComputedStyle(paper);
            const stride = paper.getBoundingClientRect().width + (parseFloat(getComputedStyle(preview).getPropertyValue('--sheet-gap')) || 0);
            const columnHeight = paper.clientHeight - parseFloat(paperStyle.paddingTop) - parseFloat(paperStyle.paddingBottom);
            const pageAt = x => Math.floor((x - paper.getBoundingClientRect().left) / stride);
            const rect = {width: parseFloat(areaStyle.width), height: parseFloat(areaStyle.height)};
            drag = {index, key, node, startX: event.clientX, startY: event.clientY, origin: Object.assign({}, el), rect, stride, columnHeight, pageAt,
                startPage: pageAt(event.clientX), startScrollLeft: stage.scrollLeft, startScrollTop: stage.scrollTop,
                resize: !!event.target.closest('.doc-resize-handle'), moved: false, pointer: event.pointerId};
            if (node && node.setPointerCapture) node.setPointerCapture(event.pointerId);
        }, true);
        preview.addEventListener('pointermove', event => {
            if (!drag || event.pointerId !== drag.pointer) return;
            const pageDelta = drag.pageAt(event.clientX) - drag.startPage;
            const dx = (event.clientX - drag.startX + stage.scrollLeft - drag.startScrollLeft - pageDelta * drag.stride) / Math.max(1, drag.rect.width) * 100;
            const dy = (event.clientY - drag.startY + stage.scrollTop - drag.startScrollTop + pageDelta * drag.columnHeight) / Math.max(1, drag.rect.height) * 100;
            if (Math.abs(dx) + Math.abs(dy) < .5 && !drag.moved) return;
            drag.moved = true;
            const o = drag.origin;
            const patch = drag.resize ? {w: clamp(Math.round(o.w + dx), 1, 100 - o.x)} : {x: clamp(Math.round(o.x + dx), 0, 100 - o.w), y: clamp(Math.round(o.y + dy), 0, 99)};
            const next = Object.assign({}, o, patch);
            if (drag.node) {
                drag.node.style.left = next.x + '%';
                drag.node.style.width = next.w + '%';
                drag.node.style.top = (next.y * drag.rect.height / 100) + 'px';
            }
            drag.patch = patch;
        });
        const endDrag = event => {
            if (!drag || (event && event.pointerId !== drag.pointer)) return;
            const done = drag;
            drag = null;
            if (done.moved && done.patch) {
                attempt(() => core.updateElement(done.index, done.key, done.patch));
                renderSelectedPanel();
                changed(true);
            }
        };
        preview.addEventListener('pointerup', endDrag);
        preview.addEventListener('pointercancel', endDrag);
        preview.addEventListener('click', event => {
            if (event.target.closest('[data-element-key]')) event.preventDefault();
        });

        // ---- Keyboard ---------------------------------------------------------------------------------
        preview.addEventListener('keydown', event => {
            const elementEl = event.target.closest('[data-element-key]');
            const holder = event.target.closest('[data-block-index]');
            if (!holder) return;
            const index = Number(holder.dataset.blockIndex);
            const arrows = {ArrowLeft: [-1, 0], ArrowRight: [1, 0], ArrowUp: [0, -1], ArrowDown: [0, 1]};
            if (elementEl && arrows[event.key]) {
                event.preventDefault();
                event.stopPropagation();
                const key = elementEl.dataset.elementKey;
                const step = event.shiftKey ? 5 : 1;
                const [dx, dy] = arrows[event.key];
                attempt(() => event.altKey && dx ? core.resize(index, key, dx * step) : core.nudge(index, key, dx * step, dy * step));
                select(index, key);
                changed(false);
                return;
            }
            if (elementEl) return;
            if (event.altKey && (event.key === 'ArrowUp' || event.key === 'ArrowDown')) {
                event.preventDefault();
                blockAction(event.key === 'ArrowUp' ? 'up' : 'down', index);
            } else if (event.key === 'Delete' && event.target === holder) {
                event.preventDefault();
                blockAction('delete', index);
            } else if ((event.key === 'Enter' || event.key === ' ') && event.target === holder) {
                event.preventDefault();
                select(index, null);
                activateTab('selected');
            }
        });
        preview.addEventListener('focusin', event => {
            const elementEl = event.target.closest('[data-element-key]');
            const holder = event.target.closest('[data-block-index]');
            if (!holder) return;
            const index = Number(holder.dataset.blockIndex);
            const key = elementEl ? elementEl.dataset.elementKey : null;
            if (selected.block !== index || selected.element !== key) select(index, key);
        });

        // ---- Block toolbar ----------------------------------------------------------------------------
        function blockAction(action, index) {
            if (index === null || index === undefined) return;
            const ok = attempt(() => {
                let next = index;
                if (action === 'up') next = core.moveBlock(index, index - 1);
                else if (action === 'down') next = core.moveBlock(index, index + 1);
                else if (action === 'duplicate') next = core.duplicateBlock(index);
                else if (action === 'delete') next = core.removeBlock(index);
                else if (action === 'layout') core.setLayout(index, !core.definition().blocks[index].layout);
                selected = {block: next, element: null};
                return true;
            });
            if (!ok) return;
            select(selected.block, null);
            changed(true);
            const target = blockNode(selected.block);
            if (target && action !== 'layout') target.focus({preventScroll: false});
        }
        form.querySelectorAll('[data-block-action]').forEach(button => button.addEventListener('click', () => blockAction(button.dataset.blockAction, selected.block)));

        // ---- Inspector: tabs and style bindings --------------------------------------------------------
        const tabs = Array.from(form.querySelectorAll('[data-tab]'));
        function activateTab(name) {
            tabs.forEach(tab => {
                const active = tab.dataset.tab === name;
                tab.setAttribute('aria-selected', active ? 'true' : 'false');
                tab.tabIndex = active ? 0 : -1;
                const panel = document.getElementById(tab.getAttribute('aria-controls'));
                if (panel) panel.hidden = !active;
            });
        }
        tabs.forEach((tab, i) => {
            tab.addEventListener('click', () => activateTab(tab.dataset.tab));
            tab.addEventListener('keydown', event => {
                if (event.key !== 'ArrowRight' && event.key !== 'ArrowLeft') return;
                const next = tabs[(i + (event.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
                activateTab(next.dataset.tab);
                next.focus();
            });
        });
        activateTab('page');

        const styleInputs = Array.from(form.querySelectorAll('[data-style]'));
        const arrayInputs = Array.from(form.querySelectorAll('[data-style-array]'));
        function fillStyles() {
            const styles = core.definition().styles;
            styleInputs.forEach(input => {
                const value = styles[input.dataset.style];
                if (input.type === 'checkbox') input.checked = !!value;
                else input.value = value;
            });
            arrayInputs.forEach(input => { input.value = styles[input.dataset.styleArray][Number(input.dataset.index)]; });
            styleInputs.concat(arrayInputs).forEach(input => input.setCustomValidity(''));
            form.querySelectorAll('[data-header-style]').forEach(button => button.setAttribute('aria-pressed', button.dataset.headerStyle === styles.header_style ? 'true' : 'false'));
        }
        // Discrete controls (checkboxes, selects, committed values) refresh at once; typing and colour dragging are debounced briefly.
        const immediateFor = (input, event) => event.type === 'change' || input.type === 'checkbox' || input.tagName === 'SELECT';
        const onStyle = input => event => {
            const ok = attempt(() => core.setStyle(input.dataset.style, input.type === 'checkbox' ? input.checked : input.value));
            input.setCustomValidity(ok === false ? status.textContent : '');
            if (ok === false) {
                // A committed invalid value is reverted so the field always shows what the preview uses.
                if (event.type === 'change') fillStyles();
                return;
            }
            if (input.dataset.style === 'header_style') fillStyles();
            changed(immediateFor(input, event));
        };
        styleInputs.forEach(input => ['input', 'change'].forEach(type => input.addEventListener(type, onStyle(input))));
        const widthInputs = field => arrayInputs.filter(input => input.dataset.styleArray === field);
        const widthBase = {};
        const onArray = input => event => {
            const field = input.dataset.styleArray;
            const index = Number(input.dataset.index);
            if (!field.endsWith('_widths')) {
                const ok = attempt(() => core.setStyleArray(field, index, input.value));
                input.setCustomValidity(ok === false ? status.textContent : '');
                if (ok !== false) changed(event.type === 'change');
                return;
            }
            const committed = event.type === 'change';
            const typed = Number(input.value);
            if (!committed && (input.value === '' || !Number.isInteger(typed) || typed < WIDTH_MIN || typed > WIDTH_MAX)) {
                // Mid-typing ("4" on the way to "40"): wait for a usable number instead of rebalancing on a fragment.
                input.setCustomValidity('Column widths are ' + WIDTH_MIN + '–' + WIDTH_MAX + '%.');
                return;
            }
            if (input.value === '' || !Number.isFinite(typed)) {
                input.setCustomValidity('');
                fillStyles();
                delete widthBase[field];
                return;
            }
            const adjustable = widthInputs(field).map(other => Number(other.dataset.index));
            // Rebalance from the widths as they were when editing of this field started, so intermediate values do not drift.
            const ok = attempt(() => core.setWidth(field, index, typed, adjustable, widthBase[field]));
            input.setCustomValidity(ok === false ? status.textContent : '');
            if (ok === false) return;
            const widths = core.definition().styles[field];
            widthInputs(field).forEach(other => {
                if (other !== input || committed) other.value = widths[Number(other.dataset.index)];
                other.setCustomValidity('');
            });
            changed(committed);
        };
        arrayInputs.forEach(input => {
            ['input', 'change'].forEach(type => input.addEventListener(type, onArray(input)));
            if (input.dataset.styleArray.endsWith('_widths')) {
                input.addEventListener('focus', () => { widthBase[input.dataset.styleArray] = core.definition().styles[input.dataset.styleArray].slice(); });
                input.addEventListener('blur', () => { delete widthBase[input.dataset.styleArray]; });
            }
        });
        form.querySelectorAll('[data-header-style]').forEach(button => button.addEventListener('click', () => {
            if (attempt(() => core.setStyle('header_style', button.dataset.headerStyle)) === false) return;
            fillStyles();
            changed(true);
        }));
        const presetButtons = Array.from(form.querySelectorAll('[data-appearance-preset]'));
        function updatePresetState() {
            const active = core.activePreset();
            form.querySelectorAll('[data-appearance-preset]').forEach(button => button.setAttribute('aria-pressed', button.dataset.appearancePreset === active ? 'true' : 'false'));
        }
        // Applying a layout is immediate and non-blocking (no confirmation dialog); it can be re-applied at any time.
        presetButtons.forEach(button => button.addEventListener('click', () => {
            if (attempt(() => core.applyPreset(button.dataset.appearancePreset)) === false) return;
            Object.keys(widthBase).forEach(field => delete widthBase[field]);
            select(null, null);
            fillStyles();
            const name = ((initial.presets || {})[button.dataset.appearancePreset] || {}).name || 'Layout';
            changed(true, name + ' layout applied. Your blocks and text were kept; every setting stays editable.');
            setStatus(info, false, true);
        }));
        fillStyles();
        updatePresetState();

        // ---- Inspector: selected block / element -------------------------------------------------------
        const el = (tag, attrs, children) => {
            const node = document.createElement(tag);
            Object.entries(attrs || {}).forEach(([key, value]) => {
                if (key === 'text') node.textContent = value;
                else if (key === 'checked') node.checked = !!value;
                else if (key === 'value') node.value = value;
                else node.setAttribute(key, value);
            });
            (children || []).forEach(child => node.appendChild(child));
            return node;
        };
        let fieldId = 0;
        const labelled = (labelText, input, wrapClass) => {
            input.id = input.id || 'doc-field-' + (++fieldId);
            if (input.type === 'checkbox') return el('label', {class: 'form-check mb-1 ' + (wrapClass || '')}, [input, el('span', {class: 'form-check-label', text: labelText})]);
            return el('div', {class: wrapClass || 'col-6'}, [el('label', {class: 'form-label small mb-1', for: input.id, text: labelText}), input]);
        };
        const numberInput = (value, min, max, onChange) => {
            const input = el('input', {type: 'number', class: 'form-control form-control-sm', min: String(min), max: String(max), step: '1', value: String(value)});
            ['input', 'change'].forEach(type => input.addEventListener(type, () => {
                const ok = attempt(() => onChange(input.value));
                input.setCustomValidity(ok === false ? status.textContent : '');
                if (ok !== false) changed(type === 'change');
            }));
            return input;
        };
        function renderSelectedPanel() {
            selectedPanel.replaceChildren();
            if (selected.block === null || !core.definition().blocks[selected.block]) {
                selectedPanel.appendChild(el('p', {class: 'small text-secondary', text: 'Select a block or text item on the page.'}));
                return;
            }
            const index = selected.block;
            const b = core.definition().blocks[index];
            selectedPanel.appendChild(el('h4', {text: core.blockLabel(index) + ' block'}));
            if (!['spacer', 'logo', 'totals', 'details'].includes(b.type)) {
                const area = el('textarea', {class: 'form-control form-control-sm', rows: b.type === 'text' ? '4' : '2', maxlength: '4000', value: b.text});
                area.value = b.text;
                ['input', 'change'].forEach(type => area.addEventListener(type, () => { core.setBlockText(index, area.value); changed(type === 'change'); }));
                selectedPanel.appendChild(labelled({heading: 'Title', items: 'Table heading', barcode: 'Barcode label', signature: 'Signature label'}[b.type] || 'Text', area, 'mb-2'));
            }
            const sizing = Object.assign({}, initial.blockDefaults, b.sizing || {});
            const sizeRow = el('div', {class: 'row g-2 mb-2'});
            Object.entries({width: 'Width %', min_height: 'Min height px', max_height: 'Max height px', padding: 'Padding px', text_size: 'Text pt (0 = auto)', spacing: 'Space after px'}).forEach(([field, text]) => {
                sizeRow.appendChild(labelled(text, numberInput(sizing[field], SIZING_FIELDS[field][0], SIZING_FIELDS[field][1], value => core.setSizing(index, field, value))));
            });
            selectedPanel.appendChild(sizeRow);
            if (core.supportsLayout(index)) {
                const toggle = el('input', {type: 'checkbox', class: 'form-check-input', checked: !!b.layout});
                toggle.checked = !!b.layout;
                toggle.addEventListener('change', () => { blockAction('layout', index); });
                selectedPanel.appendChild(labelled('Free text positioning (drag each item on the page)', toggle));
            }
            if (b.layout) {
                selectedPanel.appendChild(el('div', {class: 'row g-2 mb-2'}, [labelled('Area height px', numberInput(b.layout.height, 20, 1200, value => core.setLayoutHeight(index, value)))]));
                const keys = Object.keys(initial.elementKeys[b.type] || {});
                keys.forEach(key => {
                    const item = core.element(index, key);
                    const row = el('div', {class: 'doc-element-row' + (selected.element === key ? ' is-selected' : '')});
                    const head = el('div', {class: 'd-flex justify-content-between align-items-center mb-1'});
                    const pick = el('button', {type: 'button', class: 'btn btn-sm btn-link p-0', text: core.elementLabel(index, key)});
                    pick.addEventListener('click', () => {
                        if (!core.element(index, key)) attempt(() => core.updateElement(index, key, {}));
                        select(index, key);
                        const node = elementNode(index, key);
                        if (node) node.focus();
                    });
                    const show = el('input', {type: 'checkbox', class: 'form-check-input'});
                    show.checked = !!item && !item.hidden;
                    show.addEventListener('change', () => { attempt(() => core.updateElement(index, key, {hidden: !show.checked})); changed(true); });
                    head.append(pick, labelled('Show', show, 'mb-0'));
                    row.appendChild(head);
                    if (item && selected.element === key) {
                        const grid = el('div', {class: 'row g-1'});
                        ['x', 'y', 'w'].forEach(axis => grid.appendChild(labelled({x: 'Left %', y: 'Top %', w: 'Width %'}[axis],
                            numberInput(item[axis], axis === 'w' ? 1 : 0, axis === 'w' ? 100 : 99, value => core.updateElement(index, key, {[axis]: Number(value)})), 'col-4')));
                        grid.appendChild(labelled('Size pt', numberInput(item.size, 0, 48, value => core.updateElement(index, key, {size: Number(value)})), 'col-4'));
                        const align = el('select', {class: 'form-select form-select-sm'}, ['left', 'center', 'right'].map(v => el('option', {value: v, text: v[0].toUpperCase() + v.slice(1)})));
                        align.value = item.align;
                        align.addEventListener('change', () => { attempt(() => core.updateElement(index, key, {align: align.value})); changed(true); });
                        grid.appendChild(labelled('Align', align, 'col-4'));
                        const bold = el('input', {type: 'checkbox', class: 'form-check-input'});
                        bold.checked = item.bold;
                        bold.addEventListener('change', () => { attempt(() => core.updateElement(index, key, {bold: bold.checked})); changed(true); });
                        grid.appendChild(el('div', {class: 'col-4 d-flex align-items-end'}, [labelled('Bold', bold)]));
                        row.appendChild(grid);
                    }
                    selectedPanel.appendChild(row);
                });
            } else if (b.type === 'heading') {
                selectedPanel.appendChild(el('p', {class: 'small text-secondary', text: 'Header style, logo and colours are in the Header tab. Turn on free text positioning to drag the business name, address, show, dates, totals and logo anywhere.'}));
            }
        }

        // ---- Data source, kind, save -------------------------------------------------------------------
        if (showSelect) showSelect.addEventListener('change', () => { setStatus('Loading preview data…', false); queue.schedule(true); });
        if (reportSelect) reportSelect.addEventListener('change', () => {
            if (reportFilters) reportFilters.value = '{}';
            setStatus('Loading actual report columns…', false);
            queue.schedule(true);
        });
        const updateSamplePicker = () => {
            if (showSelect) showSelect.disabled = kindSelect.value === 'report';
            const sourceField = document.getElementById('document-report-source-field');
            if (sourceField) sourceField.hidden = kindSelect.value !== 'report';
            // Keep the selection enabled so saving an equipment-kind template does not discard preview context.
        };
        updateSamplePicker();
        kindSelect.addEventListener('change', () => { updateSamplePicker(); queue.schedule(true); });
        form.addEventListener('submit', event => {
            sync();
            const problem = core.validate();
            if (problem) {
                event.preventDefault();
                setStatus(problem, true);
            }
        });

        sync();
        decorate();
        renderColumns();
        select(null, null);
        if (showSelect && showSelect.value !== '0') queue.schedule(true);
        api.instance = {core, queue, select, blockAction, addBlock, activateTab, previewError: () => previewError};
    }

    if (typeof document !== 'undefined') {
        if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
        else init();
    }
})(typeof window !== 'undefined' ? window : globalThis);
