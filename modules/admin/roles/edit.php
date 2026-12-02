<?php
defined('APP_ROOT') || exit;
require_perm('admin.roles');
require __DIR__ . '/_save.php';

$role = DB::one('SELECT * FROM roles WHERE id = ?', [route_id()]) ?? abort(404);
$userCount = (int) DB::value('SELECT COUNT(*) FROM users WHERE role_id = ? AND deleted_at IS NULL', [$role['id']]);

if (is_post()) {
    if (input('action') === 'delete') {
        if ($role['is_system']) {
            flash('danger', 'System roles cannot be deleted.');
            redirect('admin/roles/' . $role['id'] . '/edit');
        }
        $anyUsers = (int) DB::value('SELECT COUNT(*) FROM users WHERE role_id = ?', [$role['id']]);
        if ($anyUsers) {
            flash('danger', 'Move the ' . $anyUsers . ' user(s) with this role (including deleted users) to another role first.');
            redirect('admin/roles/' . $role['id'] . '/edit');
        }
        DB::delete('roles', ['id' => $role['id']]);
        audit('role.delete', 'role', $role['id'], ['name' => $role['name']]);
        flash('success', 'Role deleted.');
        redirect('admin/roles');
    }
    [$data, $errors] = admin_role_form_data($role);
    if ($errors) {
        fail_back($errors);
    }
    DB::update('roles', $data, ['id' => $role['id']]);
    $before = admin_role_perms($role);
    $after = json_decode($data['permissions'], true);
    audit('role.update', 'role', $role['id'], [
        'name'    => $data['name'],
        'added'   => array_values(array_diff($after, $before)),
        'removed' => array_values(array_diff($before, $after)),
    ]);
    flash('success', 'Role saved.');
    redirect('admin/roles');
}

$actions = '';
if (!$role['is_system'] && $userCount === 0) {
    $actions = post_button(url('admin/roles/' . $role['id'] . '/edit'), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete the role "' . $role['name'] . '"?');
}
page([
    'title'    => 'Edit role',
    'pretitle' => $role['name'],
    'back'     => url('admin/roles'),
    'menu'     => 'roles',
    'actions'  => $actions,
    'subtitle' => $userCount . ' ' . ($userCount === 1 ? 'user has' : 'users have') . ' this role' . ($role['is_system'] ? ' · system role' : ''),
]);
require __DIR__ . '/_form.php';
