<?php
defined('APP_ROOT') || exit;

/**
 * Irreversible inventory reset, deliberately separate from safe product deletion.
 * The identifier mutex precedes the normal project → order → product/stock locks.
 */
function admin_reset_products(): array
{
    if (!is_admin()) {
        throw new DomainException('Only administrators can reset all products.');
    }
    require_once APP_ROOT . '/modules/assets/_lib.php';
    $counts = DB::transaction(function (): array {
        $driver = DB::pdo()->getAttribute(PDO::ATTR_DRIVER_NAME);
        $foreignKeys = $driver === 'mysql'
            ? DB::value('SELECT @@FOREIGN_KEY_CHECKS')
            : ($driver === 'sqlite' ? DB::value('PRAGMA foreign_keys') : 0);
        if ((int) $foreignKeys !== 1) {
            throw new RuntimeException('Product reset requires enabled foreign key constraints.');
        }
        $tables = [
            'project_operation_session_scans', 'project_operation_sessions',
            'project_asset_operations', 'project_order_revisions', 'project_order_lines',
            'project_assets', 'maintenance_job_assets', 'asset_group_items',
            'asset_group_products', 'asset_type_components', 'assets', 'asset_types',
        ];
        $transactionTables = array_merge($tables, ['asset_barcodes', 'project_orders', 'projects', 'settings', 'audit_log']);
        // Do not silently skip missing migrations or non-transactional legacy tables.
        foreach ($transactionTables as $table) {
            DB::run("SELECT * FROM `$table` WHERE 1=0");
            if ($driver === 'mysql' && strtolower((string) DB::value(
                'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',
                [$table]
            )) !== 'innodb') {
                throw new RuntimeException('Product reset requires InnoDB tables: ' . $table);
            }
        }
        DB::run('SELECT version, latest_revision_id, initial_revision_id, created_at, barcode FROM project_orders WHERE 1=0');
        DB::run('SELECT snapshot_json FROM project_order_revisions WHERE 1=0');
        DB::run('SELECT receipt_json FROM project_asset_operations WHERE 1=0');
        DB::run('SELECT receipt_json FROM project_operation_sessions WHERE 1=0');
        assets_lock_identifiers();
        DB::all('SELECT id FROM projects ORDER BY id FOR UPDATE');
        DB::all('SELECT project_id FROM project_orders ORDER BY project_id FOR UPDATE');
        DB::all('SELECT id FROM asset_types ORDER BY id FOR UPDATE');
        DB::all('SELECT id FROM assets ORDER BY id FOR UPDATE');

        // Keep versions monotonic so open editors/import previews cannot replay old drafts.
        $counts = ['orders_reset' => DB::run(
            'UPDATE project_orders SET version=version+1, latest_revision_id=NULL, initial_revision_id=NULL, created_at=NULL'
        )->rowCount()];
        foreach ($tables as $table) {
            if ($table === 'assets') {
                DB::run('UPDATE assets SET linked_asset_id=NULL');
                $counts['asset_barcodes'] = DB::run('DELETE FROM asset_barcodes WHERE asset_id IS NOT NULL')->rowCount();
            }
            $counts[$table] = DB::run("DELETE FROM `$table`")->rowCount();
        }
        // audit() is intentionally best-effort; this destructive operation must roll
        // back if its success record cannot be persisted in the same transaction.
        DB::insert('audit_log', [
            'user_id' => auth_id(),
            'action' => 'inventory.reset',
            'entity_type' => 'asset_type',
            'entity_id' => null,
            'details' => json_encode(['deleted' => $counts], JSON_THROW_ON_ERROR),
            'ip' => client_ip(),
        ]);
        return $counts;
    });
    foreach (array_keys($_SESSION ?? []) as $key) {
        if (in_array($key, ['assets_csv_upload', 'assets_csv_preview'], true)
            || str_starts_with((string) $key, 'projects_order_import_upload_')
            || str_starts_with((string) $key, 'projects_order_import_preview_')) {
            unset($_SESSION[$key]);
        }
    }
    return $counts;
}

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
