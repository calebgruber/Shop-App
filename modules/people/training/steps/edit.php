<?php
defined('APP_ROOT') || exit;
require_perm('training.manage');
require_once __DIR__ . '/../../_lib.php';

$module = people_module(route_id(0));
$moduleId = (int) $module['id'];
$step = DB::one('SELECT * FROM training_steps WHERE id = ? AND module_id = ?', [route_id(), $moduleId]) ?? abort(404);

if (is_post()) {
    $data = ['title' => str_in('title', 190), 'body' => clean_html(text_in('body', 4000000)) ?: null];
    if ($data['title'] === '') {
        fail_back(['title' => 'Please enter a title.']);
    }
    DB::update('training_steps', $data, ['id' => $step['id']]);
    audit('training.step_update', 'training', $moduleId, ['step_id' => (int) $step['id'], 'title' => $data['title']]);
    flash('success', 'Step saved.');
    redirect('people/training/' . $moduleId, ['step' => $step['id']]);
}

page([
    'title'    => 'Edit step',
    'pretitle' => $module['name'],
    'back'     => url('people/training/' . $moduleId, ['tab' => 'steps']),
    'menu'     => 'training',
    'libs'     => ['hugerte'],
    'actions'  => post_button(url('people/training/' . $moduleId), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete_step', 'step_id' => $step['id']], 'Delete this step?'),
]);
require __DIR__ . '/_form.php';
