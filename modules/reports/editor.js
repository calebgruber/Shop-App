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
    const text = value => value.replace(/\{\{(show|client|business|dates|reference)\}\}/g, (_, key) => data[key] || '');
    const currency = value => data.currency + Number(value).toLocaleString('en-GB', {minimumFractionDigits: 2, maximumFractionDigits: 2});
    function renderPreview() {
        document.getElementById('document-definition').value = JSON.stringify(definition);
        const paper = node('article', undefined, 'document-paper');
        paper.style.fontFamily = definition.styles.font;
        paper.style.fontSize = definition.styles.size + 'pt';
        paper.style.textAlign = definition.styles.align;
        paper.style.setProperty('--doc-accent', definition.styles.accent);
        for (const b of definition.blocks) {
            if (b.type === 'heading') paper.append(node('h1', text(b.text)));
            if (b.type === 'text') {
                const p = node('p', text(b.text), 'document-text');
                p.style.whiteSpace = 'pre-line';
                paper.append(p);
            }
            if (b.type === 'details') {
                const p = node('p');
                for (const value of [data.business, data.show, data.client, data.dates, data.reference]) p.append(node('span', value), node('br'));
                paper.append(p);
            }
            if (b.type === 'barcode') {
                const panel = node('div', undefined, 'document-barcode');
                panel.append(node('strong', text(b.text)), node('br'));
                if (/^data:image\/svg\+xml;base64,[A-Za-z0-9+/=]+$/.test(data.barcode_uri || '')) {
                    const image = node('img');
                    image.src = data.barcode_uri;
                    image.alt = 'Show barcode ' + data.barcode;
                    image.style.maxWidth = '100%'; image.style.height = '100px';
                    panel.append(image, node('br'), node('span', data.barcode));
                } else panel.append(node('span', 'Show barcode is not assigned.'));
                paper.append(panel);
            }
            if (b.type === 'items') {
                paper.append(node('h2', text(b.text)));
                const table = node('table');
                const head = node('thead');
                const header = node('tr');
                for (const label of ['Equipment', 'Total qty', 'Unit cost', 'Line total']) header.append(node('th', label));
                head.append(header); table.append(head);
                const body = node('tbody');
                let category;
                for (const row of data.rows) {
                    if (category !== row.category) {
                        category = row.category;
                        const tr = node('tr', undefined, 'document-category');
                        const th = node('th', category); th.colSpan = 4; tr.append(th); body.append(tr);
                    }
                    const tr = node('tr');
                    for (const value of [row.name, row.quantity, currency(row.unit_cost), currency(row.quantity * row.unit_cost)]) tr.append(node('td', String(value)));
                    body.append(tr);
                }
                table.append(body); paper.append(table);
            }
            if (b.type === 'totals') {
                paper.append(node('p', 'Total quantity: ' + data.rows.reduce((sum, r) => sum + r.quantity, 0) + ' · Line total: ' + currency(data.rows.reduce((sum, r) => sum + r.quantity * r.unit_cost, 0))));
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
    for (const field of ['font', 'size', 'accent', 'align']) {
        const control = document.getElementById('style-' + field);
        control.value = definition.styles[field];
        control.addEventListener('input', () => {
            if (field === 'size' && (!control.checkValidity() || !control.value)) return;
            definition.styles[field] = field === 'size' ? Number(control.value) : control.value;
            renderPreview();
        });
    }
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
