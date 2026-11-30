'use strict';
(() => {
    const form = document.getElementById('document-editor');
    if (!form) return;
    const initial = JSON.parse(document.getElementById('document-editor-data').textContent);
    const definition = initial.definition;
    const data = initial.data;
    const blocks = document.getElementById('document-blocks');
    const preview = document.getElementById('document-live-preview');
    const labels = {heading: 'Heading', text: 'Text', details: 'Show details', barcode: 'Show barcode', items: 'Equipment (required)', totals: 'Totals', signature: 'Signature'};
    const node = (tag, text, className) => {
        const el = document.createElement(tag);
        if (text !== undefined) el.textContent = text;
        if (className) el.className = className;
        return el;
    };
    const text = value => value.replace(/\{\{(show|contact|contact_label|client|business|dates|reference)\}\}/g, (_, key) => data[key] || '');
    const currency = value => data.currency + Number(value).toLocaleString('en-GB', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    const elementKeys = initial.elementKeys || {};
    const elementDefaults = initial.elementDefaults || {};
    const clamp = (value, min, max) => Math.min(max, Math.max(min, Math.round(value)));
    const rowDetails = row => (row.category_code ? [row.category_code] : []).concat(row.details || []);
    const totals = () => ({quantity: data.rows.reduce((sum, r) => sum + r.quantity, 0), total: data.rows.reduce((sum, r) => sum + r.quantity * (r.unit_cost ?? 0), 0)});
    /** Mirrors document_element_values(): returns nodes per element, or null when the PHP renderer omits it. */
    function elementNodes(b, key, font) {
        const s = definition.styles;
        const t = text(b.text);
        const {quantity, total} = totals();
        const plain = value => value ? [document.createTextNode(value)] : null;
        if (b.type === 'heading' || b.type === 'details') {
            if (key === 'business') return plain(data.business);
            if (key === 'address') return plain(data.business_address);
            if (key === 'show') return plain(data.show);
            if (key === 'title') return plain(t);
            if (key === 'contact') return [node('strong', data.contact_label + ':'), document.createTextNode(' ' + (data.contact ?? data.client ?? ''))];
            if (key === 'dates') return plain(data.dates);
            if (key === 'reference') return plain(data.reference);
        }
        if (key === 'total_quantity') return plain('Total quantity: ' + quantity);
        if (key === 'line_total') return data.finance ? plain('Line total: ' + currency(total)) : null;
        if (b.type === 'text') return plain(t);
        if (b.type === 'signature') return plain(t + ' __________________________________');
        if (b.type === 'barcode') {
            if (key === 'label') return plain(t);
            if (key === 'value') return plain(data.barcode);
            const generatedImage = document.getElementById('document-example-barcode')?.content.querySelector('img');
            if (!generatedImage) return plain(data.barcode ? 'PDF417 is unavailable. Install the locked Composer dependencies.' : 'Show barcode is not assigned.');
            const image = generatedImage.cloneNode(true);
            image.alt = 'PDF417 show barcode ' + data.barcode;
            image.style.height = Math.max(1, Math.min(s.layout === 'reference' ? 45 : 100, b.layout.height - font * 4 / 3 * 2.4)) + 'px';
            return [image];
        }
        return null;
    }
    function elementLayout(b, font) {
        const s = definition.styles;
        const box = node('div', undefined, 'document-element-layout');
        box.style.position = 'relative';
        box.style.height = b.layout.height + 'px';
        if (b.type === 'heading') {
            box.style.color = s.header_color;
            if (s.header_box) { box.style.backgroundColor = s.header_background; box.style.border = '1px solid ' + s.accent; }
        }
        for (const el of b.layout.elements) {
            const content = el.hidden ? null : elementNodes(b, el.key, font);
            if (!content) continue;
            const div = node('div', undefined, 'document-element document-element-' + el.key);
            Object.assign(div.style, {position: 'absolute', left: el.x + '%', top: (Math.round(el.y * b.layout.height) / 100) + 'px', width: el.w + '%', textAlign: el.align, lineHeight: '1.2', whiteSpace: 'pre-line'});
            if (el.size) div.style.fontSize = el.size + 'pt';
            if (el.bold) div.style.fontWeight = 'bold';
            div.append(...content);
            box.append(div);
        }
        return box;
    }
    function fragments(row, s, block) {
        const reference = s.layout === 'reference';
        const widths = reference ? s.reference_widths : s.column_widths;
        const pixels = (block.sizing?.text_size || s.size) * 4 / 3 * .9;
        const split = (value, column) => {
            const characters = Math.max(1, Math.floor((680 * (block.sizing?.width || 100) / 100 * widths[column] / 100 - 2 * s.cell_padding) / (pixels * .8)));
            const lines = Math.max(1, Math.floor(100 / (pixels * (reference ? 1.2 : 1.45))));
            const limit = Math.min(600, characters * lines);
            const text = Array.from(value);
            if (text.length <= limit && value.split('\n').length <= lines) return [value];
            return value.split('\n').flatMap(line => {
                const chars = Array.from(line), parts = [];
                do { parts.push(chars.splice(0, limit).join('')); } while (chars.length);
                return parts;
            });
        };
        const details = rowDetails(row).join('\n');
        const names = split(reference ? row.name : row.name + (details ? '\n' + details : ''), reference ? 1 : 0);
        const descriptions = reference ? split(details, 2) : [''];
        return Array.from({length: Math.max(names.length, descriptions.length)}, (_, i) => ({name: names[i] || '', description: descriptions[i] || '', continuation: i > 0}));
    }
    function renderPreview() {
        document.getElementById('document-definition').value = JSON.stringify(definition);
        const paper = node('article', undefined, 'document-paper document-' + definition.styles.layout);
        paper.style.fontFamily = definition.styles.font;
        paper.style.fontSize = definition.styles.size + 'pt';
        paper.style.textAlign = definition.styles.align;
        paper.style.setProperty('--doc-accent', definition.styles.accent);
        const s = definition.styles;
        const reference = s.layout === 'reference';
        let font = s.size;
        const cellStyle = (cell, part = 'item') => {
            const max = s[part + '_max_height'];
            const padding = s.cell_padding;
            const lineHeight = !reference && part !== 'heading' ? 1.45 : 1.2;
            const vertical = max ? Math.min(padding, Math.max(0, (max - font * 4 / 3 * lineHeight) / 2)) : padding;
            cell.style.padding = vertical + 'px ' + padding + 'px';
            const height = s[part + '_min_height'] || (part === 'item' || !reference ? s.row_height : 0);
            let bounded = max ? Math.min(height, max) : height;
            if (s[part + '_min_height'] || max) bounded = Math.max(0, bounded - 2 * vertical - (part === 'heading' || part === 'table_header' && reference ? 0 : 1));
            cell.style.height = bounded + 'px';
            cell.style.lineHeight = String(lineHeight);
        };
        for (const b of definition.blocks) {
            const container = node('div', undefined, 'document-content-block document-block-' + b.type);
            font = b.sizing?.text_size || s.size;
            if (b.sizing) {
                const v = b.sizing;
                const padding = v.max_height ? Math.min(v.padding, Math.max(0, (v.max_height - font * 4 / 3 * 1.2) / 2)) : v.padding;
                container.style.cssText = `width:${v.width}%;min-height:${v.min_height}px;padding:${padding}px;box-sizing:border-box;margin:0 0 ${v.spacing}px;font-size:${font}pt`;
            }
            if (b.layout) {
                container.append(elementLayout(b, font));
                paper.append(container);
                continue;
            }
            if (b.type === 'heading') {
                const heading = node('h1', text(b.text));
                if (reference) {
                    const table = node('table', undefined, 'document-business-header');
                    table.style.color = s.header_color;
                    if (s.header_box) { table.style.backgroundColor = s.header_background; table.style.border = '1px solid ' + s.accent; }
                    const row = node('tr');
                    const business = node('td'); cellStyle(business, 'heading');
                    business.append(node('strong', data.business));
                    if (data.business_address) business.append(node('br'), node('span', data.business_address));
                    const show = node('td'); cellStyle(show, 'heading'); show.style.textAlign = 'center'; show.append(node('strong', data.show));
                    const summary = node('td'); cellStyle(summary, 'heading'); summary.style.textAlign = 'right';
                    summary.append(heading, document.createTextNode('Total quantity: ' + data.rows.reduce((sum, r) => sum + r.quantity, 0)));
                    if (data.finance) summary.append(node('br'), document.createTextNode('Line total: ' + currency(data.rows.reduce((sum, r) => sum + r.quantity * (r.unit_cost ?? 0), 0))));
                    row.append(business, show, summary); table.append(row); container.append(table);
                } else {
                heading.style.color = s.header_color;
                if (s.header_box) {
                    heading.style.backgroundColor = s.header_background;
                    heading.style.border = '1px solid ' + s.accent;
                    heading.style.borderRadius = '8px';
                    heading.style.padding = '16px 20px';
                }
                if (s.heading_min_height || s.heading_max_height) { font *= 2; cellStyle(heading, 'heading'); font /= 2; }
                container.append(heading);
                }
            }
            if (b.type === 'text') {
                const p = node('p', text(b.text), 'document-text');
                p.style.whiteSpace = 'pre-line';
                container.append(p);
            }
            if (b.type === 'details') {
                const p = node('p');
                if (!reference) p.append(node('strong', data.business), node('br'), node('span', data.show), node('br'));
                p.append(node('strong', data.contact_label + ':'), document.createTextNode(' ' + (data.contact ?? data.client ?? '')),
                    reference ? document.createTextNode(' · ') : node('br'), node('span', data.dates), reference ? document.createTextNode(' · ') : node('br'), node('span', data.reference));
                container.append(p);
            }
            if (b.type === 'barcode') {
                const panel = node('div', undefined, 'document-barcode');
                panel.append(node('strong', text(b.text)), node('br'));
                const generatedImage = document.getElementById('document-example-barcode')?.content.querySelector('img');
                if (generatedImage) {
                    const image = generatedImage.cloneNode(true);
                    image.alt = 'PDF417 show barcode ' + data.barcode;
                    let height = reference ? 45 : 100;
                    if (b.sizing?.max_height) height = Math.max(1, Math.min(height, b.sizing.max_height - 2 * b.sizing.padding - font * 4 / 3 * 2.4));
                    image.style.height = height + 'px';
                    panel.append(image, node('br'), node('span', data.barcode));
                } else panel.append(node('span', data.barcode ? 'PDF417 is unavailable. Install the locked Composer dependencies.' : 'Show barcode is not assigned.'));
                container.append(panel);
            }
            if (b.type === 'items') {
                const count = data.finance ? (reference ? 5 : 4) : (reference ? 4 : 2);
                container.append(node('h2', text(b.text)));
                const table = node('table');
                table.style.tableLayout = 'fixed';
                table.style.borderCollapse = s.cell_spacing ? 'separate' : 'collapse';
                table.style.borderSpacing = s.cell_spacing + 'px';
                const columns = node('colgroup');
                const widths = (reference ? s.reference_widths : s.column_widths).slice(0, count);
                const percent = widths.map(width => Math.round(width / widths.reduce((sum, w) => sum + w, 0) * 1e6) / 1e4);
                const align = (reference ? ['document-center', 'document-text-col', 'document-text-col', 'document-num', 'document-num'] : ['document-text-col', 'document-num', 'document-num', 'document-num']).slice(0, count);
                for (const width of percent) {
                    const col = node('col'); col.style.width = width + '%'; columns.append(col);
                }
                table.append(columns);
                const head = node('thead');
                const header = node('tr');
                const tableFont = font; font *= .9;
                for (const [i, label] of (reference ? ['Line', 'ITEM', 'Description', 'Qty.', 'Item Cost'] : ['Equipment', 'Total qty', 'Unit cost', 'Line total']).slice(0, count).entries()) {
                    const th = node('th', label, align[i]); th.style.width = percent[i] + '%'; cellStyle(th, 'table_header');
                    th.style.backgroundColor = s.table_header_background; th.style.color = s.table_header_color; header.append(th);
                }
                if (!reference) { head.append(header); table.append(head); }
                const body = node('tbody');
                let category;
                let rowIndex = 0;
                for (const row of data.rows) {
                    if (category !== row.category) {
                        category = row.category;
                        const tr = node('tr', undefined, 'document-category');
                        const th = node('th', category); th.colSpan = count; cellStyle(th, 'category');
                        th.style.backgroundColor = s.category_background; th.style.color = s.category_color;
                        tr.append(th); body.append(tr);
                        if (reference) body.append(header.cloneNode(true));
                    }
                    const background = s.alternate_rows && rowIndex % 2 ? s.alternate_background : s.row_background;
                    rowIndex++;
                    const restricted = !data.finance || row.unit_cost === null;
                    const parts = fragments(row, s, b);
                    for (const part of parts) {
                    const tr = node('tr', undefined, 'document-item' + (part.continuation ? ' document-continuation' : ''));
                    const values = reference ? [part.continuation ? '' : rowIndex, part.name, part.description, part.continuation ? '' : row.quantity, part.continuation ? '' : restricted ? 'Restricted' : currency(row.unit_cost)]
                        : [parts.length === 1 ? row.name : part.name, part.continuation ? '' : row.quantity, part.continuation ? '' : restricted ? 'Restricted' : currency(row.unit_cost), part.continuation ? '' : restricted ? 'Restricted' : currency(row.quantity * row.unit_cost)];
                    for (const [i, value] of values.slice(0, count).entries()) {
                        const td = node('td', String(value), align[i]); cellStyle(td); td.style.backgroundColor = background;
                        if (reference && i === 2 || i === (reference ? 1 : 0)) td.style.whiteSpace = 'pre-line';
                        if (!reference && parts.length === 1 && i === 0 && rowDetails(row).length) {
                            td.append(node('br'));
                            const details = node('small');
                            rowDetails(row).forEach((detail, j) => { if (j) details.append(node('br')); details.append(document.createTextNode(detail)); });
                            td.append(details);
                        }
                        tr.append(td);
                    }
                    body.append(tr);
                    }
                }
                if (!data.rows.length) {
                    const tr = node('tr'); const td = node('td', 'No equipment recorded.');
                    td.colSpan = count; cellStyle(td); td.style.backgroundColor = s.row_background; tr.append(td); body.append(tr);
                }
                table.append(body); container.append(table); font = tableFont;
            }
            if (b.type === 'totals') {
                const p = node('p');
                p.append(node('strong', 'Total quantity: ' + data.rows.reduce((sum, r) => sum + r.quantity, 0) + (data.finance ? ' · Line total: ' + currency(data.rows.reduce((sum, r) => sum + r.quantity * r.unit_cost, 0)) : '')));
                container.append(p);
            }
            if (b.type === 'signature') container.append(node('p', text(b.text) + ' __________________________________', 'document-signature'));
            paper.append(container);
        }
        preview.replaceChildren(paper);
    }
    /** Per-element drag editor: pointer drag (mouse/touch/pen), arrow-key nudging and numeric fallbacks, snapped to 1%. */
    function layoutEditor(b, index) {
        const wrap = node('div', undefined, 'document-layout-editor mt-2');
        const toggleLabel = node('label', undefined, 'form-check');
        const toggle = node('input', undefined, 'form-check-input');
        toggle.type = 'checkbox'; toggle.id = 'block-' + index + '-layout'; toggle.checked = !!b.layout;
        toggleLabel.append(toggle, node('span', 'Position individual elements', 'form-check-label'));
        toggle.addEventListener('change', () => {
            if (toggle.checked) b.layout = JSON.parse(JSON.stringify(elementDefaults[b.type]));
            else delete b.layout;
            renderBlocks(); renderPreview();
        });
        wrap.append(toggleLabel);
        if (!b.layout) return wrap;
        const keys = elementKeys[b.type];
        for (const key of Object.keys(keys)) {
            if (!b.layout.elements.some(el => el.key === key)) b.layout.elements.push({key, x: 0, y: 0, w: 100, align: 'left', size: 0, bold: false, hidden: true});
        }
        const heightLabel = node('label', 'Element area height (px)', 'form-label');
        const height = node('input', undefined, 'form-control mb-2');
        height.id = heightLabel.htmlFor = 'block-' + index + '-layout_height';
        height.type = 'number'; height.min = 20; height.max = 1200; height.step = 1; height.required = true; height.value = b.layout.height;
        const canvas = node('div', undefined, 'document-layout-canvas');
        canvas.setAttribute('role', 'group');
        canvas.setAttribute('aria-label', labels[b.type] + ' element positions');
        const place = (item, el) => {
            Object.assign(item.style, {left: el.x + '%', top: el.y + '%', width: el.w + '%', textAlign: el.align, fontWeight: el.bold ? 'bold' : 'normal', opacity: el.hidden ? '.4' : '1'});
            item.setAttribute('aria-label', keys[el.key] + ': left ' + el.x + '%, top ' + el.y + '%, width ' + el.w + '%' + (el.hidden ? ', hidden' : '') + '. Arrow keys move, Alt+Left/Right resize.');
        };
        const inputs = {};
        const sync = el => {
            for (const field of ['x', 'y', 'w']) if (inputs[el.key]?.[field]) inputs[el.key][field].value = el[field];
        };
        const items = {};
        const changed = (el, live) => { place(items[el.key], el); if (!live) sync(el); renderPreview(); };
        height.addEventListener('input', () => {
            if (!height.checkValidity() || height.value === '') return;
            b.layout.height = Number(height.value); canvas.style.height = b.layout.height + 'px'; renderPreview();
        });
        canvas.style.height = b.layout.height + 'px';
        for (const el of b.layout.elements) {
            const item = node('div', keys[el.key], 'document-layout-element');
            item.id = 'block-' + index + '-element-' + el.key;
            item.tabIndex = 0;
            item.setAttribute('role', 'button');
            const handle = node('span', undefined, 'document-layout-resize');
            handle.setAttribute('aria-hidden', 'true');
            item.append(handle);
            const drag = (event, mode) => {
                if (event.button !== undefined && event.button !== 0) return;
                event.preventDefault(); event.stopPropagation();
                const target = event.currentTarget;
                const rect = canvas.getBoundingClientRect();
                const start = {x: event.clientX, y: event.clientY, ex: el.x, ey: el.y, ew: el.w};
                target.setPointerCapture?.(event.pointerId);
                const move = e => {
                    const dx = (e.clientX - start.x) / Math.max(1, rect.width) * 100;
                    const dy = (e.clientY - start.y) / Math.max(1, rect.height) * 100;
                    if (mode === 'move') { el.x = clamp(start.ex + dx, 0, 100 - el.w); el.y = clamp(start.ey + dy, 0, 99); }
                    else el.w = clamp(start.ew + dx, 1, 100 - el.x);
                    changed(el, true);
                };
                const end = () => {
                    target.removeEventListener('pointermove', move); target.removeEventListener('pointerup', end); target.removeEventListener('pointercancel', end);
                    sync(el);
                };
                target.addEventListener('pointermove', move); target.addEventListener('pointerup', end); target.addEventListener('pointercancel', end);
            };
            item.addEventListener('pointerdown', event => drag(event, 'move'));
            handle.addEventListener('pointerdown', event => drag(event, 'resize'));
            item.addEventListener('keydown', event => {
                const step = event.shiftKey ? 5 : 1;
                const moves = {ArrowLeft: [-step, 0], ArrowRight: [step, 0], ArrowUp: [0, -step], ArrowDown: [0, step]};
                if (!moves[event.key]) return;
                event.preventDefault();
                if (event.altKey && ['ArrowLeft', 'ArrowRight'].includes(event.key)) el.w = clamp(el.w + moves[event.key][0], 1, 100 - el.x);
                else { el.x = clamp(el.x + moves[event.key][0], 0, 100 - el.w); el.y = clamp(el.y + moves[event.key][1], 0, 99); }
                changed(el);
            });
            items[el.key] = item;
            place(item, el);
            canvas.append(item);
        }
        wrap.append(heightLabel, height, canvas);
        const list = node('div', undefined, 'document-layout-fields small');
        for (const el of b.layout.elements) {
            const row = node('fieldset', undefined, 'row g-1 align-items-end mb-1');
            row.append(node('legend', keys[el.key], 'col-12 small fw-bold mb-0'));
            inputs[el.key] = {};
            const field = (name, caption, control) => {
                const column = node('div', undefined, name === 'align' ? 'col-3' : 'col-2');
                const label = node('label', caption, 'form-label small mb-0');
                control.id = label.htmlFor = 'block-' + index + '-element-' + el.key + '-' + name;
                column.append(label, control); row.append(column);
                inputs[el.key][name] = control;
            };
            for (const [name, caption, min, max] of [['x', 'Left %', 0, 99], ['y', 'Top %', 0, 99], ['w', 'Width %', 1, 100], ['size', 'Size pt', 0, 48]]) {
                const input = node('input', undefined, 'form-control form-control-sm');
                input.type = 'number'; input.min = min; input.max = max; input.step = 1; input.required = true; input.value = el[name];
                input.addEventListener('input', () => {
                    const value = Number(input.value);
                    if (name === 'size') input.setCustomValidity(value > 0 && value < 6 ? 'Use 0 or 6–48 pt.' : '');
                    if (name === 'x' || name === 'w') {
                        const message = Number(inputs[el.key].x.value) + Number(inputs[el.key].w.value) > 100 ? 'Left + width must not exceed 100%.' : '';
                        inputs[el.key].x.setCustomValidity(message); inputs[el.key].w.setCustomValidity(message);
                        if (!message && inputs[el.key].x.value !== '' && inputs[el.key].w.value !== '' && inputs[el.key].x.checkValidity() && inputs[el.key].w.checkValidity()) {
                            el.x = Number(inputs[el.key].x.value); el.w = Number(inputs[el.key].w.value); changed(el, true);
                        }
                        return;
                    }
                    if (input.value === '' || !input.checkValidity()) return;
                    el[name] = value; changed(el, true);
                });
                field(name, caption, input);
            }
            const align = node('select', undefined, 'form-select form-select-sm');
            for (const value of ['left', 'center', 'right']) { const option = node('option', value[0].toUpperCase() + value.slice(1)); option.value = value; align.append(option); }
            align.value = el.align;
            align.addEventListener('change', () => { if (['left', 'center', 'right'].includes(align.value)) { el.align = align.value; changed(el, true); } });
            field('align', 'Align', align);
            for (const [name, caption] of [['bold', 'Bold'], ['hidden', 'Hide']]) {
                const column = node('div', undefined, 'col-auto');
                const label = node('label', undefined, 'form-check form-check-inline mb-0');
                const box = node('input', undefined, 'form-check-input');
                box.type = 'checkbox'; box.checked = el[name]; box.id = 'block-' + index + '-element-' + el.key + '-' + name;
                box.addEventListener('change', () => { el[name] = !!box.checked; changed(el, true); });
                label.append(box, node('span', caption, 'form-check-label')); column.append(label); row.append(column);
                inputs[el.key][name] = box;
            }
            list.append(row);
        }
        wrap.append(list);
        return wrap;
    }
    function renderBlocks() {
        blocks.replaceChildren();
        definition.blocks.forEach((b, index) => {
            const panel = node('div', undefined, 'document-block');
            const handle = node('span', '⠿ ', 'document-drag-handle');
            handle.title = 'Drag to reorder block';
            panel.append(handle, node('strong', labels[b.type]));
            const tools = node('div', undefined, 'btn-list my-2');
            const button = (label, disabled, action) => {
                const btn = node('button', label, 'btn btn-sm'); btn.type = 'button'; btn.disabled = disabled; btn.addEventListener('click', action); tools.append(btn);
            };
            const move = offset => {
                [definition.blocks[index], definition.blocks[index + offset]] = [definition.blocks[index + offset], definition.blocks[index]];
                renderBlocks(); renderPreview();
            };
            button('↑ Move up', index === 0, () => move(-1));
            button('↓ Move down', index === definition.blocks.length - 1, () => move(1));
            button('Remove', b.type === 'items', () => { definition.blocks.splice(index, 1); renderBlocks(); renderPreview(); });
            panel.append(tools);
            if (!['details', 'totals'].includes(b.type)) {
                const input = node('textarea', undefined, 'form-control');
                input.value = b.text; input.maxLength = 4000; input.setAttribute('aria-label', labels[b.type] + ' text');
                input.addEventListener('input', () => { b.text = input.value; renderPreview(); });
                panel.append(input);
            }
            const sizing = b.sizing || {width: 100, min_height: 0, max_height: 0, padding: 0, text_size: 0, spacing: 0};
            const dimensions = node('div', undefined, 'row g-2 mt-2');
            const controls = {};
            const limits = {width: [5, 100], min_height: [0, 2400], max_height: [0, 2400], padding: [0, 100], text_size: [0, 48], spacing: [0, 200]};
            const captions = {width: 'Width (%)', min_height: 'Minimum height (px)', max_height: 'Maximum height (px; 0 auto)', padding: 'Padding (px)', text_size: 'Text size (pt; 0 inherit)', spacing: 'Space after (px)'};
            for (const [key, [min, max]] of Object.entries(limits)) {
                const column = node('div', undefined, 'col-6');
                const id = 'block-' + index + '-' + key;
                const label = node('label', captions[key], 'form-label'); label.htmlFor = id;
                const input = node('input', undefined, 'form-control');
                input.id = id; input.type = 'number'; input.min = min; input.max = max; input.step = 1; input.required = true; input.value = sizing[key];
                controls[key] = input;
                input.addEventListener('input', () => {
                    controls.max_height.setCustomValidity(Number(controls.max_height.value) && Number(controls.max_height.value) < Number(controls.min_height.value) ? 'Maximum must be at least minimum.' : '');
                    controls.text_size.setCustomValidity(Number(controls.text_size.value) > 0 && Number(controls.text_size.value) < 6 ? 'Use 0 or 6–48 pt.' : '');
                    if (!Object.values(controls).every(control => control.value !== '' && control.checkValidity())) return;
                    b.sizing = Object.fromEntries(Object.entries(controls).map(([field, control]) => [field, Number(control.value)]));
                    renderPreview();
                });
                column.append(label, input); dimensions.append(column);
            }
            panel.append(dimensions);
            if (elementKeys[b.type] && elementDefaults[b.type]) panel.append(layoutEditor(b, index));
            blocks.append(panel);
        });
    }
    for (const field of Object.keys(definition.styles).filter(key => !['column_widths', 'reference_widths'].includes(key))) {
        const control = document.getElementById('style-' + field);
        if (!control) continue;
        if (control.type === 'checkbox') control.checked = definition.styles[field];
        else control.value = definition.styles[field];
        const update = () => {
            if (field.endsWith('_height') && field !== 'row_height') {
                const part = field.replace(/_(min|max)_height$/, '');
                const min = document.getElementById('style-' + part + '_min_height');
                const max = document.getElementById('style-' + part + '_max_height');
                max.setCustomValidity(Number(max.value) && Number(max.value) < Number(min.value) ? 'Maximum must be at least minimum.' : '');
                if (!min.checkValidity() || !max.checkValidity()) return;
                if (!min.value || !max.value) return;
                definition.styles[part + '_min_height'] = Number(min.value);
                definition.styles[part + '_max_height'] = Number(max.value);
            }
            if (control.type === 'number' && (!control.checkValidity() || !control.value)) return;
            definition.styles[field] = control.type === 'checkbox' ? control.checked : control.type === 'number' ? Number(control.value) : control.value;
            renderPreview();
        };
        control.addEventListener('input', update);
        control.addEventListener('change', update);
    }
    for (const [field, prefix] of [['column_widths', 'column'], ['reference_widths', 'reference-column']]) {
    const widthControls = definition.styles[field].map((width, i) => {
        const control = document.getElementById('style-' + prefix + '-' + i);
        if (control) control.value = width;
        return control;
    }).filter(Boolean);
    const expectedTotal = widthControls.reduce((sum, control) => sum + Number(control.value), 0);
    const updateWidths = () => {
        const total = widthControls.reduce((sum, control) => sum + Number(control.value), 0);
        const supported = widthControls.every(control => control.value && control.validity.rangeUnderflow === false && control.validity.rangeOverflow === false && control.validity.stepMismatch === false);
        const valid = total === expectedTotal && supported;
        widthControls[0].setCustomValidity(valid ? '' : 'Column widths must total ' + expectedTotal + '%.');
        document.getElementById('document-' + prefix + '-warning').textContent = valid ? '' : 'Column widths total ' + total + '%; use ' + expectedTotal + '% to save.';
        if (valid) {
            definition.styles[field] = definition.styles[field].map((width, i) => {
                const control = document.getElementById('style-' + prefix + '-' + i);
                return control ? Number(control.value) : width;
            });
            renderPreview();
        }
    };
    widthControls.forEach(control => {
        control.addEventListener('input', updateWidths);
        control.addEventListener('change', updateWidths);
    });
    }
    document.getElementById('add-block').addEventListener('click', () => {
        if (definition.blocks.length >= 30) return;
        const type = document.getElementById('add-block-type').value;
        definition.blocks.push({type, text: labels[type]}); renderBlocks(); renderPreview();
    });
    form.addEventListener('submit', event => {
        if (!form.checkValidity()) { event.preventDefault(); form.reportValidity(); return; }
        renderPreview();
    });
    const initSortable = () => {
        if (!window.Sortable) return;
        window.Sortable.create(blocks, {
            handle: '.document-drag-handle',
            animation: 150,
            ghostClass: 'sortable-ghost',
            onEnd: event => {
                if (event.oldIndex === event.newIndex) return;
                const moved = definition.blocks.splice(event.oldIndex, 1)[0];
                definition.blocks.splice(event.newIndex, 0, moved);
                renderBlocks(); renderPreview();
            }
        });
    };
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', initSortable, {once: true});
    else initSortable();
    renderBlocks(); renderPreview();
})();
