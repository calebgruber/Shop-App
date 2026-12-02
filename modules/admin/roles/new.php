<?php
defined('APP_ROOT') || exit;
require_perm('admin.roles');
require __DIR__ . '/_save.php';

page(['title' => 'New role', 'back' => url('admin/roles'), 'menu' => 'roles']);

if (is_post()) {
    [$data, $errors] = admin_role_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $data['sort_order'] = (int) DB::value('SELECT COALESCE(MAX(sort_order), 0) + 1 FROM roles');
    $id = DB::insert('roles', $data);
    audit('role.create', 'role', $id, ['name' => $data['name'], 'permissions' => json_decode($data['permissions'], true)]);
    flash('success', 'Role created.');
    redirect('admin/roles');
}

$role = ['color' => tabler_palette()[array_rand(tabler_palette())], 'permissions' => '[]'];
require __DIR__ . '/_form.php';
