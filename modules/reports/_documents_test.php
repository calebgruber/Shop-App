<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('APP_ROOT', dirname(__DIR__, 2));
require APP_ROOT . '/app/lib/DB.php';
require APP_ROOT . '/app/lib/helpers.php';
require APP_ROOT . '/app/lib/Auth.php';
require APP_ROOT . '/app/lib/Domain.php';
require APP_ROOT . '/app/lib/View.php';
require APP_ROOT . '/modules/reports/_documents.php';
function csp_nonce(): string
{
    return 'document-test-nonce';
}
$fail = 0;
$checks = 0;
function doc_check(string $name, bool $ok): void
{
    global $fail, $checks;
    $checks++;
    $fail += $ok ? 0 : 1;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
DB::setPdo($pdo);
$pdo->exec("CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE roles(id INTEGER PRIMARY KEY,name TEXT,permissions TEXT,color TEXT);
CREATE TABLE users(id INTEGER PRIMARY KEY,role_id INTEGER,is_active INTEGER,deleted_at TEXT,password_hash TEXT);
INSERT INTO roles VALUES(1,'Tester','[\"*\"]','#066fd1');
INSERT INTO users VALUES(1,1,1,NULL,'fixture');
CREATE TABLE projects(id INTEGER PRIMARY KEY,name TEXT,client_id INTEGER,start_at TEXT,end_at TEXT,deleted_at TEXT);
CREATE TABLE clients(id INTEGER PRIMARY KEY,name TEXT);
INSERT INTO projects VALUES(1,'Live show',1,'2026-01-01','2026-01-03',NULL);
INSERT INTO clients VALUES(1,'Example client');
CREATE TABLE asset_categories(id INTEGER PRIMARY KEY,name TEXT,parent_id INTEGER);
INSERT INTO asset_categories VALUES(1,'Lighting',NULL),(2,'Fixtures',1),(3,'LED',2);
CREATE TABLE asset_types(id INTEGER PRIMARY KEY,name TEXT,category_id INTEGER,day_rate REAL,week_rate REAL);
INSERT INTO asset_types VALUES(1,'Wash light',3,10,40);
CREATE TABLE assets(id INTEGER PRIMARY KEY,asset_type_id INTEGER,day_rate REAL,week_rate REAL,tag TEXT,linked_asset_id INTEGER);
INSERT INTO assets VALUES(1,1,NULL,NULL,'TEST-1',NULL);
CREATE TABLE asset_type_components(type_id INTEGER,component_type_id INTEGER,quantity INTEGER);
CREATE TABLE project_assets(project_id INTEGER,asset_id INTEGER,quantity INTEGER,custom_price REAL,discount_pct REAL);
INSERT INTO project_assets VALUES(1,1,2,NULL,0);
CREATE TABLE project_order_lines(project_id INTEGER,asset_type_id INTEGER,required_quantity INTEGER,spare_quantity INTEGER,rental_price REAL);
CREATE TABLE project_orders(project_id INTEGER PRIMARY KEY,version INTEGER,barcode TEXT);
INSERT INTO project_orders VALUES(1,0,'SHOW-1');
CREATE TABLE project_order_revisions(id INTEGER PRIMARY KEY,project_id INTEGER,revision_number INTEGER,snapshot_json TEXT);
CREATE TABLE project_asset_operations(id INTEGER PRIMARY KEY,project_id INTEGER,asset_id INTEGER,operation TEXT,quantity INTEGER,receipt_json TEXT,created_at TEXT);
CREATE TABLE document_templates(id INTEGER PRIMARY KEY,name TEXT,kind TEXT,definition_json TEXT,version INTEGER);");
$_SESSION = ['user_id' => 1, 'pw_fingerprint' => password_fingerprint('fixture')];
if (in_array('--editor-html', $argv, true)) {
    $_SERVER['REQUEST_METHOD'] = 'GET';
    echo '<!doctype html><html><head><meta charset="utf-8"></head><body>';
    require __DIR__ . '/templates/edit.php';
    echo '</body></html>';
    exit;
}
if (in_array('--restricted', $argv, true)) {
    DB::update('roles', ['permissions' => json_encode(['reports.view', 'projects.view', 'projects.assets'])], ['id' => 1]);
    $restricted = document_data(1, 'pull-sheet');
    doc_check('operational user cost redaction', $restricted['rows'][0]['unit_cost'] === null);
    try {
        document_data(1, 'invoice');
        doc_check('financial document denied without finance', false);
    } catch (HttpException $ex) {
        doc_check('financial document denied without finance', $ex->status === 403);
    }
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['action' => 'delete', 'id' => 1, '_csrf' => 'valid'];
    $_SESSION['_csrf'] = 'valid';
    try {
        require __DIR__ . '/templates/index.php';
        doc_check('template mutation denied without permission', false);
    } catch (HttpException $ex) {
        doc_check('template mutation denied without permission', $ex->status === 403);
    }
    exit($fail ? 1 : 0);
}
if (in_array('--csrf', $argv, true)) {
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = ['action' => 'delete', 'id' => 1, '_csrf' => 'invalid'];
    $_SESSION['_csrf'] = 'valid';
    foreach (['templates/index.php', 'templates/edit.php', 'documents/index.php'] as $file) {
        try {
            require __DIR__ . '/' . $file;
            doc_check('reject invalid CSRF ' . $file, false);
        } catch (HttpException $ex) {
            doc_check('reject invalid CSRF ' . $file, $ex->status === 419);
        }
    }
    exit($fail ? 1 : 0);
}
foreach (document_kinds() as $kind => $label) {
    doc_check('built-in ' . $kind, document_definition(document_defaults($kind)) === document_defaults($kind));
    doc_check('runtime template ' . $kind, document_template('builtin:' . $kind)['name'] === $label);
}
$invalid = document_defaults('pull-sheet');
$invalid['styles']['font'] = 'sans-serif; background:url(javascript:x)';
try {
    document_definition($invalid);
    doc_check('reject executable style', false);
} catch (InvalidArgumentException) {
    doc_check('reject executable style', true);
}
$invalid = document_defaults('pull-sheet');
$invalid['blocks'] = [['type' => 'text', 'text' => 'No equipment']];
try {
    document_definition($invalid);
    doc_check('require grouped equipment', false);
} catch (InvalidArgumentException) {
    doc_check('require grouped equipment', true);
}
$categories = [1 => ['name' => 'Root', 'parent_id' => null], 2 => ['name' => 'Child', 'parent_id' => 1], 3 => ['name' => 'Leaf', 'parent_id' => 2]];
doc_check('full hyphen hierarchy', document_categories($categories, 3) === 'Root - Child - Leaf');
$categories[1]['parent_id'] = 3;
doc_check('category cycle terminates', document_categories($categories, 3) === 'Root - Child - Leaf');
$rows = [['asset_type_id' => 1, 'name' => 'Item', 'category_id' => 3, 'quantity' => 4, 'unit_cost' => 25, 'components' => [['name' => 'Cable', 'quantity' => 2]], 'linked_accessories' => [['name' => 'Case', 'tag' => 'CASE-1']]], ['asset_type_id' => 1, 'name' => 'Item', 'category_id' => 3, 'quantity' => 2, 'unit_cost' => 25]];
doc_check('quantities aggregate', document_rows($rows, $categories, true)[0]['quantity'] === 6);
doc_check('finance redaction', document_rows($rows, $categories, false)[0]['unit_cost'] === null);
doc_check('components and accessories are descriptive not double-counted', document_rows($rows, $categories, true)[0]['details'] === ['Includes 2 × Cable', 'Linked accessory: Case [CASE-1]']);
$data = document_data(1, 'pull-sheet');
doc_check('pull sheet includes barcode block', in_array('barcode', array_column(document_defaults('pull-sheet')['blocks'], 'type'), true));
doc_check('document barcode is exact reserved show scan code', $data['barcode'] === 'SHOW-1');
$uri = document_barcode_uri($data['barcode']);
$svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')));
doc_check('embedded barcode is trusted machine-readable SVG', str_contains($svg, '<rect') && str_contains($svg, 'SHOW-1') && !str_contains($svg, '<script'));
doc_check('existing allocation fallback quantity', $data['rows'][0]['quantity'] === 2);
doc_check('show-period allocation unit cost', $data['rows'][0]['unit_cost'] === 30.0);
DB::insert('project_order_lines', ['project_id' => 1, 'asset_type_id' => 1, 'required_quantity' => 4, 'spare_quantity' => 2, 'rental_price' => 25]);
$data = document_data(1, 'shop-order');
doc_check('planned quantities combine required and spare', $data['rows'][0]['quantity'] === 6);
doc_check('planned order unit cost', $data['rows'][0]['unit_cost'] === 25.0);
DB::update('project_orders', ['version' => 1], ['project_id' => 1]);
DB::delete('project_order_lines', ['project_id' => 1]);
doc_check('intentionally empty saved order does not export allocations', document_data(1, 'shop-order')['rows'] === []);
DB::insert('project_order_lines', ['project_id' => 1, 'asset_type_id' => 1, 'required_quantity' => 4, 'spare_quantity' => 2, 'rental_price' => 25]);
$definition = document_defaults('shop-order');
$definition['blocks'][] = ['type' => 'text', 'text' => '<script>alert(1)</script> {{show}} <?php exit; ?>'];
$html = document_render($definition, $data);
doc_check('template text escaped not executed', str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>'));
doc_check('show token resolves', str_contains($html, 'Live show'));
doc_check('no external spare/required data', !str_contains($html, 'spare_quantity') && !str_contains($html, 'required_quantity'));
DB::insert('project_order_revisions', ['id' => 10, 'project_id' => 1, 'revision_number' => 1, 'snapshot_json' => json_encode(['project' => ['name' => 'Original show'], 'lines' => [['asset_type_id' => 1, 'name' => 'Original item', 'category_name' => 'Original - Category', 'required_quantity' => 3, 'spare_quantity' => 1, 'rental_price' => 12]]])]);
$data = document_data(1, 'invoice', 10);
doc_check('immutable revision identity and quantity', $data['show'] === 'Original show' && $data['rows'][0]['name'] === 'Original item' && $data['rows'][0]['quantity'] === 4);
doc_check('immutable category path', $data['rows'][0]['category'] === 'Original - Category');
DB::insert('project_order_revisions', ['id' => 11, 'project_id' => 1, 'revision_number' => 2, 'snapshot_json' => json_encode(['project' => ['name' => 'Original empty dates', 'client_name' => null, 'start_at' => null, 'end_at' => null], 'lines' => []])]);
$emptyRevision = document_data(1, 'invoice', 11);
doc_check('historical explicit null dates remain empty', $emptyRevision['dates'] === '— – —');
doc_check('historical explicit null client remains empty', $emptyRevision['client'] === '');
DB::insert('project_order_revisions', ['id' => 12, 'project_id' => 1, 'revision_number' => 3, 'snapshot_json' => json_encode(['project' => [], 'lines' => [['asset_type_id' => 1, 'name' => 'Originally uncategorised', 'category_name' => null, 'required_quantity' => 1, 'spare_quantity' => 0, 'rental_price' => 12]]])]);
doc_check('revision null category never falls back to current hierarchy', document_data(1, 'invoice', 12)['rows'][0]['category'] === 'Uncategorised');
DB::insert('project_asset_operations', ['id' => 20, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'prep', 'quantity' => 2, 'receipt_json' => json_encode(['product' => 'Prepared original', 'unit_cost' => 17, 'category_name' => 'Root - Original'])]);
$data = document_data(1, 'prep-receipt', 0, 20);
doc_check('operation receipt snapshot', $data['rows'][0]['name'] === 'Prepared original' && $data['rows'][0]['unit_cost'] === 17.0 && $data['rows'][0]['quantity'] === 2);
DB::insert('project_asset_operations', ['id' => 21, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'prep', 'quantity' => 1, 'receipt_json' => json_encode(['product' => 'Originally uncategorised', 'unit_cost' => 17, 'category_name' => null])]);
doc_check('receipt null category never falls back to current hierarchy', document_data(1, 'prep-receipt', 0, 21)['rows'][0]['category'] === 'Uncategorised');
try {
    document_data(1, 'pick-receipt', 0, 20);
    doc_check('operation must match document kind', false);
} catch (HttpException $ex) {
    doc_check('operation must match document kind', $ex->status === 404);
}
try {
    document_data(2, 'invoice', 10);
    doc_check('revision cannot cross shows', false);
} catch (HttpException $ex) {
    doc_check('revision cannot cross shows', $ex->status === 404);
}
if (document_pdf_available()) {
    $bytes = document_pdf_bytes(document_defaults('prep-receipt'), $data);
    doc_check('real server PDF bytes', str_starts_with($bytes, '%PDF-') && strlen($bytes) > 1000);
    $drawings = 0;
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $bytes, $streams);
    foreach ($streams[1] as $stream) {
        $decoded = @gzuncompress($stream);
        $drawings += preg_match_all('/[-\d.]+ [-\d.]+ [-\d.]+ [-\d.]+ re\s+f/', $decoded === false ? $stream : $decoded);
    }
    doc_check('PDF contains actual barcode vector bars', $drawings > 20);
}
echo "$checks checks, $fail failures\n";
exit($fail ? 1 : 0);
