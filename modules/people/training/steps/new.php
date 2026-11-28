<?php
defined('APP_ROOT') || exit;
require_perm('training.manage');
require_once __DIR__ . '/../../_lib.php';

$module = people_module(route_id(0));
$moduleId = (int) $module['id'];

if (is_post()) {
    $data = ['module_id' => $moduleId, 'title' => str_in('title', 190), 'body' => clean_html(text_in('body', 4000000)) ?: null];
    if ($data['title'] === '') {
        fail_back(['title' => 'Please enter a title.']);
    }
    $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM training_steps WHERE module_id = ?', [$moduleId]);
    $id = DB::insert('training_steps', $data);
    audit('training.step_create', 'training', $moduleId, ['step_id' => $id, 'title' => $data['title']]);
    flash('success', 'Step added.');
    if (input('then') === 'new') {
        redirect('people/training/' . $moduleId . '/steps/new');
    }
    redirect('people/training/' . $moduleId, ['tab' => 'steps']);
}

page([
    'title'    => 'New step',
    'pretitle' => $module['name'],
    'back'     => url('people/training/' . $moduleId, ['tab' => 'steps']),
    'menu'     => 'training',
    'libs'     => ['hugerte'],
]);
$step = [];
require __DIR__ . '/_form.php';
