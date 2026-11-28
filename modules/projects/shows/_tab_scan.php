<?php
defined('APP_ROOT') || exit;
require_perm('operations.view');
$scanOperation ??= 'prep';
$endpoint ??= url('operations/'.$scanOperation,['show_id'=>$pid]);
$orderHeader = projects_order_header($pid);
$scanLines = DB::all('SELECT pa.*,a.tag,t.name FROM project_assets pa JOIN assets a ON a.id=pa.asset_id JOIN asset_types t ON t.id=a.asset_type_id WHERE pa.project_id=? ORDER BY t.name,a.tag', [$pid]);
$lookup = DB::all('SELECT a.tag,a.serial,t.name,t.tracking_mode FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE a.deleted_at IS NULL AND (EXISTS (SELECT 1 FROM project_order_lines l WHERE l.project_id=? AND l.asset_type_id=t.id) OR EXISTS (SELECT 1 FROM project_assets pa WHERE pa.project_id=? AND pa.asset_id=a.id)) ORDER BY t.name,a.tag LIMIT 2000', [$pid,$pid]);
$operations = DB::all('SELECT id,receipt_json,created_at FROM project_asset_operations WHERE project_id=? ORDER BY id DESC LIMIT 100', [$pid]);
$canExportReceipts = can('reports.view') && can('reports.export');
?>
<div id="showScanPanel" class="card-body">
    <div class="d-flex flex-wrap align-items-center gap-3 mb-3">
        <h3 class="mb-0">Selected show: <?= e($project['name']) ?></h3>
        <span class="font-monospace"><?= projects_order_barcode_svg($orderHeader['barcode']) ?><code><?= e($orderHeader['barcode']) ?></code></span>
        <button type="button" id="scanFullscreen" class="btn ms-auto">Fullscreen</button>
        <label class="form-check mb-0"><input id="scanAudio" type="checkbox" class="form-check-input" checked><span class="form-check-label">Audio feedback</span></label>
    </div>
    <p class="text-secondary">Show labels use PDF417. Scan another show label to switch shows. USB/Bluetooth scanners enter a barcode and press Enter. Manual tag, serial or barcode lookup uses the same checks. Lifecycle: prep → pick → dispatch → return → QC. Return releases stock; QC records a post-return check. All operation receipts are immutable.</p>
    <?php if (empty($orderHeader['created_at'])): ?>
        <?php if ((int)$orderHeader['version'] === 0 && DB::value('SELECT 1 FROM project_assets WHERE project_id=? LIMIT 1',[$pid])): ?>
            <div class="alert alert-warning">Legacy show: operations can advance existing allocations only; preparation cannot exceed the quantity already allocated. New stock requires an initial product order on a separate show.</div>
        <?php else: ?>
            <div class="alert alert-warning">This show has only a draft. Create its initial product order before processing stock.</div>
        <?php endif; ?>
    <?php endif; ?>
    <?php if (can('operations.manage')): ?>
    <form id="showScanForm" class="row g-2 align-items-end">
        <div class="col-md-2"><label for="scanOperation" class="form-label">Operation</label><select id="scanOperation" class="form-select"><?php foreach (['prep'=>'Prepare','pick'=>'Pick','dispatch'=>'Dispatch','return'=>'Return','qc'=>'QC pass'] as $key=>$label): ?><option value="<?= e($key) ?>" <?= $scanOperation===$key ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-2"><label for="scanQuantity" class="form-label">Quantity</label><input id="scanQuantity" type="number" min="1" max="100000" step="1" value="1" class="form-control" required></div>
        <div class="col-md-6"><label for="scanBarcode" class="form-label">Focused scan box / manual lookup</label><input id="scanBarcode" type="text" class="form-control form-control-lg" maxlength="190" autocomplete="off" autofocus list="scanManualItems" placeholder="Scan barcode or enter exact tag / serial" required><datalist id="scanManualItems"><?php foreach($lookup as $item): ?><option value="<?= e($item['tag']) ?>"><?= e($item['name'] . ' · ' . ($item['serial'] ?: $item['tracking_mode'])) ?></option><?php endforeach; ?></datalist></div>
        <div class="col-md-2"><button class="btn btn-primary w-100" id="scanSubmit" type="submit">Record operation</button></div>
    </form>
    <?php else: ?><div class="alert alert-info">Scanning requires operations management permission.</div><?php endif; ?>
    <div class="alert alert-info mt-3" id="scanStatus" role="status" aria-live="assertive">Ready. Choose an operation, then scan.</div>
    <p id="scanLiveStatus" class="text-secondary small" role="status">Counters and receipts refresh every five seconds while this page is visible.</p>
    <button type="button" class="btn btn-sm mb-3" id="scanFocus">Focus scan box</button>
    <button type="button" class="btn btn-sm mb-3" id="scanRetry" hidden>Retry same operation safely</button>
    <div class="table-responsive"><table class="table table-sm"><thead><tr><th>Item</th><th>Product</th><th>Allocated</th><th>Prepared</th><th>Picked</th><th>Dispatched</th><th>Returned</th><th>QC passed</th></tr></thead><tbody id="scanAllocationRows"><?php foreach($scanLines as $line): ?><tr data-asset="<?= (int)$line['asset_id'] ?>"><td><?= e($line['tag']) ?></td><td><?= e($line['name']) ?></td><?php foreach(['quantity','prepared_quantity','picked_quantity','dispatched_quantity','returned_quantity','qc_quantity'] as $field): ?><td data-counter="<?= e($field) ?>"><?= (int)$line[$field] ?></td><?php endforeach; ?></tr><?php endforeach; ?></tbody></table></div>
    <h4 class="mt-3">Immutable operation receipts (latest 100)</h4>
    <ol id="scanReceipts" class="list-group list-group-numbered">
        <?php foreach($operations as $operation): $receipt=projects_order_public_receipt(json_decode($operation['receipt_json'],true)); ?>
        <li class="list-group-item"><details><summary>#<?= (int)$operation['id'] ?> · <?= e($operation['created_at'].' · '.($receipt['operation']??'').' · '.($receipt['tag']??'').' × '.($receipt['quantity']??'')) ?></summary><pre class="mb-0"><?= e(json_encode($receipt,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)) ?></pre></details><?php if ($canExportReceipts): ?><a class="btn btn-sm mt-2" href="<?= e(url('reports/documents',['project_id'=>$pid,'operation_id'=>$operation['id'],'template'=>'builtin:'.$receipt['operation'].'-receipt'])) ?>">Export receipt</a><?php endif; ?></li>
        <?php endforeach; ?>
    </ol>
</div>
<script nonce="<?= e(csp_nonce()) ?>">
(() => {
    const panel = document.getElementById('showScanPanel'), form = document.getElementById('showScanForm'), box = document.getElementById('scanBarcode'), status = document.getElementById('scanStatus'), retry = document.getElementById('scanRetry');
    let audio, pending = null, busy = false, polling = false;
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
    function feedback(level,message) { status.className = 'alert mt-3 alert-' + ({success:'success',warning:'warning',error:'danger'}[level] || 'info'); status.textContent = message; tone(level); }
    function receipt(result) {
        if(!result.receipt) return;
        if(receiptIds.has(result.operation_id)) return;
        receiptIds.add(result.operation_id);
        const r = result.receipt, list = document.getElementById('scanReceipts'), li = document.createElement('li'), details = document.createElement('details'), summary = document.createElement('summary'), pre = document.createElement('pre');
        li.className = 'list-group-item'; summary.textContent = '#' + (result.operation_id || 'retry') + ' · ' + r.at + ' · ' + r.operation + ' · ' + r.tag + ' × ' + r.quantity; pre.textContent = JSON.stringify(r,null,2); details.append(summary,pre); li.append(details); list.prepend(li);
        <?php if($canExportReceipts): ?>
        if(result.operation_id) { const link=document.createElement('a'); link.className='btn btn-sm mt-2'; link.textContent='Export receipt'; const base=<?= json_encode(url('reports/documents'),JSON_HEX_TAG) ?>; link.href=base+(base.includes('?')?'&':'?')+new URLSearchParams({project_id:String(r.project_id),operation_id:String(result.operation_id),template:'builtin:'+r.operation+'-receipt'}); li.append(link); }
        <?php endif; ?>
        if(r.allocations?.length) r.allocations.forEach(a => updateAllocation({...a,product:r.product}));
        else updateAllocation(r);
    }
    function updateAllocation(r) {
        const rows = document.getElementById('scanAllocationRows'); let row = rows.querySelector('[data-asset="' + r.asset_id + '"]');
        if(!row) {
            row = document.createElement('tr'); row.dataset.asset = r.asset_id;
            [r.tag,r.product].forEach(text => { const cell=document.createElement('td'); cell.textContent=text; row.append(cell); });
            Object.keys(r.state).forEach(key => { const cell=document.createElement('td'); cell.dataset.counter=key; row.append(cell); }); rows.append(row);
        }
        Object.entries(r.state).forEach(([key,value]) => { row.querySelector('[data-counter="' + key + '"]').textContent=String(value); });
    }
    async function poll() {
        if(document.hidden || busy || pending || polling) return;
        polling = true;
        try {
            const endpoint = <?= json_encode($endpoint,JSON_HEX_TAG) ?>;
            const response = await fetch(endpoint+(endpoint.includes('?')?'&':'?')+new URLSearchParams({operations_api:'live',after_id:String(lastOperation)}),{headers:{Accept:'application/json'},cache:'no-store'});
            if(!response.ok) { document.getElementById('scanLiveStatus').textContent='Live updates unavailable; last known counters are shown.'; return; }
            const result = await response.json();
            if(busy || pending) return;
            result.receipts.forEach(receipt); result.allocations.forEach(updateAllocation);
            lastOperation = Math.max(lastOperation,...result.receipts.map(r=>r.operation_id));
            const current = new Set(result.allocations.map(r=>String(r.asset_id)));
            document.querySelectorAll('#scanAllocationRows tr').forEach(row=>{ if(!current.has(row.dataset.asset)) row.remove(); });
            document.getElementById('scanLiveStatus').textContent='Live counters updated '+new Date().toLocaleTimeString();
        } catch(error) { document.getElementById('scanLiveStatus').textContent='Connection interrupted; last known counters are shown.'; }
        finally { polling = false; }
    }
    setInterval(poll,5000);
    document.addEventListener('visibilitychange',()=>{ if(!document.hidden) poll(); });
    async function send() {
        if(busy || !pending) return; busy = true; retry.hidden = true; document.getElementById('scanSubmit').disabled = true; status.textContent = 'Recording…';
        try {
            const response = await fetch(<?= json_encode($endpoint,JSON_HEX_TAG) ?>,{method:'POST',headers:{Accept:'application/json'},body:new URLSearchParams(pending)});
            const result = await response.json();
            if(!response.ok) { const error = new Error(result.error || 'Operation rejected'); error.status = response.status; throw error; }
            feedback(result.level,result.message); receipt(result); pending = null; box.value = '';
            if(result.redirect_url) window.location.assign(result.redirect_url);
        } catch(error) {
            feedback('error',error.message + (error.status ? '' : ' Connection interrupted. Retry the same request to avoid duplicate operations.'));
            if(error.status && error.status < 500) pending = null;
            retry.hidden = !pending;
        } finally { busy = false; document.getElementById('scanSubmit').disabled = false; focus(); }
    }
    form?.addEventListener('submit',event => {
        event.preventDefault(); if(busy) return;
        unlockAudio();
        if(pending) { feedback('warning','Retry the outstanding operation before scanning another item.'); return; }
        const bytes = new Uint8Array(16); crypto.getRandomValues(bytes);
        pending = {_csrf:<?= json_encode(csrf_token()) ?>,action:'order_scan',barcode:box.value.trim(),operation:document.getElementById('scanOperation').value,quantity:document.getElementById('scanQuantity').value,request_key:[...bytes].map(x=>x.toString(16).padStart(2,'0')).join('')}; send();
    });
    retry.addEventListener('click',() => { unlockAudio(); send(); }); document.getElementById('scanFocus').addEventListener('click',focus);
    document.getElementById('scanAudio').addEventListener('change',unlockAudio);
    document.getElementById('scanOperation')?.addEventListener('change',event => {
        if(event.target.tomselect) { event.target.tomselect.close(); event.target.tomselect.blur(); }
        requestAnimationFrame(focus);
    });
    document.getElementById('scanFullscreen').addEventListener('click',async () => {
        try { if(document.fullscreenElement) await document.exitFullscreen(); else await panel.requestFullscreen(); focus(); }
        catch(error) { feedback('warning','Fullscreen is unavailable in this browser. Scanning still works here.'); }
    });
    document.addEventListener('fullscreenchange',() => { panel.style.overflow = document.fullscreenElement ? 'auto' : ''; panel.style.background = 'var(--tblr-body-bg, white)'; document.getElementById('scanFullscreen').textContent=document.fullscreenElement?'Exit fullscreen':'Fullscreen'; focus(); });
    focus();
})();
</script>
