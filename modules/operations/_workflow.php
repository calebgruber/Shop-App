<?php
defined('APP_ROOT') || exit;
require_perm('operations.view');
require_once APP_ROOT . '/modules/projects/_lib.php';
require_once APP_ROOT . '/modules/projects/shows/_order.php';
$labels = projects_operation_labels();
$pid = id_in('show_id','get');
$selectionError = '';
if (query('show_barcode') !== null) {
    $barcode = str_in('show_barcode',190,'get');
    $pid = (int)DB::value('SELECT o.project_id FROM project_orders o JOIN projects p ON p.id=o.project_id WHERE o.barcode=? AND p.deleted_at IS NULL',[$barcode]);
    if (!$pid) {
        $selectionError = 'Show barcode not found. Scan a show label or select a show below; item scans are not accepted before selecting a show.';
    }
}
$project = $pid ? projects_load($pid) : null;
if ($pid && !$project) {
    $selectionError = 'Show not found or deleted. Select another show.';
}
if (query('operations_api') === 'items') {
    require_perm('operations.manage');
    if (!$project) {
        json_response(['error'=>'Select a valid show first.'],422);
    }
    $term = str_in('q', 100, 'get');
    $offset = max(0, min(100000, int_in('offset', 0, 'get')));
    $items = DB::all('SELECT a.id,a.tag,a.serial,a.archived,t.name,t.tracking_mode
        FROM assets a JOIN asset_types t ON t.id=a.asset_type_id
        WHERE a.deleted_at IS NULL
          AND (EXISTS (SELECT 1 FROM project_order_lines l WHERE l.project_id=? AND l.asset_type_id=a.asset_type_id)
            OR EXISTS (SELECT 1 FROM project_assets pa WHERE pa.project_id=? AND pa.asset_id=a.id))
          AND (INSTR(LOWER(t.name),LOWER(?))>0 OR INSTR(LOWER(a.tag),LOWER(?))>0 OR INSTR(LOWER(COALESCE(a.serial,\'\')),LOWER(?))>0 OR CAST(a.id AS CHAR)=?
            OR EXISTS (SELECT 1 FROM asset_barcodes b WHERE b.asset_id=a.id AND INSTR(LOWER(b.value),LOWER(?))>0))
        ORDER BY t.name,a.tag,a.id LIMIT 51 OFFSET ?', [$pid,$pid,...array_fill(0,5,$term),$offset]);
    $more = count($items) > 50;
    json_response(['items'=>array_slice($items,0,50),'more'=>$more]);
}
if (query('operations_api') === 'live') {
    if (!$project) {
        json_response(['error'=>'Select a valid show first.'],422);
    }
    $allocations = [];
    foreach (DB::all('SELECT pa.*,a.tag,t.name FROM project_assets pa JOIN assets a ON a.id=pa.asset_id JOIN asset_types t ON t.id=a.asset_type_id WHERE pa.project_id=? ORDER BY t.name,a.tag',[$pid]) as $line) {
        $state = [];
        foreach (['quantity','prepared_quantity','picked_quantity','dispatched_quantity','returned_quantity','qc_quantity'] as $field) {
            $state[$field] = (int)$line[$field];
        }
        $allocations[] = ['asset_id'=>(int)$line['asset_id'],'tag'=>$line['tag'],'product'=>$line['name'],'state'=>$state];
    }
    $receipts = [];
    foreach (DB::all('SELECT id,receipt_json FROM project_asset_operations WHERE project_id=? AND id>? ORDER BY id LIMIT 50',[$pid,id_in('after_id','get') ?? 0]) as $operation) {
        $receipt = json_decode($operation['receipt_json'],true);
        $receipts[] = ['operation_id'=>(int)$operation['id'],'receipt'=>projects_order_public_receipt($receipt)];
    }
    json_response(['allocations'=>$allocations,'products'=>projects_operation_products($pid),'steps'=>projects_operation_steps($pid),'receipts'=>$receipts,'version'=>(int)projects_order_header($pid)['version'],'revision_label'=>projects_operation_revision_label($pid)]);
}
if (is_post()) {
    if ($project && in_array(input('action'),['operation_finish','operation_workflow'],true)) {
        require_perm('operations.manage');
        if (!csrf_valid()) json_response(['error'=>'Your session expired. Reload before continuing.'],419);
        try {
            if (input('action')==='operation_finish') {
                $result = projects_operation_finish($project);
                json_response($result,isset($result['error']) ? 409 : 200);
            }
            $steps = input('steps',[]);
            if (!is_array($steps)) throw new InvalidArgumentException('Invalid workflow.');
            $steps = projects_operation_validate_steps($steps);
            projects_order_transaction(function () use ($pid,$steps) {
                DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$pid]);
                if (!projects_load($pid)) throw new InvalidArgumentException('This show was deleted.');
                if (DB::value('SELECT 1 FROM project_assets WHERE project_id=? AND (prepared_quantity>0 OR picked_quantity>0 OR dispatched_quantity>0 OR returned_quantity>0 OR qc_quantity>0) LIMIT 1',[$pid])) {
                    throw new InvalidArgumentException('Steps cannot change after stock processing starts. Use a new show for a different workflow.');
                }
                DB::run('INSERT INTO project_operation_workflows (project_id,steps_json) VALUES (?,?) ON DUPLICATE KEY UPDATE steps_json=VALUES(steps_json)',[$pid,json_encode($steps,JSON_THROW_ON_ERROR)]);
                audit('project.operation_workflow','project',$pid,['steps'=>$steps]);
            });
            flash('success','Show operation steps saved.');
            redirect('operations/'.$steps[0],['show_id'=>$pid]);
        } catch (InvalidArgumentException | JsonException $error) {
            if (input('action')==='operation_workflow') {
                flash('danger',$error->getMessage());
                redirect('operations/'.$scanOperation,['show_id'=>$pid]);
            }
            json_response(['error'=>$error->getMessage()],422);
        }
    }
    if (!$project || input('action') !== 'order_scan') {
        json_response(['error'=>'Select a valid show before recording an operation.'],422);
    }
    require APP_ROOT . '/modules/projects/shows/_order_actions.php';
}
$enabledSteps = $project ? projects_operation_steps($pid) : array_keys($labels);
if ($project && !in_array($scanOperation,$enabledSteps,true)) {
    redirect('operations/'.$enabledSteps[0],['show_id'=>$pid]);
}
page(['title'=>$project ? $labels[$scanOperation] : 'Select a show','pretitle'=>'Operations — select show first']);
$endpoint = url('operations/'.$scanOperation,['show_id'=>$pid]);
?>
<div class="card mb-3">
    <div class="card-header"><h3 class="card-title">1. Select or scan a show</h3></div>
    <div class="card-body">
        <?php if ($selectionError): ?><div class="alert alert-warning" role="alert"><?= e($selectionError) ?></div><?php endif; ?>
        <form method="get" action="<?= e(url('operations/'.$scanOperation)) ?>" class="row g-2 mb-3">
            <div class="col-md-9"><label class="form-label" for="showBarcode">Show barcode (PDF417)</label><input class="form-control form-control-lg" id="showBarcode" name="show_barcode" maxlength="190" autocomplete="off" placeholder="Scan SHOW-ID then Enter" <?= !$project ? 'autofocus' : '' ?> required></div>
            <div class="col-md-3 align-self-end"><button class="btn btn-primary w-100">Select show</button></div>
        </form>
        <form method="get" action="<?= e(url('operations/'.$scanOperation)) ?>" class="row g-2">
            <div class="col-md-9"><label class="form-label" for="operationShow">Or choose show</label><select class="form-select" id="operationShow" name="show_id" required><option value="">Choose show…</option>
                <?php foreach (DB::all('SELECT p.id,p.name,p.start_at FROM projects p WHERE p.deleted_at IS NULL ORDER BY p.start_at DESC,p.name') as $show): ?><option value="<?= (int)$show['id'] ?>" <?= (int)$show['id']===$pid ? 'selected' : '' ?>><?= e($show['name'].' · '.fmt_date($show['start_at'])) ?></option><?php endforeach; ?>
            </select></div>
            <div class="col-md-3 align-self-end"><button class="btn w-100">Open show operations</button></div>
        </form>
    </div>
</div>
<?php if ($project): ?>
<div class="d-flex flex-wrap gap-2 mb-3" aria-label="Operations for selected show">
    <?php foreach ($enabledSteps as $operation): $label=$labels[$operation]; ?><a class="btn <?= $operation===$scanOperation ? 'btn-primary' : '' ?>" href="<?= e(url('operations/'.$operation,['show_id'=>$pid])) ?>"><?= e($label) ?></a><?php endforeach; ?>
</div>
<?php if (can('operations.manage')): ?>
<details class="card mb-3"><summary class="card-body">Configure this show’s operations</summary><form method="post" class="card-body pt-0">
    <?= csrf_field() ?><input type="hidden" name="action" value="operation_workflow">
    <p class="text-secondary">Choose the steps used by this show before its first stock scan. For Pull and Return only, select Pull / prepare and Return, and clear Pick, Dispatch and QC. Skipped stages advance automatically while stock remains held until Return. Return is required; each step can be finished in partial sessions over multiple days.</p>
    <div class="d-flex flex-wrap gap-3 mb-3"><?php foreach (projects_operation_labels() as $step=>$label): ?><label class="form-check"><input class="form-check-input" type="checkbox" name="steps[]" value="<?= e($step) ?>" <?= in_array($step,$enabledSteps,true) ? 'checked' : '' ?> <?= $step==='return' ? 'disabled' : '' ?>><span class="form-check-label"><?= e($label) ?></span></label><?php endforeach; ?></div>
    <input type="hidden" name="steps[]" value="return">
    <button class="btn btn-sm" type="submit">Save show steps</button>
</form></details>
<?php endif; ?>
<div class="card"><div class="card-header"><h3 class="card-title">2. <?= e($labels[$scanOperation]) ?> stock for <?= e($project['name']) ?></h3>
    <?php if (can('projects.view')): ?><a class="btn btn-sm ms-auto" href="<?= e(url('projects/shows/'.$pid,['tab'=>'order'])) ?>">Open product order</a><?php endif; ?>
</div><?php require APP_ROOT . '/modules/projects/shows/_tab_scan.php'; ?></div>
<?php endif; ?>
