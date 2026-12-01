<?php
defined('APP_ROOT') || exit;

/* ==========================================================================
 * Live updates (app/pages/live.php + the live module in assets/js/app.js)
 *
 * Open pages poll /live for audit-log changes. Only the action, entity and the
 * owning module are exposed – never details or IP addresses – and only for
 * modules the signed-in user can open.
 * ======================================================================== */

/** Read-only / noisy audit actions that never require other pages to refresh. */
function live_ignored_action(string $action): bool
{
    return in_array($action, ['auth.login', 'auth.logout', 'report.export', 'document.export', 'custom-report.export'], true)
        || str_starts_with($action, 'user.passkey');
}

/** The module a change belongs to, from its audit entity type (or the sort table name). */
function live_entity_module(?string $entityType): string
{
    static $map = [
        'project' => 'projects', 'project_settings' => 'projects', 'project_status' => 'projects', 'project_type' => 'projects',
        'location' => 'projects', 'client' => 'projects', 'project_statuses' => 'projects', 'project_types' => 'projects',
        'asset' => 'assets', 'asset_type' => 'assets', 'asset_group' => 'assets', 'asset_category' => 'assets',
        'barcode' => 'assets', 'manufacturer' => 'assets', 'asset_categories' => 'assets',
        // Assignment statuses are managed in Assets › Settings (modules/assets/settings).
        'assignment_status' => 'assets', 'assignment_statuses' => 'assets',
        'maintenance' => 'maintenance', 'maintenance_status' => 'maintenance', 'maintenance_statuses' => 'maintenance',
        'user' => 'admin', 'role' => 'admin', 'audit' => 'admin', 'roles' => 'admin', 'setting' => 'admin', 'settings' => 'admin',
        // Wiki pages live in the (hidden) people module: modules/people/wiki.
        'cms' => 'people', 'cms_pages' => 'people',
        'document_template' => 'reports', 'report' => 'reports', 'custom_report' => 'reports',
    ];
    return $map[(string) $entityType] ?? 'global';
}

/** Whether the signed-in user may be told about a change (no details are ever sent). */
function live_change_visible(array $change, ?int $userId): bool
{
    $module = $change['module'];
    $action = $change['action'];
    if ($module === 'global' || in_array($change['entity_type'], ['setting', 'settings', 'role'], true)) {
        return true;
    }
    // Users always learn about changes to their own account (role, password, deactivation).
    if ($change['entity_type'] === 'user' && $userId !== null && $change['entity_id'] === $userId) {
        return true;
    }
    if ($action === 'project.operation') {
        return can('projects.view') || can('operations.view');
    }
    $m = module($module);
    return $m !== null && $m['enabled'] && can($m['permission']);
}

/** Highest audit_log and project_asset_operations ids. @return array{0:int,1:int} */
function live_cursors(): array
{
    return [
        (int) DB::value('SELECT MAX(id) FROM audit_log'),
        (int) DB::value('SELECT MAX(id) FROM project_asset_operations'),
    ];
}

/**
 * Changes after the given cursors that the current user may see.
 * @return array{cursor:int, op_cursor:int, changes:array}
 */
function live_changes(int $after, int $afterOp, int $limit = 100): array
{
    [$cursor, $opCursor] = live_cursors();
    $changes = [];
    $me = auth_id();
    if ($after > 0 && $cursor > $after) {
        $rows = DB::all('SELECT id, user_id, action, entity_type, entity_id FROM audit_log WHERE id > ? ORDER BY id LIMIT ' . max(1, $limit), [$after]);
        foreach ($rows as $r) {
            $cursor = max($after, (int) $r['id']);
            $after = $cursor;
            if (live_ignored_action((string) $r['action'])) {
                continue;
            }
            $uid = $r['user_id'] === null ? null : (int) $r['user_id'];
            $change = [
                'action'      => (string) $r['action'],
                'entity_type' => $r['entity_type'] === null ? null : (string) $r['entity_type'],
                'entity_id'   => $r['entity_id'] === null ? null : (int) $r['entity_id'],
                'module'      => live_entity_module($r['entity_type']),
                'user_id'     => $uid,
                'self'        => $uid !== null && $uid === $me,
            ];
            if (live_change_visible($change, $me)) {
                $changes[] = $change;
            }
        }
    }
    if ($afterOp > 0 && $opCursor > $afterOp) {
        $rows = DB::all('SELECT id, project_id, created_by FROM project_asset_operations WHERE id > ? ORDER BY id LIMIT ' . max(1, $limit), [$afterOp]);
        $show = can('projects.view') || can('operations.view');
        foreach ($rows as $r) {
            $opCursor = max($afterOp, (int) $r['id']);
            $afterOp = $opCursor;
            if (!$show) {
                continue;
            }
            $uid = $r['created_by'] === null ? null : (int) $r['created_by'];
            $changes[] = [
                'action'      => 'project.operation',
                'entity_type' => 'project',
                'entity_id'   => (int) $r['project_id'],
                'module'      => 'projects',
                'user_id'     => $uid,
                'self'        => $uid !== null && $uid === $me,
            ];
        }
    }
    return ['cursor' => $cursor, 'op_cursor' => $opCursor, 'changes' => $changes];
}
