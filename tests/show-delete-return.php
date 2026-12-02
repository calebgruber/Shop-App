<?php
/** Show deletion auto-returns stock (admins only): php tests/show-delete-return.php (requires PDO SQLite) */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_ROOT', dirname(__DIR__));
function csp_nonce(): string
{
    return 'show-delete-test-nonce';
}
foreach (['DB', 'helpers', 'ProductionContact', 'Auth', 'Modules', 'View', 'Files', 'Domain'] as $lib) {
    require APP_ROOT . '/app/lib/' . $lib . '.php';
}
require APP_ROOT . '/modules/projects/shows/_order.php';

final class MysqlishPdo extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare((string) preg_replace('/\s+FOR UPDATE\b/', '', $query), $options);
    }
}

$pdo = new MysqlishPdo('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
DB::setPdo($pdo);
$pdo->exec(<<<'SQL'
CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE asset_categories (id INTEGER PRIMARY KEY, name TEXT, tag TEXT, short_name TEXT, parent_id INTEGER, sort_order INTEGER, color TEXT, icon TEXT);
CREATE TABLE asset_types (id INTEGER PRIMARY KEY, name TEXT, tracking_mode TEXT, category_id INTEGER);
CREATE TABLE assets (id INTEGER PRIMARY KEY, asset_type_id INTEGER, tag TEXT, quantity INTEGER, deleted_at TEXT);
CREATE TABLE projects (id INTEGER PRIMARY KEY, name TEXT, deleted_at TEXT);
CREATE TABLE project_orders (project_id INTEGER PRIMARY KEY, barcode TEXT);
CREATE TABLE project_assets (id INTEGER PRIMARY KEY, project_id INTEGER, asset_id INTEGER, quantity INTEGER DEFAULT 0,
    prepared_quantity INTEGER DEFAULT 0, picked_quantity INTEGER DEFAULT 0, dispatched_quantity INTEGER DEFAULT 0,
    returned_quantity INTEGER DEFAULT 0, qc_quantity INTEGER DEFAULT 0);
CREATE TABLE project_asset_operations (id INTEGER PRIMARY KEY, project_id INTEGER, asset_id INTEGER, operation TEXT, quantity INTEGER,
    request_key TEXT, receipt_json TEXT, created_by INTEGER, UNIQUE (project_id, request_key));
INSERT INTO asset_categories (id, name, parent_id, sort_order) VALUES (1, 'Lighting', NULL, 0);
INSERT INTO asset_types VALUES (1, 'Spotlight', 'serial', 1), (2, 'Cable', 'bulk', 1);
INSERT INTO assets VALUES (1, 1, 'SPOT-1', 1, NULL), (2, 2, 'CABLE', 10, NULL), (3, 1, 'SPOT-2', 1, NULL);
INSERT INTO projects VALUES (1, 'Busy show', NULL), (2, 'Quiet show', NULL);
INSERT INTO project_orders VALUES (1, 'SHOW-1'), (2, 'SHOW-2');
INSERT INTO project_assets (id, project_id, asset_id, quantity, prepared_quantity, picked_quantity, dispatched_quantity, returned_quantity) VALUES
    (1, 1, 1, 1, 1, 1, 1, 0),
    (2, 1, 2, 8, 6, 6, 0, 2),
    (3, 1, 3, 1, 1, 1, 1, 1),
    (4, 2, 3, 1, 0, 0, 0, 0);
SQL);

$checks = 0;
$assert = static function (bool $ok, string $name) use (&$checks): void {
    $checks++;
    if (!$ok) {
        throw new RuntimeException('Failed: ' . $name);
    }
};

try {
    DB::transaction(fn () => projects_show_delete(1, false));
    $assert(false, 'Non-admin cannot delete a show holding stock');
} catch (InvalidArgumentException $ex) {
    $assert(str_contains($ex->getMessage(), '2 stock items out') && str_contains($ex->getMessage(), 'administrator'), 'Non-admin gets a clear error naming the stock still out');
}
$assert(DB::value('SELECT deleted_at FROM projects WHERE id=1') === null, 'Blocked delete leaves the show in place');
$assert((int) DB::value('SELECT COUNT(*) FROM project_asset_operations') === 0, 'Blocked delete records no returns');

$quiet = DB::transaction(fn () => projects_show_delete(2, false));
$assert($quiet['returned'] === [] && DB::value('SELECT deleted_at FROM projects WHERE id=2') !== null, 'Non-admin can still delete a show with no stock out');

$result = DB::transaction(fn () => projects_show_delete(1, true));
$assert(DB::value('SELECT deleted_at FROM projects WHERE id=1') !== null, 'Admin delete soft-deletes the show');
$assert(count($result['returned']) === 2, 'Only allocations with stock out are returned');
$assert(!projects_order_has_outstanding(1), 'No stock remains out after the admin delete');
$spot = DB::one('SELECT * FROM project_assets WHERE id=1');
$assert((int) $spot['returned_quantity'] === 1 && (int) $spot['dispatched_quantity'] === 1 && (int) $spot['prepared_quantity'] === 1, 'Serial item is returned through the lifecycle');
$cable = DB::one('SELECT * FROM project_assets WHERE id=2');
$assert((int) $cable['returned_quantity'] === 6 && (int) $cable['dispatched_quantity'] === 6, 'Bulk stock returns the outstanding quantity and passes earlier stages');
$assert((int) DB::one('SELECT returned_quantity FROM project_assets WHERE id=3')['returned_quantity'] === 1, 'Already returned stock is untouched');
$ops = DB::all('SELECT * FROM project_asset_operations ORDER BY asset_id');
$assert(count($ops) === 2 && $ops[0]['operation'] === 'return' && (int) $ops[1]['quantity'] === 4, 'Return operations are recorded with the returned quantity');
$receipt = json_decode($ops[1]['receipt_json'], true);
$assert($receipt['reason'] === 'show_deleted' && $receipt['tag'] === 'CABLE' && $receipt['category_name'] === 'Lighting', 'Receipts explain the automatic return');
$assert((bool) preg_match('/^[a-zA-Z0-9-]{16,64}$/D', $ops[0]['request_key']), 'Request keys use the scan key format');
$assert(projects_order_stock_hold(DB::one('SELECT pa.*, p.deleted_at, NULL AS start_at, NULL AS end_at, 0 AS assets_released FROM project_assets pa JOIN projects p ON p.id=pa.project_id WHERE pa.id=2'), null, null) === 0, 'Returned stock is available again');

try {
    DB::transaction(fn () => projects_show_delete(1, true));
    $assert(false, 'Deleting twice fails');
} catch (InvalidArgumentException $ex) {
    $assert(str_contains($ex->getMessage(), 'already deleted'), 'Deleting twice is reported');
}
echo "All $checks show delete auto-return checks passed\n";
