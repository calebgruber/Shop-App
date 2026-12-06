<?php
/** Delete regression for packages, stock and products (bulk + single product delete): php tests/bulk-delete.php (requires PDO SQLite) */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_ROOT', dirname(__DIR__));
function csp_nonce(): string
{
    return 'bulk-delete-test-nonce';
}
foreach (['DB', 'helpers', 'ProductionContact', 'Auth', 'Modules', 'View', 'Files', 'Domain', 'Router'] as $lib) {
    require APP_ROOT . '/app/lib/' . $lib . '.php';
}
require APP_ROOT . '/modules/assets/_lib.php';

/** Translates the two MySQL-only locking idioms used by the asset helpers into SQLite. */
final class MysqlishPdo extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = preg_replace('/ON DUPLICATE KEY UPDATE `value` = `value`/', 'ON CONFLICT(`key`) DO NOTHING', $query);
        $query = preg_replace('/\s+FOR UPDATE\b/', '', (string) $query);
        return parent::prepare((string) $query, $options);
    }
}

$role = $argv[1] ?? 'admin';
$pdo = new MysqlishPdo('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
DB::setPdo($pdo);
$pdo->exec(<<<'SQL'
CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, permissions TEXT, color TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY, role_id INTEGER, password_hash TEXT, is_active INTEGER, deleted_at TEXT,
    first_name TEXT, last_name TEXT, color TEXT, email TEXT);
CREATE TABLE manufacturers (id INTEGER PRIMARY KEY, name TEXT, website TEXT);
CREATE TABLE asset_categories (id INTEGER PRIMARY KEY, name TEXT, tag TEXT, parent_id INTEGER, sort_order INTEGER, color TEXT, icon TEXT, short_name TEXT);
CREATE TABLE asset_types (id INTEGER PRIMARY KEY, name TEXT, tag TEXT, tracking_mode TEXT, category_id INTEGER, manufacturer_id INTEGER,
    custom_fields TEXT, description TEXT, product_link TEXT, day_rate NUMERIC, week_rate NUMERIC, value NUMERIC, mass_kg NUMERIC, created_at TEXT);
CREATE TABLE assets (id INTEGER PRIMARY KEY, asset_type_id INTEGER, tag TEXT, serial TEXT, quantity INTEGER, archived INTEGER,
    deleted_at TEXT, storage_location_id INTEGER, day_rate NUMERIC, week_rate NUMERIC, value NUMERIC, mass_kg NUMERIC, custom_values TEXT,
    linked_asset_id INTEGER, notes TEXT, created_at TEXT);
CREATE TABLE locations (id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, archived INTEGER);
CREATE TABLE asset_barcodes (id INTEGER PRIMARY KEY, asset_id INTEGER, value TEXT);
CREATE TABLE project_orders (project_id INTEGER PRIMARY KEY, barcode TEXT);
CREATE TABLE project_order_lines (project_id INTEGER, asset_type_id INTEGER, quantity INTEGER);
CREATE TABLE projects (id INTEGER PRIMARY KEY, name TEXT, deleted_at TEXT, status_id INTEGER, start_at TEXT, end_at TEXT);
CREATE TABLE project_statuses (id INTEGER PRIMARY KEY, name TEXT, color TEXT, assets_released INTEGER, is_cancelled INTEGER);
CREATE TABLE project_assets (id INTEGER PRIMARY KEY, project_id INTEGER, asset_id INTEGER,
    prepared_quantity INTEGER DEFAULT 0, picked_quantity INTEGER DEFAULT 0, returned_quantity INTEGER DEFAULT 0);
CREATE TABLE project_asset_operations (id INTEGER PRIMARY KEY, project_id INTEGER, asset_id INTEGER);
CREATE TABLE maintenance_jobs (id INTEGER PRIMARY KEY, status_id INTEGER, block_assets INTEGER, flag_assets INTEGER, deleted_at TEXT);
CREATE TABLE maintenance_job_assets (job_id INTEGER, asset_id INTEGER);
CREATE TABLE maintenance_statuses (id INTEGER PRIMARY KEY, is_closed INTEGER);
CREATE TABLE asset_groups (id INTEGER PRIMARY KEY, name TEXT, description TEXT, color TEXT, created_by INTEGER);
CREATE TABLE asset_group_items (group_id INTEGER, asset_id INTEGER);
CREATE TABLE asset_group_products (group_id INTEGER, asset_type_id INTEGER, quantity INTEGER DEFAULT 1);
CREATE TABLE asset_type_components (type_id INTEGER, component_type_id INTEGER, quantity INTEGER);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, details TEXT, ip TEXT, created_at TEXT);
INSERT INTO roles VALUES (1, 'Administrator', '["*"]', '#123456'),
    (2, 'Crew', '["assets.view","assets.create","assets.edit","assets.delete"]', '#654321');
INSERT INTO users VALUES (1, 1, 'fixture-hash', 1, NULL, 'Test', 'Admin', '#123456', 'admin@example.invalid'),
    (2, 2, 'fixture-hash', 1, NULL, 'Test', 'Crew', '#654321', 'crew@example.invalid');
INSERT INTO asset_types (id, name, tag, tracking_mode, created_at) VALUES
    (1, 'Free product', 'F', 'serial', '2026-01-01'),
    (2, 'Packaged product', 'P', 'serial', '2026-01-01'),
    (3, 'Component product', 'C', 'serial', '2026-01-01'),
    (4, 'Ordered product', 'O', 'bulk', '2026-01-01'),
    (5, 'Shown product', 'S', 'serial', '2026-01-01'),
    (6, 'Scanned product', 'N', 'serial', '2026-01-01'),
    (7, 'Repaired product', 'R', 'serial', '2026-01-01'),
    (8, 'Linked product', 'L', 'serial', '2026-01-01'),
    (9, 'Linking product', 'K', 'serial', '2026-01-01'),
    (10, 'Recipe product', 'Q', 'serial', '2026-01-01');
INSERT INTO assets (id, asset_type_id, tag, quantity, archived, deleted_at, linked_asset_id, created_at) VALUES
    (1, 1, 'F-1', 1, 0, NULL, NULL, '2026-01-01'),
    (2, 1, 'F-2', 1, 0, '2026-01-02', 1, '2026-01-01'),
    (3, 2, 'P-1', 1, 0, NULL, NULL, '2026-01-01'),
    (4, 5, 'S-1', 1, 0, '2026-01-02', NULL, '2026-01-01'),
    (5, 6, 'N-1', 1, 0, NULL, NULL, '2026-01-01'),
    (6, 7, 'R-1', 1, 0, NULL, NULL, '2026-01-01'),
    (7, 8, 'L-1', 1, 0, NULL, NULL, '2026-01-01'),
    (8, 9, 'K-1', 1, 0, NULL, 7, '2026-01-01'),
    (9, 10, 'Q-1', 1, 0, NULL, NULL, '2026-01-01'),
    (10, 4, 'O-1', 5, 0, NULL, NULL, '2026-01-01'),
    (11, 5, 'S-2', 1, 0, NULL, NULL, '2026-01-01');
INSERT INTO asset_barcodes VALUES (1, 1, 'F-1-BC'), (2, 2, 'F-2-BC');
INSERT INTO asset_type_components VALUES (10, 3, 1);
INSERT INTO asset_group_products VALUES (1, 2, 1);
INSERT INTO project_order_lines VALUES (1, 4, 2);
INSERT INTO projects VALUES (1, 'Fixture show', NULL, NULL, '2026-01-01 00:00:00', '2026-01-02 00:00:00');
INSERT INTO project_assets (id, project_id, asset_id, prepared_quantity, picked_quantity, returned_quantity) VALUES
    (1, 1, 4, 0, 0, 0), (2, 1, 11, 1, 1, 0);
INSERT INTO project_asset_operations VALUES (1, 1, 5);
INSERT INTO maintenance_job_assets VALUES (1, 6);
INSERT INTO asset_groups VALUES (1, 'Alpha kit', NULL, '#123456', 1), (2, 'Zulu kit', NULL, '#123456', 1), (3, 'Keep kit', NULL, '#123456', 1);
INSERT INTO asset_group_items VALUES (1, 3), (2, 3);
SQL);
$_SESSION = ['user_id' => $role === 'admin' ? 1 : 2, 'pw_fingerprint' => password_fingerprint('fixture-hash')];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/assets';
$checks = 0;
$assert = static function (bool $ok, string $name) use (&$checks): void {
    $checks++;
    if (!$ok) {
        throw new RuntimeException($name);
    }
};
$render = static function (string $file): string {
    ob_start();
    try {
        require APP_ROOT . '/' . $file;
        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
};
$pages = ['groups' => 'packages', 'items' => 'stock', 'types' => 'products'];
/** Stock is managed on the product page, so its bulk UI is rendered from types/view.php. */
$page = static function (string $kind): string {
    if ($kind !== 'items') {
        return 'modules/assets/' . $kind . '/index.php';
    }
    $GLOBALS['APP_ROUTE'] = ['ids' => [1]];
    $_GET['tab'] = 'assets';
    return 'modules/assets/types/view.php';
};

if ($role !== 'admin') {
    $assert(!is_admin() && can('assets.delete'), 'Crew role has asset permissions but is not an administrator');
    foreach ($pages as $kind => $label) {
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_POST = [];
        $html = $render($page($kind));
        $assert(!str_contains($html, 'Delete selected') && !str_contains($html, 'value="delete"'), $label . ' list hides bulk delete from non-admins');
        if ($kind !== 'items') {
            $assert(!str_contains($html, 'name="ids[]"') && !str_contains($html, 'id="bulk-form"'), $label . ' list hides bulk checkboxes from non-admins');
        } else {
            $assert(str_contains($html, 'value="archive"'), 'stock list keeps non-admin archive bulk action');
        }
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $_POST = ['bulk_action' => 'delete', 'ids' => ['1', '2', '3']];
        $status = 0;
        try {
            $render('modules/assets/' . $kind . '/index.php');
        } catch (HttpException $e) {
            $status = $e->status;
        }
        $assert($status === 403, $label . ' bulk delete POST is forbidden for non-admins');
    }
    $assert((int) DB::value('SELECT COUNT(*) FROM asset_groups') === 3, 'Non-admin POSTs deleted no packages');
    $assert((int) DB::value('SELECT COUNT(*) FROM asset_types') === 10, 'Non-admin POSTs deleted no products');
    $assert((int) DB::value('SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL') === 9, 'Non-admin POSTs deleted no stock');
    echo "$checks\n";
    exit(0);
}

$assert(is_admin(), 'Wildcard role is an administrator');
foreach ($pages as $kind => $label) {
    $html = $render($page($kind));
    $assert(str_contains($html, 'name="ids[]"') && str_contains($html, 'data-check-all'), $label . ' list shows bulk checkboxes to admins');
    $assert(str_contains($html, 'name="_csrf"'), $label . ' bulk form carries a CSRF token');
    $assert(str_contains($html, 'nonce="bulk-delete-test-nonce"'), $label . ' bulk script carries the CSP nonce');
    $assert(!preg_match('/\son(?:click|submit|change)=/i', $html), $label . ' list uses no inline event handlers');
    $assert($kind === 'items' ? str_contains($html, '<option value="delete">') : str_contains($html, 'Delete selected') && str_contains($html, 'data-confirm='), $label . ' list offers a confirmed bulk delete to admins');
}
$html = $render($page('items'));
$assert(str_contains($html, "bulk_action.value !== 'delete'"), 'stock delete is confirmed in JavaScript before submit');
$assert(str_contains($html, 'F-1-BC') && !str_contains($html, 'F-2-BC'), 'Product page lists live stock with barcodes and hides deleted stock');
$assert(str_contains($html, 'assets/items/new?type=1'), 'Product page offers Add stock for the product');
$html = $render('modules/assets/types/index.php');
$assert(str_contains($html, 'data-stock-toggle="1"') && str_contains($html, 'id="stock-1"') && str_contains($html, 'F-1'), 'Products list expands to show each product\'s stock');
$assert(!str_contains($html, 'F-2'), 'Products list stock rows omit deleted stock');
$_GET = ['q' => 'F-1-BC'];
$html = $render('modules/assets/types/index.php');
$assert(str_contains($html, 'Free product') && !str_contains($html, 'Packaged product'), 'Products search matches stock barcodes');
$assert(preg_match('/<tr class="stock-row[^"]*" id="stock-1"/', $html) && !preg_match('/<tr class="stock-row[^"]*d-none[^"]*" id="stock-1"/', $html), 'Stock matching the search is expanded');
$_GET = [];
$assert(!str_contains(file_get_contents(APP_ROOT . '/app/config/modules.php'), "'path' => 'items'"), 'Inventory menu has no separate Stock tab');

$expect = [
    2 => 'package', 3 => 'component', 4 => 'show order', 5 => 'show history',
    6 => 'scan/operation history', 7 => 'maintenance history', 8 => 'linked from another',
];
foreach ($expect as $typeId => $fragment) {
    $reason = assets_purge_product($typeId);
    $assert(is_string($reason) && str_contains($reason, $fragment), 'Product ' . $typeId . ' is skipped because it ' . $fragment . ' (' . var_export($reason, true) . ')');
}
$assert((int) DB::value('SELECT COUNT(*) FROM asset_types WHERE id BETWEEN 2 AND 8') === 7, 'Skipped products are kept');
$assert((int) DB::value('SELECT COUNT(*) FROM assets WHERE asset_type_id BETWEEN 2 AND 8') === 7, 'Skipped products keep their stock');
$reason = assets_delete_product(1);
$assert(is_string($reason) && str_contains($reason, 'still has 1 stock'), 'Single product delete refuses while live stock remains');
$reason = assets_delete_product(2);
$assert(is_string($reason) && str_contains($reason, 'still has 1 stock'), 'Single product delete reports live stock before history references');
DB::run("INSERT INTO asset_types (id, name, tag, tracking_mode, created_at) VALUES (12, 'Historic product', 'H', 'serial', '2026-01-01')");
DB::run("INSERT INTO assets (id, asset_type_id, tag, quantity, archived, deleted_at, created_at) VALUES (14, 12, 'H-1', 1, 0, '2026-01-02', '2026-01-01')");
DB::run('INSERT INTO project_assets (id, project_id, asset_id) VALUES (3, 1, 14)');
$reason = assets_delete_product(12);
$assert(is_string($reason) && str_contains($reason, 'cannot be deleted') && str_contains($reason, 'show history'), 'Single product delete explains kept history');
$assert((bool) DB::value('SELECT 1 FROM assets WHERE id = 14'), 'Deleted stock with show history is kept');
DB::run("INSERT INTO asset_types (id, name, tag, tracking_mode, created_at) VALUES (11, 'Emptied product', 'E', 'serial', '2026-01-01')");
DB::run("INSERT INTO assets (id, asset_type_id, tag, quantity, archived, deleted_at, created_at) VALUES (12, 11, 'E-1', 1, 0, '2026-01-02', '2026-01-01'), (13, 11, 'E-2', 1, 1, '2026-01-02', '2026-01-01')");
DB::run("INSERT INTO asset_barcodes VALUES (3, 12, 'E-1-BC')");
$assert(assets_delete_product(11) === null, 'Product whose stock was all deleted can now be deleted');
$assert(!DB::value('SELECT 1 FROM asset_types WHERE id = 11') && !DB::value('SELECT 1 FROM assets WHERE asset_type_id = 11'), 'Deleting an emptied product purges its deleted stock (barcodes cascade in MySQL)');
$assert(assets_purge_product(1) === null, 'Unused product with live and soft-deleted stock is purged');
$assert(!DB::value('SELECT 1 FROM asset_types WHERE id = 1') && !DB::value('SELECT 1 FROM assets WHERE asset_type_id = 1'), 'Purged product and all of its stock rows are hard-deleted');
$assert(assets_purge_product(10) === null, 'Product whose recipe uses components (type_id side) is purged');
$assert(assets_purge_product(9) === null, 'Product whose stock links to other stock is purged');
$assert(assets_purge_product(99) !== null, 'Missing product reports a reason');
$audit = DB::one("SELECT details FROM audit_log WHERE action = 'asset_type.delete' AND entity_id = 1");
$assert($audit && json_decode((string) $audit['details'], true) == ['name' => 'Free product', 'stock_deleted' => 2], 'Product purge is audited with the stock count');
$assert(assets_purge_product(8) === null, 'Formerly linked product can be purged once the linking stock is gone');

$assert(assets_change_stock_state(11, 'delete') === false, 'Stock still out on a show is not deleted');
$assert(assets_change_stock_state(10, 'delete') === true && DB::value('SELECT deleted_at FROM assets WHERE id = 10') !== null, 'Stock bulk delete soft-deletes');

$assert((int) DB::delete('asset_groups', ['id' => 1]) === 1, 'Package delete removes the package row');
echo "All $checks bulk delete checks passed (admin)\n";

$cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' crew';
exec($cmd . ' 2>&1', $out, $code);
if ($code !== 0) {
    fwrite(STDERR, implode("\n", $out) . "\n");
    exit(1);
}
echo 'All ' . trim((string) end($out)) . " bulk delete checks passed (non-admin)\n";
