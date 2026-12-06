<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_custom.php';
if (!can('reports.view')) {
    abort(403);
}
if (is_post()) {
    if (!csrf_valid()) {
        abort(419);
    }
    if (!can('reports.templates') || input('action') !== 'delete') {
        abort(403);
    }
    $id = int_in('id') ?? abort(400);
    DB::transaction(function () use ($id) {
        $report = DB::one('SELECT name,version FROM custom_reports WHERE id=? AND created_by=? FOR UPDATE', [$id, auth_id()]) ?? abort(404);
        if ((int) $report['version'] !== int_in('version')) {
            abort(409, 'This report changed. Reload the list before deleting it.');
        }
        DB::delete('custom_reports', ['id' => $id, 'created_by' => auth_id(), 'version' => (int) $report['version']]);
        audit('custom-report.delete', 'custom_report', $id, ['name' => $report['name']]);
    });
    flash('success', 'Report deleted.');
    redirect('reports/custom');
}
$reports = DB::all('SELECT id,name,version,updated_at FROM custom_reports WHERE created_by=? ORDER BY name', [auth_id()]);
page(['title' => 'My custom reports', 'pretitle' => 'Reports', 'menu' => 'custom',
    'actions' => can('reports.templates') ? btn('New report', url('reports/custom/edit'), 'plus', 'btn-primary') : '']);
?>
<div class="alert alert-info">Build reports from permitted datasets with selected fields, ALL/ANY conditions and a document template. Saved reports belong to you; dataset and finance permissions are checked again whenever you run them.</div>
<div class="card"><div class="list-group list-group-flush">
<?php if (!$reports): ?><div class="list-group-item">No saved custom reports yet.</div><?php endif; ?>
<?php foreach ($reports as $report): ?>
<div class="list-group-item d-flex align-items-center"><div class="flex-fill"><strong><?= e($report['name']) ?></strong><div class="small text-secondary">Version <?= (int) $report['version'] ?></div></div>
<?= btn('Run', url('reports/custom/' . $report['id'] . '/run'), 'player-play', 'btn btn-sm') ?>
<?php if (can('reports.templates')): ?>
<?= btn('Edit', url('reports/custom/' . $report['id'] . '/edit'), 'edit', 'btn btn-sm ms-2') ?>
<?= post_button(url('reports/custom'), 'Delete', 'trash', 'btn btn-sm btn-outline-danger ms-2', ['action' => 'delete', 'id' => $report['id'], 'version' => $report['version']], 'Delete this report definition?') ?>
<?php endif; ?></div>
<?php endforeach; ?>
</div></div>
