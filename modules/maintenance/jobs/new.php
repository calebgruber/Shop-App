<?php
defined('APP_ROOT') || exit;
require_perm('maintenance.create');
require __DIR__ . '/_save.php';

page(['title' => 'New maintenance job', 'back' => url('maintenance/jobs'), 'menu' => 'jobs']);

if (is_post()) {
    [$data, $assetIds, $errors] = maint_job_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $data['created_by'] = auth_id();
    $id = DB::transaction(function () use ($data, $assetIds) {
        $id = DB::insert('maintenance_jobs', $data);
        maint_sync_assets($id, $assetIds);
        return $id;
    });
    audit('maintenance.create', 'maintenance', $id, ['title' => $data['title'], 'assets' => $assetIds]);
    flash('success', 'Job created.');
    redirect('maintenance/jobs/' . $id);
}

$job = [];
$prefill = id_in('asset', 'get');
$assetIds = $prefill ? [$prefill] : [];
if ($prefill && ($a = maint_asset_options([$prefill]))) {
    $job['title'] = 'Fault: ' . $a[$prefill]['label'];
}
require __DIR__ . '/_form.php';
