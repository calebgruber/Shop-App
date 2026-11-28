<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

/** Permission catalogue from app/config/permissions.php: [group => [key => description]]. */
function admin_permission_groups(): array
{
    static $groups = null;
    return $groups ??= require APP_ROOT . '/app/config/permissions.php';
}

/** Validate the role form. Returns [data, errors]. */
function admin_role_form_data(?array $role = null): array
{
    $groups = admin_permission_groups();
    $full = bool_in('full') === 1;
    $perms = [];
    $posted = is_array($_POST['perms'] ?? null) ? $_POST['perms'] : [];
    $allGroups = is_array($_POST['groups'] ?? null) ? $_POST['groups'] : [];
    foreach ($groups as $group => $items) {
        foreach ($items as $key => $_) {
            if (in_array($key, $posted, true) || in_array($group, $allGroups, true)) {
                $perms[] = $key;
            }
        }
    }
    $data = [
        'name'        => str_in('name', 100),
        'description' => str_in('description', 255) ?: null,
        'color'       => color_in('color', $role['color'] ?? '#066fd1'),
        'permissions' => json_encode($full ? ['*'] : $perms),
    ];
    $errors = [];
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter a role name.';
    } elseif (DB::value('SELECT id FROM roles WHERE name = ? AND id <> ?', [$data['name'], (int) ($role['id'] ?? 0)])) {
        $errors['name'] = 'Another role already has this name.';
    }
    if ($role && !$full && admin_role_is_full($role)) {
        $users = (int) DB::value('SELECT COUNT(*) FROM users WHERE role_id = ? AND deleted_at IS NULL AND is_active = 1', [$role['id']]);
        if ($users > 0 && admin_full_access_users(0, (int) $role['id']) === 0) {
            $errors['full'] = 'This is the only role giving active users full access. Give another active user full access first.';
        }
    }
    return [$data, $errors];
}
