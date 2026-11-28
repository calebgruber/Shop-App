<?php
defined('APP_ROOT') || exit;
require_perm('operations.view');
require_once APP_ROOT . '/modules/projects/_lib.php';
require_once APP_ROOT . '/modules/projects/shows/_order.php';
$labels = ['prep'=>'Prepare','pick'=>'Pick','dispatch'=>'Dispatch','return'=>'Return','qc'=>'Quality control'];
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
if (is_post()) {
    if (!$project || input('action') !== 'order_scan') {
        json_response(['error'=>'Select a valid show before recording an operation.'],422);
    }
    require APP_ROOT . '/modules/projects/shows/_order_actions.php';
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
    <?php foreach ($labels as $operation=>$label): ?><a class="btn <?= $operation===$scanOperation ? 'btn-primary' : '' ?>" href="<?= e(url('operations/'.$operation,['show_id'=>$pid])) ?>"><?= e($label) ?></a><?php endforeach; ?>
</div>
<div class="card"><div class="card-header"><h3 class="card-title">2. <?= e($labels[$scanOperation]) ?> stock for <?= e($project['name']) ?></h3>
    <?php if (can('projects.view')): ?><a class="btn btn-sm ms-auto" href="<?= e(url('projects/shows/'.$pid,['tab'=>'order'])) ?>">Open product order</a><?php endif; ?>
</div><?php require APP_ROOT . '/modules/projects/shows/_tab_scan.php'; ?></div>
<?php endif; ?>
