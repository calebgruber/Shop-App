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
$lastOperationId = (int)DB::value('SELECT COALESCE(MAX(id),0) FROM project_asset_operations WHERE project_id=?', [$pid]);
$canExportReceipts = can('reports.view') && can('reports.export');
$kdsView = $scanOperation === 'pick' && projects_operation_kds_enabled();
?>
<style>
.scan-product { border-left: .3rem solid var(--scan-color); border-radius: .6rem; box-shadow: 0 2px 8px rgba(20,35,55,.05); }
.scan-product-red { --scan-color: #d63939; }
.scan-product-yellow { --scan-color: #f59f00; }
.scan-product-green { --scan-color: #2fb344; }
.scan-product-heading { display: flex; align-items: flex-start; gap: .75rem; }
.scan-product-heading h4 { flex: 1; min-width: 0; overflow-wrap: anywhere; }
.scan-product h4 { margin: 0 0 .35rem; font-size: 1.4rem; font-weight: 650; }
.scan-product .scan-category { margin: 0 0 .55rem; font-size: 1.05rem; }
.scan-product .scan-identifier { color: var(--tblr-secondary-color, #667085); font-size: 1.05rem; overflow-wrap: anywhere; margin: 0 0 .75rem; }
.scan-product .scan-count { display: block; font-size: 1.8rem; font-weight: 700; line-height: 1.2; margin-bottom: .35rem; }
.scan-barcode-scroll { max-width: 100%; min-width: 0; overflow-x: auto; }
.scan-barcode { display: block; width: max(6rem, calc(var(--barcode-modules) * 1.5px)); height: auto; margin: 0 0 .75rem; background: #fff; fill: #000; }
.scan-barcode.scan-barcode-matrix { width: max(3.5rem, calc(var(--barcode-modules) * 1.5px)); }
.scan-card-barcode { flex: 0 0 4.5rem; width: 4.5rem; }
.scan-card-barcode .scan-barcode { width: 100%; margin: 0; }
.scan-card-barcode .scan-barcode-matrix { width: 2rem; margin-left: auto; }
.scan-card-barcode:focus-within { flex-basis: min(60%, 20rem); width: min(60%, 20rem); }
.scan-card-barcode:focus-within .scan-barcode { width: max(6rem, calc(var(--barcode-modules) * 1.5px)); }
.scan-card-barcode:focus-within .scan-barcode-matrix { width: max(3.5rem, calc(var(--barcode-modules) * 1.5px)); }
.scan-single-barcode { margin: .35rem 0 0; }
.scan-product .scan-detail { margin: 0; color: var(--tblr-secondary-color, #667085); font-size: 1.05rem; overflow-wrap: anywhere; }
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
#showScanPanel:fullscreen .scan-product h4 { font-size: clamp(1.4rem,1.8vw,1.75rem); }
#showScanPanel:fullscreen .scan-product .scan-count { font-size: clamp(1.8rem,2.6vw,2.5rem); }
.scan-card-meter { height: .45rem; border-radius: 999px; background: color-mix(in srgb,var(--scan-color) 16%,transparent); overflow: hidden; margin-top: .85rem; }
.scan-card-meter span { display: block; height: 100%; width: var(--scan-done,0%); background: var(--scan-color); }
#scanKds { display: none; }
#showScanPanel:fullscreen.scan-view-single, #showScanPanel:fullscreen.scan-view-kds { min-height: 100vh; display: flex; flex-direction: column; }
#showScanPanel:fullscreen.scan-view-single #scanSingleProduct { flex: 1; display: flex; flex-direction: column; min-height: 0; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-stage,
#showScanPanel:fullscreen #scanSingleProduct .scan-single-complete {
    flex: 1; display: flex; flex-direction: column; gap: clamp(1rem,2.5vh,2rem); min-height: clamp(20rem,55vh,44rem);
    padding: clamp(1.25rem,3vw,2.75rem); border: 1px solid var(--tblr-border-color,rgba(120,135,155,.25));
    border-left: .75rem solid var(--scan-color); border-radius: .75rem; background: var(--tblr-bg-surface,#fff);
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-top { display: flex; align-items: center; gap: 1rem; font-size: clamp(1rem,1.4vw,1.25rem); font-weight: 600; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-meter { flex: 1; height: .75rem; border-radius: 999px; background: var(--tblr-border-color,#e6e9ef); overflow: hidden; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-meter span { display: block; height: 100%; width: var(--scan-done,0%); background: #2fb344; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-body {
    flex: 1; display: grid; grid-template-columns: minmax(0,1.5fr) minmax(15rem,.75fr); gap: clamp(1.5rem,4vw,4rem); align-items: center;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-step {
    display: inline-block; padding: .35rem .8rem; border-radius: 999px; margin: 0 0 1rem;
    background: var(--scan-color); color: #fff; font-size: clamp(.95rem,1.3vw,1.2rem); font-weight: 700;
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-category { color: var(--tblr-secondary-color,#667085); font-size: clamp(1rem,1.5vw,1.35rem); font-weight: 600; margin: 0 0 .25rem; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-name { font-size: clamp(2.25rem,5.5vw,5.5rem); line-height: 1.05; font-weight: 750; margin: 0 0 1.25rem; overflow-wrap: anywhere; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-identifier {
    display: inline-flex; flex-direction: column; gap: .3rem; max-width: 100%; padding: .75rem 1rem;
    border: 1px solid var(--tblr-border-color,rgba(120,135,155,.25)); border-radius: .5rem; color: var(--tblr-secondary-color,#667085);
}
#showScanPanel:fullscreen #scanSingleProduct .scan-single-identifier strong { color: var(--tblr-body-color,#182433); font-family: var(--tblr-font-monospace,monospace); font-size: clamp(1.1rem,2vw,1.75rem); overflow-wrap: anywhere; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-progress { text-align: center; padding: clamp(1rem,2vw,2rem); border-radius: .75rem; background: color-mix(in srgb,var(--scan-color) 10%,transparent); }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-label { color: var(--tblr-secondary-color,#667085); font-size: clamp(.95rem,1.3vw,1.15rem); font-weight: 600; margin: 0 0 .25rem; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-count { font-size: clamp(3.5rem,8vw,7.5rem); line-height: 1; font-weight: 800; margin: 0 0 .75rem; font-variant-numeric: tabular-nums; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-detail { display: flex; justify-content: center; align-items: center; gap: .5rem; font-size: clamp(1.15rem,1.9vw,1.75rem); font-weight: 700; margin: 0; overflow-wrap: anywhere; color: var(--scan-color); }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-state { display: inline-grid; place-items: center; flex: 0 0 2.2rem; width: 2.2rem; height: 2.2rem; border-radius: 50%; background: var(--scan-color); color: #fff; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-next { display: flex; flex-wrap: wrap; align-items: center; gap: .5rem; margin: 0; padding: 0; list-style: none; font-size: clamp(.95rem,1.2vw,1.1rem); }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-next li { padding: .3rem .7rem; border-radius: .4rem; border: 1px solid var(--tblr-border-color,rgba(120,135,155,.25)); border-left: .3rem solid var(--scan-color); }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-next li:first-child { border: 0; padding-left: 0; font-weight: 700; color: var(--tblr-secondary-color,#667085); }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-complete { --scan-color: #2fb344; align-items: center; justify-content: center; text-align: center; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-complete h3 { font-size: clamp(2.4rem,6vw,5rem); font-weight: 750; margin: 0; }
#showScanPanel:fullscreen #scanSingleProduct .scan-single-complete p { font-size: clamp(1.05rem,1.6vw,1.4rem); color: var(--tblr-secondary-color,#667085); margin: 0; }
html[data-bs-theme="dark"] #showScanPanel:fullscreen { background: var(--tblr-body-bg,#182433); color: var(--tblr-body-color,#f8fafc); }
html[data-bs-theme="dark"] #showScanPanel:fullscreen #scanSingleProduct .scan-single-stage,
html[data-bs-theme="dark"] #showScanPanel:fullscreen #scanSingleProduct .scan-single-complete { background: var(--tblr-bg-surface,#1f2937); }
html[data-bs-theme="dark"] #showScanPanel:fullscreen #scanSingleProduct .scan-single-identifier strong { color: var(--tblr-body-color,#f8fafc); }
html[data-bs-theme="dark"] #showScanPanel:fullscreen #scanSingleProduct .scan-single-progress { background: color-mix(in srgb,var(--scan-color) 18%,transparent); }
@media (max-width: 760px) {
    #showScanPanel:fullscreen #scanSingleProduct .scan-single-body { grid-template-columns: 1fr; gap: 1.25rem; }
    #showScanPanel:fullscreen #scanSingleProduct .scan-single-name { font-size: clamp(2rem,10vw,3.5rem); }
}
/* Hidden kitchen-display view for experienced crew; presentation only. */
#showScanPanel:fullscreen.scan-view-kds { background: #000 !important; color: #fff; padding: 0; }
#showScanPanel:fullscreen.scan-view-kds > :not(#scanKds):not(#showScanForm) { display: none !important; }
#showScanPanel:fullscreen.scan-view-kds #showScanForm { position: fixed; left: -10000px; top: 0; width: 1px; height: 1px; overflow: hidden; }
#showScanPanel:fullscreen.scan-view-kds #scanKds { display: flex; flex-direction: column; flex: 1; min-height: 0; }
#scanKdsTickets { flex: 1; overflow: auto; }
#scanKds .kds-keys { padding: .6rem 1rem; color: #ccc; text-align: center; }
#scanKds .kds-keys span { display: inline-block; margin: .15rem .5rem; }
#scanKds .kds-rail { display: grid; grid-auto-flow: column; grid-auto-columns: minmax(16rem,1fr); gap: .8rem; padding: .6rem; align-items: start; }
#scanKds .kds-ticket { --kds-head: #2b8a3e; display: flex; flex-direction: column; min-height: 16rem; background: #f8f9fa; color: #111; border-radius: .25rem; overflow: hidden; font-family: var(--tblr-font-monospace,monospace); }
#scanKds .kds-ticket-aging { --kds-head: #e67700; }
#scanKds .kds-ticket-late { --kds-head: #c92a2a; }
#scanKds .kds-ticket-current { box-shadow: 0 0 0 .3rem #fab005; }
#scanKds .kds-ticket-head { display: flex; justify-content: space-between; gap: .5rem; padding: .45rem .65rem; background: var(--kds-head); color: #fff; font-size: 1.2rem; font-weight: 800; }
#scanKds .kds-ticket-name { padding: .35rem .65rem; background: #212529; color: #fff; font-weight: 700; text-transform: uppercase; overflow-wrap: anywhere; }
#scanKds .kds-line { display: grid; grid-template-columns: 2.6rem minmax(0,1fr) auto; gap: .4rem; align-items: baseline; padding: .4rem .65rem; border-bottom: 1px dashed #ced4da; font-size: 1.15rem; }
#scanKds .kds-line-qty { font-size: 1.45rem; font-weight: 900; }
#scanKds .kds-line-name { font-weight: 700; overflow-wrap: anywhere; }
#scanKds .kds-line-note { grid-column: 2 / 4; font-size: .9rem; font-weight: 700; color: #c92a2a; text-transform: uppercase; }
#scanKds .kds-line-count { font-weight: 800; font-variant-numeric: tabular-nums; }
#scanKds .kds-line-done { color: #868e96; }
#scanKds .kds-line-done .kds-line-name { text-decoration: line-through; }
#scanKds .kds-line-warn { background: #fff3bf; }
#scanKds .kds-line-last { box-shadow: inset .35rem 0 0 #1c7ed6; }
#scanKds .kds-ticket-foot { margin-top: auto; padding: .4rem .65rem; background: #e9ecef; font-size: .85rem; font-weight: 700; text-transform: uppercase; }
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
        <?php if ($kdsView): ?><button type="button" id="scanViewKds" class="btn" aria-pressed="false" title="Kitchen display view for experienced crew">KDS</button><?php endif; ?>
    </div>
    <ol class="text-secondary scan-normal-only ps-3 mb-3">
        <li>Scan an item barcode (or type a tag / serial) and press Enter — or search for a product below and click it. Either way counts as one scan; nothing is added to the product order.</li>
        <li>Cards turn <strong>green</strong> when the right quantity is scanned. Items can be scanned in any order: scanning a later step also marks the earlier steps.</li>
        <li>Press <strong>Finish</strong> whenever you stop to print a receipt for what you scanned. Anything left can be done later.</li>
    </ol>
    <p class="text-secondary small scan-normal-only">This show’s steps: <?= e(implode(' → ',array_map(fn($step)=>projects_operation_labels()[$step],$enabledSteps))) ?>. Return releases stock; finishing a session does not.</p>
    <?php if (empty($orderHeader['created_at'])): ?>
        <?php if ((int)$orderHeader['version'] === 0 && DB::value('SELECT 1 FROM project_assets WHERE project_id=? LIMIT 1',[$pid])): ?>
            <div class="alert alert-warning">Legacy show: operations can advance existing allocations only; preparation cannot exceed the quantity already allocated. New stock requires an initial product order on a separate show.</div>
        <?php else: ?>
            <div class="alert alert-warning">This show has only a draft. Create its initial product order before processing stock.</div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (can('operations.manage')): ?>
    <form id="showScanForm" class="row g-2 align-items-end">
        <div class="col-md-2"><label for="scanQuantity" class="form-label">Quantity</label><input id="scanQuantity" type="number" min="1" max="100000" step="1" value="1" class="form-control" required></div>
        <div class="col-md-8"><label for="scanBarcode" class="form-label">Scan or type a barcode</label><input id="scanBarcode" type="text" class="form-control form-control-lg" maxlength="190" autocomplete="off" autofocus list="scanManualItems" placeholder="Scan barcode or enter exact tag / serial" required><datalist id="scanManualItems"><?php foreach($lookup as $item): ?><option value="<?= e($item['tag']) ?>"><?= e($item['name'] . ' · ' . ($item['serial'] ?: $item['tracking_mode'])) ?></option><?php endforeach; ?></datalist></div>
        <div class="col-md-2"><button class="btn btn-primary w-100" id="scanSubmit" type="submit"><?= e(projects_operation_labels()[$scanOperation]) ?></button></div>
    </form>
    <div class="mt-3">
        <label for="scanItemSearch" class="form-label">No barcode? Search for a product</label>
        <input id="scanItemSearch" type="search" class="form-control" maxlength="100" autocomplete="off" placeholder="Product name, tag, serial or barcode">
        <div id="scanItemResults" class="list-group mt-2" aria-label="Matching stock items"></div>
        <p id="scanItemSearchStatus" class="text-secondary small mt-1" role="status">Click a result to count it as a scan (uses the quantity above). This never changes the product order.</p>
    </div>
    <?php else: ?><div class="alert alert-info">Scanning requires operations management permission.</div><?php endif; ?>
    <div class="alert alert-info mt-3" id="scanStatus" role="status" aria-live="assertive">Ready to scan.</div>
    <p id="scanLiveStatus" class="text-secondary small" role="status">Counters update live while this page is open.</p>
    <button type="button" class="btn btn-sm mb-3 scan-normal-only" id="scanFocus">Focus scan box</button>
    <button type="button" class="btn btn-sm mb-3" id="scanRetry" hidden>Retry same operation safely</button>
    <button type="button" class="btn btn-warning mb-3" id="scanClearWarnings" hidden>Acknowledge scan warnings</button>
    <?php if (can('operations.manage')): ?><button type="button" class="btn btn-success mb-3" id="scanFinish">Finish partial session<?= $canExportReceipts ? ' & print receipt' : '' ?></button><a id="scanSessionReceipt" class="btn mb-3" hidden>Print finished session receipt</a><?php endif; ?>
    <p class="text-secondary small scan-normal-only">Red: not scanned · Yellow: partly scanned or a warning · Green ✓: done. Unfinished products stay at the top.</p>
    <?php if ($kdsView): ?>
    <div id="scanKds" aria-label="Kitchen display tickets">
        <div id="scanKdsTickets"></div>
        <footer class="kds-keys">
            <div id="scanKdsError" role="status"></div>
            <span><kbd>←</kbd> <kbd>→</kbd> Select</span><span><kbd>F2</kbd> Bump</span><span><kbd>F3</kbd> Recall last</span>
            <span><kbd>F4</kbd> Scanner controls</span><span><kbd>Esc</kbd> Exit fullscreen</span>
        </footer>
    </div>
    <?php endif; ?>
    <div id="scanSingleProduct" aria-live="polite"></div>
    <div id="scanProductCards" class="row g-3" aria-live="polite"></div>
    <details class="mt-3 scan-normal-only"><summary>Physical stock counters</summary><div class="table-responsive"><table class="table table-sm"><thead><tr><th>Item</th><th>Product</th><th>Allocated</th><th>Prepared</th><th>Picked</th><th>Dispatched</th><th>Returned</th><th>QC passed</th></tr></thead><tbody id="scanAllocationRows"><?php foreach($scanLines as $line): ?><tr data-asset="<?= (int)$line['asset_id'] ?>"><td><?= e($line['tag']) ?></td><td><?= e($line['name']) ?></td><?php foreach(['quantity','prepared_quantity','picked_quantity','dispatched_quantity','returned_quantity','qc_quantity'] as $field): ?><td data-counter="<?= e($field) ?>"><?= (int)$line[$field] ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div></details>
    <?php if ($canExportReceipts): ?>
    <details class="mt-3 scan-normal-only"><summary>Finished partial session receipts</summary><ul class="list-group"><?php foreach(DB::all('SELECT id,operation,created_at FROM project_operation_sessions WHERE project_id=? ORDER BY id DESC LIMIT 100',[$pid]) as $session): ?><li class="list-group-item"><a href="<?= e(url('operations/receipts/'.$session['id'])) ?>">#<?= (int)$session['id'] ?> · <?= e($session['operation'].' · '.$session['created_at']) ?></a></li><?php endforeach; ?></ul></details>
    <?php endif; ?>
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
    const operation = () => <?= json_encode($scanOperation) ?>;
    function barcodeGraphic(code, className) {
        if (!code || !Array.isArray(code.bars) || !code.bars.length || !(Number(code.width) > 0) || !(Number(code.height) > 0)) return null;
        const ns='http://www.w3.org/2000/svg', svg=document.createElementNS(ns,'svg'), title=document.createElementNS(ns,'title'), wrapper=document.createElement('div');
        // The shared renderer uses 2 units per linear/PDF417 module and 4 per matrix module.
        svg.style.setProperty('--barcode-modules',String(Number(code.width)/(code.matrix ? 4 : 2)));
        svg.setAttribute('width',String(Number(code.width))); svg.setAttribute('height',String(Number(code.height)));
        svg.setAttribute('viewBox','0 0 '+Number(code.width)+' '+Number(code.height));
        svg.setAttribute('preserveAspectRatio','xMinYMid meet'); svg.setAttribute('role','img');
        svg.setAttribute('aria-label','Barcode '+code.value); svg.setAttribute('class',className+(code.matrix ? ' scan-barcode-matrix' : ''));
        title.textContent='Barcode '+code.value; svg.append(title);
        code.bars.forEach(bar=>{
            const rect=document.createElementNS(ns,'rect');
            ['x','y','width','height'].forEach((name,index)=>rect.setAttribute(name,String(Number(bar[index]) || 0)));
            svg.append(rect);
        });
        wrapper.className='scan-barcode-scroll'; wrapper.tabIndex=0;
        wrapper.setAttribute('aria-label','Scrollable barcode '+code.value); wrapper.append(svg);
        return wrapper;
    }
    let lastRenderKey = '', lastScanned = 0, kdsSelected = null;
    let kdsState, kdsActive = [], kdsRows = [], kdsBumped = new Map();
    const percent = r => r.target>0 ? Math.min(100,Math.round(r.actual/r.target*100)) : 100;
    const clock = ms => { const total=Math.max(0,Math.floor(ms/1000)); return String(Math.floor(total/60)).padStart(2,'0')+':'+String(total%60).padStart(2,'0'); };
    const kdsAge = ms => ms>=600000 ? 'late' : ms>=300000 ? 'aging' : 'fresh';
    function rowMessage(r) {
        if(r.warning) return r.warning;
        if(r.color==='green') return r.target===0 ? 'Nothing needed at this step' : 'Done';
        if(r.actual===0) return 'Scan '+r.target+(r.target===1 ? ' item' : ' items');
        if(r.actual<r.target) return 'Scan '+(r.target-r.actual)+' more';
        return (r.actual-r.target)+' too many scanned — check with a supervisor';
    }
    function element(tag, className, text) {
        const node=document.createElement(tag);
        if(className) node.className=className;
        if(text!==undefined) node.textContent=String(text);
        return node;
    }
    function meter(className, value) {
        const bar=element('div',className), fill=element('span');
        fill.style.setProperty('--scan-done',value+'%'); bar.append(fill);
        return bar;
    }
    function renderProducts() {
        const op=operation(), cards=document.getElementById('scanProductCards');
        const ordered=[...products.values()].map(p=>{
            const target=['return','qc'].includes(op) ? Number(p.state.prepared_quantity) : Number(p.expected);
            const actual=Number(p.state[fields[op]] || 0), warning=warnings.get(p.asset_type_id);
            const color=warning ? 'yellow' : actual===target ? 'green' : actual===0 ? 'red' : 'yellow';
            return {p,target,actual,color,warning};
        }).sort((a,b)=>a.p.category.localeCompare(b.p.category) || a.p.name.localeCompare(b.p.name) || a.p.asset_type_id-b.p.asset_type_id);
        const ranked=[...ordered].sort((a,b)=>({red:0,yellow:1,green:2}[a.color]-{red:0,yellow:1,green:2}[b.color]));
        allComplete=ordered.length>0 && ordered.every(r=>r.color==='green');
        if(!allComplete) finishedComplete=false;
        document.getElementById('scanClearWarnings').hidden=warnings.size===0;
        // Live polling calls this every few seconds; only touch the DOM when something visible changed.
        const key=JSON.stringify([op,allComplete,finishedComplete,lastScanned,ordered.map(r=>[r.p.asset_type_id,r.p.name,r.p.category,r.p.identifier?.label,r.p.identifier?.value,r.p.barcode?.value,r.target,r.actual,r.color,r.warning || ''])]);
        if(key===lastRenderKey) return;
        lastRenderKey=key;
        const makeCard=r=>{
            const {p,target,actual,color}=r;
            const card=element('div','card card-body h-100 scan-product scan-product-'+color), heading=element('div','scan-product-heading'), title=element('h4','',p.name);
            const category=element('p','scan-category text-secondary small',p.category);
            const identifier=element('p','scan-identifier',p.identifier ? p.identifier.label+': '+p.identifier.value : 'No stock tag or SKU available');
            const count=element('strong','scan-count',actual+' / '+target+' scanned');
            const detail=element('p','scan-detail',(color==='green' ? '✓ ' : '')+rowMessage(r));
            heading.append(title);
            const code=barcodeGraphic(p.barcode,'scan-barcode');
            if(code) {
                code.classList.add('scan-card-barcode');
                code.setAttribute('aria-label','Barcode '+p.barcode.value+'. Focus to enlarge and scroll.');
                code.title='Focus or click to enlarge barcode';
                heading.append(code);
            }
            card.append(heading,category,identifier,count,detail,meter('scan-card-meter',percent(r)));
            return card;
        };
        cards.replaceChildren(...ranked.map(item=>{
            const column=element('div','col-md-6 col-xl-4');
            column.append(makeCard(item));
            return column;
        }));
        const single=document.getElementById('scanSingleProduct');
        const done=ordered.filter(r=>r.color==='green').length;
        const index=ordered.findIndex(item=>item.color!=='green'), current=ordered[index];
        if(current) {
            const stage=element('section','scan-single-stage scan-product-'+current.color), top=element('div','scan-single-top');
            const body=element('div','scan-single-body'), main=element('div','scan-single-main'), progress=element('div','scan-single-progress');
            const over=current.actual>current.target;
            const step=element('p','scan-single-step',current.warning || over ? 'Check this item' : current.actual===0 ? 'Find and scan this item' : 'Keep scanning this item');
            const category=element('p','scan-single-category',current.p.category), title=element('h3','scan-single-name',current.p.name);
            const identifier=element('div','scan-single-identifier');
            identifier.append(element('span','',current.p.identifier?.label || 'Identifier unavailable'),element('strong','',current.p.identifier?.value || 'Scan the stock label'));
            const singleCode=barcodeGraphic(current.p.barcode,'scan-barcode scan-single-barcode');
            if(singleCode) identifier.append(singleCode);
            const detail=element('p','scan-single-detail'), state=element('span','scan-single-state',current.color==='yellow' ? '!' : '•');
            state.setAttribute('aria-hidden','true');
            detail.append(state,document.createTextNode(rowMessage(current)));
            stage.setAttribute('aria-label','Current product');
            top.append(element('span','',done+' of '+ordered.length+' products done'),meter('scan-single-meter',Math.round(done/ordered.length*100)));
            main.append(step,category,title,identifier);
            progress.append(element('p','scan-single-label','Scanned / required'),element('p','scan-single-count',current.actual+' / '+current.target),detail);
            body.append(main,progress); stage.append(top,body);
            const upcoming=ordered.slice(index+1).filter(r=>r.color!=='green').slice(0,4);
            if(upcoming.length) {
                const next=element('ul','scan-single-next');
                next.setAttribute('aria-label','Up next');
                next.append(element('li','','Up next'),...upcoming.map(r=>element('li','scan-product-'+r.color,r.p.name+' · '+r.actual+'/'+r.target)));
                stage.append(next);
            }
            single.replaceChildren(stage);
        }
        else {
            const message=element('section','scan-single-complete');
            message.append(
                element('h3','',allComplete ? (finishedComplete ? '✓ Session complete' : '✓ All items are ready') : 'No items in this order'),
                element('p','',finishedComplete ? 'This session has been finished.' : allComplete && form ? 'Press Enter in the empty scan box to finish this session, or use Finish partial session.' : 'You can finish a partial session when ready.'));
            single.replaceChildren(message);
        }
        const kds=document.getElementById('scanKdsTickets');
        if(kds) renderKds(kds,ordered);
    }
    function renderKds(root, ordered) {
        if(!kdsState) {
            let saved;
            try { saved=JSON.parse(sessionStorage.getItem(sessionStorageKey+':kds')); } catch(error) {}
            kdsState={start:{...saved?.start}, overrides:{...saved?.overrides}, history:Array.isArray(saved?.history) ? saved.history : []};
        }
        kdsRows=ordered;
        const now=Date.now(), groups=new Map();
        ordered.forEach(r=>{
            const key='t:'+r.p.category;
            if(!groups.has(key)) groups.set(key,{key,name:r.p.category,rows:[]});
            groups.get(key).rows.push(r);
        });
        let number=100;
        const tickets=[...groups.values()].map(ticket=>{
            ticket.number=++number;
            ticket.start=Number(kdsState.start[ticket.key]) || (kdsState.start[ticket.key]=now);
            // Manual bump/recall applies to this version of the ticket, not to inventory.
            ticket.signature=JSON.stringify(ticket.rows.map(r=>[r.p.asset_type_id,r.target,r.actual,r.warning || '']));
            if(kdsState.overrides[ticket.key]?.signature!==ticket.signature) delete kdsState.overrides[ticket.key];
            ticket.bumped=kdsState.overrides[ticket.key]?.bumped ?? ticket.rows.every(r=>r.color==='green');
            return ticket;
        });
        const bumped=new Map(tickets.filter(t=>t.bumped).map(t=>[t.key,t]));
        kdsState.history=kdsState.history.filter(key=>bumped.has(key));
        for(const key of bumped.keys()) if(!kdsState.history.includes(key)) kdsState.history.push(key);
        for(const key of Object.keys(kdsState.start)) {
            if(!groups.has(key)) { delete kdsState.start[key]; delete kdsState.overrides[key]; }
        }
        try { sessionStorage.setItem(sessionStorageKey+':kds',JSON.stringify(kdsState)); } catch(error) {}
        kdsActive=tickets.filter(t=>!t.bumped).sort((a,b)=>a.start-b.start || a.number-b.number);
        if(!kdsActive.some(t=>t.key===kdsSelected)) kdsSelected=kdsActive[0]?.key;
        const rail=element('div','kds-rail');
        kdsActive.forEach(ticket=>{
            const card=element('article','kds-ticket kds-ticket-'+kdsAge(now-ticket.start)+(ticket.key===kdsSelected ? ' kds-ticket-current' : ''));
            const head=element('div','kds-ticket-head'), timer=element('span','',clock(now-ticket.start));
            timer.dataset.kdsSince=String(ticket.start); card.dataset.kdsStart=String(ticket.start);
            head.append(element('span','','#'+ticket.number),timer);
            card.append(head,element('div','kds-ticket-name',ticket.name));
            ticket.rows.forEach(r=>{
                const line=element('div','kds-line'+(r.color==='green' ? ' kds-line-done' : r.color==='yellow' ? ' kds-line-warn' : '')+(r.p.asset_type_id===lastScanned ? ' kds-line-last' : ''));
                line.append(element('span','kds-line-qty',r.target),element('span','kds-line-name',r.p.name),element('span','kds-line-count',(r.color==='green' ? '✓ ' : '')+r.actual+'/'+r.target));
                if(r.warning || r.actual>r.target) line.append(element('span','kds-line-note',r.warning || 'Over by '+(r.actual-r.target)));
                card.append(line);
            });
            const finished=ticket.rows.filter(r=>r.color==='green').length;
            card.append(element('div','kds-ticket-foot',finished+'/'+ticket.rows.length+' lines done'));
            rail.append(card);
        });
        root.replaceChildren(rail);
        kdsBumped=bumped;
    }
    const inKds = () => document.fullscreenElement === panel && panel.classList.contains('scan-view-kds');
    function kdsKeydown(event) {
        if(!inKds() || event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey || event.isComposing) return;
        if(!['ArrowLeft','ArrowRight','F2','F3','F4'].includes(event.key)) return;
        if(event.key.startsWith('Arrow') && box?.value) return;
        event.preventDefault();
        if(event.repeat) return;
        if(event.key==='F4') { setScanView('single'); return; }
        const selected=kdsActive.findIndex(t=>t.key===kdsSelected);
        if(event.key==='F2' || event.key==='F3') {
            const bump=event.key==='F2';
            const ticket=bump ? kdsActive[selected] : kdsBumped.get(kdsState?.history.at(-1));
            if(!ticket) return;
            kdsState.overrides[ticket.key]={signature:ticket.signature,bumped:bump};
            kdsSelected=bump ? (kdsActive[selected+1] || kdsActive[selected-1])?.key : ticket.key;
        } else {
            const next=kdsActive[selected+(event.key==='ArrowRight' ? 1 : -1)];
            if(!next) return;
            kdsSelected=next.key;
        }
        const root=document.getElementById('scanKdsTickets');
        renderKds(root,kdsRows);
        root.querySelector('.kds-ticket-current')?.scrollIntoView({block:'nearest',inline:'nearest'});
    }
    function kdsTick() {
        if(!panel.classList.contains('scan-view-kds')) return;
        const now=Date.now();
        document.querySelectorAll('#scanKds [data-kds-since]').forEach(node=>{ node.textContent=clock(now-Number(node.dataset.kdsSince)); });
        document.querySelectorAll('#scanKds [data-kds-start]').forEach(card=>{
            const age=kdsAge(now-Number(card.dataset.kdsStart));
            ['fresh','aging','late'].forEach(name=>card.classList.toggle('kds-ticket-'+name,name===age));
        });
    }
    const receiptIds = new Set();
    let lastOperation = <?= $lastOperationId ?>;
    const focus = () => { if(box) { box.focus({preventScroll:true}); box.select(); } };
    function keepScannerFocused() {
        if(inKds() && box && document.activeElement !== box) box.focus({preventScroll:true});
    }
    if(document.getElementById('scanKds')) {
        document.addEventListener('keydown',kdsKeydown);
        box?.addEventListener('blur',()=>requestAnimationFrame(keepScannerFocused));
        window.addEventListener('focus',keepScannerFocused);
        panel.addEventListener('click',keepScannerFocused);
    }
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
        const kdsError=document.getElementById('scanKdsError');
        if(kdsError) kdsError.textContent=level==='error' || level==='warning' ? message : '';
    }
    function receipt(result) {
        if(!result.receipt) return;
        if(receiptIds.has(result.operation_id)) return;
        receiptIds.add(result.operation_id);
        const r = result.receipt;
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
            const response = await fetch(endpoint+(endpoint.includes('?')?'&':'?')+new URLSearchParams({operations_api:'live',after_id:String(lastOperation)}),{headers:{Accept:'application/json','X-Live-Poll':'passive'},cache:'no-store'});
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
    setInterval(poll,2500);
    if(document.getElementById('scanKds')) setInterval(kdsTick,1000);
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
                lastScanned=Number(result.receipt.asset_type_id);
                warnings.delete(lastScanned); saveSession(); renderProducts();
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
        pending = {_csrf:<?= json_encode(csrf_token()) ?>,action:'order_scan',...item,operation:operation(),quantity:document.getElementById('scanQuantity').value,request_key:[...bytes].map(x=>x.toString(16).padStart(2,'0')).join('')}; send();
    }
    form?.addEventListener('submit',event => {
        event.preventDefault();
        recordItem({barcode:box.value.trim()});
    });
    const search = document.getElementById('scanItemSearch'), results = document.getElementById('scanItemResults');
    let searchTimer, searchSequence = 0;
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
                    results.replaceChildren();
                    search.value = '';
                    message.textContent = 'Counted as a scan: '+button.textContent;
                    recordItem({asset_id:String(item.id)});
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
            message.textContent = data.items.length ? 'Click a result to count it as a scan.' : 'No matching stock on this show.';
        } catch(error) {
            if (sequence === searchSequence) { results.replaceChildren(); message.textContent = 'Search unavailable. Try again.'; }
        }
    }
    search?.addEventListener('input',() => {
        searchSequence++; clearTimeout(searchTimer);
        results.replaceChildren();
        searchTimer = setTimeout(searchItems,250);
    });
    search?.addEventListener('focus',() => { if (!results.children.length) searchItems(); });
    box?.addEventListener('keydown',event => {
        if(event.key !== 'Enter' || event.repeat || event.isComposing || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey
            || document.fullscreenElement !== panel || !panel.classList.contains('scan-view-single') || !allComplete || finishedComplete || box.value.trim()) return;
        event.preventDefault();
        document.getElementById('scanFinish')?.click();
    });
    retry.addEventListener('click',() => { unlockAudio(); send(); }); document.getElementById('scanFocus').addEventListener('click',focus);
    document.getElementById('scanClearWarnings').addEventListener('click',() => { warnings.clear(); renderProducts(); focus(); });
    document.getElementById('scanAudio').addEventListener('change',unlockAudio);
    function setScanView(mode, remember = true) {
        if(mode==='kds' && !document.getElementById('scanViewKds')) { mode='single'; remember=false; }
        panel.classList.toggle('scan-view-single',mode==='single');
        panel.classList.toggle('scan-view-kds',mode==='kds');
        for(const [id,active] of [['scanViewSingle',mode==='single'],['scanViewCards',mode==='cards'],['scanViewKds',mode==='kds']]) {
            const button=document.getElementById(id);
            if(!button) continue;
            button.setAttribute('aria-pressed',String(active)); button.classList.toggle('btn-primary',active);
        }
        if(remember) try { localStorage.setItem('scan-fullscreen-view',mode); } catch(error) {}
        syncScannerSuggestions();
        if(mode==='kds') kdsTick();
        focus();
    }
    function syncScannerSuggestions() {
        if(!box) return;
        if(inKds()) box.removeAttribute('list');
        else box.setAttribute('list','scanManualItems');
    }
    document.getElementById('scanViewSingle').addEventListener('click',()=>setScanView('single'));
    document.getElementById('scanViewCards').addEventListener('click',()=>setScanView('cards'));
    document.getElementById('scanViewKds')?.addEventListener('click',()=>setScanView('kds'));
    try { const saved=localStorage.getItem('scan-fullscreen-view'); if(saved==='cards' || saved==='kds') setScanView(saved,false); } catch(error) {}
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
    document.addEventListener('fullscreenchange',() => { syncScannerSuggestions(); document.getElementById('scanFullscreen').textContent=document.fullscreenElement?'Exit fullscreen':'Fullscreen'; focus(); });
    renderProducts(); focus();
})();
</script>
