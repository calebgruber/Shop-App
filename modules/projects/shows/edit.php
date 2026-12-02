<?php
defined('APP_ROOT') || exit;
require_perm('projects.edit');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';
require_once __DIR__ . '/_order.php';

$project = DB::one('SELECT * FROM projects WHERE id = ? AND deleted_at IS NULL', [route_id()]) ?? abort(404);
page(['title' => 'Edit ' . $project['name'], 'back' => url('projects/shows/' . $project['id']), 'menu' => 'shows']);

if (is_post()) {
    [$data, $errors] = projects_form_data((int) $project['id']);
    if ($errors) {
        fail_back($errors);
    }
    $changed = [];
    foreach ($data as $k => $v) {
        if ((string) $project[$k] !== (string) $v) {
            $changed[] = $k;
        }
    }
    $saved = DB::transaction(function () use ($project,$data) {
        DB::one('SELECT id FROM projects WHERE id=? FOR UPDATE',[$project['id']]);
        if (projects_order_has_outstanding((int)$project['id'])) {
            $released = $data['status_id'] ? DB::value('SELECT assets_released FROM project_statuses WHERE id=?',[$data['status_id']]) : false;
            $usesAssets = $data['type_id'] ? DB::value('SELECT uses_assets FROM project_types WHERE id=?',[$data['type_id']]) : true;
            if ($released || !$usesAssets || $data['start_at'] !== $project['start_at'] || $data['end_at'] !== $project['end_at']) {
                return false;
            }
        }
        DB::update('projects', $data, ['id' => $project['id']]);
        return true;
    });
    if (!$saved) {
        fail_back(['status_id'=>'Pick and return all prepared stock before releasing stock, disabling assets or changing the show dates.']);
    }
    audit('project.update', 'project', (int) $project['id'], ['changed' => $changed]);
    flash('success', 'Project saved.');
    redirect('projects/shows/' . $project['id']);
}

require __DIR__ . '/_form.php';
