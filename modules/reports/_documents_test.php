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
CREATE TABLE projects(id INTEGER PRIMARY KEY,name TEXT,client_id INTEGER,start_at TEXT,end_at TEXT,deleted_at TEXT,archived INTEGER DEFAULT 0,contact_name TEXT);
CREATE TABLE clients(id INTEGER PRIMARY KEY,name TEXT);
INSERT INTO projects(id,name,client_id,start_at,end_at,deleted_at,contact_name) VALUES(1,'Live show',1,'2026-01-01','2026-01-03',NULL,'Alex current');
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
if (in_array('--shared-csv', $argv, true)) {
    DB::insert('project_asset_operations', ['id' => 1, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'prep', 'quantity' => 5,
        'receipt_json' => json_encode(['product' => 'Recorded shared product', 'category_name' => 'Recorded', 'unit_cost' => 999,
            'allocations' => [['asset_id' => 1, 'quantity' => 2, 'unit_cost' => 12.5], ['asset_id' => 2, 'quantity' => 3, 'unit_cost' => 7]]])]);
    document_csv(document_data(1, 'prep-receipt', 0, 1), 'shared-test');
}
if (in_array('--operations-only', $argv, true) || in_array('--operations-manage-only', $argv, true)) {
    $permission = in_array('--operations-manage-only', $argv, true) ? 'operations.manage' : 'operations.view';
    DB::update('roles', ['permissions' => json_encode(['reports.view', 'reports.export', $permission])], ['id' => 1]);
    foreach (['prep', 'pick', 'dispatch', 'return', 'qc'] as $i => $operation) {
        DB::insert('project_asset_operations', ['id' => $i + 1, 'project_id' => 1, 'asset_id' => 1, 'operation' => $operation, 'quantity' => 1, 'receipt_json' => json_encode(['product' => 'Recorded equipment', 'unit_cost' => 17])]);
        $receipt = document_data(1, $operation . '-receipt', 0, $i + 1);
        doc_check($permission . ' receipt without legacy project permissions ' . $operation, $receipt['rows'][0]['quantity'] === 1 && $receipt['rows'][0]['unit_cost'] === null);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['template' => 'builtin:' . $operation . '-receipt', 'project_id' => 1, 'operation_id' => $i + 1];
        ob_start();
        require __DIR__ . '/documents/index.php';
        $routeHtml = ob_get_clean();
        doc_check('document route allows operations-only selected show and export ' . $operation, str_contains($routeHtml, 'Preview document') && str_contains($routeHtml, 'Export grouped CSV') && str_contains($routeHtml, 'Recorded equipment') && str_contains($routeHtml, 'Restricted'));
    }
    DB::insert('project_asset_operations', ['id' => 6, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'prep', 'quantity' => 3,
        'receipt_json' => json_encode(['product' => 'Shared equipment', 'allocations' => [
            ['asset_id' => 1, 'quantity' => 1, 'unit_cost' => 11], ['asset_id' => 2, 'quantity' => 2, 'unit_cost' => 23],
        ]])]);
    $receipt = document_data(1, 'prep-receipt', 0, 6);
    doc_check('operations-only shared receipt redacts all allocation costs', count($receipt['rows']) === 1 && $receipt['rows'][0]['quantity'] === 3 && $receipt['rows'][0]['unit_cost'] === null);
    foreach (['shop-order', 'pull-sheet', 'invoice', 'rental-receipt'] as $kind) {
        try {
            document_data(1, $kind);
            doc_check('operations-only cannot read non-receipt ' . $kind, false);
        } catch (HttpException $ex) {
            doc_check('operations-only cannot read non-receipt ' . $kind, $ex->status === 403);
        }
    }
    exit($fail ? 1 : 0);
}
if (in_array('--receipt-denied', $argv, true)) {
    DB::update('roles', ['permissions' => json_encode(['reports.view', 'reports.export', 'projects.view', 'projects.assets'])], ['id' => 1]);
    foreach (['prep', 'pick', 'dispatch', 'return', 'qc'] as $operation) {
        try {
            document_data(1, $operation . '-receipt');
            doc_check('legacy permissions cannot bypass operations gate ' . $operation, false);
        } catch (HttpException $ex) {
            doc_check('legacy permissions cannot bypass operations gate ' . $operation, $ex->status === 403);
        }
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['template' => 'builtin:' . $operation . '-receipt'];
        try {
            require __DIR__ . '/documents/index.php';
            doc_check('document route enforces operations gate ' . $operation, false);
        } catch (HttpException $ex) {
            doc_check('document route enforces operations gate ' . $operation, $ex->status === 403);
        }
    }
    exit($fail ? 1 : 0);
}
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
$legacy = document_defaults('pull-sheet');
$legacy['styles'] = ['font' => 'sans-serif', 'size' => 12, 'accent' => '#aabbcc', 'align' => 'left'];
$normalizedLegacy = document_definition($legacy);
doc_check('legacy defaults remain unboxed and unstriped', !$normalizedLegacy['styles']['header_box'] && !$normalizedLegacy['styles']['alternate_rows']);
doc_check('legacy accent supplies heading and category colours', $normalizedLegacy['styles']['header_color'] === '#aabbcc' && $normalizedLegacy['styles']['category_color'] === '#aabbcc');
foreach (document_kinds() as $kind => $label) {
    doc_check('modern boxed builtin ' . $kind, document_defaults($kind)['styles']['header_box'] && document_defaults($kind)['styles']['alternate_rows']);
}
foreach (['cell_padding' => -1, 'cell_spacing' => 17, 'row_height' => 101, 'alternate_rows' => 'false', 'header_box' => 1, 'header_color' => 'red;position:fixed', 'column_widths' => [60, 20, 20, 20]] as $field => $value) {
    $invalid = document_defaults('pull-sheet');
    $invalid['styles'][$field] = $value;
    try {
        document_definition($invalid);
        doc_check('reject unsafe layout ' . $field, false);
    } catch (InvalidArgumentException) {
        doc_check('reject unsafe layout ' . $field, true);
    }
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
doc_check('current contact comes from show free text, not clients table', $data['contact'] === 'Alex current' && $data['client'] === 'Alex current');
doc_check('default configurable contact label', $data['contact_label'] === 'Production Electrician');
DB::insert('settings', ['key' => 'business.production_contact_label', 'value' => 'Production Lead']);
setting('__flush__');
$customLabelData = document_data(1, 'pull-sheet');
doc_check('company label used in details and new tokens', str_contains(document_render(document_defaults('pull-sheet'), $customLabelData), '<strong>Production Lead:</strong> Alex current') && document_text('{{contact_label}}: {{contact}} / {{client}}', $customLabelData) === 'Production Lead: Alex current / Alex current');
DB::delete('settings', ['key' => 'business.production_contact_label']);
setting('__flush__');
doc_check('pull sheet includes barcode block', in_array('barcode', array_column(document_defaults('pull-sheet')['blocks'], 'type'), true));
doc_check('document barcode is exact reserved show scan code', $data['barcode'] === 'SHOW-1');
$uri = document_barcode_uri($data['barcode']);
$svg = base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')));
doc_check('embedded barcode is trusted machine-readable SVG', str_contains($svg, '<rect') && str_contains($svg, 'SHOW-1') && !str_contains($svg, '<script'));
doc_check('all barcodes explicitly PDF417', str_contains($svg, 'PDF417 show barcode'));
$hostileSvg = ShowBarcode::svg('"><script>alert(1)</script>');
doc_check('barcode labels escape hostile text', $hostileSvg !== '' && !str_contains($hostileSvg, '<script>') && str_contains($hostileSvg, '&lt;script&gt;'));
doc_check('invalid or missing code never generates fallback symbology', ShowBarcode::svg('') === '' && ShowBarcode::svg("SHOW-\n1") === '' && ShowBarcode::svg(str_repeat('x', 191)) === '');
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
doc_check('built-in heading is boxed', str_contains($html, 'border-radius:8px;padding:16px 20px'));
doc_check('equipment columns carry exact defaults', str_contains($html, '<col style="width:50%">') && str_contains($html, '<col style="width:14%">'));
$styled = $definition;
$styled['styles'] = array_replace($styled['styles'], ['column_widths' => [55, 15, 15, 15], 'cell_padding' => 11, 'cell_spacing' => 3, 'row_height' => 44, 'row_background' => '#ffeecc', 'alternate_background' => '#cceeff', 'category_color' => '#123456', 'table_header_background' => '#654321']);
$styleData = $data;
$styleData['rows'][] = $styleData['rows'][0];
$styledHtml = document_render($styled, $styleData);
doc_check('custom layout applies exact padding spacing height widths', str_contains($styledHtml, 'padding:11px;height:44px') && str_contains($styledHtml, 'border-collapse:separate;border-spacing:3px') && str_contains($styledHtml, '<col style="width:55%">'));
doc_check('alternating item colours skip category rows', str_contains($styledHtml, 'background:#ffeecc') && str_contains($styledHtml, 'background:#cceeff'));
$styled['styles']['alternate_rows'] = false;
doc_check('stripe toggle disables alternate colour', !str_contains(document_render($styled, $styleData), 'background:#cceeff'));
doc_check('template text escaped not executed', str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>'));
doc_check('show token resolves', str_contains($html, 'Live show'));
doc_check('no external spare/required data', !str_contains($html, 'spare_quantity') && !str_contains($html, 'required_quantity'));
DB::insert('project_order_revisions', ['id' => 10, 'project_id' => 1, 'revision_number' => 1, 'snapshot_json' => json_encode(['project' => ['name' => 'Original show', 'client_name' => 'Legacy client'], 'lines' => [['asset_type_id' => 1, 'name' => 'Original item', 'category_name' => 'Original - Category', 'required_quantity' => 3, 'spare_quantity' => 1, 'rental_price' => 12]]])]);
$data = document_data(1, 'invoice', 10);
doc_check('immutable revision identity and quantity', $data['show'] === 'Original show' && $data['rows'][0]['name'] === 'Original item' && $data['rows'][0]['quantity'] === 4);
doc_check('immutable category path', $data['rows'][0]['category'] === 'Original - Category');
doc_check('historical legacy client alias remains immutable', $data['contact'] === 'Legacy client' && $data['client'] === 'Legacy client');
DB::insert('project_order_revisions', ['id' => 11, 'project_id' => 1, 'revision_number' => 2, 'snapshot_json' => json_encode(['project' => ['name' => 'Original empty dates', 'client_name' => null, 'start_at' => null, 'end_at' => null], 'lines' => []])]);
$emptyRevision = document_data(1, 'invoice', 11);
doc_check('historical explicit null dates remain empty', $emptyRevision['dates'] === '— – —');
doc_check('historical explicit null client remains empty', $emptyRevision['client'] === '');
DB::insert('project_order_revisions', ['id' => 12, 'project_id' => 1, 'revision_number' => 3, 'snapshot_json' => json_encode(['project' => [], 'lines' => [['asset_type_id' => 1, 'name' => 'Originally uncategorised', 'category_name' => null, 'required_quantity' => 1, 'spare_quantity' => 0, 'rental_price' => 12]]])]);
doc_check('revision null category never falls back to current hierarchy', document_data(1, 'invoice', 12)['rows'][0]['category'] === 'Uncategorised');
DB::insert('project_order_revisions', ['id' => 13, 'project_id' => 1, 'revision_number' => 4, 'snapshot_json' => json_encode(['project' => ['contact_name' => null, 'client_name' => 'Do not fallback'], 'lines' => []])]);
doc_check('explicit null snapshot contact never falls back to legacy or current values', document_data(1, 'invoice', 13)['contact'] === '');
DB::insert('project_asset_operations', ['id' => 20, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'prep', 'quantity' => 2, 'receipt_json' => json_encode(['product' => 'Prepared original', 'unit_cost' => 17, 'category_name' => 'Root - Original', 'client_name' => 'Legacy receipt contact'])]);
$data = document_data(1, 'prep-receipt', 0, 20);
doc_check('operation receipt snapshot', $data['rows'][0]['name'] === 'Prepared original' && $data['rows'][0]['unit_cost'] === 17.0 && $data['rows'][0]['quantity'] === 2);
doc_check('historical receipt contact alias remains immutable', $data['contact'] === 'Legacy receipt contact');
DB::insert('project_asset_operations', ['id' => 21, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'prep', 'quantity' => 1, 'receipt_json' => json_encode(['product' => 'Originally uncategorised', 'unit_cost' => 17, 'category_name' => null])]);
doc_check('receipt null category never falls back to current hierarchy', document_data(1, 'prep-receipt', 0, 21)['rows'][0]['category'] === 'Uncategorised');
$sharedReceipt = ['product' => 'Recorded shared product', 'category_name' => 'Recorded - Category', 'show_name' => 'Recorded show',
    'contact_name' => 'Recorded contact', 'unit_cost' => 999, 'components' => [['name' => 'Original component', 'quantity' => 2]],
    'linked_accessories' => [['name' => 'Original accessory', 'tag' => 'OLD']],
    'allocations' => [
        ['asset_id' => 1, 'quantity' => 2, 'unit_cost' => 12.5],
        ['asset_id' => 2, 'quantity' => 3, 'unit_cost' => 7],
        ['asset_id' => 3, 'quantity' => 1, 'unit_cost' => 0],
    ]];
DB::insert('project_asset_operations', ['id' => 22, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'prep', 'quantity' => 6, 'receipt_json' => json_encode($sharedReceipt)]);
$shared = document_data(1, 'prep-receipt', 0, 22);
$byCost = [];
foreach ($shared['rows'] as $row) {
    $byCost[(string) $row['unit_cost']] = $row;
}
doc_check('shared receipt uses each allocation quantity and cost', count($shared['rows']) === 3 && $byCost['12.5']['quantity'] === 2 && $byCost['7']['quantity'] === 3 && $byCost['0']['quantity'] === 1);
doc_check('shared receipt preserves recorded identity and details', $shared['show'] === 'Recorded show' && $shared['contact'] === 'Recorded contact'
    && $byCost['7']['category'] === 'Recorded - Category' && $byCost['7']['name'] === 'Recorded shared product'
    && in_array('Includes 2 × Original component', $byCost['7']['details'], true)
    && in_array('Linked accessory: Original accessory [OLD]', $byCost['7']['details'], true));
$cumulative = document_data(1, 'prep-receipt');
$sharedCumulative = array_values(array_filter($cumulative['rows'], fn ($row) => $row['name'] === 'Recorded shared product'));
doc_check('cumulative receipts include each shared allocation once', count($sharedCumulative) === 3 && array_sum(array_column($sharedCumulative, 'quantity')) === 6);
$redactedShared = document_rows(array_map(fn ($row) => ['asset_type_id' => 1, 'name' => 'Recorded shared product',
    'category_name' => 'Recorded - Category', 'quantity' => $row['quantity'], 'unit_cost' => $row['unit_cost']], $shared['rows']), [], false);
doc_check('shared receipt hides costs without finance and aggregates quantities', count($redactedShared) === 1 && $redactedShared[0]['quantity'] === 6 && $redactedShared[0]['unit_cost'] === null);
$csvProcess = proc_open([PHP_BINARY, __FILE__, '--shared-csv'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $csvPipes, APP_ROOT);
if (!is_resource($csvProcess)) {
    throw new RuntimeException('Could not start shared receipt CSV regression.');
}
fclose($csvPipes[0]);
$csv = stream_get_contents($csvPipes[1]);
$csvError = stream_get_contents($csvPipes[2]);
fclose($csvPipes[1]);
fclose($csvPipes[2]);
$csvExit = proc_close($csvProcess);
doc_check('shared receipt CSV exports allocation quantities and line totals', $csvExit === 0 && $csvError === ''
    && str_contains($csv, ',"Recorded shared product",2,12.5,25') && str_contains($csv, ',"Recorded shared product",3,7,21'));
foreach (['dispatch', 'qc'] as $i => $operation) {
    $id = 30 + $i;
    DB::insert('project_asset_operations', ['id' => $id, 'project_id' => 1, 'asset_id' => 1, 'operation' => $operation, 'quantity' => 1, 'receipt_json' => json_encode(['product' => ucfirst($operation) . ' original', 'unit_cost' => 7])]);
    doc_check($operation . ' receipt snapshot', document_data(1, $operation . '-receipt', 0, $id)['rows'][0]['name'] === ucfirst($operation) . ' original');
}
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
    $customPdf = document_pdf_bytes($styled, $styleData);
    doc_check('custom layout produces real PDF', str_starts_with($customPdf, '%PDF-') && strlen($customPdf) > 1000);
    $drawingCommands = '';
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $customPdf, $streams);
    foreach ($streams[1] as $stream) {
        $decoded = @gzuncompress($stream);
        $drawingCommands .= $decoded === false ? $stream : $decoded;
    }
    doc_check('PDF draws selected row and header colours', str_contains($drawingCommands, '1.000 0.933 0.800 rg') && str_contains($drawingCommands, '0.396 0.263 0.129 rg'));
    doc_check('PDF draws boxed heading background', str_contains($drawingCommands, '0.929 0.957 0.988 rg'));
}
$pdo->exec('ALTER TABLE project_orders ADD COLUMN created_at TEXT; ALTER TABLE project_orders ADD COLUMN initial_revision_id INTEGER; ALTER TABLE project_orders ADD COLUMN latest_revision_id INTEGER;');
try {
    document_data(1, 'shop-order');
    doc_check('draft order publication denied', false);
} catch (HttpException $ex) {
    doc_check('draft order publication denied', $ex->status === 422);
}
DB::update('project_orders', ['created_at' => '2026-01-01', 'initial_revision_id' => 10, 'latest_revision_id' => 11], ['project_id' => 1]);
doc_check('default document uses latest explicitly created revision', document_data(1, 'shop-order')['show'] === 'Original empty dates');
doc_check('initial revision remains independently printable', document_data(1, 'shop-order', 10)['show'] === 'Original show');
$pdo->exec("ALTER TABLE projects ADD COLUMN status_id INTEGER; ALTER TABLE projects ADD COLUMN manager_id INTEGER;
ALTER TABLE projects ADD COLUMN location_id INTEGER; ALTER TABLE projects ADD COLUMN deliver_at TEXT; ALTER TABLE projects ADD COLUMN return_at TEXT;
ALTER TABLE users ADD COLUMN first_name TEXT; ALTER TABLE users ADD COLUMN last_name TEXT;
ALTER TABLE assets ADD COLUMN mass_kg REAL; ALTER TABLE asset_types ADD COLUMN mass_kg REAL;
CREATE TABLE project_statuses(id INTEGER PRIMARY KEY,name TEXT,color TEXT,is_cancelled INTEGER);
CREATE TABLE locations(id INTEGER PRIMARY KEY,name TEXT);
CREATE TABLE project_payments(id INTEGER PRIMARY KEY,project_id INTEGER,type TEXT,paid_on TEXT,description TEXT,comment TEXT,quantity INTEGER,amount REAL,created_by INTEGER);
INSERT INTO project_payments VALUES(1,1,'received','2026-01-02','Rental payment','',1,50,1);");
DB::update('projects', ['start_at' => '2026-01-01 09:00:00', 'deliver_at' => '2026-01-01 09:00:00'], ['id' => 1]);
$pdo->sqliteCreateFunction('CONCAT', static fn (...$parts) => implode('', $parts));
require APP_ROOT . '/app/lib/Modules.php';
require APP_ROOT . '/modules/reports/_lib.php';
$period = ['from' => '2026-01-01', 'to' => '2026-01-31'];
foreach (['payments-received' => ['period' => $period, 'contact' => 'Alex', 'q' => ''],
    'project-revenue' => ['period' => $period, 'contact' => 'Alex', 'status' => [], 'outstanding' => false],
    'upcoming-dispatches' => ['period' => $period, 'manager' => null, 'cancelled' => false]] as $slug => $filters) {
    $report = require __DIR__ . '/_definitions/' . $slug . '.php';
    $result = ($report['run'])($filters);
    doc_check($slug . ' uses free-text contact and configured column label', count($result['rows']) === 1 && $result['rows'][0]['contact'] === 'Alex current' && $result['columns']['contact']['label'] === ProductionContact::label() && !isset($result['columns']['client']));
    if (isset($filters['contact'])) {
        doc_check($slug . ' contact filter is text not client dropdown', $report['filters'][1]['type'] === 'text' && $report['filters'][1]['name'] === 'contact');
        $filters['contact'] = 'Example client';
        doc_check($slug . ' filter does not match legacy client association', ($report['run'])($filters)['rows'] === []);
    }
}
echo "$checks checks, $fail failures\n";
exit($fail ? 1 : 0);
