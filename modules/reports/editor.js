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
    function renderPreview() {
        document.getElementById('document-definition').value = JSON.stringify(definition);
        const paper = node('article', undefined, 'document-paper');
        paper.style.fontFamily = definition.styles.font;
        paper.style.fontSize = definition.styles.size + 'pt';
        paper.style.textAlign = definition.styles.align;
        paper.style.setProperty('--doc-accent', definition.styles.accent);
        const s = definition.styles;
        const cellStyle = cell => {
            cell.style.padding = s.cell_padding + 'px';
            cell.style.height = s.row_height + 'px';
        };
        for (const b of definition.blocks) {
            if (b.type === 'heading') {
                const heading = node('h1', text(b.text));
                heading.style.color = s.header_color;
                if (s.header_box) {
                    heading.style.backgroundColor = s.header_background;
                    heading.style.border = '1px solid ' + s.accent;
                    heading.style.borderRadius = '8px';
                    heading.style.padding = '16px 20px';
                }
                paper.append(heading);
            }
            if (b.type === 'text') {
                const p = node('p', text(b.text), 'document-text');
                p.style.whiteSpace = 'pre-line';
                paper.append(p);
            }
            if (b.type === 'details') {
                const p = node('p');
                p.append(node('strong', data.business), node('br'), node('span', data.show), node('br'),
                    node('strong', data.contact_label + ':'), document.createTextNode(' ' + (data.contact ?? data.client ?? '')),
                    node('br'), node('span', data.dates), node('br'), node('span', data.reference));
                paper.append(p);
            }
            if (b.type === 'barcode') {
                const panel = node('div', undefined, 'document-barcode');
                panel.append(node('strong', text(b.text)), node('br'));
                const generatedImage = document.getElementById('document-example-barcode')?.content.querySelector('img');
                if (generatedImage) {
                    const image = generatedImage.cloneNode(true);
                    image.alt = 'PDF417 show barcode ' + data.barcode;
                    panel.append(image, node('br'), node('span', data.barcode));
                } else panel.append(node('span', data.barcode ? 'PDF417 is unavailable. Install the locked Composer dependencies.' : 'Show barcode is not assigned.'));
                paper.append(panel);
            }
            if (b.type === 'items') {
                paper.append(node('h2', text(b.text)));
                const table = node('table');
                table.style.tableLayout = 'fixed';
                table.style.borderCollapse = s.cell_spacing ? 'separate' : 'collapse';
                table.style.borderSpacing = s.cell_spacing + 'px';
                const columns = node('colgroup');
                for (const width of s.column_widths) {
                    const col = node('col'); col.style.width = width + '%'; columns.append(col);
                }
                table.append(columns);
                const head = node('thead');
                const header = node('tr');
                for (const label of ['Equipment', 'Total qty', 'Unit cost', 'Line total']) {
                    const th = node('th', label); cellStyle(th);
                    th.style.backgroundColor = s.table_header_background; th.style.color = s.table_header_color; header.append(th);
                }
                head.append(header); table.append(head);
                const body = node('tbody');
                let category;
                let rowIndex = 0;
                for (const row of data.rows) {
                    if (category !== row.category) {
                        category = row.category;
                        const tr = node('tr', undefined, 'document-category');
                        const th = node('th', category); th.colSpan = 4; cellStyle(th);
                        th.style.backgroundColor = s.category_background; th.style.color = s.category_color;
                        tr.append(th); body.append(tr);
                    }
                    const tr = node('tr', undefined, 'document-item');
                    const background = s.alternate_rows && rowIndex++ % 2 ? s.alternate_background : s.row_background;
                    for (const [i, value] of [row.name, row.quantity, row.unit_cost === null ? 'Restricted' : currency(row.unit_cost), row.unit_cost === null ? 'Restricted' : currency(row.quantity * row.unit_cost)].entries()) {
                        const td = node('td', String(value)); cellStyle(td); td.style.backgroundColor = background;
                        if (i === 0 && row.details?.length) {
                            td.append(node('br'));
                            const details = node('small');
                            row.details.forEach((detail, j) => { if (j) details.append(node('br')); details.append(document.createTextNode(detail)); });
                            td.append(details);
                        }
                        tr.append(td);
                    }
                    body.append(tr);
                }
                table.append(body); paper.append(table);
            }
            if (b.type === 'totals') {
                const p = node('p');
                p.append(node('strong', 'Total quantity: ' + data.rows.reduce((sum, r) => sum + r.quantity, 0) + (data.finance ? ' · Line total: ' + currency(data.rows.reduce((sum, r) => sum + r.quantity * r.unit_cost, 0)) : '')));
                paper.append(p);
            }
            if (b.type === 'signature') paper.append(node('p', text(b.text) + ' __________________________________', 'document-signature'));
        }
        preview.replaceChildren(paper);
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
            blocks.append(panel);
        });
    }
    for (const field of Object.keys(definition.styles).filter(key => key !== 'column_widths')) {
        const control = document.getElementById('style-' + field);
        if (!control) continue;
        if (control.type === 'checkbox') control.checked = definition.styles[field];
        else control.value = definition.styles[field];
        const update = () => {
            if (control.type === 'number' && (!control.checkValidity() || !control.value)) return;
            definition.styles[field] = control.type === 'checkbox' ? control.checked : control.type === 'number' ? Number(control.value) : control.value;
            renderPreview();
        };
        control.addEventListener('input', update);
        control.addEventListener('change', update);
    }
    const widthControls = definition.styles.column_widths.map((width, i) => {
        const control = document.getElementById('style-column-' + i); control.value = width;
        return control;
    });
    const updateWidths = () => {
        const total = widthControls.reduce((sum, control) => sum + Number(control.value), 0);
        const supported = widthControls.every(control => control.value && control.validity.rangeUnderflow === false && control.validity.rangeOverflow === false && control.validity.stepMismatch === false);
        const valid = total === 100 && supported;
        widthControls[0].setCustomValidity(valid ? '' : 'Column widths must total 100%.');
        document.getElementById('document-width-warning').textContent = valid ? '' : 'Column widths total ' + total + '%; use 100% to save.';
        if (supported) { definition.styles.column_widths = widthControls.map(control => Number(control.value)); renderPreview(); }
    };
    widthControls.forEach(control => {
        control.addEventListener('input', updateWidths);
        control.addEventListener('change', updateWidths);
    });
    document.getElementById('add-block').addEventListener('click', () => {
        if (definition.blocks.length >= 30) return;
        const type = document.getElementById('add-block-type').value;
        definition.blocks.push({type, text: labels[type]}); renderBlocks(); renderPreview();
    });
    form.addEventListener('submit', renderPreview);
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
