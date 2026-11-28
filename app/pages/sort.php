<?php
/**
 * Generic drag-and-drop ordering endpoint for SortableJS lists.
 * POST JSON {table, ids[], scope} with X-CSRF-Token header.
 * Only whitelisted tables can be reordered, each guarded by a permission.
 */
defined('APP_ROOT') || exit;

if (!is_post()) {
    abort(405);
}
page(['layout' => false]);

$raw = json_decode((string) file_get_contents('php://input'), true);
if (!is_array($raw)) {
    json_response(['error' => 'Bad request'], 400);
}

// table => [permission, scope column (or null)]
$allowed = [
    'project_statuses'    => ['projects.settings', null],
    'project_types'       => ['projects.settings', null],
    'project_crew'        => ['projects.crew', 'project_id'],
    'crew_vacancies'      => ['projects.crew', 'project_id'],
    'asset_categories'    => ['assets.settings', null],
    'assignment_statuses' => ['assets.settings', null],
    'maintenance_statuses'=> ['maintenance.settings', null],
    'positions'           => ['training.manage', null],
    'training_modules'    => ['training.manage', null],
    'training_steps'      => ['training.manage', 'module_id'],
    'cms_pages'           => ['cms.edit', null],
    'roles'               => ['admin.roles', null],
];

$table = is_string($raw['table'] ?? null) ? $raw['table'] : '';
if (!isset($allowed[$table])) {
    json_response(['error' => 'Unknown list'], 400);
}
[$perm, $scopeCol] = $allowed[$table];
if (!can($perm)) {
    json_response(['error' => 'Forbidden'], 403);
}
$ids = array_values(array_filter(array_map('intval', is_array($raw['ids'] ?? null) ? $raw['ids'] : []), fn ($i) => $i > 0));
if (!$ids || count($ids) > 1000) {
    json_response(['error' => 'No items'], 400);
}
$scope = [];
if ($scopeCol) {
    $scopeVal = (int) ($raw['scope'] ?? 0);
    if ($scopeVal <= 0) {
        json_response(['error' => 'Missing scope'], 400);
    }
    $scope[$scopeCol] = $scopeVal;
}
DB::reorder($table, $ids, 'sort_order', $scope);
audit('sort', $table, $scope ? (int) reset($scope) : null, ['ids' => $ids]);
json_response(['ok' => true]);
