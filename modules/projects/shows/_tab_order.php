<?php
defined('APP_ROOT') || exit;
$orderHeader = projects_order_header($pid);
$catalog = projects_order_catalog($project);
$orderCategories = array_unique(array_column($catalog, 'category_name'));
natcasesort($orderCategories);
$orderSnapshot = projects_order_public_snapshot(projects_order_comparison_snapshot(projects_order_snapshot($project), $pid));
$revisions = DB::all('SELECT id,revision_number,created_at FROM project_order_revisions WHERE project_id=? ORDER BY revision_number DESC LIMIT 200', [$pid]);
$canOrder = can('projects.assets');
$canPrice = can('projects.finance');
$legacyBlock = (int)$orderHeader['version'] === 0 && (bool)DB::value('SELECT 1 FROM project_assets WHERE project_id=? LIMIT 1', [$pid]);
$packages = projects_order_packages();
$latestRevision = $orderHeader['latest_revision_id'] ? DB::one('SELECT id,revision_number,created_at FROM project_order_revisions WHERE id=? AND project_id=?', [$orderHeader['latest_revision_id'], $pid]) : ($revisions[0] ?? null);
$importShows = $canOrder && can('projects.view') ? DB::all(
    'SELECT p.id,p.name FROM projects p LEFT JOIN project_types t ON t.id=p.type_id WHERE p.id<>? AND p.deleted_at IS NULL AND COALESCE(t.uses_assets,1)=1 ORDER BY p.name,p.id', [$pid]
) : [];
?>
<div class="card-body border-bottom">
    <?php if ($legacyBlock): ?>
    <div class="alert alert-warning" role="alert"><?= values_enabled()
        ? 'Saving an order would replace legacy allocation hire charges. Retain this show for finance and receipts and duplicate it to create a new product order. Historical receipts and prices are not converted.'
        : 'Saving an order would replace legacy allocations. Retain this show for historical receipts and duplicate it to create a new product order.' ?></div>
    <?php endif; ?>
    <div class="alert alert-info d-flex flex-wrap align-items-center gap-2 mb-3" id="orderModeBar">
        <span class="badge bg-blue text-blue-fg" id="orderModeBadge">Editing</span>
        <strong id="orderModeText" aria-live="polite"><?php if ($latestRevision): ?>Editing: Current draft (based on Revision <?= (int)$latestRevision['revision_number'] ?>, saved <?= e($latestRevision['created_at']) ?>)<?php elseif ($orderHeader['created_at']): ?>Editing: Current draft<?php else: ?>Editing: Current draft (no revision saved yet)<?php endif; ?></strong>
        <span class="ms-auto d-flex align-items-center gap-2"><label class="small text-nowrap" for="orderRevision">Working on</label><select id="orderRevision" class="form-select form-select-sm w-auto"><option value="">Current draft (editable)</option><?php foreach ($revisions as $revision): ?><option value="<?= (int)$revision['id'] ?>">Revision <?= (int)$revision['revision_number'] ?> · <?= e($revision['created_at']) ?> (read-only)</option><?php endforeach; ?></select></span>
        <span class="badge bg-green-lt" id="orderAutosave" data-state="saved" role="status" aria-live="polite" title="Draft autosave state">Saved</span>
        <button class="btn btn-sm btn-outline-secondary d-none" id="orderBackToDraft" type="button">Back to current draft</button>
    </div>
    <p class="text-secondary small" id="orderComparison" aria-live="polite"></p>
    <div class="row g-2 align-items-end">
        <div class="col-md-5"><label class="form-label" for="orderSearch">Search products</label><input class="form-control" id="orderSearch" type="search" placeholder="Product code, name or description"></div>
        <div class="col-md-4"><label class="form-label" for="orderCategory">Category / subcategory</label><select id="orderCategory" class="form-select"><option value="">All categories</option><?php foreach ($orderCategories as $category): ?><option value="<?= e($category ?? '') ?>"><?= e($category ?: 'Uncategorised') ?></option><?php endforeach; ?></select></div>
        <div class="col-md-3"><span id="orderSaveStatus" class="text-secondary small" aria-live="polite"><?= $orderHeader['created_at'] ? 'Order created' : 'Draft only · Save as a revision when ready' ?></span></div>
    </div>
    <div class="d-flex flex-wrap gap-2 mt-3 align-items-center">
        <?php if ($canOrder): ?>
        <button class="btn btn-sm" id="orderSave" type="button" <?= $legacyBlock ? 'disabled' : '' ?>>Save draft</button>
        <button class="btn btn-primary btn-sm" id="orderSnapshot" type="button" <?= $legacyBlock ? 'disabled' : '' ?>><?= $orderHeader['created_at'] ? 'Save as new revision' : 'Create initial order (Revision 1)' ?></button>
        <?php if (!$legacyBlock): ?><a class="btn btn-sm" href="<?= e(url('projects/shows/'.$pid.'/order-import')) ?>">Import from spreadsheet…</a><?php endif; ?>
        <span class="text-secondary small">Drafts autosave as you type. A revision is a frozen, read-only copy of the draft at that moment.</span>
        <?php endif; ?>
        <?php if ($canPrice): ?><strong class="ms-auto" id="orderRentalTotal"></strong><?php endif; ?>
    </div>
    <details class="mt-3">
        <summary>Advanced tools</summary>
        <div class="d-flex flex-wrap gap-2 mt-2 align-items-center">
        <label for="orderScope">Show</label><select id="orderScope" class="form-select w-auto"><option value="all">All products</option><option value="order">On this order</option><option value="available">Available stock</option></select>
        <button class="btn btn-sm" id="orderExport" type="button">Download displayed order JSON</button>
        <a class="btn btn-sm" href="<?= e(url('projects/shows/'.$pid,['tab'=>'order'])) ?>">Reload latest</a>
        <?php if (can('projects.view')): ?><a class="btn btn-sm" href="<?= e(url('projects/shows/'.$pid,['pick_list'=>1])) ?>">Physical allocation pick list</a><?php endif; ?>
        </div>
    </details>
    <?php if ($canOrder): ?>
    <details class="mt-2">
        <summary>Copy an order, packages &amp; accessories</summary>
    <?php if ($canOrder && can('projects.view')): ?>
    <div class="d-flex flex-wrap gap-2 align-items-end mt-3">
        <div><label class="form-label" for="orderImportShow">Copy from another show</label><select id="orderImportShow" class="form-select" <?= $legacyBlock ? 'disabled' : '' ?>><option value="">Choose a show…</option><?php foreach ($importShows as $show): ?><option value="<?= (int)$show['id'] ?>"><?= e($show['name']) ?> · #<?= (int)$show['id'] ?></option><?php endforeach; ?></select></div>
        <div><label class="form-label" for="orderImportRevision">Source version</label><select id="orderImportRevision" class="form-select" disabled><option value="">Current draft</option></select></div>
        <button class="btn btn-sm" type="button" id="orderImport" disabled>Copy into this draft…</button>
    </div>
    <p class="text-secondary small mb-0 mt-2">Copy replaces this draft only after confirmation; source and saved revisions remain unchanged. Prepared stock limits still apply. Create a snapshot separately when ready.</p>
    <?php endif; ?>
    <?php if ($canOrder): ?>
    <div class="d-flex flex-wrap gap-2 align-items-center mt-2">
        <button class="btn btn-sm" type="button" id="orderAccessories" <?= $legacyBlock ? 'disabled' : '' ?>>Include linked product accessories</button>
        <select id="orderPackage" class="form-select w-auto" aria-label="Package" <?= $legacyBlock ? 'disabled' : '' ?>><option value="">Choose package…</option><?php foreach($packages as $package): ?><option value="<?= (int)$package['id'] ?>"><?= e($package['name']) ?></option><?php endforeach; ?></select>
        <input id="orderPackageQuantity" type="number" class="form-control w-auto" min="1" max="100000" step="1" value="1" aria-label="Number of packages" <?= $legacyBlock ? 'disabled' : '' ?>>
        <button class="btn btn-sm" type="button" id="orderAddPackage" <?= $legacyBlock ? 'disabled' : '' ?>>Add package contents</button>
    </div>
    <?php endif; ?>
    </details>
    <?php endif; ?>
    <details class="mt-2">
        <summary>Product order help</summary>
    <p class="text-secondary small mb-0 mt-2">Products are sorted by full category / subcategory path, then name. Enter required and spare quantities to include a product.</p>
    <p class="text-secondary small mb-0 mt-2">Total quantity changes are compared with the preceding revision (the latest saved revision for a draft). Increases are green and decreases red. Rows with notes are blue; their left border still indicates an increase or decrease. Removed products remain visible at zero. The first revision has no comparison.</p>
    <p class="text-secondary small mb-0 mt-2">Edits autosave only the draft. Explicitly create the initial order before revisions or processing new stock. Version-zero legacy shows may process existing allocations without increasing them. Only the manual revision button captures a new immutable snapshot of the current draft; initial and historical snapshots never change. Availability is advisory until physical preparation. Return releases stock; QC records a post-return check.<?php if ($canPrice): ?> Rental is the unit price for the entire show period.<?php endif; ?> Accessories multiply required/spare quantities; packages add declared contents × count.</p>
    </details>
</div>
<style>
#productOrder .order-category-divider th { position: sticky; top: 0; z-index: 1; background: var(--tblr-bg-surface-secondary, #f6f8fb); text-transform: none; font-size: .875rem; letter-spacing: normal; border-top: 2px solid var(--tblr-border-color, #dce1e7); }
#productOrder tr.order-increase > td { box-shadow: inset 0 0 0 9999px rgba(47, 179, 68, .15); }
#productOrder tr.order-decrease > td { box-shadow: inset 0 0 0 9999px rgba(214, 57, 57, .15); }
#productOrder tr.order-note > td { box-shadow: inset 0 0 0 9999px rgba(32, 107, 196, .18); }
#productOrder tr.order-increase > td:first-child { border-left: 4px solid #2fb344; }
#productOrder tr.order-decrease > td:first-child { border-left: 4px solid #d63939; }
</style>
<div class="table-responsive">
    <table class="table table-vcenter" id="productOrder"><thead><tr><th>Include</th><th>Product / description</th><th>Shop total</th><th>Available</th><th>Required</th><th>Spare</th><th>Total</th><?php if ($canPrice): ?><th>Unit rental</th><th>Line rental</th><?php endif; ?><th>Notes</th></tr></thead><tbody></tbody></table>
</div>
<script nonce="<?= e(csp_nonce()) ?>">
(() => {
    const catalog = <?= json_encode($catalog, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    const initial = <?= json_encode($orderSnapshot, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    let comparison = initial.comparison;
    const quantityLabel = (quantity, delta) => String(quantity) + (delta ? ' (' + (delta > 0 ? '+' : '') + delta + ')' : '');
    const packages = <?= json_encode($packages, JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    const canEdit = <?= $canOrder && !$legacyBlock ? 'true' : 'false' ?>, canPrice = <?= $canPrice ? 'true' : 'false' ?>;
    const endpoint = <?= json_encode(url('projects/shows/'.$pid), JSON_HEX_TAG) ?>, csrf = <?= json_encode(csrf_token()) ?>;
    let displayedProject = initial.project, displayedNumber = null, created = <?= $orderHeader['created_at'] ? 'true' : 'false' ?>, version = <?= (int)$orderHeader['version'] ?>, draft = initial.lines, latest = structuredClone(draft), timer, dirty = false, busy = false, conflict = false, generation = 0, historical = false, revisionLoading = false, revisionRequest = 0, displayedRevision = '';
    const status = document.getElementById('orderSaveStatus'), body = document.querySelector('#productOrder tbody'), revision = document.getElementById('orderRevision');
    let latestRevision = <?= json_encode($latestRevision ? ['number'=>(int)$latestRevision['revision_number'],'created_at'=>$latestRevision['created_at']] : null, JSON_HEX_TAG|JSON_HEX_AMP) ?>, saveError = false, savedAt = '';
    const modeBar = document.getElementById('orderModeBar'), modeText = document.getElementById('orderModeText'), modeBadge = document.getElementById('orderModeBadge'), autosave = document.getElementById('orderAutosave'), backToDraft = document.getElementById('orderBackToDraft');
    function updateState() {
        modeBar.className = 'alert d-flex flex-wrap align-items-center gap-2 mb-3 ' + (historical ? 'alert-warning' : 'alert-info');
        modeBadge.className = 'badge ' + (historical ? 'bg-yellow text-yellow-fg' : 'bg-blue text-blue-fg');
        modeBadge.textContent = historical ? 'Read-only' : (canEdit ? 'Editing' : 'Viewing');
        modeText.textContent = historical
            ? 'Viewing Revision ' + displayedNumber + ' (read-only)' + (canEdit ? ' · switch back to the current draft to edit' : '')
            : (canEdit ? 'Editing: ' : 'Viewing: ') + 'Current draft' + (latestRevision ? ' (based on Revision ' + latestRevision.number + ', saved ' + latestRevision.created_at + ')' : ' (no revision saved yet)');
        backToDraft.classList.toggle('d-none', !historical);
        document.getElementById('orderComparison').textContent = comparison
            ? 'Total quantity changes in parentheses vs Revision ' + comparison.revision_number + '.'
            : 'No preceding revision · Quantity changes are not shown.';
        const [state, label, css] = historical ? ['readonly', 'Read-only', 'bg-secondary-lt']
            : !canEdit ? ['readonly', 'View only', 'bg-secondary-lt']
            : saveError || conflict ? ['error', 'Error · not saved', 'bg-red text-red-fg']
            : busy ? ['saving', 'Saving…', 'bg-blue-lt']
            : dirty ? ['dirty', 'Unsaved changes', 'bg-yellow text-yellow-fg']
            : ['saved', savedAt ? 'Saved ' + savedAt : 'Saved', 'bg-green-lt'];
        autosave.dataset.state = state; autosave.textContent = label; autosave.className = 'badge ' + css;
        const saveButton = document.getElementById('orderSave');
        if(saveButton) saveButton.disabled = !canEdit || historical || revisionLoading || conflict || busy || (!dirty && !saveError);
    }
    const msg = (text, error = false) => { status.textContent = text; status.className = 'small ' + (error ? 'text-danger' : 'text-secondary'); updateState(); };
    function selectRevision(value) {
        if(revision.tomselect) revision.tomselect.setValue(value,true); else revision.value=value;
    }
    function addRevision(result) {
        const value=String(result.revision_id), text='Revision '+result.revision_number;
        if(revision.tomselect) { revision.tomselect.addOption({value,text}); revision.tomselect.refreshOptions(false); }
        else { const option=document.createElement('option');option.value=value;option.textContent=text;revision.insertBefore(option,revision.options[1]||null); }
    }
    function filter() {
        const q = document.getElementById('orderSearch').value.toLowerCase(), cat = document.getElementById('orderCategory').value, scope = document.getElementById('orderScope').value;
        body.querySelectorAll('tr[data-id]').forEach(row => {
            row.hidden = !row.dataset.search.includes(q) || (cat && row.dataset.category !== cat) || (scope === 'order' && !row.querySelector('[data-field=include]').checked && row.dataset.removed !== '1') || (scope === 'available' && row.dataset.untracked !== '1' && Number(row.dataset.available) < 1);
        });
        // Category dividers only show when at least one of their products is visible.
        body.querySelectorAll('tr[data-divider]').forEach(divider => {
            let shown = 0, onOrder = 0, total = 0;
            for(let row = divider.nextElementSibling; row && !row.dataset.divider; row = row.nextElementSibling) {
                total++;
                if(!row.hidden) shown++;
                if(row.querySelector('[data-field=include]').checked) onOrder++;
            }
            divider.hidden = shown === 0;
            divider.querySelector('[data-count]').textContent = (shown === total ? total + (total === 1 ? ' product' : ' products') : shown + ' of ' + total + ' products') + ' · ' + onOrder + ' on order';
        });
    }
    function collect() {
        return [...body.querySelectorAll('tr[data-id]')].filter(r => r.querySelector('[data-field=include]').checked).map(r => {
            const line = {asset_type_id: Number(r.dataset.id)};
            r.querySelectorAll('[data-field]').forEach(el => { if (el.dataset.field !== 'include') line[el.dataset.field] = el.value; });
            return line;
        });
    }
    function totals() {
        let total = 0;
        const previous = new Map((comparison?.lines || []).map(line => [Number(line.asset_type_id), line]));
        body.querySelectorAll('tr[data-id]').forEach(r => {
            const included = r.querySelector('[data-field=include]').checked, before = previous.get(Number(r.dataset.id));
            const required = included ? Number(r.querySelector('[data-field=required_quantity]').value) : 0;
            const spare = included ? Number(r.querySelector('[data-field=spare_quantity]').value) : 0, qty = required + spare;
            const delta = comparison ? qty - Number(before?.required_quantity || 0) - Number(before?.spare_quantity || 0) : 0;
            r.classList.toggle('order-increase', delta > 0);
            r.classList.toggle('order-decrease', delta < 0);
            r.classList.toggle('order-note', r.querySelector('[data-field=notes]').value.trim() !== '');
            r.dataset.removed = !included && Number(before?.required_quantity || 0) + Number(before?.spare_quantity || 0) > 0 ? '1' : '0';
            r.querySelector('[data-removed]').hidden = r.dataset.removed !== '1';
            r.querySelector('[data-total]').textContent = quantityLabel(qty, delta);
            r.querySelector('[data-total]').className = r.dataset.untracked !== '1' && qty > Number(r.dataset.available) ? 'text-warning fw-bold' : '';
            if (canPrice) {
                const price = qty * Number(r.querySelector('[data-field=rental_price]').value);
                r.querySelector('[data-rental]').textContent = historical && !included ? '—' : price.toFixed(2);
                if (r.querySelector('[data-field=include]').checked) total += price;
            }
        });
        if (canPrice) document.getElementById('orderRentalTotal').textContent = 'Order rental total: ' + total.toFixed(2);
    }
    function render(lines) {
        const selected = new Map(lines.map(l => [Number(l.asset_type_id), l]));
        const removed = (comparison?.lines || []).filter(line => !selected.has(Number(line.asset_type_id)) && Number(line.required_quantity) + Number(line.spare_quantity) > 0);
        body.replaceChildren();
        const liveProducts = new Map(catalog.map(product=>[Number(product.id),product]));
        const products = historical ? [...lines, ...removed].map(line=>({
            ...(liveProducts.get(Number(line.asset_type_id)) || {shop_total:0,available:0}),
            ...line,id:line.asset_type_id,name:line.name,description:line.description,category_name:line.category_name,
            product_code:line.product_code || '',
            components:line.components || [],linked_accessories:line.linked_accessories || []
        })) : [...catalog, ...removed.filter(line=>!liveProducts.has(Number(line.asset_type_id))).map(line=>({...line,id:line.asset_type_id,shop_total:0,available:0}))];
        const columns = document.querySelectorAll('#productOrder thead th').length;
        let lastCategory = null;
        // Sort a display copy: historical snapshot order and export data stay untouched.
        [...products].sort((a, b) =>
            (a.category_name || '').localeCompare(b.category_name || '', undefined, {numeric:true, sensitivity:'base'}) ||
            (selected.get(Number(a.id))?.name || a.name || '').localeCompare(selected.get(Number(b.id))?.name || b.name || '', undefined, {numeric:true, sensitivity:'base'}) ||
            Number(a.id) - Number(b.id)
        ).forEach(product => {
            const categoryName = product.category_name || '';
            if(categoryName !== lastCategory || !body.lastElementChild) {
                lastCategory = categoryName;
                const divider = document.createElement('tr'), th = document.createElement('th'), count = document.createElement('span');
                divider.className = 'order-category-divider'; divider.dataset.divider = '1'; divider.dataset.category = categoryName;
                th.colSpan = columns; th.scope = 'colgroup'; th.textContent = categoryName || 'Uncategorised';
                count.className = 'ms-2 fw-normal text-secondary small'; count.dataset.count = '';
                th.append(count); divider.append(th); body.append(divider);
            }
            const line = selected.get(Number(product.id)), row = document.createElement('tr');
            row.dataset.id = product.id; row.dataset.category = product.category_name || ''; row.dataset.available = product.available;
            row.dataset.untracked = product.tracking_mode === 'untracked' ? '1' : '0';
            row.dataset.search = ((line?.name || product.name) + ' ' + (line?.description || product.description || '') + ' ' + product.product_code).toLowerCase();
            const cell = text => { const td = document.createElement('td'); td.textContent = text; row.append(td); return td; };
            const input = (field, value, type='number') => {
                const td = cell(''), el = document.createElement('input'); el.type = type; el.className = type === 'checkbox' ? 'form-check-input' : 'form-control form-control-sm';
                el.dataset.field = field; el.disabled = !canEdit || historical; el.setAttribute('aria-label', product.name + ': ' + field.replaceAll('_',' '));
                if (type === 'checkbox') el.checked = Boolean(line); else { el.value = value; if(type === 'number') { el.min = '0'; el.max = field === 'rental_price' ? '9999999999.99' : '100000'; el.step = field === 'rental_price' ? '0.01' : '1'; el.style.minWidth = '6rem'; } else el.maxLength = 5000; }
                td.append(el);
                return el;
            };
            input('include', '', 'checkbox');
            const identity = cell(line?.name || product.name), detail = document.createElement('div'); detail.className = 'text-secondary small'; detail.textContent = (line?.description || product.description || '') + ' · ' + (line?.category_name || product.category_name || 'Uncategorised'); identity.append(detail);
            const removedLabel = document.createElement('div'); removedLabel.dataset.removed = ''; removedLabel.textContent = 'Removed from order'; removedLabel.className = 'text-secondary small'; removedLabel.hidden = true; identity.append(removedLabel);
            if(product.product_code) { const code = document.createElement('div'); code.className = 'text-secondary small text-break'; code.textContent = product.product_code; identity.append(code); }
            const components = line?.components || product.components || [], links = line?.linked_accessories || product.linked_accessories || [];
            row.dataset.search += ' ' + components.map(c=>c.name).join(' ').toLowerCase() + ' ' + links.map(a=>a.name+' '+a.tag).join(' ').toLowerCase();
            if(components.length || links.length) {
                const accessories = document.createElement('div'); accessories.className='small text-secondary'; accessories.textContent = (components.length ? 'Product accessories: ' + components.map(c=>c.quantity+' × '+c.name).join(', ') : '') + (links.length ? ' · Linked stock: '+links.slice(0,12).map(a=>a.tag+' '+a.name).join(', ')+(links.length>12?'…':'') : ''); identity.append(accessories);
            }
            cell(String(product.shop_total)); cell(product.tracking_mode === 'untracked' ? 'Untracked' : String(product.available));
            input('required_quantity', line?.required_quantity || 0); input('spare_quantity', line?.spare_quantity || 0); cell('').dataset.total = '';
            if(canPrice) {
                const price = Number(product.default_rental_price || 0);
                input('rental_price', historical && !line ? '' : (line?.rental_price ?? price)); cell('').dataset.rental = '';
            }
            input('notes', line?.notes || '', 'text'); body.append(row);
        });
        totals(); filter();
    }
    async function post(action, extra={}) {
        const data = new URLSearchParams({_csrf:csrf,action,version:String(version),...extra});
        const response = await fetch(endpoint,{method:'POST',body:data,headers:{Accept:'application/json'}});
        const result = await response.json();
        if(!response.ok) { const error = new Error(result.error || 'Save failed'); error.status = response.status; throw error; }
        return result;
    }
    async function save(action='order_save') {
        if(!canEdit || historical || revisionLoading || conflict || busy || (!dirty && action==='order_save')) return;
        if([...body.querySelectorAll('input')].some(el => !el.checkValidity())) { saveError = true; msg(canPrice ? 'Not saved: fix invalid quantities or prices.' : 'Not saved: fix invalid quantities.',true); return; }
        busy = true; document.getElementById('orderSnapshot')?.toggleAttribute('disabled',true);
        const captured = generation, saved = collect(); msg('Saving…');
        try {
            const result = await post(action,{lines:JSON.stringify(saved)}); version = result.version; latest = structuredClone(saved);
            saveError = false; savedAt = new Date().toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'});
            if(result.revision_id) {
                latestRevision = {number: result.revision_number, created_at: new Date().toLocaleString()};
                comparison = {revision_number:result.revision_number, lines:structuredClone(saved)};
                totals(); filter();
            }
            if(captured === generation) { dirty = false; msg(result.revision_id ? 'Immutable snapshot '+result.revision_number+' created' : 'Draft saved · No revision created'); } else { msg('Unsaved changes…'); }
            if(result.revision_id) { addRevision(result); created=true; document.getElementById('orderSnapshot').textContent='Save as new revision'; }
        } catch(error) { conflict = error.status === 409; saveError = true; msg(error.message + (conflict ? ' Download your edits before reloading.' : ' Click Save draft to retry.'),true); }
        finally { busy = false; updateState(); document.getElementById('orderSnapshot')?.toggleAttribute('disabled',!canEdit || historical || revisionLoading || conflict); if(dirty && captured !== generation && !conflict) timer = setTimeout(()=>save(),800); }
    }
    body.addEventListener('input', event => {
        if(!canEdit || historical || revisionLoading) return;
        if(event.target.dataset.field === 'include' && !event.target.checked) {
            event.target.closest('tr').querySelector('[data-field=required_quantity]').value = '0';
            event.target.closest('tr').querySelector('[data-field=spare_quantity]').value = '0';
        }
        if(['required_quantity','spare_quantity'].includes(event.target.dataset.field) && Number(event.target.value)>0) event.target.closest('tr').querySelector('[data-field=include]').checked = true;
        if(event.target.dataset.field === 'include' && event.target.checked) {
            const required = event.target.closest('tr').querySelector('[data-field=required_quantity]'); if(Number(required.value) === 0) required.value = '1';
        }
        draft = collect(); dirty = true; generation++; totals(); filter(); msg('Unsaved changes…'); clearTimeout(timer); timer = setTimeout(()=>save(),800);
    });
    ['orderSearch','orderCategory','orderScope'].forEach(id => { document.getElementById(id).addEventListener('input', filter); document.getElementById(id).addEventListener('change', filter); });
    document.getElementById('orderSave')?.addEventListener('click',()=>save());
    document.getElementById('orderSnapshot')?.addEventListener('click',() => {
        clearTimeout(timer);
        save(created ? 'order_revision' : 'order_create');
    });
    const importShow = document.getElementById('orderImportShow'), importRevision = document.getElementById('orderImportRevision'), importButton = document.getElementById('orderImport');
    let importOptionsRequest = 0;
    function setImportRevisions(items, enabled) {
        if(importRevision.tomselect) {
            const control = importRevision.tomselect;
            control.clear(true); control.clearOptions();
            items.forEach(item=>control.addOption({value:item.value,text:item.text}));
            control.setValue('',true); control.refreshOptions(false);
            if(enabled) control.enable(); else control.disable();
        } else {
            importRevision.replaceChildren(...items.map(item=>new Option(item.text,item.value)));
            importRevision.disabled = !enabled;
        }
    }
    importShow?.addEventListener('change', async () => {
        const request = ++importOptionsRequest, source = importShow.value;
        setImportRevisions([{value:'',text:'Current draft'}],false); importButton.disabled = true;
        if(!source) return;
        try {
            const response = await fetch(endpoint + (endpoint.includes('?')?'&':'?') + new URLSearchParams({order_api:'import_options',source_id:source}),{headers:{Accept:'application/json'},cache:'no-store'});
            const data = await response.json();
            if(request !== importOptionsRequest) return;
            if(!response.ok) throw new Error(data.error || 'Could not load source versions.');
            setImportRevisions([{value:'',text:'Current draft'},...data.revisions.map(item=>({value:String(item.id),text:'Revision '+item.revision_number+' · '+item.created_at}))],true);
            importButton.disabled = false;
        } catch(error) { if(request === importOptionsRequest) msg(error.message,true); }
    });
    importButton?.addEventListener('click', async () => {
        if(historical || revisionLoading || busy || conflict) { msg('Select the current draft and resolve pending saves before copying.',true); return; }
        const source = importShow.value, sourceRevision = importRevision.value, sourceName = importShow.selectedOptions[0].textContent;
        if(!source) return;
        clearTimeout(timer); revisionLoading = true; busy = true;
        body.querySelectorAll('input').forEach(el=>el.disabled=true);
        document.getElementById('orderSnapshot')?.toggleAttribute('disabled',true);
        msg('Loading source order…');
        try {
            const response = await fetch(endpoint + (endpoint.includes('?')?'&':'?') + new URLSearchParams({order_api:'import',source_id:source,revision_id:sourceRevision}),{headers:{Accept:'application/json'},cache:'no-store'});
            const data = await response.json();
            if(!response.ok) throw new Error(data.error || 'Could not load source order.');
            const ids = new Set(catalog.map(product=>Number(product.id)));
            if(!Array.isArray(data.lines) || data.lines.length > 1000 || data.lines.some(line=>!ids.has(Number(line.asset_type_id)))) throw new Error('The source contains unavailable products. Nothing was copied.');
            if(!confirm('Replace this show’s current draft with '+(sourceRevision ? 'the selected revision' : 'the current draft')+' from '+sourceName+'? Your current draft edits will be replaced. Saved revisions and the source will not change.')) {
                msg(dirty ? 'Copy cancelled · Unsaved changes retained' : 'Copy cancelled');
                return;
            }
            draft = data.lines; historical = false; displayedProject = initial.project; displayedNumber = null;
            dirty = true; generation++; render(draft);
            msg('Copied into draft · Saving; no revision created');
        } catch(error) { msg(error.message,true); }
        finally {
            busy = false; revisionLoading = false; updateState();
            body.querySelectorAll('input').forEach(el=>el.disabled=!canEdit || historical);
            document.getElementById('orderSnapshot')?.toggleAttribute('disabled',!canEdit || historical || conflict);
            if(dirty && !conflict) timer = setTimeout(()=>save(),800);
        }
    });
    document.getElementById('orderAddPackage')?.addEventListener('click',() => {
        if(historical || revisionLoading || busy || conflict) { msg('Track latest and resolve pending saves before adding a package.',true); return; }
        const chosen = packages.find(p=>String(p.id)===document.getElementById('orderPackage').value), count=Number(document.getElementById('orderPackageQuantity').value);
        if(!chosen || !Number.isInteger(count) || count<1 || count>100000) { msg('Choose a package and a valid whole-number package count.',true); return; }
        const updates = [];
        for(const component of chosen.products) {
            const row=body.querySelector('[data-id="'+component.asset_type_id+'"]'); if(!row) continue;
            const el=row.querySelector('[data-field=required_quantity]'), next=Number(el.value)+Number(component.quantity)*count;
            if(next>100000) { msg('Package contents exceed the 100000 quantity limit.',true); return; }
            updates.push([row,el,next]);
        }
        if(!updates.length) { msg('This package has no active contents.',true); return; }
        for(const [row,el,next] of updates) { el.value=next; row.querySelector('[data-field=include]').checked=true; const notes=row.querySelector('[data-field=notes]'); if(!notes.value) notes.value='Package: '+chosen.name; }
        draft=collect(); dirty=true; generation++; totals(); filter(); msg('Package added · Unsaved changes…'); clearTimeout(timer); timer=setTimeout(()=>save(),800);
    });
    document.getElementById('orderAccessories')?.addEventListener('click',async () => {
        if(historical || revisionLoading || busy || conflict) { msg('Track latest and resolve pending saves before including accessories.',true); return; }
        if([...body.querySelectorAll('input')].some(el=>!el.checkValidity())) { msg('Fix invalid quantities before expanding accessories.',true); return; }
        busy=true; dirty=true; generation++; clearTimeout(timer); body.querySelectorAll('input').forEach(el=>el.disabled=true); msg('Including accessories and saving…');
        try {
            const result=await post('order_save',{lines:JSON.stringify(collect()),include_components:'1'}); version=result.version; draft=result.snapshot.lines; latest=structuredClone(draft); dirty=false; render(draft);
            saveError=false; savedAt=new Date().toLocaleTimeString([], {hour:'2-digit', minute:'2-digit'}); msg('Accessories included · Draft saved; no revision created');
        } catch(error) { conflict=error.status===409; saveError=true; msg(error.message,true); body.querySelectorAll('input').forEach(el=>el.disabled=false); } finally { busy=false; updateState(); }
    });
    revision.addEventListener('change',async () => {
        if(dirty || busy) { selectRevision(displayedRevision); msg('Save or download/reload your edits before selecting a revision.',true); return; }
        if(!revisionLoading && revision.value===displayedRevision) return;
        const request = ++revisionRequest, requestedRevision = revision.value;
        revisionLoading = true; document.getElementById('orderSnapshot')?.toggleAttribute('disabled',true);
        body.querySelectorAll('input').forEach(el=>el.disabled=true); msg('Loading revision…');
        try {
            const res = await fetch(endpoint + (endpoint.includes('?')?'&':'?') + new URLSearchParams({order_api:requestedRevision?'revision':'latest',revision_id:requestedRevision}),{headers:{Accept:'application/json'}}); const data = await res.json();
            if(request !== revisionRequest || revision.value !== requestedRevision) return;
            if(!res.ok) throw new Error(data.error);
            historical = Boolean(requestedRevision); displayedRevision = requestedRevision; draft = data.lines;
            displayedProject = data.project; displayedNumber = data.revision_number ?? null; comparison = data.comparison;
            if(!historical) { version = data.version; latest = structuredClone(draft); conflict = false; }
            render(draft); document.getElementById('orderSnapshot')?.toggleAttribute('disabled',!canEdit || historical || conflict); msg(historical ? 'Earlier revision · Read-only' : 'Tracking current draft');
        } catch(error) {
            if(request !== revisionRequest) return;
            selectRevision(displayedRevision); render(draft); document.getElementById('orderSnapshot')?.toggleAttribute('disabled',!canEdit || historical || conflict); msg(error.message,true);
        } finally { if(request === revisionRequest) { revisionLoading=false; updateState(); } }
    });
    backToDraft.addEventListener('click', () => { selectRevision(''); revision.dispatchEvent(new Event('change')); });
    document.getElementById('orderExport').addEventListener('click',() => {
        const previous = new Map((comparison?.lines || []).map(line=>[Number(line.asset_type_id),line]));
        const quantityChanges = [...body.querySelectorAll('tr[data-id]')].filter(row=>row.querySelector('[data-field=include]').checked || row.dataset.removed === '1').map(row=>{
            const id = Number(row.dataset.id), before = previous.get(id);
            const required = Number(row.querySelector('[data-field=required_quantity]').value), spare = Number(row.querySelector('[data-field=spare_quantity]').value);
            return {asset_type_id:id, required_quantity:required, spare_quantity:spare, quantity:required+spare,
                ...(comparison ? {required_delta:required-Number(before?.required_quantity || 0), spare_delta:spare-Number(before?.spare_quantity || 0),
                    quantity_delta:required+spare-Number(before?.required_quantity || 0)-Number(before?.spare_quantity || 0)} : {}),
                removed:row.dataset.removed === '1', quantity_label:row.querySelector('[data-total]').textContent};
        });
        const blob = new Blob([JSON.stringify({project:displayedProject,draft_version:historical ? null : version,revision_id:displayedRevision || null,revision_number:displayedNumber,comparison_revision_number:comparison?.revision_number ?? null,quantity_changes:quantityChanges,lines:historical ? draft : collect()},null,2)],{type:'application/json'}), a = document.createElement('a'); a.href = URL.createObjectURL(blob); a.download = 'show-order-<?= $pid ?>.json'; a.click(); URL.revokeObjectURL(a.href);
    });
    window.addEventListener('beforeunload',event => { if(dirty || busy) { event.preventDefault(); event.returnValue = ''; } });
    let checkingVersion = false;
    async function checkRemoteVersion() {
        if(document.hidden || busy || historical || revisionLoading || conflict || checkingVersion) return;
        checkingVersion = true;
        try {
            const response = await fetch(endpoint+(endpoint.includes('?')?'&':'?')+'order_api=version',{headers:{Accept:'application/json'},cache:'no-store'});
            if(!response.ok) return;
            const remote = await response.json();
            if(busy || historical || revisionLoading) return;
            if(remote.version !== version) {
                conflict = true; clearTimeout(timer); updateState();
                msg('Another editor changed the draft. '+(dirty ? 'Your local edits are retained; download them before reloading.' : 'Reload latest to see the new draft.'),true);
            }
        } catch(error) { /* Saving still performs the authoritative concurrency check. */ }
        finally { checkingVersion = false; }
    }
    setInterval(checkRemoteVersion,5000);
    document.addEventListener('visibilitychange',()=>{ if(!document.hidden) checkRemoteVersion(); });
    render(draft); updateState();
})();
</script>
<?php require __DIR__ . '/_legacy_allocations.php'; ?>
