<?php
/** Isolated financial policy regression: php tests/values-policy.php */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_ROOT', dirname(__DIR__));
function csp_nonce(): string
{
    return 'policy-test-nonce';
}
foreach (['DB', 'helpers', 'ProductionContact', 'Auth', 'Modules', 'View', 'Files', 'Domain'] as $lib) {
    require APP_ROOT . '/app/lib/' . $lib . '.php';
}
require APP_ROOT . '/modules/assets/_lib.php';
require APP_ROOT . '/modules/assets/types/_save.php';
require APP_ROOT . '/modules/assets/items/_save.php';

$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
DB::setPdo($pdo);
$pdo->exec(<<<'SQL'
CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, permissions TEXT, color TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY, role_id INTEGER, password_hash TEXT, is_active INTEGER, deleted_at TEXT,
    first_name TEXT, last_name TEXT, color TEXT, email TEXT);
CREATE TABLE manufacturers (id INTEGER PRIMARY KEY, name TEXT);
CREATE TABLE asset_categories (id INTEGER PRIMARY KEY, name TEXT, tag TEXT, parent_id INTEGER, sort_order INTEGER, color TEXT, icon TEXT, short_name TEXT);
CREATE TABLE asset_types (id INTEGER PRIMARY KEY, name TEXT, tag TEXT, tracking_mode TEXT, category_id INTEGER, manufacturer_id INTEGER,
    custom_fields TEXT, description TEXT, product_link TEXT, day_rate NUMERIC, week_rate NUMERIC, value NUMERIC, mass_kg NUMERIC, created_at TEXT);
CREATE TABLE assets (id INTEGER PRIMARY KEY, asset_type_id INTEGER, tag TEXT, serial TEXT, quantity INTEGER, archived INTEGER,
    deleted_at TEXT, storage_location_id INTEGER, day_rate NUMERIC, week_rate NUMERIC, value NUMERIC, mass_kg NUMERIC, custom_values TEXT,
    linked_asset_id INTEGER, notes TEXT, created_at TEXT);
CREATE TABLE locations (id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, archived INTEGER);
CREATE TABLE asset_barcodes (id INTEGER PRIMARY KEY, asset_id INTEGER, value TEXT);
CREATE TABLE project_orders (project_id INTEGER PRIMARY KEY, barcode TEXT);
CREATE TABLE projects (id INTEGER PRIMARY KEY, deleted_at TEXT, status_id INTEGER, start_at TEXT, end_at TEXT);
CREATE TABLE project_statuses (id INTEGER PRIMARY KEY, assets_released INTEGER, is_cancelled INTEGER);
CREATE TABLE project_assets (id INTEGER PRIMARY KEY, project_id INTEGER, asset_id INTEGER);
CREATE TABLE maintenance_jobs (id INTEGER PRIMARY KEY, status_id INTEGER, block_assets INTEGER, flag_assets INTEGER, deleted_at TEXT);
CREATE TABLE maintenance_job_assets (job_id INTEGER, asset_id INTEGER);
CREATE TABLE maintenance_statuses (id INTEGER PRIMARY KEY, is_closed INTEGER);
CREATE TABLE asset_groups (id INTEGER PRIMARY KEY, name TEXT, description TEXT, color TEXT, created_by INTEGER);
CREATE TABLE asset_group_items (group_id INTEGER, asset_id INTEGER);
CREATE TABLE asset_group_products (group_id INTEGER, asset_type_id INTEGER);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, details TEXT, ip TEXT, created_at TEXT);
INSERT INTO roles VALUES (1, 'Administrator', '["*"]', '#123456');
INSERT INTO users VALUES (1, 1, 'fixture-hash', 1, NULL, 'Test', 'Admin', '#123456', 'test@example.invalid');
INSERT INTO asset_types VALUES (1, 'Alpha', 'A', 'serial', NULL, NULL, NULL, NULL, NULL, 9876.54, 23456.78, 76543.21, 2, '2026-01-01'),
    (2, 'Zulu', 'Z', 'serial', NULL, NULL, NULL, NULL, NULL, 1, 2, 3, 4, '2026-01-01');
INSERT INTO assets VALUES (1, 1, 'A-0001', NULL, 1, 0, NULL, NULL, 4567.89, NULL, 65432.10, NULL, NULL, NULL, NULL, '2026-01-01'),
    (2, 2, 'Z-0001', NULL, 1, 0, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, '2026-01-01');
INSERT INTO asset_groups VALUES (1, 'Alpha kit', NULL, '#123456', 1), (2, 'Zulu kit', NULL, '#123456', 1);
INSERT INTO asset_group_items VALUES (1, 1), (2, 2);
INSERT INTO audit_log VALUES (1, 1, 'asset.update', 'asset', 1, '{"day_rate":9876.54,"nested":{"value":76543.21}}', '192.0.2.1', '2026-01-01'),
    (2, 1, 'asset.update', 'asset', 1, 'Historical cost 9876.54', '192.0.2.2', '2026-01-01'),
    (3, 1, 'project.payment_add', 'project', 1, '{"amount":9876.54}', '192.0.2.3', '2026-01-01');
SQL);
$_SESSION = ['user_id' => 1, 'pw_fingerprint' => password_fingerprint('fixture-hash')];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/assets/types';
$checks = 0;
$assert = static function (bool $ok, string $name) use (&$checks): void {
    $checks++;
    if (!$ok) {
        throw new RuntimeException($name);
    }
};
$enable = static function (bool $on) use ($pdo): void {
    $pdo->prepare('INSERT OR REPLACE INTO settings (`key`, `value`) VALUES (?, ?)')->execute(['business.values_enabled', $on ? '1' : '0']);
    setting('__flush__');
};
$render = static function (string $file, array $variables = []): string {
    extract($variables);
    ob_start();
    try {
        require APP_ROOT . '/' . $file;
        return (string) ob_get_contents();
    } finally {
        ob_end_clean();
    }
};

$assert(values_enabled(), 'Missing setting defaults to enabled');
$assert(can('projects.finance'), 'Wildcard user can access finance by default');
$type = DB::one('SELECT * FROM asset_types WHERE id=1');
$asset = DB::one('SELECT * FROM assets WHERE id=1');
$enable(false);
$assert(!values_enabled(), 'Disabled setting is respected');
$assert(!can('projects.finance') && !can('reports.finance'), 'Disable overrides wildcard finance grants');
$assert(can('assets.edit') && can('admin.settings'), 'Nonfinancial permissions remain available');
$assert(form_money('value', 'Value', '76543.21') === '', 'Global financial input defense emits nothing');
$assert(hire_price(10, 50, 8) === 60.0, 'Internal historical pricing remains stable when disabled');

$_POST = ['name' => 'Alpha updated', 'tag' => 'A', 'tracking_mode' => 'serial', 'day_rate' => '-999', 'week_rate' => '777', 'value' => '888', 'mass_kg' => '3'];
[$data, $errors] = asset_type_form_data($type);
$assert(!$errors, 'Forged financial fields do not cause validation failures');
foreach (['day_rate', 'week_rate', 'value'] as $key) {
    $assert($data[$key] === $type[$key], 'Existing product ' . $key . ' is preserved');
}
$assert($data['mass_kg'] === 3.0, 'Nonfinancial product fields still update');
[$new] = asset_type_form_data();
$assert($new['day_rate'] === 0.0 && $new['week_rate'] === 0.0 && $new['value'] === 0.0, 'New product financial defaults are zero');

$_POST = ['asset_type_id' => '1', 'tag' => 'A-0001', 'day_rate' => '-999', 'week_rate' => '777', 'value' => '888', 'mass_kg' => '3'];
[$data, $errors] = asset_form_data($asset);
$assert(!$errors, 'Existing stock accepts ordinary changes with forged financial input ignored');
foreach (['day_rate', 'week_rate', 'value'] as $key) {
    $assert($data[$key] === $asset[$key], 'Existing stock ' . $key . ' is preserved, including null');
}
$_POST['tag'] = 'NEW-0001';
[$new, $errors] = asset_form_data();
$assert(!$errors && $new['day_rate'] === null && $new['week_rate'] === null && $new['value'] === null, 'New stock financial defaults remain null');
$_POST = [];
foreach (['types' => ['type' => $type], 'items' => ['type' => $type, 'asset' => $asset]] as $kind => $variables) {
    $html = $render('modules/assets/' . $kind . '/_form.php', $variables);
    $assert(!preg_match('/name="(?:day_rate|week_rate|value)"/', $html), $kind . ' form omits monetary controls');
    $assert(!str_contains($html, '9876') && !str_contains($html, '76543'), $kind . ' form omits stored values and default hints');
    $assert(str_contains($html, 'name="mass_kg"'), $kind . ' form keeps mass');
}

foreach (['types' => ['Alpha', 'Zulu'], 'items' => ['A-0001', 'Z-0001'], 'groups' => ['Alpha kit', 'Zulu kit']] as $kind => [$first, $second]) {
    foreach (['value', 'day_rate'] as $sort) {
        $_GET = ['sort' => $sort, 'dir' => 'asc'];
        $html = $render('modules/assets/' . $kind . '/index.php');
        $assert(!str_contains($html, 'Day rate') && !str_contains($html, 'Total value'), $kind . ' list omits monetary headings');
        $assert(!str_contains($html, '9,876.54') && !str_contains($html, '65,432.10'), $kind . ' list omits monetary values');
        $assert(strpos($html, $first) < strpos($html, $second), $kind . ' ignores financial sort requests');
    }
}
$_GET = [];
$html = $render('modules/admin/settings/index.php');
$assert(str_contains($html, 'name="business_values_enabled"'), 'Business settings always expose the financial toggle');
$assert(!str_contains($html, 'name="business_currency"') && !str_contains($html, 'name="business_currency_symbol"'), 'Business settings hide currency controls when disabled');
$assert(str_contains($html, 'name="business_name"'), 'Business settings keep nonfinancial controls when disabled');
$assert(substr_count($html, '<div') === substr_count($html, '</div>'), 'Business settings keep balanced layout containers when currency controls are omitted');
$html = $render('modules/assets/index.php');
$assert(!str_contains($html, 'Total value') && !str_contains($html, 'Value by category') && !str_contains($html, 'Replacement value'), 'Overview omits all financial cards and chart payloads');
$assert(substr_count($html, '<div') === substr_count($html, '</div>'), 'Overview keeps balanced layout containers when financial chart is omitted');
$html = $render('modules/admin/audit/index.php');
$assert(!str_contains($html, '9876.54') && !str_contains($html, '76543.21') && !str_contains($html, '<summary'), 'Audit hides both structured and free-text details and summaries');
$assert(!str_contains($html, 'project.payment_add') && !str_contains($html, '192.0.2.3'), 'Audit omits financial-only events and filter options');
$_GET = ['action' => 'project.payment_add'];
$html = $render('modules/admin/audit/index.php');
$assert(str_contains($html, 'No audit events'), 'Direct financial-only audit filters cannot bypass the policy');
$_GET = ['q' => '9876.54'];
$html = $render('modules/admin/audit/index.php');
$assert(str_contains($html, 'No audit events'), 'Audit search cannot infer hidden financial details');
$assert(DB::value('SELECT details FROM audit_log WHERE id=1') === '{"day_rate":9876.54,"nested":{"value":76543.21}}', 'Audit history is not modified');

$enable(true);
$_GET = [];
$html = $render('modules/admin/audit/index.php');
$assert(str_contains($html, 'project.payment_add') && str_contains($html, '9876.54'), 'Re-enabling restores original audit events and details');
$html = $render('modules/admin/settings/index.php');
$assert(str_contains($html, 'name="business_currency"') && str_contains($html, 'name="business_currency_symbol"'), 'Re-enabling restores currency controls');
$assert(can('projects.finance'), 'Re-enabling restores wildcard finance access');
$html = $render('modules/assets/types/_form.php', ['type' => $type]);
$assert(str_contains($html, 'name="day_rate"') && str_contains($html, '9876.54'), 'Re-enabling restores original product prices');
$_POST = ['name' => 'Alpha', 'tag' => 'A', 'tracking_mode' => 'serial', 'day_rate' => '11', 'week_rate' => '22', 'value' => '33'];
[$data, $errors] = asset_type_form_data($type);
$assert(!$errors && $data['day_rate'] === 11.0 && $data['week_rate'] === 22.0 && $data['value'] === 33.0, 'Enabled product saves retain existing financial behavior');
echo "All $checks financial policy checks passed\n";
