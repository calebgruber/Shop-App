<?php
/** Isolated FK-on regression: php tests/admin-product-reset.php */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('APP_ROOT', dirname(__DIR__));
define('APP_INSTALLED', false);
function csp_nonce(): string { return 'product-reset-test'; }
foreach (['DB', 'helpers', 'ProductionContact', 'Auth', 'Modules', 'View', 'Files', 'Domain', 'Router'] as $lib) {
    require APP_ROOT . '/app/lib/' . $lib . '.php';
}
require APP_ROOT . '/modules/admin/_lib.php';
require APP_ROOT . '/modules/projects/_lib.php';
require APP_ROOT . '/modules/projects/shows/_order.php';

final class ResetTestPdo extends PDO
{
    public array $queries = [];
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $this->queries[] = $query;
        if (str_starts_with($query, 'SET TRANSACTION ISOLATION LEVEL')) {
            $query = 'SELECT 1';
        }
        $query = str_replace('ON DUPLICATE KEY UPDATE `value` = `value`', 'ON CONFLICT(`key`) DO NOTHING', $query);
        $query = preg_replace('/\s+FOR UPDATE\b/', '', $query);
        return parent::prepare((string) $query, $options);
    }
    public function exec(string $statement): int|false
    {
        if (str_starts_with($statement, 'SET TRANSACTION ISOLATION LEVEL')) {
            return 0;
        }
        return parent::exec($statement);
    }
}

$mysql = ($argv[1] ?? '') === '--mysql';
$options = [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
];
if ($mysql) {
    $dsn = getenv('SHOP_PRODUCT_RESET_TEST_DSN');
    if (!$dsn || !str_starts_with($dsn, 'mysql:') || stripos($dsn, 'dbname=') !== false) {
        throw new RuntimeException('Supply a disposable MySQL server DSN without dbname in SHOP_PRODUCT_RESET_TEST_DSN.');
    }
    $pdo = new PDO($dsn, getenv('SHOP_PRODUCT_RESET_TEST_USER') ?: 'root',
        getenv('SHOP_PRODUCT_RESET_TEST_PASSWORD') ?: '', $options + [PDO::ATTR_EMULATE_PREPARES=>false]);
    $database = 'shop_product_reset_test_' . bin2hex(random_bytes(6));
    $pdo->exec("CREATE DATABASE `$database` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    register_shutdown_function(static function () use ($pdo, $database): void {
        $pdo->exec("DROP DATABASE `$database`");
    });
    $pdo->exec("USE `$database`");
} else {
    $pdo = new ResetTestPdo('sqlite::memory:', null, null, $options);
    $pdo->exec('PRAGMA foreign_keys=ON');
}
DB::setPdo($pdo);
// Translate only DDL syntax: retain every real table, column, UNIQUE and FK edge.
$schema = (string) file_get_contents(APP_ROOT . '/database/schema.sql');
foreach (DB::splitSql($schema) as $statement) {
    if ($mysql) { $pdo->exec($statement); continue; }
    if (!str_starts_with($statement, 'CREATE TABLE')) { continue; }
    $statement = preg_replace("/\bENUM\([^)]*\)/i", 'TEXT', $statement);
    $statement = preg_replace("/\s+COMMENT\s+'(?:[^']|'')*'/i", '', (string) $statement);
    $statement = preg_replace('/\b(?:INT|BIGINT)\b/i', 'INTEGER', (string) $statement);
    $statement = preg_replace('/\s+(?:UNSIGNED|AUTO_INCREMENT)\b/i', '', (string) $statement);
    $statement = preg_replace('/\s+ON UPDATE CURRENT_TIMESTAMP/i', '', (string) $statement);
    $statement = preg_replace('/\s+CHARACTER SET \w+ COLLATE \w+/i', '', (string) $statement);
    $statement = preg_replace('/^\s*KEY\s+\w+\s*\([^\n]*\),?\s*$/m', '', (string) $statement);
    $statement = preg_replace('/UNIQUE KEY\s+\w+\s*\(/i', 'UNIQUE (', (string) $statement);
    $statement = preg_replace('/\)\s*ENGINE=.*$/s', ')', (string) $statement);
    $statement = preg_replace('/,\s*\)$/s', "\n)", (string) $statement);
    $pdo->exec((string) $statement);
}

DB::insert('roles', ['id'=>1, 'name'=>'Admin', 'permissions'=>'["*"]']);
DB::insert('roles', ['id'=>2, 'name'=>'Settings manager', 'permissions'=>'["admin.access","admin.settings"]']);
foreach ([1, 2] as $id) {
    DB::insert('users', ['id'=>$id, 'role_id'=>$id, 'email'=>"reset$id@example.invalid",
        'first_name'=>'Fixture', 'last_name'=>(string) $id, 'password_hash'=>'fixture-hash']);
}
DB::insert('settings', ['key'=>'business.name', 'value'=>'Keep business']);
DB::insert('settings', ['key'=>'assets.identifier_lock', 'value'=>'1']);
DB::insert('locations', ['id'=>1, 'name'=>'Keep location']);
DB::insert('manufacturers', ['id'=>1, 'name'=>'Keep manufacturer']);
DB::insert('asset_categories', ['id'=>1, 'name'=>'Parent']);
DB::insert('asset_categories', ['id'=>2, 'name'=>'Child', 'parent_id'=>1]);
DB::insert('project_types', ['id'=>1, 'name'=>'Fixture show', 'uses_assets'=>1]);
DB::insert('project_statuses', ['id'=>1, 'name'=>'Keep status']);
foreach ([1, 2, 3] as $id) {
    DB::insert('projects', ['id'=>$id, 'name'=>"Keep show $id", 'type_id'=>1, 'status_id'=>1,
        'deleted_at'=>$id === 2 ? '2026-01-02' : null]);
    DB::insert('project_orders', ['project_id'=>$id, 'version'=>$id === 3 ? 0 : $id,
        'barcode'=>"SHOW-$id", 'created_at'=>$id === 3 ? null : '2026-01-01']);
    DB::insert('asset_types', ['id'=>$id, 'name'=>"Erase product $id", 'category_id'=>$id === 3 ? null : $id,
        'tracking_mode'=>['serial','bulk','untracked'][$id - 1]]);
    DB::insert('assets', ['id'=>$id, 'asset_type_id'=>$id, 'tag'=>"ERASE-$id", 'quantity'=>5,
        'archived'=>$id === 2 ? 1 : 0, 'deleted_at'=>$id === 3 ? '2026-01-02' : null]);
}
DB::update('assets', ['linked_asset_id'=>2], ['id'=>1]);
DB::update('assets', ['linked_asset_id'=>1], ['id'=>2]);
DB::insert('asset_barcodes', ['asset_id'=>1, 'value'=>'ERASE-BARCODE']);
DB::insert('asset_barcodes', ['location_id'=>1, 'value'=>'KEEP-LOCATION']);
DB::insert('asset_groups', ['id'=>1, 'name'=>'Keep empty package']);
DB::insert('asset_group_items', ['group_id'=>1, 'asset_id'=>1]);
DB::insert('asset_group_products', ['group_id'=>1, 'asset_type_id'=>2]);
DB::insert('asset_type_components', ['type_id'=>1, 'component_type_id'=>2]);
DB::insert('maintenance_jobs', ['id'=>1, 'title'=>'Keep maintenance job']);
DB::insert('maintenance_job_assets', ['job_id'=>1, 'asset_id'=>3]);
DB::insert('maintenance_messages', ['job_id'=>1, 'body'=>'Keep maintenance message']);
foreach ([1, 2] as $id) {
    DB::insert('project_order_lines', ['project_id'=>$id, 'asset_type_id'=>$id, 'required_quantity'=>5, 'rental_price'=>123]);
    DB::insert('project_assets', ['project_id'=>$id, 'asset_id'=>$id, 'quantity'=>5,
        'prepared_quantity'=>5, 'picked_quantity'=>4, 'dispatched_quantity'=>3, 'returned_quantity'=>2, 'qc_quantity'=>1]);
    DB::insert('project_order_revisions', ['id'=>$id, 'project_id'=>$id, 'revision_number'=>1,
        'snapshot_json'=>'{"lines":[{"asset_type_id":'.$id.',"name":"Erase product","total":615}]}']);
    DB::update('project_orders', ['latest_revision_id'=>$id, 'initial_revision_id'=>$id], ['project_id'=>$id]);
    DB::insert('project_asset_operations', ['id'=>$id, 'project_id'=>$id, 'asset_id'=>$id,
        'operation'=>'pick', 'quantity'=>1, 'request_key'=>"old-scan-$id",
        'receipt_json'=>'{"asset_id":'.$id.',"total":615}']);
    DB::insert('project_operation_sessions', ['id'=>$id, 'project_id'=>$id, 'operation'=>'pick',
        'request_key'=>"old-session-$id", 'receipt_json'=>'{"lines":[{"asset_id":'.$id.',"name":"Erase product"}]}']);
    DB::insert('project_operation_session_scans', ['session_id'=>$id, 'operation_id'=>$id]);
}
DB::insert('project_operation_workflows', ['project_id'=>1, 'steps_json'=>'["pick","return","qc"]']);
DB::insert('project_dates', ['project_id'=>1, 'label'=>'Keep date', 'start_at'=>'2026-01-01', 'end_at'=>'2026-01-02']);
DB::insert('project_notes', ['project_id'=>1, 'title'=>'Keep show note', 'body'=>'Keep show note']);
DB::insert('project_payments', ['project_id'=>1, 'type'=>'received', 'description'=>'Keep payment', 'amount'=>20, 'paid_on'=>'2026-01-01']);
DB::insert('custom_reports', ['name'=>'Keep report', 'created_by'=>1, 'definition_json'=>'{"filters":[]}']);
DB::insert('document_templates', ['name'=>'Keep template', 'kind'=>'order', 'definition_json'=>'{"blocks":[]}']);
DB::insert('files', ['entity_type'=>'asset', 'entity_id'=>1, 'original_name'=>'Keep file',
    'stored_name'=>'fixture', 'mime'=>'text/plain', 'size'=>1]);
DB::insert('audit_log', ['action'=>'fixture.keep', 'details'=>'{"product_name":"Historical audit retained"}']);

$mode = $argv[1] ?? '';
$manager = str_contains($mode, 'manager');
$_SESSION = ['user_id'=>$manager ? 2 : 1, 'pw_fingerprint'=>password_fingerprint('fixture-hash'),
    '_csrf'=>'fixture-csrf', 'assets_csv_upload'=>['fixture'], 'assets_csv_preview'=>['fixture'],
    'projects_order_import_upload_1'=>['fixture'], 'projects_order_import_preview_1'=>['draft_version'=>1],
    'unrelated_session'=>'keep'];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/admin/settings';
$checks = 0;
$assert = static function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) { throw new RuntimeException('FAIL ' . $label); }
    $checks++;
};
$render = static function (): string {
    ob_start();
    try { require APP_ROOT . '/modules/admin/settings/index.php'; return (string) ob_get_contents(); }
    finally { ob_end_clean(); }
};

if (str_starts_with($mode, 'handler-')) {
    $_GET = ['tab'=>'danger'];
    $_SERVER['REQUEST_METHOD'] = $mode === 'handler-get' ? 'GET' : 'POST';
    $_POST = ['section'=>'reset_products', '_csrf'=>'fixture-csrf',
        'confirm_reset'=>'DELETE ALL PRODUCTS', 'acknowledge_reset'=>'1'];
    if ($mode === 'handler-manager') { $_GET = []; }
    if ($mode === 'handler-csrf') { $_POST['_csrf'] = 'wrong'; }
    if ($mode === 'handler-csrf-array') { $_POST['_csrf'] = ['wrong']; }
    if ($mode === 'handler-missing-csrf') { unset($_POST['_csrf']); }
    if ($mode === 'handler-typed') { $_POST['confirm_reset'] = ' DELETE ALL PRODUCTS'; }
    if ($mode === 'handler-typed-array') { $_POST['confirm_reset'] = ['DELETE ALL PRODUCTS']; }
    if ($mode === 'handler-ack') { $_POST['acknowledge_reset'] = 'yes'; }
    if ($mode === 'handler-ack-array') { $_POST['acknowledge_reset'] = ['1']; }
    $status = 303;
    register_shutdown_function(static function () use (&$status): void {
        echo json_encode(['status'=>$status, 'products'=>(int) DB::value('SELECT COUNT(*) FROM asset_types'),
            'audit'=>(int) DB::value("SELECT COUNT(*) FROM audit_log WHERE action='inventory.reset'"),
            'flash'=>$_SESSION['_flash'] ?? [], 'session'=>isset($_SESSION['assets_csv_preview'])]);
    });
    try { $render(); $status = 200; }
    catch (HttpException $e) { $status = $e->status; }
    exit;
}
if ($mode === 'manager-helper') {
    $assert(can('admin.settings') && !is_admin(), 'settings permission is not administrator access');
    try { admin_reset_products(); $assert(false, 'helper must reject settings manager'); }
    catch (DomainException) { $assert(true, 'direct helper denies manager'); }
    $assert((int) DB::value('SELECT COUNT(*) FROM asset_types') === 3, 'unauthorized helper preserves inventory');
    echo "$checks manager assertions passed\n";
    exit;
}
if ($mode === 'manager-ui') {
    $_GET = ['tab'=>'business'];
    $html = $render();
    $assert(!str_contains($html, 'Danger zone') && !str_contains($html, 'name="confirm_reset"'), 'settings manager cannot see reset form or tab');
    $_GET = ['tab'=>'danger'];
    try { $render(); $assert(false, 'manager cannot open danger tab'); }
    catch (HttpException $e) { $assert($e->status === 403, 'manager danger GET forbidden'); }
    echo "$checks manager UI assertions passed\n";
    exit;
}

$fkQuery = $mysql ? 'SELECT @@FOREIGN_KEY_CHECKS' : 'PRAGMA foreign_keys';
$assert((int) DB::value($fkQuery) === 1, 'fixture uses FK enforcement');
$assert(Router::resolve('/admin/settings')['file'] === APP_ROOT . '/modules/admin/settings/index.php', 'settings route resolves');
$_GET = ['tab'=>'danger'];
$html = $render();
$assert(str_contains($html, 'name="confirm_reset"') && str_contains($html, 'name="acknowledge_reset"')
    && str_contains($html, 'name="_csrf"'), 'danger zone renders complete POST form');
$assert(str_contains($html, 'all revision snapshots') && str_contains($html, 'audit history'), 'warning explains erased and retained history');
$assert((int) DB::value('SELECT COUNT(*) FROM asset_types') === 3, 'GET cannot erase products');

$before = [];
foreach (['projects','project_orders','assets','asset_types','project_order_revisions','project_operation_sessions','audit_log'] as $table) {
    $before[$table] = DB::all("SELECT * FROM $table");
}
$unchanged = static function (string $label) use ($before, $assert): void {
    foreach ($before as $table=>$rows) {
        $assert(DB::all("SELECT * FROM $table") === $rows, "$label restores $table");
    }
    $assert(isset($_SESSION['assets_csv_preview']), "$label preserves import previews");
};
$pdo->exec($mysql
    ? "CREATE TRIGGER fail_reset BEFORE DELETE ON asset_types FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture delete failure'"
    : "CREATE TRIGGER fail_reset BEFORE DELETE ON asset_types BEGIN SELECT RAISE(ABORT, 'fixture delete failure'); END");
try { admin_reset_products(); $assert(false, 'delete failure must propagate'); }
catch (PDOException) { $unchanged('late delete failure'); }
$pdo->exec('DROP TRIGGER fail_reset');
$pdo->exec($mysql
    ? "CREATE TRIGGER fail_audit BEFORE INSERT ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='fixture audit failure'"
    : "CREATE TRIGGER fail_audit BEFORE INSERT ON audit_log BEGIN SELECT RAISE(ABORT, 'fixture audit failure'); END");
try { admin_reset_products(); $assert(false, 'audit failure must propagate'); }
catch (PDOException) { $unchanged('audit failure'); }
$pdo->exec('DROP TRIGGER fail_audit');
$pdo->exec('ALTER TABLE project_operation_session_scans RENAME TO missing_migration_scans');
try { admin_reset_products(); $assert(false, 'missing migration must fail'); }
catch (PDOException) { $unchanged('missing migration'); }
$pdo->exec('ALTER TABLE missing_migration_scans RENAME TO project_operation_session_scans');
$pdo->exec($mysql ? 'SET FOREIGN_KEY_CHECKS=0' : 'PRAGMA foreign_keys=OFF');
try { admin_reset_products(); $assert(false, 'disabled FK must fail'); }
catch (RuntimeException) { $unchanged('disabled constraints'); }
$pdo->exec($mysql ? 'SET FOREIGN_KEY_CHECKS=1' : 'PRAGMA foreign_keys=ON');

$keep = [];
foreach (['projects','users','roles','settings','asset_categories','manufacturers','locations','asset_groups',
    'maintenance_jobs','maintenance_messages','project_notes','project_dates','project_payments',
    'project_operation_workflows','custom_reports','document_templates','files'] as $table) {
    $keep[$table] = DB::all("SELECT * FROM $table");
}
if (!$mysql) { $pdo->queries = []; }
$counts = admin_reset_products();
$assert($counts['asset_types'] === 3 && $counts['assets'] === 3 && $counts['asset_barcodes'] === 1
    && $counts['orders_reset'] === 3, 'counts include all categories, uncategorized and soft-deleted stock');
foreach (['asset_types','assets','asset_type_components','asset_group_items','asset_group_products','maintenance_job_assets',
    'project_assets','project_order_lines','project_order_revisions','project_asset_operations',
    'project_operation_sessions','project_operation_session_scans'] as $table) {
    $assert((int) DB::value("SELECT COUNT(*) FROM $table") === 0, "cleared $table");
}
foreach ($keep as $table=>$rows) {
    $assert(DB::all("SELECT * FROM $table") === $rows, "retained $table");
}
$assert(DB::pairs('SELECT value, location_id FROM asset_barcodes') === ['KEEP-LOCATION'=>1], 'location-only barcodes survive');
$assert((int) DB::value("SELECT COUNT(*) FROM audit_log WHERE action='fixture.keep'") === 1, 'previous audit survives');
$audit = json_decode((string) DB::value("SELECT details FROM audit_log WHERE action='inventory.reset'"), true, 32, JSON_THROW_ON_ERROR);
$assert($audit['deleted'] === $counts, 'success audit counts committed atomically');
foreach (DB::all('SELECT * FROM project_orders ORDER BY project_id') as $index=>$header) {
    $old = $before['project_orders'][$index];
    $assert((int) $header['version'] === (int) $old['version'] + 1
        && $header['barcode'] === $old['barcode'] && $header['created_at'] === null
        && $header['latest_revision_id'] === null && $header['initial_revision_id'] === null,
        'empty order retains barcode and invalidates drafts including never-created orders');
}
foreach (['assets_csv_upload', 'assets_csv_preview', 'projects_order_import_upload_1', 'projects_order_import_preview_1'] as $key) {
    $assert(!isset($_SESSION[$key]), "$key cleared");
}
$assert($_SESSION['unrelated_session'] === 'keep', 'unrelated session state retained');
if (!$mysql) {
    $locks = array_values(array_filter($pdo->queries, fn ($sql) => str_contains($sql, 'FOR UPDATE')));
    $assert(array_slice($locks, 0, 4) === [
        'SELECT id FROM projects ORDER BY id FOR UPDATE',
        'SELECT project_id FROM project_orders ORDER BY project_id FOR UPDATE',
        'SELECT id FROM asset_types ORDER BY id FOR UPDATE',
        'SELECT id FROM assets ORDER BY id FOR UPDATE',
    ], 'locks are acquired in the existing project/order/asset order');
    $assert(DB::all('PRAGMA foreign_key_check') === [], 'constraints remain consistent');
}
$assert((int) DB::value($fkQuery) === 1, 'constraints remain enabled');
$again = admin_reset_products();
$assert($again['asset_types'] === 0 && $again['assets'] === 0 && $again['project_operation_sessions'] === 0, 'repeated reset safely clears empty inventory');
foreach ([1, 3] as $pid) {
    $header = projects_order_header($pid);
    try {
        projects_order_save_lines($pid, 'order_save', $pid === 1 ? 1 : 0, '[]');
        $assert(false, 'stale draft version must fail');
    } catch (RuntimeException $e) { $assert($e->getCode() === 409, 'stale editors/imports rejected'); }
    $created = projects_order_save_lines($pid, 'order_create', $header['version'], '[]');
    $assert($created['created'] && $created['revision_number'] === 1, 'fresh initial order works after monotonic reset');
}

foreach ([
    'handler-manager'=>[403,3], 'handler-csrf'=>[419,3], 'handler-csrf-array'=>[419,3],
    'handler-missing-csrf'=>[419,3], 'handler-typed'=>[303,3], 'handler-typed-array'=>[303,3],
    'handler-ack'=>[303,3], 'handler-ack-array'=>[303,3], 'handler-get'=>[200,3], 'handler-success'=>[303,0],
] as $scenario=>[$status,$products]) {
    $output = [];
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($scenario), $output, $exit);
    $result = json_decode(implode("\n", $output), true, 32, JSON_THROW_ON_ERROR);
    $assert($exit === 0 && $result['status'] === $status && $result['products'] === $products, "$scenario enforced by actual handler");
    $assert($result['audit'] === ($products === 0 ? 1 : 0), "$scenario audit matches outcome");
}
$output = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' manager-helper', $output, $exit);
$assert($exit === 0 && str_contains(implode('', $output), '3 manager assertions passed'), 'direct helper denies settings-only role');
$output = [];
exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' manager-ui', $output, $exit);
$assert($exit === 0 && str_contains(implode('', $output), '2 manager UI assertions passed'), 'settings-only role cannot discover or open reset UI');
echo "$checks product reset assertions passed (" . ($mysql ? 'MySQL disposable database' : 'SQLite in-memory') . ")\n";
