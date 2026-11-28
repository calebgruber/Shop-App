<?php
defined('APP_ROOT') || exit;
require_perm('training.manage');
require __DIR__ . '/_save.php';

$module = people_module(route_id());
$moduleId = (int) $module['id'];

if (is_post()) {
    if (input('action') === 'delete') {
        DB::delete('training_modules', ['id' => $moduleId]);
        audit('training.delete', 'training', $moduleId, ['name' => $module['name']]);
        flash('success', 'Module deleted.');
        redirect('people/training', ['manage' => 1]);
    }
    [$data, $errors] = people_module_form_data();
    if ($errors) {
        fail_back($errors);
    }
    DB::update('training_modules', $data, ['id' => $moduleId]);
    $changes = array_filter($data, fn ($v, $k) => (string) $module[$k] !== (string) $v, ARRAY_FILTER_USE_BOTH);
    audit('training.update', 'training', $moduleId, $changes);
    flash('success', 'Module saved.');
    redirect('people/training/' . $moduleId);
}

page([
    'title'    => 'Edit module',
    'pretitle' => $module['name'],
    'back'     => url('people/training/' . $moduleId),
    'menu'     => 'training',
    'actions'  => post_button(url('people/training/' . $moduleId . '/edit'), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete this module with all its steps, progress and certifications?'),
]);
require __DIR__ . '/_form.php';
