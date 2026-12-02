<?php
defined('APP_ROOT') || exit;
require_perm('projects.create');
require_once __DIR__ . '/../_lib.php';
require __DIR__ . '/_save.php';
require_once __DIR__ . '/_order.php';

page(['title' => 'New project', 'back' => url('projects/shows'), 'menu' => 'shows']);

if (is_post()) {
    [$data, $errors] = projects_form_data();
    if ($errors) {
        fail_back($errors);
    }
    if ($data['status_id'] === null) {
        $data['status_id'] = DB::value('SELECT id FROM project_statuses ORDER BY sort_order, id LIMIT 1') ?: null;
    }
    $data['created_by'] = auth_id();
    $id = DB::transaction(function () use ($data) {
        assets_lock_identifiers();
        $id = DB::insert('projects',$data);
        projects_order_header($id,true);
        return $id;
    });
    audit('project.create', 'project', $id, ['name' => $data['name']]);
    flash('success', 'Project created.');
    redirect('projects/shows/' . $id);
}

$project = [];
$cloneParent = id_in('parent', 'get');
if ($cloneParent) {
    $project['parent_id'] = $cloneParent;
}
require __DIR__ . '/_form.php';
