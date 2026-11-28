<?php
defined('APP_ROOT') || exit;
require_perm('projects.edit');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';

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
    DB::update('projects', $data, ['id' => $project['id']]);
    audit('project.update', 'project', (int) $project['id'], ['changed' => $changed]);
    flash('success', 'Project saved.');
    redirect('projects/shows/' . $project['id']);
}

require __DIR__ . '/_form.php';
