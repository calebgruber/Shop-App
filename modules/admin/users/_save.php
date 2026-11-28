<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

/**
 * Validate the user form. $user is the existing row when editing.
 * Returns [data, errors, ?password hash].
 */
function admin_user_form_data(?array $user = null): array
{
    $data = [
        'first_name'           => str_in('first_name', 100),
        'last_name'            => str_in('last_name', 100),
        'email'                => email_in('email'),
        'username'             => username_in(),
        'role_id'              => id_in('role_id'),
        'job_title'            => str_in('job_title', 120) ?: null,
        'phone'                => str_in('phone', 50) ?: null,
        'color'                => color_in('color', $user['color'] ?? '#066fd1'),
        'must_change_password' => bool_in('must_change_password'),
        'is_active'            => bool_in('is_active'),
    ];
    $errors = [];
    if ($data['first_name'] === '') {
        $errors['first_name'] = 'Please enter a first name.';
    }
    if ($data['email'] === '') {
        $errors['email'] = 'Please enter a valid email address.';
    } else {
        $dupe = DB::one('SELECT id, deleted_at FROM users WHERE email = ? AND id <> ?', [$data['email'], (int) ($user['id'] ?? 0)]);
        if ($dupe) {
            $errors['email'] = $dupe['deleted_at'] ? 'A deleted user already has this email. Restore that user instead (Users › filter: Deleted).' : 'Another user already has this email address.';
        }
    }
    if ($p = username_problem($data['username'], (int) ($user['id'] ?? 0))) {
        $errors['username'] = $p;
    }
    $role = $data['role_id'] ? DB::one('SELECT * FROM roles WHERE id = ?', [$data['role_id']]) : null;
    if (!$role) {
        $errors['role_id'] = 'Please choose a role.';
    }

    $hash = null;
    $pw = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
    $confirm = is_string($_POST['password_confirm'] ?? null) ? $_POST['password_confirm'] : '';
    if (!$user || $pw !== '' || $confirm !== '') {
        if ($problem = password_problem($pw, $confirm)) {
            $errors['password'] = $problem;
        } else {
            $hash = password_hash($pw, PASSWORD_DEFAULT);
        }
    }

    if ($user) {
        $self = (int) $user['id'] === auth_id();
        if ($self && !$data['is_active']) {
            $errors['is_active'] = 'You cannot deactivate your own account.';
        }
        if ($role && admin_is_last_full_user($user) && (!$data['is_active'] || !admin_role_is_full($role))) {
            $errors['role_id'] = 'This is the last active user with full access. Give someone else full access first.';
        }
    }
    return [$data, $errors, $hash];
}
