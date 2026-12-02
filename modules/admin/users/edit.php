<?php
defined('APP_ROOT') || exit;
require_perm('admin.users');
require __DIR__ . '/_save.php';

$user = DB::one('SELECT * FROM users WHERE id = ? AND deleted_at IS NULL', [route_id()]) ?? abort(404);
page(['title' => 'Edit ' . full_name($user), 'back' => url('admin/users/' . $user['id']), 'menu' => 'users']);

if (is_post()) {
    [$data, $errors, $hash] = admin_user_form_data($user);
    if ($errors) {
        fail_back($errors);
    }
    if ($hash !== null) {
        $data['password_hash'] = $hash;
    }
    DB::update('users', $data, ['id' => $user['id']]);
    $changed = array_keys(array_filter($data, fn ($v, $k) => $k !== 'password_hash' && (string) $v !== (string) ($user[$k] ?? ''), ARRAY_FILTER_USE_BOTH));
    audit('user.update', 'user', $user['id'], ['changed' => $changed, 'password_reset' => $hash !== null]);
    if ($hash !== null && (int) $user['id'] === auth_id()) {
        login_user((int) $user['id'], $hash);
    }
    flash('success', 'User saved.' . ($hash !== null ? ' The password has been reset.' : ''));
    redirect('admin/users/' . $user['id']);
}

require __DIR__ . '/_form.php';
