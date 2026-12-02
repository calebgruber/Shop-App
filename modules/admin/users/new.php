<?php
defined('APP_ROOT') || exit;
require_perm('admin.users');
require __DIR__ . '/_save.php';

page(['title' => 'New user', 'back' => url('admin/users'), 'menu' => 'users']);

if (is_post()) {
    [$data, $errors, $hash] = admin_user_form_data();
    if ($errors) {
        fail_back($errors);
    }
    $data['password_hash'] = $hash;
    $id = DB::insert('users', $data);
    audit('user.create', 'user', $id, ['email' => $data['email'], 'role_id' => $data['role_id']]);
    flash('success', 'User created. Share the temporary password with them securely.');
    redirect('admin/users/' . $id);
}

$user = ['color' => tabler_palette()[array_rand(tabler_palette())], 'must_change_password' => 1, 'is_active' => 1];
require __DIR__ . '/_form.php';
