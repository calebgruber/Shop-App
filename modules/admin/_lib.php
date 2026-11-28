<?php
defined('APP_ROOT') || exit;

/** Decoded permission list of a role row. */
function admin_role_perms(?array $role): array
{
    $p = json_decode((string) ($role['permissions'] ?? '[]'), true);
    return is_array($p) ? array_values(array_filter($p, 'is_string')) : [];
}

function admin_role_is_full(?array $role): bool
{
    return in_array('*', admin_role_perms($role), true);
}

/** Ids of roles that grant "*". */
function admin_full_role_ids(): array
{
    $ids = [];
    foreach (DB::all('SELECT id, permissions FROM roles') as $r) {
        if (admin_role_is_full($r)) {
            $ids[] = (int) $r['id'];
        }
    }
    return $ids;
}

/**
 * Number of active, non-deleted users holding a "*" role, optionally ignoring
 * one user and/or treating one role as no longer full access.
 */
function admin_full_access_users(int $excludeUser = 0, int $excludeRole = 0): int
{
    $roles = array_values(array_diff(admin_full_role_ids(), [$excludeRole]));
    if (!$roles) {
        return 0;
    }
    $params = ['ex' => $excludeUser];
    $in = [];
    foreach ($roles as $i => $r) {
        $params['r' . $i] = $r;
        $in[] = ':r' . $i;
    }
    return (int) DB::value(
        'SELECT COUNT(*) FROM users WHERE deleted_at IS NULL AND is_active = 1 AND id <> :ex AND role_id IN (' . implode(',', $in) . ')',
        $params
    );
}

/** True when $user is currently the only active user that can do everything. */
function admin_is_last_full_user(array $user): bool
{
    return in_array((int) $user['role_id'], admin_full_role_ids(), true)
        && (int) $user['is_active'] === 1 && $user['deleted_at'] === null
        && admin_full_access_users((int) $user['id']) === 0;
}

/** [id => [label, color, sub]] for role pickers. */
function admin_role_options(): array
{
    $out = [];
    foreach (DB::all('SELECT id, name, color, description, permissions FROM roles ORDER BY sort_order, name') as $r) {
        $out[$r['id']] = ['label' => $r['name'], 'color' => $r['color'], 'sub' => admin_role_is_full($r) ? 'Full access' : ($r['description'] ?? '')];
    }
    return $out;
}

/** Link to the page for an audited entity, or null. */
function admin_entity_url(?string $type, ?int $id): ?string
{
    if (!$type || !$id) {
        return null;
    }
    $map = [
        'user'        => 'admin/users/%d',
        'role'        => 'admin/roles/%d/edit',
        'client'      => 'projects/clients/%d',
        'project'     => 'projects/shows/%d',
        'location'    => 'projects/locations/%d',
        'asset'       => 'assets/items/%d',
        'asset_type'  => 'assets/types/%d',
        'maintenance' => 'maintenance/jobs/%d',
        'maintenance_job' => 'maintenance/jobs/%d',
        'job'         => 'maintenance/jobs/%d',
        'cms_page'    => 'people/wiki/%d',
        'training'    => 'people/training/%d',
        'asset_group' => 'assets/groups/%d',
    ];
    return isset($map[$type]) ? url(sprintf($map[$type], $id)) : null;
}

/** Colour for an audit action badge based on its verb. */
function admin_action_color(string $action): string
{
    $verb = substr($action, strrpos($action, '.') !== false ? strrpos($action, '.') + 1 : 0);
    return match (true) {
        str_contains($verb, 'delete'), str_contains($verb, 'fail'), str_contains($verb, 'lock') => '#d63939',
        str_contains($verb, 'create'), str_contains($verb, 'restore'), str_contains($verb, 'activate') && !str_contains($verb, 'deactivate') => '#2fb344',
        str_contains($verb, 'update'), str_contains($verb, 'edit'), str_contains($verb, 'save') => '#066fd1',
        str_contains($verb, 'login'), str_contains($verb, 'logout') => '#4299e1',
        str_contains($verb, 'deactivate'), str_contains($verb, 'archive') => '#f59f00',
        str_contains($verb, 'export') => '#ae3ec9',
        default => '#868e96',
    };
}
