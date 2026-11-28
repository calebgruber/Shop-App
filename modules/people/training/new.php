<?php
defined('APP_ROOT') || exit;
require_perm('training.manage');
require __DIR__ . '/_save.php';

page(['title' => 'New training module', 'back' => url('people/training'), 'menu' => 'training']);

if (is_post()) {
    [$data, $errors] = people_module_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM training_modules');
    $id = DB::insert('training_modules', $data);
    audit('training.create', 'training', $id, ['name' => $data['name']]);
    flash('success', 'Module created. Now add its steps.');
    redirect('people/training/' . $id, ['tab' => 'steps']);
}

$module = [];
require __DIR__ . '/_form.php';
