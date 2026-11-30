<?php
defined('APP_ROOT') || exit;
require_perm('operations.view');
$scanOperation ??= 'prep';
$endpoint ??= url('operations/'.$scanOperation,['show_id'=>$pid]);
$orderHeader = projects_order_header($pid);
$scanLines = DB::all('SELECT pa.*,a.tag,a.asset_type_id,t.name FROM project_assets pa JOIN assets a ON a.id=pa.asset_id JOIN asset_types t ON t.id=a.asset_type_id WHERE pa.project_id=? ORDER BY t.name,a.tag', [$pid]);
$lookup = DB::all('SELECT a.id,a.asset_type_id,a.tag,a.serial,b.value AS barcode,t.name,t.tracking_mode FROM assets a JOIN asset_types t ON t.id=a.asset_type_id LEFT JOIN asset_barcodes b ON b.asset_id=a.id WHERE a.deleted_at IS NULL AND (EXISTS (SELECT 1 FROM project_order_lines l WHERE l.project_id=? AND l.asset_type_id=t.id) OR EXISTS (SELECT 1 FROM project_assets pa WHERE pa.project_id=? AND pa.asset_id=a.id)) ORDER BY t.name,a.tag LIMIT 5000', [$pid,$pid]);
$scanProducts = projects_operation_products($pid);
$enabledSteps = projects_operation_steps($pid);
$operations = DB::all('SELECT id,receipt_json,created_at FROM project_asset_operations WHERE project_id=? ORDER BY id DESC LIMIT 100', [$pid]);
$canExportReceipts = can('reports.view') && can('reports.export');
?>
<style>
.scan-product { border-left: .3rem solid var(--scan-color); border-radius: .6rem; box-shadow: 0 2px 8px rgba(20,35,55,.05); }
.scan-product-red { --scan-color: #d63939; }
.scan-product-yellow { --scan-color: #f59f00; }
.scan-product-green { --scan-color: #2fb344; }
.scan-product h4 { margin: 0 0 .35rem; font-size: 1.1rem; font-weight: 650; }
.scan-product .scan-category { margin: 0 0 .55rem; }
.scan-product .scan-identifier { color: var(--tblr-secondary-color, #667085); font-size: .9rem; overflow-wrap: anywhere; margin: 0 0 .75rem; }
.scan-product .scan-count { display: block; font-size: 1.5rem; font-weight: 700; line-height: 1.2; margin-bottom: .35rem; }
.scan-product .scan-detail { margin: 0; color: var(--tblr-secondary-color, #667085); font-size: .9rem; overflow-wrap: anywhere; }
#scanFullscreenHeading, #scanViewControls, #scanSingleProduct { display: none; }
#showScanPanel:fullscreen { overflow: auto; padding: clamp(1rem, 2vw, 2rem); background: var(--tblr-body-bg, #f6f8fb); }
#showScanPanel:fullscreen .scan-normal-only { display: none !important; }
#showScanPanel:fullscreen #scanFullscreenHeading { display: block; font-size: clamp(1.5rem,2.1vw,2.25rem); line-height: 1.2; font-weight: 700; margin: 0 0 .35rem; }
#showScanPanel:fullscreen #scanRevision { font-size: .9rem; margin-bottom: 1rem; }
#showScanPanel:fullscreen #scanViewControls { display: flex; flex-wrap: wrap; gap: .35rem; margin-bottom: 1rem; }
#showScanPanel:fullscreen #showScanForm .form-control,
#showScanPanel:fullscreen #showScanForm .form-select, #showScanPanel:fullscreen #showScanForm .btn { font-size: 1rem; min-height: 2.75rem; }
#showScanPanel:fullscreen #scanStatus { font-size: 1rem; font-weight: 500; padding: .65rem .85rem; margin-bottom: .75rem; }
#showScanPanel:fullscreen #scanLiveStatus:not(.scan-live-error) { display: none; }
#showScanPanel:fullscreen #scanLiveStatus.scan-live-error { font-size: 1rem; font-weight: 600; color: #b42318 !important; }
#showScanPanel:fullscreen.scan-view-single #scanProductCards { display: none; }
#showScanPanel:fullscreen.scan-view-single #scanSingleProduct { display: block; }
#showScanPanel:fullscreen .scan-product { padding: 1.2rem 1.35rem; }
#showScanPanel:fullscreen .scan-product h4 { font-size: clamp(1.15rem,1.5vw,1.45rem); }
#showScanPanel:fullscreen .scan-product .scan-count { font-size: clamp(1.6rem,2.4vw,2.25rem); }
#showScanPanel:fullscreen.scan-view-single { min-height: 100vh; display: flex; flex-direction: column; }
#showScanPanel:fullscreen.scan-view-single #scanSingleProduct { flex: 1; display: flex; min-height: 0; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-stage {
    width: 100%; flex: 1; min-height: clamp(22rem,55vh,42rem); display: grid;
    grid-template-columns: minmax(0,1.45fr) minmax(16rem,.8fr); gap: clamp(1.5rem,5vw,5rem);
    align-items: center; padding: clamp(2rem,6vw,6rem); position: relative; overflow: hidden;
    border: 1px solid var(--tblr-border-color,rgba(120,135,155,.2)); border-top: .5rem solid var(--scan-color);
    border-radius: 1rem; background: var(--tblr-bg-surface,#fff);
    box-shadow: 0 1.25rem 3.5rem rgba(20,35,55,.1);
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-stage::after {
    content: ''; position: absolute; width: 28rem; height: 28rem; right: -14rem; top: -15rem;
    border-radius: 50%; background: color-mix(in srgb,var(--scan-color) 8%,transparent); pointer-events: none;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-main,
#showScanPanel:fullscreen #scanSingleProduct .scan-single-progress { position: relative; z-index: 1; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-category {
    color: var(--tblr-secondary-color,#667085); text-transform: uppercase; letter-spacing: .12em;
    font-size: clamp(.85rem,1.15vw,1.05rem); font-weight: 700; margin: 0 0 1rem;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-name {
    font-size: clamp(2.4rem,6.6vw,6.5rem); line-height: 1.02; letter-spacing: -.045em;
    font-weight: 750; margin: 0 0 1.6rem; overflow-wrap: anywhere;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-identifier {
    display: inline-flex; flex-direction: column; gap: .3rem; max-width: 100%;
    padding: .8rem 1rem; border: 1px solid var(--tblr-border-color,rgba(120,135,155,.25)); border-radius: .65rem;
    background: var(--tblr-bg-surface-secondary,var(--tblr-bg-surface,#fff)); color: var(--tblr-secondary-color,#667085);
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-identifier strong {
    color: var(--tblr-body-color,#182433); font-family: var(--tblr-font-monospace,monospace);
    font-size: clamp(1.1rem,2vw,1.8rem); overflow-wrap: anywhere;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-progress {
    border-left: 1px solid var(--tblr-border-color,rgba(120,135,155,.25)); padding-left: clamp(1.5rem,4vw,4rem);
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-label {
    color: var(--tblr-secondary-color,#667085); text-transform: uppercase; letter-spacing: .1em;
    font-size: .9rem; font-weight: 700; margin: 0 0 .5rem;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-count {
    font-size: clamp(3rem,7vw,7rem); line-height: .95; letter-spacing: -.05em; font-weight: 750;
    margin: 0 0 1rem; font-variant-numeric: tabular-nums;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-detail {
    display: inline-flex; align-items: center; gap: .55rem; font-size: clamp(1rem,1.5vw,1.35rem);
    font-weight: 600; margin: 0; overflow-wrap: anywhere;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-state {
    display: inline-grid; place-items: center; flex: 0 0 2rem; width: 2rem; height: 2rem;
    border-radius: 50%; background: color-mix(in srgb,var(--scan-color) 16%,var(--tblr-bg-surface,#fff)); color: var(--scan-color);
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-complete {
    display: grid; place-items: center; align-content: center; text-align: center;
    width: 100%; flex: 1; min-height: clamp(22rem,55vh,42rem); padding: 3rem;
    border: 1px solid color-mix(in srgb,#2fb344 35%,var(--tblr-border-color,transparent)); border-radius: 1rem;
    background: var(--tblr-bg-surface,#fff); box-shadow: 0 1.25rem 3.5rem rgba(20,35,55,.1);
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-complete h3 {
    font-size: clamp(2.4rem,6vw,5rem); font-weight: 750; letter-spacing: -.04em; margin: 0 0 .75rem;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-complete p {
    font-size: clamp(1rem,1.5vw,1.3rem); color: var(--tblr-secondary-color,#667085); margin: 0;
}
html[data-bs-theme="dark"] #showScanPanel:fullscreen { background: var(--tblr-body-bg,#182433); color: var(--tblr-body-color,#f8fafc); }
html[data-bs-theme="dark"] #showScanPanel:fullscreen #scanSingleProduct .scan-single-stage,
html[data-bs-theme="dark"] #showScanPanel:fullscreen #scanSingleProduct .scan-single-complete {
    background: var(--tblr-bg-surface,#1f2937); box-shadow: 0 1.25rem 3.5rem rgba(0,0,0,.28);
}
html[data-bs-theme="dark"] #showScanPanel:fullscreen #scanSingleProduct .scan-single-identifier {
    background: var(--tblr-bg-surface-secondary,#263445);
}
html[data-bs-theme="dark"] #showScanPanel:fullscreen #scanSingleProduct .scan-single-identifier strong {
    color: var(--tblr-body-color,#f8fafc);
}
html[data-bs-theme="dark"] #showScanPanel:fullscreen #scanSingleProduct .scan-single-state {
    background: color-mix(in srgb,var(--scan-color) 24%,var(--tblr-bg-surface,#1f2937));
}
@media (max-width: 760px) {
    #showScanPanel:fullscreen #scanSingleProduct .scan-single-stage { grid-template-columns: 1fr; gap: 1.5rem; padding: 1.5rem; }
    #showScanPanel:fullscreen #scanSingleProduct .scan-single-name { font-size: clamp(2.1rem,11vw,4rem); }
    #showScanPanel:fullscreen #scanSingleProduct .scan-single-progress { border-left: 0; border-top: 1px solid rgba(120,135,155,.25); padding: 1.25rem 0 0; }
    #showScanPanel:fullscreen #scanSingleProduct .scan-single-count { font-size: clamp(3rem,15vw,5rem); }
}
@media (prefers-reduced-motion: no-preference) {
    #showScanPanel:fullscreen #scanSingleProduct .scan-single-stage,
    #showScanPanel:fullscreen #scanSingleProduct .scan-single-complete {
        animation: scan-stage-in .24s ease-out both;
    }
}
@keyframes scan-stage-in {
    from { opacity: 0; transform: translateY(8px); }
    to { opacity: 1; transform: translateY(0); }
}
</style>
<div id="showScanPanel" class="card-body scan-view-single">
    <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
        <h3 class="mb-0 scan-normal-only">Selected show: <?= e($project['name']) ?></h3>
        <span class="font-monospace scan-normal-only"><?= projects_order_barcode_svg($orderHeader['barcode']) ?><code><?= e($orderHeader['barcode']) ?></code></span>
        <button type="button" id="scanFullscreen" class="btn ms-auto">Fullscreen</button>
        <label class="form-check mb-0"><input id="scanAudio" type="checkbox" class="form-check-input" checked><span class="form-check-label">Audio feedback</span></label>
    </div>
    <h2 id="scanFullscreenHeading"><span id="scanFullscreenOperation"><?= e(projects_operation_labels()[$scanOperation]) ?></span> · <?= e($project['name']) ?></h2>
    <p id="scanRevision" class="text-secondary"><?= e(projects_operation_revision_label($pid)) ?></p>
    <div id="scanViewControls" role="group" aria-label="Fullscreen view">
        <button type="button" id="scanViewSingle" class="btn btn-primary" aria-pressed="true">One item</button>
        <button type="button" id="scanViewCards" class="btn" aria-pressed="false">All cards</button>
    </div>
    <p class="text-secondary scan-normal-only">Scan a show label to switch shows; item scanners enter a barcode then Enter. Workflow: <?= e(implode(' → ',array_map(fn($step)=>projects_operation_labels()[$step],$enabledSteps))) ?>. Finish any partial session and print its receipt; continue remaining products later. Return releases stock; finishing a session does not. Receipts are immutable.</p>
    <?php if (empty($orderHeader['created_at'])): ?>
        <?php if ((int)$orderHeader['version'] === 0 && DB::value('SELECT 1 FROM project_assets WHERE project_id=? LIMIT 1',[$pid])): ?>
            <div class="alert alert-warning">Legacy show: operations can advance existing allocations only; preparation cannot exceed the quantity already allocated. New stock requires an initial product order on a separate show.</div>
        <?php else: ?>
            <div class="alert alert-warning">This show has only a draft. Create its initial product order before processing stock.</div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (can('operations.manage')): ?>
    <form id="showScanForm" class="row g-2 align-items-end">
        <div class="col-md-2"><label for="scanOperation" class="form-label">Operation</label><select id="scanOperation" class="form-select"><?php foreach ($enabledSteps as $key): $label=projects_operation_labels()[$key]; ?><option value="<?= e($key) ?>" <?= $scanOperation===$key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label for="scanQuantity" class="form-label">Quantity</label><input id="scanQuantity" type="number" min="1" max="100000" step="1" value="1" class="form-control" required></div>
        <div class="col-md-6"><label for="scanBarcode" class="form-label">Focused scan box / manual lookup</label><input id="scanBarcode" type="text" class="form-control form-control-lg" maxlength="190" autocomplete="off" autofocus list="scanManualItems" placeholder="Scan barcode or enter exact tag / serial" required><datalist id="scanManualItems"><?php foreach($lookup as $item): ?><option value="<?= e($item['tag']) ?>"><?= e($item['name'] . ' · ' . ($item['serial'] ?: $item['tracking_mode'])) ?></option><?php endforeach; ?></datalist></div>
        <div class="col-md-2"><button class="btn btn-primary w-100" id="scanSubmit" type="submit">Record operation</button></div>
    </form>
    <div class="mt-3">
        <label for="scanItemSearch" class="form-label">Search stock by product, tag, serial, barcode or stock ID</label>
        <input id="scanItemSearch" type="search" class="form-control" maxlength="100" autocomplete="off" placeholder="Search items on this show">
        <div id="scanItemResults" class="list-group mt-2" aria-label="Matching stock items"></div>
        <p id="scanItemSearchStatus" class="text-secondary small mt-1" role="status">Search to select a physical stock item.</p>
        <p id="scanItemSelection" class="small" aria-live="polite">No stock item selected.</p>
        <button type="button" class="btn btn-primary" id="scanAddItem" disabled>Record selected item</button>
        <span class="text-secondary small">Uses the operation and quantity above. Select the specific stock item, especially for serialised products.</span>
    </div>
    <?php else: ?><div class="alert alert-info">Scanning requires operations management permission.</div><?php endif; ?>
    <div class="alert alert-info mt-3" id="scanStatus" role="status" aria-live="assertive">Ready. Choose an operation, then scan.</div>
    <p id="scanLiveStatus" class="text-secondary small" role="status">Counters and receipts refresh every five seconds while this page is visible.</p>
    <button type="button" class="btn btn-sm mb-3 scan-normal-only" id="scanFocus">Focus scan box</button>
    <button type="button" class="btn btn-sm mb-3" id="scanRetry" hidden>Retry same operation safely</button>
    <button type="button" class="btn btn-warning mb-3" id="scanClearWarnings" hidden>Acknowledge scan warnings</button>
    <?php if (can('operations.manage')): ?><button type="button" class="btn btn-success mb-3" id="scanFinish">Finish partial session<?= $canExportReceipts ? ' & print receipt' : '' ?></button><a id="scanSessionReceipt" class="btn mb-3" hidden>Print finished session receipt</a><?php endif; ?>
    <p class="text-secondary small scan-normal-only">Red: not scanned · Yellow: partial / warning · Green ✓: correct. Outstanding products stay above completed products. Return targets physically prepared stock; QC targets returned stock.</p>
    <div id="scanSingleProduct" aria-live="polite"></div>
    <div id="scanProductCards" class="row g-3" aria-live="polite"></div>
    <details class="mt-3 scan-normal-only"><summary>Physical stock counters</summary><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Item</th><th>Product</th><th>Allocated</th><th>Prepared</th><th>Picked</th><th>Dispatched</th><th>Returned</th><th>QC passed</th></tr></thead><tbody id="scanAllocationRows"><?php foreach($scanLines as $line): ?><tr data-asset="<?= (int)$line['asset_id'] ?>"><td><?= e($line['tag']) ?></td><td><?= e($line['name']) ?></td><?php foreach(['quantity','prepared_quantity','picked_quantity','dispatched_quantity','returned_quantity','qc_quantity'] as $field): ?><td data-counter="<?= e($field) ?>"><?= (int)$line[$field] ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></details>
    <?php if ($canExportReceipts): ?>
    <details class="mt-3 scan-normal-only"><summary>Finished partial session receipts</summary><ul class="list-group"><?php foreach(DB::all('SELECT id,operation,created_at FROM project_operation_sessions WHERE project_id=? ORDER BY id DESC LIMIT 100',[$pid]) as $session): ?><li class="list-group-item"><a href="<?= e(url('operations/receipts/'.$session['id'])) ?>">#<?= (int)$session['id'] ?> · <?= e($session['operation'].' · '.$session['created_at']) ?></a></li><?php endforeach; ?></ul></details>
    <?php endif; ?>
    <h4 class="mt-3 scan-normal-only">Immutable operation receipts (latest 100)</h4>
    <ol id="scanReceipts" class="list-group list-group-numbered scan-normal-only">
        <?php foreach($operations as $operation): $receipt=projects_order_public_receipt(json_decode($operation['receipt_json'],true)); ?>
        <li class="list-group-item"><details><summary>#<?= (int)$operation['id'] ?> · <?= e($operation['created_at'].' · '.($receipt['operation']??'').' · '.($receipt['tag']??'').' × '.($receipt['quantity']??'')) ?></summary><pre class="mb-0"><?= e(json_encode($receipt,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)) ?></pre></details><?php if ($canExportReceipts): ?><a class="btn btn-sm mt-2" href="<?= e(url('reports/documents',['project_id'=>$pid,'operation_id'=>$operation['id'],'template'=>'default:'.$receipt['operation'].'-receipt'])) ?>">Export receipt</a><?php endif; ?></li>
        <?php endforeach; ?>
    </ol>
</div>
<script nonce="<?= e(csp_nonce()) ?>">
(() => {
    const panel = document.getElementById('showScanPanel'), form = document.getElementById('showScanForm'), box = document.getElementById('scanBarcode'), status = document.getElementById('scanStatus'), retry = document.getElementById('scanRetry');
    let audio, pending = null, busy = false, polling = false, finishing = false, allComplete = false, finishedComplete = false;
    const products = new Map(<?= json_encode($scanProducts,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>.map(p=>[p.asset_type_id,p]));
    const allocations = new Map(<?= json_encode($scanLines,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>.map(a=>[Number(a.asset_id),a]));
    const lookup = <?= json_encode($lookup,JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT) ?>;
    const warnings = new Map(), fields = {prep:'prepared_quantity',pick:'picked_quantity',dispatch:'dispatched_quantity',return:'returned_quantity',qc:'qc_quantity'};
    const sessionStorageKey = <?= json_encode('show-operation-session:'.$pid.':'.auth_id()) ?>;
    let sessionScans = {}, finishRequest = null;
    try { const saved = JSON.parse(sessionStorage.getItem(sessionStorageKey) || '{}'); sessionScans = saved.scans || {}; finishRequest = saved.finish || null; } catch(error) {}
    function saveSession() { try { sessionStorage.setItem(sessionStorageKey,JSON.stringify({scans:sessionScans,finish:finishRequest})); } catch(error) {} }
    const operation = () => document.getElementById('scanOperation')?.value || <?= json_encode($scanOperation) ?>;
    function renderProducts() {
        const op=operation(), cards=document.getElementById('scanProductCards');
        const ordered=[...products.values()].map(p=>{
            const target=op==='return' ? Number(p.state.prepared_quantity) : op==='qc' ? Number(p.state.returned_quantity) : Number(p.expected);
            const actual=Number(p.state[fields[op]] || 0), warning=warnings.get(p.asset_type_id);
            const color=warning ? 'yellow' : actual===target ? 'green' : actual===0 ? 'red' : 'yellow';
            return {p,target,actual,color,warning};
        }).sort((a,b)=>a.p.category.localeCompare(b.p.category) || a.p.name.localeCompare(b.p.name) || a.p.asset_type_id-b.p.asset_type_id);
        const ranked=[...ordered].sort((a,b)=>({red:0,yellow:1,green:2}[a.color]-{red:0,yellow:1,green:2}[b.color]));
        allComplete=ordered.length>0 && ordered.every(r=>r.color==='green');
        if(!allComplete) finishedComplete=false;
        const makeCard=({p,target,actual,color,warning})=>{
            const card=document.createElement('div'), title=document.createElement('h4'), category=document.createElement('p'), identifier=document.createElement('p'), count=document.createElement('strong'), detail=document.createElement('p');
            card.className='card card-body h-100 scan-product scan-product-'+color;
            title.textContent=p.name;
            category.className='scan-category text-secondary small'; category.textContent=p.category;
            identifier.className='scan-identifier'; identifier.textContent=p.identifier ? p.identifier.label+': '+p.identifier.value : 'No stock tag or SKU available';
            count.className='scan-count';
            count.textContent=actual+' / '+target+' scanned';
            detail.className='scan-detail'; detail.textContent=warning || (color==='green' ? '✓ Complete'+(target===0 ? ' — no stock at this stage' : '') : actual===0 ? 'Not scanned' : actual<target ? (target-actual)+' remaining' : 'Too many scanned');
            card.append(title,category,identifier,count,detail);
            return card;
        };
        cards.replaceChildren();
        ranked.forEach(item=>{
            const column=document.createElement('div');
            column.className='col-md-6 col-xl-4'; column.append(makeCard(item)); cards.append(column);
        });
        const single=document.getElementById('scanSingleProduct');
        single.replaceChildren();
        const current=ordered.find(item=>item.color!=='green');
        if(current) {
            const stage=document.createElement('section'), main=document.createElement('div'), progress=document.createElement('div');
            const category=document.createElement('p'), title=document.createElement('h3'), identifier=document.createElement('div');
            const identifierLabel=document.createElement('span'), identifierValue=document.createElement('strong');
            const countLabel=document.createElement('p'), count=document.createElement('p'), detail=document.createElement('p'), state=document.createElement('span');
            stage.className='scan-single-stage scan-product-'+current.color; stage.setAttribute('aria-label','Current product');
            main.className='scan-single-main'; progress.className='scan-single-progress';
            category.className='scan-single-category'; category.textContent=current.p.category;
            title.className='scan-single-name'; title.textContent=current.p.name;
            identifier.className='scan-single-identifier';
            identifierLabel.textContent=current.p.identifier?.label || 'Identifier unavailable';
            identifierValue.textContent=current.p.identifier?.value || 'Scan the stock label';
            identifier.append(identifierLabel,identifierValue);
            countLabel.className='scan-single-label'; countLabel.textContent='Scanned / required';
            count.className='scan-single-count'; count.textContent=current.actual+' / '+current.target;
            detail.className='scan-single-detail'; state.className='scan-single-state';
            state.setAttribute('aria-hidden','true');
            const message=current.warning || (current.color==='green' ? 'Complete' : current.actual===0 ? 'Ready to scan' : current.actual<current.target ? current.target-current.actual+' remaining' : 'Too many scanned');
            state.textContent=current.color==='green' ? '✓' : current.color==='yellow' ? '!' : '•';
            detail.append(state,document.createTextNode(message));
            main.append(category,title,identifier); progress.append(countLabel,count,detail); stage.append(main,progress); single.append(stage);
        }
        else {
            const message=document.createElement('section'), title=document.createElement('h3'), detail=document.createElement('p');
            message.className='scan-single-complete';
            title.textContent=allComplete ? (finishedComplete ? 'Session complete' : 'All items are ready') : 'No items in this order';
            detail.textContent=finishedComplete ? 'This session has been finished.' : allComplete && form ? 'Press Enter in the empty scan box to finish this session, or use Finish partial session.' : 'You can finish a partial session when ready.';
            message.append(title,detail); single.append(message);
        }
        document.getElementById('scanClearWarnings').hidden=warnings.size===0;
    }
    const receiptIds = new Set(<?= json_encode(array_map('intval',array_column($operations,'id'))) ?>);
    let lastOperation = Math.max(0,...receiptIds);
    const focus = () => { if(box) { box.focus(); box.select(); } };
    function unlockAudio() {
        if(!document.getElementById('scanAudio').checked) return;
        try { audio ||= new (window.AudioContext || window.webkitAudioContext)(); audio.resume().catch(()=>{}); } catch(error) {}
    }
    function tone(level) {
        if(!document.getElementById('scanAudio').checked) return;
        try {
            audio ||= new (window.AudioContext || window.webkitAudioContext)(); audio.resume().catch(()=>{});
            const frequencies = level === 'success' ? [880,1175] : level === 'warning' ? [440,440] : [220,165,110];
            frequencies.forEach((frequency,index) => {
                const oscillator = audio.createOscillator(), gain = audio.createGain(), at = audio.currentTime + index * 0.14;
                oscillator.type = level === 'error' ? 'square' : 'sine'; oscillator.frequency.value = frequency;
                gain.gain.setValueAtTime(0.08,at); gain.gain.exponentialRampToValueAtTime(0.001,at+0.12);
                oscillator.connect(gain); gain.connect(audio.destination); oscillator.start(at); oscillator.stop(at+0.13);
            });
        } catch(error) { /* Visual status remains available when audio is unsupported. */ }
    }
    function feedback(level,message) {
        status.className = 'alert mt-3 alert-' + ({success:'success',warning:'warning',error:'danger'}[level] || 'info'); status.textContent = message; tone(level);
    }
    function receipt(result) {
        if(!result.receipt) return;
        if(receiptIds.has(result.operation_id)) return;
        receiptIds.add(result.operation_id);
        const r = result.receipt, list = document.getElementById('scanReceipts'), li = document.createElement('li'), details = document.createElement('details'), summary = document.createElement('summary'), pre = document.createElement('pre');
        li.className = 'list-group-item'; summary.textContent = '#' + (result.operation_id || 'retry') + ' · ' + r.at + ' · ' + r.operation + ' · ' + r.tag + ' × ' + r.quantity; pre.textContent = JSON.stringify(r,null,2); details.append(summary,pre); li.append(details); list.prepend(li);
        <?php if($canExportReceipts): ?>
        if(result.operation_id) { const link=document.createElement('a'); link.className='btn btn-sm mt-2'; link.textContent='Export receipt'; const base=<?= json_encode(url('reports/documents'),JSON_HEX_TAG) ?>; link.href=base+(base.includes('?')?'&':'?')+new URLSearchParams({project_id:String(r.project_id),operation_id:String(result.operation_id),template:'default:'+r.operation+'-receipt'}); li.append(link); }
        <?php endif; ?>
        if(r.allocations?.length) r.allocations.forEach(a => updateAllocation({...a,product:r.product,asset_type_id:r.asset_type_id}));
        else updateAllocation(r);
    }
    function updateAllocation(r) {
        const previous=allocations.get(Number(r.asset_id)), type=Number(r.asset_type_id || previous?.asset_type_id);
        const product=products.get(type);
        if(product) Object.entries(r.state).forEach(([key,value])=>{ product.state[key]=Number(product.state[key] || 0)+Number(value)-Number(previous?.state?.[key] ?? previous?.[key] ?? 0); });
        allocations.set(Number(r.asset_id),{...r,asset_type_id:type});
        const rows = document.getElementById('scanAllocationRows'); let row = rows.querySelector('[data-asset="' + r.asset_id + '"]');
        if(!row) {
            row = document.createElement('tr'); row.dataset.asset = r.asset_id;
            [r.tag,r.product].forEach(text => { const cell=document.createElement('td'); cell.textContent=text; row.append(cell); });
            Object.keys(r.state).forEach(key => { const cell=document.createElement('td'); cell.dataset.counter=key; row.append(cell); }); rows.append(row);
        }
        Object.entries(r.state).forEach(([key,value]) => { row.querySelector('[data-counter="' + key + '"]').textContent=String(value); });
        renderProducts();
    }
    async function poll() {
        if(document.hidden || busy || pending || polling || finishing) return;
        polling = true;
        try {
            const endpoint = <?= json_encode($endpoint,JSON_HEX_TAG) ?>;
            const response = await fetch(endpoint+(endpoint.includes('?')?'&':'?')+new URLSearchParams({operations_api:'live',after_id:String(lastOperation)}),{headers:{Accept:'application/json'},cache:'no-store'});
            if(!response.ok) { liveStatus('Live updates unavailable; last known counters are shown.',true); return; }
            const result = await response.json();
            if(busy || pending || finishing) return;
            result.receipts.forEach(receipt); result.allocations.forEach(updateAllocation);
            products.clear(); result.products.forEach(p=>products.set(p.asset_type_id,p)); renderProducts();
            if(typeof result.revision_label === 'string') document.getElementById('scanRevision').textContent=result.revision_label;
            lastOperation = Math.max(lastOperation,...result.receipts.map(r=>r.operation_id));
            const current = new Set(result.allocations.map(r=>String(r.asset_id)));
            document.querySelectorAll('#scanAllocationRows tr').forEach(row=>{ if(!current.has(row.dataset.asset)) row.remove(); });
            liveStatus('Live counters updated '+new Date().toLocaleTimeString(),false);
        } catch(error) { liveStatus('Connection interrupted; last known counters are shown.',true); }
        finally { polling = false; }
    }
    function liveStatus(message,failed) {
        const element=document.getElementById('scanLiveStatus');
        element.textContent=message; element.classList.toggle('scan-live-error',failed);
    }
    setInterval(poll,5000);
    document.addEventListener('visibilitychange',()=>{ if(!document.hidden) poll(); });
    async function send() {
        if(busy || !pending) return; busy = true; retry.hidden = true; document.getElementById('scanSubmit').disabled = true; status.textContent = 'Recording…';
        try {
            const response = await fetch(<?= json_encode($endpoint,JSON_HEX_TAG) ?>,{method:'POST',headers:{Accept:'application/json'},body:new URLSearchParams(pending)});
            const result = await response.json();
            if(!response.ok) { const error = new Error(result.error || 'Operation rejected'); error.status = response.status; throw error; }
            receipt(result);
            if(result.operation_id) {
                const ids=sessionScans[pending.operation] ||= [];
                if(!ids.includes(result.operation_id)) ids.push(result.operation_id);
                warnings.delete(Number(result.receipt.asset_type_id)); saveSession(); renderProducts();
            }
            if(pending.asset_id) {
                selectedItem = null;
                document.getElementById('scanAddItem').disabled = true;
                document.getElementById('scanItemSelection').textContent = 'No stock item selected.';
                document.getElementById('scanItemSearchStatus').textContent = 'Search to select another stock item.';
            }
            feedback(result.level,result.message); pending = null; box.value = '';
            if(result.redirect_url) window.location.assign(result.redirect_url);
        } catch(error) {
            const match=lookup.find(item=>pending?.asset_id ? Number(item.id)===Number(pending.asset_id) : [item.tag,item.serial,item.barcode].includes(pending?.barcode));
            if(match) { warnings.set(Number(match.asset_type_id),error.message); renderProducts(); }
            feedback('error',error.message + (error.status ? '' : ' Connection interrupted. Retry the same request to avoid duplicate operations.'));
            if(error.status && error.status < 500) pending = null;
            retry.hidden = !pending;
        } finally { busy = false; document.getElementById('scanSubmit').disabled = false; focus(); }
    }
    function recordItem(item) {
        if(busy || finishing) return;
        unlockAudio();
        if(pending || finishRequest) { feedback('warning','Retry the outstanding scan or finish request before scanning another item.'); return; }
        if((sessionScans[operation()] || []).length>=2000) { feedback('warning','Finish this partial session before recording more scans (2000 scans per receipt).'); return; }
        if(!document.getElementById('scanQuantity').reportValidity()) return;
        const bytes = new Uint8Array(16); crypto.getRandomValues(bytes);
        pending = {_csrf:<?= json_encode(csrf_token()) ?>,action:'order_scan',...item,operation:document.getElementById('scanOperation').value,quantity:document.getElementById('scanQuantity').value,request_key:[...bytes].map(x=>x.toString(16).padStart(2,'0')).join('')}; send();
    }
    form?.addEventListener('submit',event => {
        event.preventDefault();
        recordItem({barcode:box.value.trim()});
    });
    const search = document.getElementById('scanItemSearch'), results = document.getElementById('scanItemResults');
    let selectedItem = null, searchTimer, searchSequence = 0;
    async function searchItems(offset = 0) {
        const sequence = ++searchSequence;
        const message = document.getElementById('scanItemSearchStatus');
        message.textContent = 'Searching…';
        try {
            const endpoint = <?= json_encode($endpoint,JSON_HEX_TAG) ?>;
            const response = await fetch(endpoint+(endpoint.includes('?')?'&':'?')+new URLSearchParams({operations_api:'items',q:search.value.trim(),offset:String(offset)}),{headers:{Accept:'application/json'},cache:'no-store'});
            if (!response.ok) throw new Error('Search unavailable. Try again.');
            const data = await response.json();
            if (sequence !== searchSequence) return;
            results.replaceChildren();
            data.items.forEach(item => {
                const button = document.createElement('button');
                button.type = 'button'; button.className = 'list-group-item list-group-item-action';
                button.textContent = item.name+' · '+item.tag+(item.serial ? ' · Serial: '+item.serial : '')+' · '+item.tracking_mode+' · Stock #'+item.id+(Number(item.archived) ? ' · Archived' : '');
                button.addEventListener('click',() => {
                    searchSequence++;
                    selectedItem = item;
                    document.getElementById('scanItemSelection').textContent = 'Selected: '+button.textContent;
                    document.getElementById('scanAddItem').disabled = false;
                    results.replaceChildren();
                    message.textContent = 'Stock selected. Check the operation and quantity, then record it.';
                });
                results.append(button);
            });
            if (offset > 0) {
                const previous = document.createElement('button');
                previous.type = 'button'; previous.className = 'list-group-item list-group-item-action';
                previous.textContent = 'Previous results';
                previous.addEventListener('click',() => searchItems(Math.max(0,offset-50)));
                results.append(previous);
            }
            if (data.more && offset < 100000) {
                const next = document.createElement('button');
                next.type = 'button'; next.className = 'list-group-item list-group-item-action';
                next.textContent = 'Next results';
                next.addEventListener('click',() => searchItems(offset+50));
                results.append(next);
            }
            message.textContent = data.items.length ? 'Select a stock item.' : 'No matching stock on this show.';
        } catch(error) {
            if (sequence === searchSequence) { results.replaceChildren(); message.textContent = 'Search unavailable. Try again.'; }
        }
    }
    search?.addEventListener('input',() => {
        searchSequence++; clearTimeout(searchTimer);
        selectedItem = null; document.getElementById('scanAddItem').disabled = true;
        document.getElementById('scanItemSelection').textContent = 'No stock item selected.';
        results.replaceChildren();
        searchTimer = setTimeout(searchItems,250);
    });
    search?.addEventListener('focus',() => { if (!selectedItem && !results.children.length) searchItems(); });
    document.getElementById('scanAddItem')?.addEventListener('click',() => { if(selectedItem) recordItem({asset_id:String(selectedItem.id)}); });
    box?.addEventListener('keydown',event => {
        if(event.key !== 'Enter' || event.repeat || event.isComposing || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
            || document.fullscreenElement !== panel || !panel.classList.contains('scan-view-single') || !allComplete || finishedComplete || box.value.trim()) return;
        event.preventDefault();
        document.getElementById('scanFinish')?.click();
    });
    retry.addEventListener('click',() => { unlockAudio(); send(); }); document.getElementById('scanFocus').addEventListener('click',focus);
    document.getElementById('scanClearWarnings').addEventListener('click',() => { warnings.clear(); renderProducts(); focus(); });
    document.getElementById('scanAudio').addEventListener('change',unlockAudio);
    document.getElementById('scanOperation')?.addEventListener('change',event => {
        document.getElementById('scanFullscreenOperation').textContent=event.target.selectedOptions[0]?.textContent || event.target.value;
        finishedComplete=false; warnings.clear(); renderProducts();
        if(event.target.tomselect) { event.target.tomselect.close(); event.target.tomselect.blur(); }
        requestAnimationFrame(focus);
    });
    function setScanView(single) {
        panel.classList.toggle('scan-view-single',single);
        for(const [id,active] of [['scanViewSingle',single],['scanViewCards',!single]]) {
            const button=document.getElementById(id);
            button.setAttribute('aria-pressed',String(active)); button.classList.toggle('btn-primary',active);
        }
        focus();
    }
    document.getElementById('scanViewSingle').addEventListener('click',()=>setScanView(true));
    document.getElementById('scanViewCards').addEventListener('click',()=>setScanView(false));
    document.getElementById('scanFinish')?.addEventListener('click',async()=>{
        if(busy || pending || finishing) { feedback('warning','Resolve the pending scan before finishing.'); return; }
        const op=operation();
        if(!finishRequest) {
            const bytes=new Uint8Array(16); crypto.getRandomValues(bytes);
            finishRequest={_csrf:<?= json_encode(csrf_token()) ?>,action:'operation_finish',operation:op,operation_ids:JSON.stringify((sessionScans[op] || []).slice(0,2000)),request_key:[...bytes].map(x=>x.toString(16).padStart(2,'0')).join('')};
            saveSession();
        }
        finishing=true; document.getElementById('scanFinish').disabled=true;
        try {
            finishRequest._csrf=<?= json_encode(csrf_token()) ?>;
            const response=await fetch(<?= json_encode($endpoint,JSON_HEX_TAG) ?>,{method:'POST',headers:{Accept:'application/json'},body:new URLSearchParams(finishRequest)});
            const result=await response.json();
            if(!response.ok) {
                if(result.finished_operation_ids) {
                    const claimed=new Set(result.finished_operation_ids);
                    sessionScans[finishRequest.operation]=(sessionScans[finishRequest.operation] || []).filter(id=>!claimed.has(id)); saveSession();
                }
                const error=new Error(result.error || 'Finish rejected'); error.status=response.status; throw error;
            }
            const submitted=new Set(JSON.parse(finishRequest.operation_ids));
            const finishedOperation=finishRequest.operation;
            sessionScans[finishedOperation]=(sessionScans[finishedOperation] || []).filter(id=>!submitted.has(id)); finishRequest=null; saveSession();
            finishedComplete=finishedOperation===operation() && allComplete; renderProducts();
            feedback('success',result.message);
            <?php if ($canExportReceipts): ?>
            const link=document.getElementById('scanSessionReceipt'); link.href=result.receipt_url; link.hidden=false; window.location.assign(result.receipt_url);
            <?php endif; ?>
        } catch(error) {
            if(error.status && error.status<500) { finishRequest=null; saveSession(); }
            feedback('error',error.message+' Click Finish again to retry safely.');
        } finally { finishing=false; document.getElementById('scanFinish').disabled=false; focus(); }
    });
    document.getElementById('scanFullscreen').addEventListener('click',async () => {
        try { if(document.fullscreenElement) await document.exitFullscreen(); else await panel.requestFullscreen(); focus(); }
        catch(error) { feedback('warning','Fullscreen is unavailable in this browser. Scanning still works here.'); }
    });
    document.addEventListener('fullscreenchange',() => { panel.style.overflow = document.fullscreenElement ? 'auto' : ''; panel.style.background = 'var(--tblr-body-bg, white)'; document.getElementById('scanFullscreen').textContent=document.fullscreenElement?'Exit fullscreen':'Fullscreen'; focus(); });
    renderProducts(); focus();
})();
</script>
