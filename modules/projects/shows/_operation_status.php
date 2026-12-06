<?php
defined('APP_ROOT') || exit;

/** Automatic show status changes driven by operation start/finish rules. */
function projects_operation_status_triggers(): array
{
    return ['start'=>'When started (first scan)','finish'=>'When finished / complete'];
}

/** @return array<string, array<string, int>> [operation][trigger] => status id */
function projects_operation_status_rules(): array
{
    $rules = [];
    foreach (DB::all('SELECT operation,trigger_event,status_id FROM project_operation_status_rules') as $rule) {
        $rules[$rule['operation']][$rule['trigger_event']] = (int)$rule['status_id'];
    }
    return $rules;
}

/** Validate posted rules: '' (no change) or a non-cancelled status id. */
function projects_operation_status_validate_rules(mixed $input, array $statuses): array
{
    if (!is_array($input)) {
        $input = [];
    }
    $byId = array_column($statuses, null, 'id');
    $rules = [];
    foreach (array_keys(projects_operation_labels()) as $operation) {
        foreach (array_keys(projects_operation_status_triggers()) as $trigger) {
            $value = $input[$operation][$trigger] ?? '';
            if ($value === '' || $value === null) {
                continue;
            }
            if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9]\d{0,9}$/D', (string)$value)) {
                throw new InvalidArgumentException('Choose a status or “No change” for every rule.');
            }
            $status = $byId[(int)$value] ?? null;
            if (!$status) {
                throw new InvalidArgumentException('A selected status no longer exists. Reload and try again.');
            }
            if (!empty($status['is_cancelled'])) {
                throw new InvalidArgumentException('Operations can never move a show to a cancelled status.');
            }
            $rules[$operation][$trigger] = (int)$value;
        }
    }
    return $rules;
}

/**
 * Pure: has every product finished this operation stage?
 * Outbound stages compare with the ordered quantity; return/QC compare with prepared stock.
 */
function projects_operation_is_complete(array $products, string $operation): bool
{
    $field = projects_operation_field($operation);
    $done = 0;
    foreach ($products as $product) {
        $state = $product['state'] ?? [];
        $target = in_array($operation, ['return','qc'], true)
            ? (int)($state['prepared_quantity'] ?? 0)
            : (int)($product['expected'] ?? 0);
        if ((int)($state[$field] ?? 0) < $target) {
            return false;
        }
        $done += $target;
    }
    return $done > 0;
}

/**
 * Pure decision: never leave or enter a cancelled status, only move forward in the
 * status order, and never release stock that is still out.
 */
function projects_operation_status_allowed(?array $current, ?array $target, bool $outstanding): bool
{
    if (!$target || !empty($target['is_cancelled'])) {
        return false;
    }
    if ($current && !empty($current['is_cancelled'])) {
        return false;
    }
    if ($current && (int)$current['id'] === (int)$target['id']) {
        return false;
    }
    if ($current && [(int)$target['sort_order'], (int)$target['id']] <= [(int)$current['sort_order'], (int)$current['id']]) {
        return false;
    }
    return !(!empty($target['assets_released']) && $outstanding);
}

/** Apply a configured rule inside the caller's transaction; the project row must already be locked. */
function projects_operation_apply_status(int $pid, string $operation, string $trigger): ?array
{
    $statusId = projects_operation_status_rules()[$operation][$trigger] ?? null;
    if (!$statusId) {
        return null;
    }
    $columns = 'id,name,sort_order,is_cancelled,assets_released';
    $target = DB::one("SELECT $columns FROM project_statuses WHERE id=?", [$statusId]);
    $currentId = DB::value('SELECT status_id FROM projects WHERE id=?', [$pid]);
    $current = $currentId ? DB::one("SELECT $columns FROM project_statuses WHERE id=?", [$currentId]) : null;
    $outstanding = (bool)DB::value('SELECT 1 FROM project_assets WHERE project_id=? AND prepared_quantity>returned_quantity LIMIT 1', [$pid]);
    if (!projects_operation_status_allowed($current, $target, $outstanding)) {
        return null;
    }
    DB::update('projects', ['status_id'=>$target['id']], ['id'=>$pid]);
    $change = ['from'=>$current['name'] ?? null,'to'=>$target['name'],'automatic'=>true,'operation'=>$operation,'trigger'=>$trigger];
    audit('project.status', 'project', $pid, $change);
    return $change;
}

/** After a recorded scan: start rule on the first scan of the operation, finish rule once complete. */
function projects_operation_scan_status(int $pid, string $operation): ?array
{
    $rules = projects_operation_status_rules()[$operation] ?? [];
    if (!$rules) {
        return null;
    }
    $change = null;
    if (isset($rules['start']) && (int)DB::value('SELECT COUNT(*) FROM project_asset_operations WHERE project_id=? AND operation=?', [$pid,$operation]) === 1) {
        $change = projects_operation_apply_status($pid, $operation, 'start');
    }
    if (isset($rules['finish']) && projects_operation_is_complete(projects_operation_products($pid), $operation)) {
        $change = projects_operation_apply_status($pid, $operation, 'finish') ?? $change;
    }
    return $change;
}
