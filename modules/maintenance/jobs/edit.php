<?php
defined('APP_ROOT') || exit;
require_perm('maintenance.edit');
require __DIR__ . '/_save.php';

$job = maint_job(route_id());
page(['title' => 'Edit job #' . $job['id'], 'pretitle' => $job['title'], 'back' => url('maintenance/jobs/' . $job['id'])]);

if (is_post()) {
    [$data, $assetIds, $errors] = maint_job_form_data();
    if ($errors) {
        fail_back($errors);
    }
    DB::transaction(function () use ($data, $assetIds, $job) {
        DB::update('maintenance_jobs', $data, ['id' => $job['id']]);
        DB::run('UPDATE maintenance_jobs SET updated_at = NOW() WHERE id = ?', [$job['id']]);
        maint_sync_assets((int) $job['id'], $assetIds);
    });
    $changes = [];
    foreach ($data as $k => $v) {
        if ((string) ($job[$k] ?? '') !== (string) ($v ?? '')) {
            $changes[$k] = $k === 'description' ? '(changed)' : $v;
        }
    }
    $changes['assets'] = $assetIds;
    audit('maintenance.update', 'maintenance', (int) $job['id'], $changes);
    flash('success', 'Job saved.');
    redirect('maintenance/jobs/' . $job['id']);
}

$assetIds = array_map('intval', array_column(maint_job_assets((int) $job['id']), 'id'));
require __DIR__ . '/_form.php';
