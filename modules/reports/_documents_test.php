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
require_once APP_ROOT . '/app/lib/Modules.php';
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
CREATE TABLE project_order_lines(project_id INTEGER,asset_type_id INTEGER,required_quantity INTEGER,spare_quantity INTEGER,rental_price REAL,notes TEXT);
CREATE TABLE project_orders(project_id INTEGER PRIMARY KEY,version INTEGER,barcode TEXT);
INSERT INTO project_orders VALUES(1,0,'SHOW-1');
CREATE TABLE project_order_revisions(id INTEGER PRIMARY KEY,project_id INTEGER,revision_number INTEGER,snapshot_json TEXT);
CREATE TABLE project_asset_operations(id INTEGER PRIMARY KEY,project_id INTEGER,asset_id INTEGER,operation TEXT,quantity INTEGER,receipt_json TEXT,created_at TEXT);
CREATE TABLE document_templates(id INTEGER PRIMARY KEY,name TEXT,kind TEXT,definition_json TEXT,version INTEGER);");
$_SESSION = ['user_id' => 1, 'pw_fingerprint' => password_fingerprint('fixture')];
foreach ($argv as $arg) {
    if (!str_starts_with($arg, '--report-route=')) continue;
    $mode = substr($arg, strlen('--report-route='));
    require_once APP_ROOT . '/app/lib/Modules.php';
    DB::update('roles', ['permissions' => json_encode($mode === 'denied' ? ['reports.view'] : ['reports.view', 'projects.view'])], ['id' => 1]);
    if ($mode === 'finance') {
        $data = document_report_sample_data();
        $data['columns']['value'] = ['label' => 'Sensitive value', 'type' => 'money'];
        $data['rows'][0]['value'] = 1234;
        $definition = document_defaults('report');
        $definition['styles']['report_column_order'] = ['value', 'items', 'project'];
        $restricted = document_render($definition, $data);
        $data['report_money_authorized'] = true;
        $authorized = document_render($definition, $data);
        DB::insert('settings', ['key' => 'business.values_enabled', 'value' => '0']);
        setting('__flush__');
        $disabled = document_render($definition, $data);
        echo json_encode(['restricted' => $restricted, 'authorized' => $authorized, 'disabled' => $disabled]);
        exit;
    }
    $pdo->sqliteCreateFunction('NOW', fn () => '2026-01-01 00:00:00');
    $pdo->exec("ALTER TABLE projects ADD COLUMN status_id INTEGER;
        ALTER TABLE projects ADD COLUMN type_id INTEGER;
        CREATE TABLE project_statuses(id INTEGER PRIMARY KEY,name TEXT,color TEXT,sort_order INTEGER);
        INSERT INTO project_statuses VALUES(1,'Alpha','#123456',1),(2,'Zulu','#123456',2);
        CREATE TABLE project_types(id INTEGER PRIMARY KEY,name TEXT,color TEXT,sort_order INTEGER);
        UPDATE projects SET status_id=1 WHERE id=1;
        INSERT INTO projects(id,name,start_at,end_at,archived,status_id) VALUES(2,'Second','2026-01-01','2026-01-02',0,2);");
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_GET = ['r' => 'projects-by-status', 'period_from' => '2026-01-01', 'period_to' => '2026-12-31',
        'sort' => 'status', 'dir' => 'desc', 'export' => ['format' => $mode === 'pdf' ? 'pdf' : 'print',
            'template' => $mode === 'mismatch' ? 'builtin:pull-sheet' : ($mode === 'invalid' ? '1 OR 1=1' : 'builtin:report')]];
    if ($mode === 'bad-export') {
        $_GET['export'] = ['format' => ['print'], 'template' => 'builtin:report'];
    }
    if ($mode === 'screen' || $mode === 'custom') {
        $pdo->exec('CREATE TABLE document_template_defaults(kind TEXT PRIMARY KEY,template_key TEXT,updated_by INTEGER,updated_at TEXT)');
        $definition = document_defaults('report');
        $definition['blocks'][0]['text'] = 'Custom report heading';
        DB::insert('document_templates', ['id' => 80, 'name' => 'Report look', 'kind' => 'report', 'definition_json' => json_encode($definition), 'version' => 1]);
        document_set_default('report', '80');
        if ($mode === 'screen') {
            unset($_GET['export']);
        } else {
            $_GET['export']['template'] = '80';
        }
    }
    ob_start();
    try {
        require __DIR__ . '/run.php';
        $body = ob_get_clean();
        echo json_encode(['status' => 200, 'html' => $body]);
    } catch (HttpException $ex) {
        ob_end_clean();
        echo json_encode(['status' => $ex->status]);
    }
    exit;
}
if (in_array('--values-disabled', $argv, true)) {
    DB::insert('settings', ['key' => 'business.values_enabled', 'value' => '0']);
    setting('__flush__');
}
if (in_array('--revision-csv', $argv, true)) {
    $changes = projects_order_quantity_changes([
        ['asset_type_id' => 1, 'name' => 'Changed', 'required_quantity' => 8, 'spare_quantity' => 1],
    ], ['lines' => [
        ['asset_type_id' => 1, 'name' => 'Changed', 'required_quantity' => 5, 'spare_quantity' => 2],
        ['asset_type_id' => 2, 'name' => 'Removed', 'required_quantity' => 3, 'spare_quantity' => 1, 'rental_price' => 987],
    ]]);
    $rows = array_map(fn ($row) => $row + ['unit_cost' => 20], $changes);
    document_csv(['finance' => true, 'rows' => document_rows($rows, [], true)], 'revision-test');
}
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
        doc_check($permission . ' receipt without legacy project permissions ' . $operation, $receipt['rows'][0]['quantity'] === 1 && !array_key_exists('unit_cost', $receipt['rows'][0]));
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_GET = ['template' => 'builtin:' . $operation . '-receipt', 'project_id' => 1, 'operation_id' => $i + 1];
        ob_start();
        require __DIR__ . '/documents/index.php';
        $routeHtml = ob_get_clean();
        doc_check('document route allows operations-only selected show and export ' . $operation, str_contains($routeHtml, 'Preview document') && str_contains($routeHtml, 'Export grouped CSV') && str_contains($routeHtml, 'Recorded equipment') && !str_contains($routeHtml, 'Restricted') && !str_contains($routeHtml, 'Item Cost'));
    }
    DB::insert('project_asset_operations', ['id' => 6, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'prep', 'quantity' => 3,
        'receipt_json' => json_encode(['product' => 'Shared equipment', 'allocations' => [
            ['asset_id' => 1, 'quantity' => 1, 'unit_cost' => 11], ['asset_id' => 2, 'quantity' => 2, 'unit_cost' => 23],
        ]])]);
    $receipt = document_data(1, 'prep-receipt', 0, 6);
    doc_check('operations-only shared receipt redacts all allocation costs', count($receipt['rows']) === 1 && $receipt['rows'][0]['quantity'] === 3 && !array_key_exists('unit_cost', $receipt['rows'][0]));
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
if (in_array('--values-disabled', $argv, true)) {
    $data = document_data(1, 'pull-sheet');
    doc_check('disabled document payload omits currency and costs', !isset($data['currency']) && !array_key_exists('unit_cost', $data['rows'][0]));
    foreach (['reference', 'legacy'] as $layout) {
        $definition = document_defaults('pull-sheet');
        $definition['styles']['layout'] = $layout;
        $html = document_render($definition, $data);
        doc_check('disabled ' . $layout . ' document keeps equipment but omits monetary headers/totals', str_contains($html, 'Wash light') && str_contains($html, 'Total quantity')
            && !str_contains($html, 'Unit cost') && !str_contains($html, 'Item Cost') && !str_contains($html, 'Line total') && !str_contains($html, '£'));
    }
    $previewHtml = document_preview_payload(json_encode(document_defaults('pull-sheet')), 'pull-sheet', 0)['html'];
    doc_check('disabled preview example data omits prices and money headers', !str_contains($previewHtml, '25.00') && !str_contains($previewHtml, 'Item Cost') && !str_contains($previewHtml, '£'));
    $previewHtml = document_preview_payload(json_encode(document_defaults('pull-sheet')), 'pull-sheet', 1)['html'];
    doc_check('disabled preview show data omits prices', !str_contains($previewHtml, 'Item Cost') && !str_contains($previewHtml, '£') && str_contains($previewHtml, 'Wash light'));
    $notesDef = document_defaults('pull-sheet');
    $notesDef['styles']['notes_column'] = true;
    $notesDef['styles']['show_required'] = $notesDef['styles']['show_spare'] = true;
    $notesDef['styles']['equipment_column_order'] = ['unit_cost', 'line_total', 'required', 'quantity', 'spare', 'notes'];
    $previewHtml = document_preview_payload(json_encode($notesDef), 'pull-sheet', 0)['html'];
    doc_check('disabled values notes-column preview keeps notes but never prices', str_contains($previewHtml, '>Notes</th>')
        && str_contains($previewHtml, 'Rig on the upstage truss.') && !str_contains($previewHtml, 'Item Cost') && !str_contains($previewHtml, '25.00'));
    foreach (['invoice', 'rental-receipt'] as $kind) {
        doc_check('disabled finance kind denied ' . $kind, !document_can_view($kind) && !isset(document_visible_kinds()[$kind]));
    }
    exit($fail ? 1 : 0);
}
if (in_array('--restricted', $argv, true)) {
    DB::update('roles', ['permissions' => json_encode(['reports.view', 'projects.view', 'projects.assets'])], ['id' => 1]);
    $restricted = document_data(1, 'pull-sheet');
    doc_check('operational user cost redaction', !array_key_exists('unit_cost', $restricted['rows'][0]));
    $notesDef = document_defaults('pull-sheet');
    $notesDef['styles']['notes_column'] = true;
    $notesDef['styles']['show_required'] = $notesDef['styles']['show_spare'] = true;
    $notesDef['styles']['equipment_column_order'] = ['unit_cost', 'line_total', 'required', 'quantity', 'spare', 'notes'];
    $restrictedHtml = document_render($notesDef, ['finance' => true, 'rows' => [['category' => 'A', 'name' => 'Item', 'quantity' => 1, 'unit_cost' => 99, 'note' => 'Private note']]]
        + $restricted);
    doc_check('notes column cannot bypass finance permission', str_contains($restrictedHtml, '>Notes</th>') && str_contains($restrictedHtml, 'Private note')
        && !str_contains($restrictedHtml, 'Item Cost') && !str_contains($restrictedHtml, '99.00'));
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
if (($mode = array_values(preg_grep('/^--preview-endpoint=/', $argv))[0] ?? null) !== null) {
    $mode = substr($mode, 19);
    $_SESSION['_csrf'] = 'valid';
    $_SERVER['REQUEST_METHOD'] = $mode === 'get' ? 'GET' : 'POST';
    $_POST = ['_csrf' => $mode === 'csrf' ? 'invalid' : 'valid', 'definition_json' => json_encode(document_defaults('pull-sheet')), 'kind' => 'pull-sheet', 'show_id' => $mode === 'show' ? '1' : '0'];
    if ($mode === 'denied') {
        DB::update('roles', ['permissions' => json_encode(['reports.view', 'projects.view', 'projects.assets'])], ['id' => 1]);
    }
    if ($mode === 'invalid') {
        $_POST['definition_json'] = '{"styles":{"header_style":"neon"},"blocks":[]}';
    }
    if ($mode === 'report-denied') {
        DB::update('roles', ['permissions' => '["reports.view","reports.templates"]'], ['id' => 1]);
        $_POST['definition_json'] = json_encode(document_defaults('report'));
        $_POST['kind'] = 'report';
        $_POST['report_source'] = 'standard:asset-utilisation';
    }
    require __DIR__ . '/templates/preview.php';
    exit;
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
doc_check('legacy cells retain original padding, inherited line height and fit height', document_cell_style($normalizedLegacy['styles'], 'item', 12 * .9) === 'padding:8px 8px;height:0px;line-height:1.45;');
foreach (document_kinds() as $kind => $label) {
    doc_check('reference builtin ' . $kind, document_defaults($kind)['styles']['layout'] === 'reference' && !document_defaults($kind)['styles']['header_box'] && document_defaults($kind)['styles']['alternate_rows']);
}
foreach (['item', 'table_header', 'category', 'heading'] as $part) {
    foreach ([null, [], true, -1, 601, 1.5, '1px'] as $value) {
        $invalid = document_defaults('pull-sheet');
        $invalid['styles'][$part . '_max_height'] = $value;
        try { document_definition($invalid); doc_check('reject ' . $part . ' bound ' . json_encode($value), false); }
        catch (InvalidArgumentException) { doc_check('reject ' . $part . ' bound ' . json_encode($value), true); }
    }
    $invalid = document_defaults('pull-sheet');
    $invalid['styles'][$part . '_min_height'] = 30;
    $invalid['styles'][$part . '_max_height'] = 20;
    try { document_definition($invalid); doc_check('reject inverted ' . $part . ' bounds', false); }
    catch (InvalidArgumentException) { doc_check('reject inverted ' . $part . ' bounds', true); }
}
foreach (['width' => [0, 101, true], 'min_height' => [-1, 2401], 'max_height' => [null, [], -1, 2401], 'padding' => [101], 'text_size' => [5, 49], 'spacing' => [201]] as $field => $values) {
    foreach ($values as $value) {
        $invalid = document_defaults('pull-sheet');
        $invalid['blocks'][0]['sizing'][$field] = $value;
        try { document_definition($invalid); doc_check('reject block ' . $field . ' ' . json_encode($value), false); }
        catch (InvalidArgumentException) { doc_check('reject block ' . $field . ' ' . json_encode($value), true); }
    }
}
$invalid = document_defaults('pull-sheet');
$invalid['blocks'][0]['sizing'] = document_block_defaults() + [];
$invalid['blocks'][0]['sizing']['min_height'] = 100;
$invalid['blocks'][0]['sizing']['max_height'] = 20;
try { document_definition($invalid); doc_check('reject inverted block bounds', false); }
catch (InvalidArgumentException) { doc_check('reject inverted block bounds', true); }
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
doc_check('finance redaction', !array_key_exists('unit_cost', document_rows($rows, $categories, false)[0]));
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
doc_check('current order keeps required and spare separately', $data['rows'][0]['required_quantity'] === 4 && $data['rows'][0]['spare_quantity'] === 2);
doc_check('planned order unit cost', $data['rows'][0]['unit_cost'] === 25.0);
DB::update('project_orders', ['version' => 1], ['project_id' => 1]);
DB::delete('project_order_lines', ['project_id' => 1]);
doc_check('intentionally empty saved order does not export allocations', document_data(1, 'shop-order')['rows'] === []);
DB::insert('project_order_lines', ['project_id' => 1, 'asset_type_id' => 1, 'required_quantity' => 4, 'spare_quantity' => 2, 'rental_price' => 25]);
$definition = document_defaults('shop-order');
$definition['blocks'][] = ['type' => 'text', 'text' => '<script>alert(1)</script> {{show}} <?php exit; ?>'];
$html = document_render($definition, $data);
doc_check('built-in heading has three business/show/summary columns', str_contains($html, 'document-business-header') && str_contains($html, 'Total quantity: 6') && !str_contains($html, 'border-radius:8px'));
doc_check('equipment reference columns carry exact defaults', str_contains($html, '<col style="width:6%">') && str_contains($html, '<col style="width:39%">') && str_contains($html, '>Description</th>'));
$styled = $definition;
$styled['styles'] = array_replace($styled['styles'], ['layout' => 'legacy', 'header_box' => true, 'header_background' => '#edf4fc', 'column_widths' => [55, 15, 15, 15], 'cell_padding' => 11, 'cell_spacing' => 3, 'row_height' => 44, 'row_background' => '#ffeecc', 'alternate_background' => '#cceeff', 'category_color' => '#123456', 'table_header_background' => '#654321']);
$styleData = $data;
$styleData['rows'][] = $styleData['rows'][0];
$styledHtml = document_render($styled, $styleData);
doc_check('custom layout applies exact padding spacing height widths', str_contains($styledHtml, 'padding:11px 11px;height:44px') && str_contains($styledHtml, 'border-collapse:separate;border-spacing:3px') && str_contains($styledHtml, '<col style="width:55%">'));
doc_check('legacy layout retains all four financial columns', str_contains($styledHtml, '>Line total</th>') && !str_contains($styledHtml, '>Description</th>'));
$bounded = document_defaults('pull-sheet');
$bounded['styles'] = array_replace($bounded['styles'], ['row_height' => 100, 'item_min_height' => 20, 'item_max_height' => 30, 'table_header_min_height' => 15, 'table_header_max_height' => 25, 'category_min_height' => 20, 'category_max_height' => 35, 'heading_min_height' => 40, 'heading_max_height' => 60]);
$boundedData = $styleData;
$boundedData['rows'][1]['category'] = 'Second category';
$boundedData['rows'][1]['details'] = [str_repeat('Oversized preserved description ', 100) . 'END-OF-RECEIPT-DATA'];
foreach ($bounded['blocks'] as &$block) {
    $block['sizing'] = array_replace(document_block_defaults(), ['width' => 75, 'padding' => 10, 'text_size' => 10, 'spacing' => 4, 'max_height' => 80]);
}
unset($block);
$boundedHtml = document_render($bounded, $boundedData);
doc_check('category first, repeated headers and continuous numbering', substr_count($boundedHtml, '>Description</th>') === 2 && strpos($boundedHtml, 'document-category') < strpos($boundedHtml, '>Description</th>') && str_contains($boundedHtml, '>2</td>'));
doc_check('independent row minima override legacy fallback', str_contains($boundedHtml, 'height:13px;') && str_contains($boundedHtml, 'height:9px;') && str_contains($boundedHtml, 'height:34px;') && !str_contains($boundedHtml, 'height:100px;'));
doc_check('every editable block carries sizing', substr_count($boundedHtml, 'width:75%;min-height:0px;') === count($bounded['blocks']) && str_contains($boundedHtml, 'font-size:10pt'));
$parsedDocument = new DOMDocument();
@$parsedDocument->loadHTML($boundedHtml);
$xpath = new DOMXPath($parsedDocument);
doc_check('block wrappers are independent siblings and tables close before blocks', $xpath->query('//article/div')->length === count($bounded['blocks']) && $xpath->query('//table//div')->length === 0 && substr_count($boundedHtml, '<div') === substr_count($boundedHtml, '</div>'));
doc_check('oversized receipt text preserved without clipping styles', str_contains($boundedHtml, 'END-OF-RECEIPT-DATA') && !str_contains($boundedHtml, 'overflow:hidden') && !str_contains($boundedHtml, 'max-height:'));
$boundedData['finance'] = false;
doc_check('render omits monetary columns even when caller provides numeric costs', !str_contains(document_render($bounded, $boundedData), '£') && !str_contains(document_render($bounded, $boundedData), 'Item Cost'));
$boundedData['finance'] = true;
if (in_array('--sample-html', $argv, true)) {
    echo '<!doctype html><html><head><meta charset="utf-8"><style>' . file_get_contents(__DIR__ . '/documents.css') . '</style></head><body>' . $boundedHtml . '</body></html>';
    exit;
}
doc_check('alternating item colours skip category rows', str_contains($styledHtml, 'background:#ffeecc') && str_contains($styledHtml, 'background:#cceeff'));
$styled['styles']['alternate_rows'] = false;
doc_check('stripe toggle disables alternate colour', !str_contains(document_render($styled, $styleData), 'background:#cceeff'));
doc_check('template text escaped not executed', str_contains($html, '&lt;script&gt;') && !str_contains($html, '<script>'));
doc_check('show token resolves', str_contains($html, 'Live show'));
doc_check('no external spare/required data', !str_contains($html, 'spare_quantity') && !str_contains($html, 'required_quantity'));
DB::insert('project_order_revisions', ['id' => 10, 'project_id' => 1, 'revision_number' => 1, 'snapshot_json' => json_encode(['project' => ['name' => 'Original show', 'client_name' => 'Legacy client'], 'lines' => [['asset_type_id' => 1, 'name' => 'Original item', 'category_name' => 'Original - Category', 'required_quantity' => 3, 'spare_quantity' => 1, 'rental_price' => 12]]])]);
$data = document_data(1, 'invoice', 10);
doc_check('immutable revision identity and quantity', $data['show'] === 'Original show' && $data['rows'][0]['name'] === 'Original item' && $data['rows'][0]['quantity'] === 4);
doc_check('immutable category heading uses only its main category', $data['rows'][0]['category'] === 'Original');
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
    && $byCost['7']['category'] === 'Recorded' && $byCost['7']['name'] === 'Recorded shared product'
    && in_array('Includes 2 × Original component', $byCost['7']['details'], true)
    && in_array('Linked accessory: Original accessory [OLD]', $byCost['7']['details'], true));
$cumulative = document_data(1, 'prep-receipt');
$sharedCumulative = array_values(array_filter($cumulative['rows'], fn ($row) => $row['name'] === 'Recorded shared product'));
doc_check('cumulative receipts include each shared allocation once', count($sharedCumulative) === 3 && array_sum(array_column($sharedCumulative, 'quantity')) === 6);
$redactedShared = document_rows(array_map(fn ($row) => ['asset_type_id' => 1, 'name' => 'Recorded shared product',
    'category_name' => 'Recorded - Category', 'quantity' => $row['quantity'], 'unit_cost' => $row['unit_cost']], $shared['rows']), [], false);
doc_check('shared receipt hides costs without finance and aggregates quantities', count($redactedShared) === 1 && $redactedShared[0]['quantity'] === 6 && !array_key_exists('unit_cost', $redactedShared[0]));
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
    && str_contains($csv, ",\"Recorded shared product · LIG - FIX - LED\",2,12.5,25") && str_contains($csv, ",\"Recorded shared product · LIG - FIX - LED\",3,7,21"));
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
    $boundedPdf = document_pdf_bytes($bounded, $boundedData);
    doc_check('oversized descriptions render as multi-page PDF continuation rows', str_starts_with($boundedPdf, '%PDF-') && preg_match('/\/Count\s+([2-9]|\d{2,})\b/', $boundedPdf) === 1);
    $fragments = document_item_fragments($boundedData['rows'][1], $bounded['styles'], $bounded['blocks'][3]);
    doc_check('continuations preserve every description character exactly', implode('', array_column($fragments, 'description')) === implode('', document_row_details($boundedData['rows'][1])) && count($fragments) > 1);
    $pdfText = '';
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $boundedPdf, $streams);
    foreach ($streams[1] as $stream) {
        $decoded = @gzuncompress($stream);
        if ($decoded !== false) {
            preg_match_all('/\[\((.*?)\)\] TJ/s', str_replace("\0", '', $decoded), $textCommands);
            $pdfText .= implode('', $textCommands[1]);
        }
    }
    doc_check('final oversized receipt marker actually printed in PDF text commands', str_contains($pdfText, 'END-OF-RECEIPT-DATA'));
    $shortDefinition = document_defaults('pull-sheet');
    $shortDefinition['styles'] = array_replace($shortDefinition['styles'], ['row_height' => 100, 'item_max_height' => 30, 'row_background' => '#ff00aa']);
    $shortData = $data;
    $shortData['rows'][0]['details'] = [];
    $shortPdf = document_pdf_bytes($shortDefinition, $shortData);
    $shortDrawing = '';
    preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $shortPdf, $streams);
    foreach ($streams[1] as $stream) {
        $decoded = @gzuncompress($stream);
        $shortDrawing .= $decoded === false ? '' : $decoded;
    }
    preg_match_all('/1\.000 0\.000 0\.667 rg\s+[-\d.]+ [-\d.]+ [-\d.]+ ([-\d.]+) re f/', $shortDrawing, $rowRectangles);
    doc_check('PDF maximum caps normal row background height, not ignored table CSS', count($rowRectangles[1]) >= 4 && max(array_map('floatval', $rowRectangles[1])) <= 23.5);
    $extreme = $shortDefinition;
    $extreme['styles']['item_min_height'] = 600;
    $extreme['styles']['item_max_height'] = 600;
    $extremeData = $shortData;
    $extremeData['rows'][] = $extremeData['rows'][0];
    $extremePdf = document_pdf_bytes($extreme, $extremeData);
    doc_check('largest allowed row minimum paginates safely in PDF', str_starts_with($extremePdf, '%PDF-') && preg_match('/\/Count\s+([2-9]|\d{2,})\b/', $extremePdf) === 1);
    if (in_array('--render-samples', $argv, true)) {
        file_put_contents(APP_ROOT . '/storage/documents/bounded-sample.pdf', $boundedPdf);
        file_put_contents(APP_ROOT . '/storage/documents/short-sample.pdf', $shortPdf);
    }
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
require_once APP_ROOT . '/app/lib/Modules.php';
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
$pdo->exec("CREATE TABLE assignment_statuses(id INTEGER PRIMARY KEY,name TEXT,color TEXT);
ALTER TABLE project_assets ADD COLUMN assignment_status_id INTEGER;
ALTER TABLE project_assets ADD COLUMN comment TEXT;
ALTER TABLE assets ADD COLUMN serial TEXT;
ALTER TABLE assets ADD COLUMN value REAL;
ALTER TABLE asset_types ADD COLUMN value REAL;
ALTER TABLE asset_categories ADD COLUMN color TEXT;
ALTER TABLE asset_categories ADD COLUMN icon TEXT;
ALTER TABLE asset_categories ADD COLUMN sort_order INTEGER;");
DB::update('project_assets', ['comment' => 'Physical-only comment'], ['project_id' => 1]);
DB::update('assets', ['serial' => 'SERIAL-ORIGINAL', 'mass_kg' => 3.5], ['id' => 1]);
require_once APP_ROOT . '/modules/projects/_lib.php';
$project = ['id' => 1, 'name' => 'Physical show', 'start_at' => '2026-01-01', 'end_at' => '2026-01-03',
    'location_name' => 'Physical venue', 'client_name' => 'Physical contact', 'deliver_at' => '2026-01-01', 'return_at' => '2026-01-03', 'delivery_notes' => 'Keep upright <important>'];
$pid = 1;
$_GET = ['pick_list' => '1'];
ob_start();
require APP_ROOT . '/modules/projects/shows/_physical_pick_list.php';
$physicalHtml = ob_get_clean();
doc_check('physical paperwork keeps stock identity and allocation quantities, not order demand', str_contains($physicalHtml, 'TEST-1') && str_contains($physicalHtml, 'Wash light × 2') && str_contains($physicalHtml, 'SERIAL-ORIGINAL') && !str_contains($physicalHtml, 'Original item'));
doc_check('physical paperwork preserves checks comments delivery and mass without financial values', str_contains($physicalHtml, 'Physical-only comment') && str_contains($physicalHtml, '>Out</th>') && str_contains($physicalHtml, '>In</th>') && str_contains($physicalHtml, '7.0 kg') && str_contains($physicalHtml, 'Keep upright &lt;important&gt;') && str_contains($physicalHtml, 'Deliver:') && str_contains($physicalHtml, 'Return:') && !str_contains($physicalHtml, '£'));
doc_check('physical paperwork headings show only the main category', (bool) preg_match('/document-category"><th[^>]*>Lighting \(\d+\)</', $physicalHtml) && !preg_match('/document-category"><th[^>]*>(Fixtures|LED) \(/', $physicalHtml));
doc_check('physical style form stays on physical route and uses advanced selects', str_contains($physicalHtml, 'name="pick_list" value="1"') && str_contains($physicalHtml, 'action="' . e(url('projects/shows/1')) . '"') && str_contains($physicalHtml, 'class="form-select" id="physical-template"'));
DB::insert('document_templates', ['id' => 40, 'name' => 'Physical custom style', 'kind' => 'pull-sheet', 'definition_json' => json_encode($bounded), 'version' => 1]);
$_GET['template'] = '40';
ob_start();
require APP_ROOT . '/modules/projects/shows/_physical_pick_list.php';
$physicalCustomHtml = ob_get_clean();
doc_check('physical custom style applies block sizing without grouping away allocations', str_contains($physicalCustomHtml, 'width:75%;min-height:0px;') && str_contains($physicalCustomHtml, 'font-size:10pt') && str_contains($physicalCustomHtml, 'Wash light × 2'));
doc_check('assets print link opens physical paperwork instead of printing live financial UI', str_contains(file_get_contents(APP_ROOT . '/modules/projects/shows/_tab_assets.php'), "['pick_list' => 1]") && !str_contains(file_get_contents(APP_ROOT . '/modules/projects/shows/_tab_assets.php'), 'data-print'));

// Document rows group by top-level category and use only short names in descriptions.
$codeCategories = [1 => ['name' => 'Control', 'short_name' => 'CONSOLE', 'parent_id' => null], 2 => ['name' => 'Digital', 'short_name' => 'DIGITAL', 'parent_id' => 1],
    3 => ['name' => 'Large frame', 'short_name' => '', 'parent_id' => 2], 4 => ['name' => 'Loose', 'parent_id' => null]];
doc_check('category code uses short names along ancestor chain', document_category_code($codeCategories, 2) === 'CONSOLE - DIGITAL');
doc_check('category code uses the settings automatic abbreviation for blank short names', document_category_code($codeCategories, 3) === 'CONSOLE - DIGITAL - LF' && document_category_code($codeCategories, 4) === 'LOO');
doc_check('category code is blank for uncategorised products', document_category_code($codeCategories, 0) === '' && document_category_code($codeCategories, 99) === '');
$codeCategories[1]['parent_id'] = 2;
doc_check('category code cycle terminates', document_category_code($codeCategories, 2) === 'CONSOLE - DIGITAL');
$codeCategories[1]['parent_id'] = null;
$codeRows = document_rows([['asset_type_id' => 5, 'name' => 'Desk', 'category_id' => 2, 'quantity' => 1, 'components' => [['name' => 'PSU', 'quantity' => 1]]]], $codeCategories, false);
doc_check('live rows group under the main category and carry short-name code before included details', $codeRows[0]['category'] === 'Control' && $codeRows[0]['category_code'] === 'CONSOLE - DIGITAL' && $codeRows[0]['details'] === ['Includes 1 × PSU']
    && document_row_details($codeRows[0]) === ['CONSOLE - DIGITAL', 'Includes 1 × PSU']);
$frozenRows = document_rows([['asset_type_id' => 5, 'name' => 'Desk', 'category_id' => 2, 'category_name' => 'Frozen', 'quantity' => 1]], $codeCategories, false);
doc_check('frozen row category heading keeps only its main category and derives a short-name code', $frozenRows[0]['category'] === 'Frozen'
    && $frozenRows[0]['category_code'] === 'CONSOLE - DIGITAL' && document_row_details($frozenRows[0]) === ['CONSOLE - DIGITAL']);
$recordedRows = document_rows([['asset_type_id' => 5, 'name' => 'Desk', 'category_id' => 2, 'category_name' => 'Frozen', 'category_code' => 'OLD-CODE', 'quantity' => 1]], $codeCategories, false);
doc_check('old recorded category codes are replaced by short names only', $recordedRows[0]['category_code'] === 'CONSOLE - DIGITAL');
$codeData = ['show' => 'S', 'contact' => '', 'contact_label' => 'Contact', 'business' => 'B', 'business_address' => '', 'dates' => 'D', 'reference' => 'R', 'barcode' => '', 'finance' => false, 'rows' => $codeRows];
$referenceCodeHtml = document_render(document_defaults('pick-receipt'), $codeData);
$legacyCodeDefinition = document_defaults('pick-receipt');
$legacyCodeDefinition['styles']['layout'] = 'legacy';
$legacyCodeHtml = document_render($legacyCodeDefinition, $codeData);
// Printed and downloaded paperwork uses narrow margins and aligns headers with data.
$documentCss = file_get_contents(__DIR__ . '/documents.css');
doc_check('browser print uses narrow page margins and full paper width', str_contains($documentCss, '@page{size:auto;margin:8mm}') && !str_contains($documentCss, 'margin:15mm')
    && str_contains($documentCss, '.document-print .document-paper{border:0;padding:0!important;margin:0;width:100%;max-width:none!important'));
doc_check('PDF download uses narrow page margins', str_contains(file_get_contents(__DIR__ . '/_documents.php'), "'@page{margin:8mm}") && !str_contains(file_get_contents(__DIR__ . '/_documents.php'), 'margin:15mm'));
doc_check('header and data cells share explicit alignment rules', str_contains($documentCss, '.document-paper table th,.document-paper table td{text-align:left;') && str_contains($documentCss, '.document-paper table .document-num{text-align:right}'));
$alignmentDefinition = document_defaults('pick-receipt');
foreach ([['reference', true], ['legacy', true], ['reference', false], ['legacy', false]] as [$alignmentLayout, $alignmentFinance]) {
    $alignmentDefinition['styles']['layout'] = $alignmentLayout;
    $alignmentHtml = document_render($alignmentDefinition, ['finance' => $alignmentFinance, 'rows' => [['category' => 'Control', 'name' => 'Desk', 'quantity' => 2, 'unit_cost' => 5, 'category_code' => 'CON']]] + $codeData);
    preg_match('/<tr class="document-column-header">(.*?)<\/tr>/s', $alignmentHtml, $alignmentHeader);
    preg_match('/<tr class="document-item">(.*?)<\/tr>/s', $alignmentHtml, $alignmentRow);
    preg_match_all('/<th class="([^"]+)" style="width:([\d.]+)%/', $alignmentHeader[1] ?? '', $alignmentTh);
    preg_match_all('/<td class="([^"]+)"/', $alignmentRow[1] ?? '', $alignmentTd);
    preg_match_all('/<col style="width:([\d.]+)%">/', $alignmentHtml, $alignmentCols);
    doc_check("$alignmentLayout " . ($alignmentFinance ? 'finance' : 'no-finance') . ' header cells match data column alignment and widths',
        $alignmentTh[1] && $alignmentTh[1] === $alignmentTd[1] && $alignmentTh[2] === $alignmentCols[1] && in_array('document-num', $alignmentTd[1], true));
}
doc_check('reference description column shows category code before includes', str_contains($referenceCodeHtml, 'CONSOLE - DIGITAL<br />' . "\n" . 'Includes 1 × PSU'));
doc_check('legacy description line shows category code before includes', str_contains($legacyCodeHtml, 'Desk<br><small>CONSOLE - DIGITAL<br>Includes 1 × PSU</small>'));

$noteDefinition = document_defaults('pull-sheet');
doc_check('notes column defaults off for built-in and older templates', !$noteDefinition['styles']['notes_column']
    && !document_definition(['styles' => ['font' => 'sans-serif', 'size' => 9, 'accent' => '#066fd1', 'align' => 'left'], 'blocks' => [['type' => 'items', 'text' => '']]])['styles']['notes_column']);
$invalidNotes = $noteDefinition;
$invalidNotes['styles']['notes_column'] = 'true';
try {
    document_definition($invalidNotes);
    doc_check('notes column requires a boolean', false);
} catch (InvalidArgumentException) {
    doc_check('notes column requires a boolean', true);
}
$longNote = str_repeat('Long-note-', 150) . "\n" . str_repeat('More-', 50) . '<end>';
$noteRows = [['category' => 'Control', 'name' => 'Desk', 'quantity' => 2, 'quantity_delta' => 1, 'quantity_label' => '2 (+1)',
    'unit_cost' => 5, 'note' => $longNote, 'details' => ['Cable']]];
foreach (['reference', 'legacy'] as $layout) {
    foreach ([false, true] as $finance) {
        $noteDefinition['styles'] = array_replace($noteDefinition['styles'], ['layout' => $layout, 'notes_column' => true,
            'show_notes' => true, 'highlight_notes' => true, 'highlight_changes' => true, 'note_color' => '#123456',
            'increase_color' => '#abcdef', 'decrease_color' => '#ff0000', 'cell_padding' => 0, 'table_header_mode' => 'top']);
        $noteData = ['finance' => $finance, 'rows' => $noteRows] + $codeData;
        $html = document_render($noteDefinition, $noteData);
        $preview = document_render($noteDefinition, $noteData, ['editor' => true]);
        $dom = new DOMDocument();
        $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($dom);
        $headers = $xpath->query('//tr[contains(@class,"document-column-header")]/th');
        $items = $xpath->query('//tr[contains(@class,"document-item")]');
        $cols = $xpath->query('//div[contains(@class,"document-block-items")]//col');
        $expectedCount = ($finance ? ($layout === 'reference' ? 5 : 4) : ($layout === 'reference' ? 4 : 2)) + 1;
        $last = $headers->item($expectedCount - 1);
        $qty = $headers->item($expectedCount - 2);
        $noteText = '';
        $aligned = $headers->length === $expectedCount && $cols->length === $expectedCount;
        foreach ($items as $item) {
            $cells = $xpath->query('./td', $item);
            $aligned = $aligned && $cells->length === $expectedCount;
            foreach ($cells as $i => $cellNode) {
                $aligned = $aligned && $cellNode->getAttribute('class') === $headers->item($i)->getAttribute('class');
            }
            $noteText .= $cells->item($expectedCount - 1)->textContent;
        }
        foreach ($headers as $i => $headerNode) {
            preg_match('/width:([\d.]+)%/', $headerNode->getAttribute('style'), $headerWidth);
            preg_match('/width:([\d.]+)%/', $cols->item($i)->getAttribute('style'), $colWidth);
            $aligned = $aligned && ($headerWidth[1] ?? null) === ($colWidth[1] ?? null);
        }
        $prefix = "$layout " . ($finance ? 'finance' : 'no finance');
        doc_check("$prefix notes headers and continuations align", $aligned && $items->length > 1 && $last->textContent === 'Notes'
            && $qty->textContent === ($layout === 'reference' ? 'Qty.' : 'Total qty')
            && $xpath->query('//tr[contains(@class,"document-category")]/th')->item(0)->getAttribute('colspan') === (string) $expectedCount);
        $quantityPadded = str_contains($qty->getAttribute('style'), 'padding-right:12px;') && str_contains($qty->getAttribute('style'), 'padding-left:12px;');
        $contexts = 0;
        foreach ($items as $index => $item) {
            $cells = $xpath->query('./td', $item);
            $quantityPadded = $quantityPadded && str_contains($cells->item($expectedCount - 2)->getAttribute('style'), 'padding-right:12px;')
                && str_contains($cells->item($expectedCount - 2)->getAttribute('style'), 'padding-left:12px;');
            if ($index > 0) {
                $quantityPadded = $quantityPadded && $cells->item($expectedCount - 2)->textContent === '';
            }
            $contexts += $xpath->query('.//small[@class="document-item-context" and text()="Desk"]', $item)->length;
        }
        doc_check("$prefix quantity and notes have matching header/data spacing", $quantityPadded);
        doc_check("$prefix notes-only continuations repeat item context", $contexts > 0);
        doc_check("$prefix long notes escape and survive continuations without duplication", $noteText === $longNote
            && str_contains($html, '&lt;') && str_contains($html, '&gt;') && !str_contains($html, '<end>') && !str_contains($html, 'Note: ') && str_contains($html, 'document-continuation'));
        doc_check("$prefix notes mode preserves highlights and preview", str_contains($html, 'document-has-note')
            && str_contains($html, 'document-change-increase') && str_contains($html, 'border-left:4px solid #abcdef;')
            && str_contains($html, document_tint('#123456', '#ffffff', .18)) && str_contains($preview, 'border-left:4px solid #abcdef;')
            && str_contains($preview, '&gt;') && !str_contains($preview, '<end>'));
        doc_check("$prefix finance columns remain permission dependent", $finance ? str_contains($html, $layout === 'reference' ? 'Item Cost' : 'Unit cost') : !str_contains($html, 'Item Cost') && !str_contains($html, 'Unit cost') && !str_contains($html, '5.00'));
        $hiddenDefinition = $noteDefinition;
        $hiddenDefinition['styles']['show_notes'] = false;
        $hidden = document_render($hiddenDefinition, $noteData);
        doc_check("$prefix hidden note content keeps optional highlight", !str_contains($hidden, '&lt;end&gt;') && str_contains($hidden, 'document-has-note') && str_contains($hidden, '>Notes</th>'));
        $empty = document_render($noteDefinition, ['finance' => $finance, 'rows' => []] + $codeData);
        doc_check("$prefix empty table colspan includes notes", str_contains($empty, 'colspan="' . $expectedCount . '"') && str_contains($empty, 'No equipment recorded.'));
        $noColumn = $noteDefinition;
        $noColumn['styles']['notes_column'] = false;
        $noColumnHtml = document_render($noColumn, $noteData);
        doc_check("$prefix legacy inline notes preserved", str_contains($noColumnHtml, 'Note: Long-note-') && !str_contains($noColumnHtml, '>Notes</th>'));
        if (!$finance) {
            doc_check("$prefix last quantity padded even at zero padding", substr_count($noColumnHtml, 'padding-right:12px;') >= 2);
        }
        $shortData = ['finance' => $finance, 'rows' => [[
            'category' => 'Control', 'name' => 'Desk', 'quantity' => 2, 'unit_cost' => 5, 'note' => "First line\nSecond <line>",
        ]]] + $codeData;
        $shortHtml = document_render($noteDefinition, $shortData);
        doc_check("$prefix short multiline note stays together and escaped", substr_count($shortHtml, 'class="document-item') === 1
            && str_contains($shortHtml, "First line<br />\nSecond &lt;line&gt;") && !str_contains($shortHtml, 'document-item-context'));
    }
    $fragmentDefinition = $noteDefinition;
    $fragmentDefinition['styles']['layout'] = $layout;
    $longName = str_repeat('Long item ', 60) . '<last name>';
    $fragmentRow = ['name' => $longName, 'note' => str_repeat('N', 3000), 'details' => []];
    $fragments = document_item_fragments($fragmentRow, $fragmentDefinition['styles'], $fragmentDefinition['blocks'][3]);
    $reassembledName = implode('', array_column($fragments, 'name'));
    $reassembledNote = implode('', array_column($fragments, 'note'));
    $validContexts = true;
    $contextCount = 0;
    foreach ($fragments as $fragment) {
        if ($fragment['context'] !== '') {
            $contextCount++;
            $validContexts = $validContexts && $fragment['continuation'] && $fragment['name'] === ''
                && $fragment['description'] === '' && $fragment['note'] !== ''
                && mb_strlen($fragment['context']) < mb_strlen($longName);
        }
    }
    doc_check("$layout split long names and notes retain all data and use bounded context only on notes-only rows",
        $reassembledName === $longName && $reassembledNote === $fragmentRow['note'] && $validContexts && $contextCount > 0);
    $manyLines = implode("\n", array_fill(0, 40, 'line <x>'));
    $fragmentRow = ['name' => '<Desk>', 'note' => $manyLines, 'details' => []];
    $fragments = document_item_fragments($fragmentRow, $fragmentDefinition['styles'], $fragmentDefinition['blocks'][3]);
    $contextData = ['finance' => false, 'rows' => [$fragmentRow + ['category' => 'A', 'quantity' => 1]]] + $codeData;
    $contextHtml = document_render($fragmentDefinition, $contextData);
    doc_check("$layout multiline notes preserve line breaks across fragments and escape repeated context",
        count($fragments) > 1 && implode('', array_column($fragments, 'note')) === $manyLines
        && str_contains($contextHtml, '<small class="document-item-context">&lt;Desk&gt;</small>')
        && !str_contains($contextHtml, '<Desk>'));
    $fragmentDefinition['styles']['cell_padding'] = 16;
    $paddedHtml = document_render($fragmentDefinition, $contextData, ['editor' => true]);
    doc_check("$layout configured larger quantity padding is retained in preview", str_contains($paddedHtml, 'padding-right:16px;')
        && !str_contains($paddedHtml, 'padding-right:8px;'));
}
$highlightDefinition = $noteDefinition;
$highlightDefinition['styles']['highlight_notes'] = false;
$highlightData = ['finance' => false, 'rows' => [
    ['category' => 'Control', 'name' => 'Up', 'quantity' => 1, 'quantity_delta' => 1, 'note' => 'Note'],
    ['category' => 'Control', 'name' => 'Down', 'quantity' => 1, 'quantity_delta' => -1],
    ['category' => 'Control', 'name' => 'Removed', 'quantity' => 0, 'removed' => true],
]] + $codeData;
$highlightHtml = document_render($highlightDefinition, $highlightData);
doc_check('notes column uses configured increase and decrease highlights when note highlighting is off',
    str_contains($highlightHtml, document_tint('#abcdef', '#ffffff', .15))
    && str_contains($highlightHtml, document_tint('#ff0000', '#ffffff', .15))
    && substr_count($highlightHtml, 'document-change-decrease') === 2 && !str_contains($highlightHtml, 'document-has-note'));
$highlightDefinition['styles']['highlight_changes'] = false;
$highlightDefinition['styles']['highlight_notes'] = true;
$highlightHtml = document_render($highlightDefinition, $highlightData);
doc_check('notes column supports note highlight without change highlights',
    str_contains($highlightHtml, 'document-has-note') && !str_contains($highlightHtml, 'document-change-') && !str_contains($highlightHtml, 'border-left:4px'));
if (document_pdf_available()) {
    foreach (['reference', 'legacy'] as $layout) {
        $pdfDefinition = $noteDefinition;
        $pdfDefinition['styles']['layout'] = $layout;
        $pdfData = ['finance' => true, 'rows' => [[
            'category' => 'A', 'name' => 'Long note', 'quantity' => 1, 'unit_cost' => 5,
            'note' => str_repeat('note text ', 1000) . 'END-OF-NOTES',
        ]]] + $codeData;
        $pdf = document_pdf_bytes($pdfDefinition, $pdfData);
        $pdfText = '';
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $pdf, $streams);
        foreach ($streams[1] as $stream) {
            $decoded = @gzuncompress($stream);
            if ($decoded !== false) {
                $pdfText .= str_replace("\0", '', $decoded);
            }
        }
        doc_check("$layout PDF continues long notes through final marker", str_starts_with($pdf, '%PDF-')
            && preg_match('/\/Count\s+([2-9]|\d{2,})\b/', $pdf) === 1 && str_contains($pdfText, 'END-OF-NOTES'));
    }
}
$pdo->exec("ALTER TABLE asset_categories ADD COLUMN short_name TEXT");
DB::update('asset_categories', ['short_name' => 'LX'], ['id' => 1]);
DB::update('asset_categories', ['short_name' => 'FIX'], ['id' => 2]);
DB::insert('project_asset_operations', ['id' => 71, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'qc', 'quantity' => 1, 'receipt_json' => json_encode(['product' => 'Live category item'])]);
$liveCodeData = document_data(1, 'qc-receipt', 0, 71);
doc_check('live document data derives category code from short names, abbreviating blanks like category settings', ($liveCodeData['rows'][0]['category_code'] ?? '') === 'LX - FIX - LED');
doc_check('historical revision derives category descriptions from short names only', (document_data(1, 'shop-order', 10)['rows'][0]['category_code'] ?? '') === 'LX - FIX - LED');

// Default template per action.
DB::insert('document_templates', ['id' => 60, 'name' => 'Branded pick', 'kind' => 'pick-receipt', 'definition_json' => json_encode(document_defaults('pick-receipt')), 'version' => 1]);
DB::insert('document_templates', ['id' => 61, 'name' => 'Other return', 'kind' => 'return-receipt', 'definition_json' => json_encode(document_defaults('return-receipt')), 'version' => 1]);
doc_check('missing defaults table falls back to built-in', document_default_key('pick-receipt') === 'builtin:pick-receipt');
$pdo->exec("CREATE TABLE document_template_defaults(kind TEXT PRIMARY KEY, template_key TEXT NOT NULL, updated_by INTEGER, updated_at TEXT)");
doc_check('unset default is built-in', document_default_key('pick-receipt') === 'builtin:pick-receipt' && document_resolve_key('default:pick-receipt') === 'builtin:pick-receipt');
document_set_default('pick-receipt', '60', 1);
doc_check('configured custom default resolves', document_default_key('pick-receipt') === '60' && document_template('default:pick-receipt')['name'] === 'Branded pick');
doc_check('explicit template still wins over the default', document_template('builtin:pick-receipt')['id'] === 0);
foreach ([['pick-receipt', '61'], ['pick-receipt', '999'], ['pick-receipt', 'builtin:return-receipt'], ['pick-receipt', '60 OR 1=1'], ['unknown-kind', 'builtin:unknown-kind']] as [$kind, $key]) {
    try {
        document_set_default($kind, $key);
        doc_check('reject mismatched default ' . $kind . ' ' . $key, false);
    } catch (InvalidArgumentException) {
        doc_check('reject mismatched default ' . $kind . ' ' . $key, document_default_key('pick-receipt') === '60');
    }
}
try {
    document_resolve_key('default:not-a-kind');
    doc_check('unknown default kind is 404', false);
} catch (HttpException $ex) {
    doc_check('unknown default kind is 404', $ex->status === 404);
}
DB::update('document_templates', ['kind' => 'return-receipt'], ['id' => 60]);
doc_check('stale default whose template changed kind falls back to built-in', document_default_key('pick-receipt') === 'builtin:pick-receipt');
DB::update('document_templates', ['kind' => 'pick-receipt'], ['id' => 60]);
DB::insert('project_asset_operations', ['id' => 70, 'project_id' => 1, 'asset_id' => 1, 'operation' => 'pick', 'quantity' => 1, 'receipt_json' => json_encode(['product' => 'Default picked'])]);
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET = ['template' => 'default:pick-receipt', 'project_id' => 1, 'operation_id' => 70];
ob_start();
require __DIR__ . '/documents/index.php';
$defaultRouteHtml = ob_get_clean();
doc_check('receipt link without explicit template uses configured default', str_contains($defaultRouteHtml, '<option value="60" selected>') && str_contains($defaultRouteHtml, 'Default picked'));
document_set_default('pick-receipt', 'builtin:pick-receipt');
doc_check('choosing built-in clears the stored default', DB::value('SELECT COUNT(*) FROM document_template_defaults') == 0);
document_set_default('pick-receipt', '60');
$_GET = [];
$pdo->exec("ALTER TABLE document_templates ADD COLUMN updated_at TEXT");
ob_start();
require __DIR__ . '/templates/index.php';
$templatesHtml = ob_get_clean();
doc_check('templates list offers per-action defaults with same-kind options only', str_contains($templatesHtml, 'name="defaults[pick-receipt]"') && str_contains($templatesHtml, '<option value="60" selected>Branded pick</option>')
    && preg_match('/name="defaults\[pick-receipt\]">(.*?)<\/select>/s', $templatesHtml, $pickSelect) === 1 && !str_contains($pickSelect[1], 'value="61"')
    && str_contains($templatesHtml, 'Default</span>'));
doc_check('scanner links finished session receipts instead of a per-scan log', str_contains(file_get_contents(APP_ROOT . '/modules/projects/shows/_tab_scan.php'), "url('operations/receipts/'") && !str_contains(file_get_contents(APP_ROOT . '/modules/projects/shows/_tab_scan.php'), 'scanReceipts'));

// Individually positioned elements.
foreach (array_keys(document_element_keys()) as $type) {
    $layoutDefinition = document_defaults('pull-sheet');
    $layoutDefinition['blocks'][] = ['type' => $type, 'text' => 'Positioned', 'layout' => document_element_defaults($type)];
    doc_check('default element layout validates ' . $type, document_definition($layoutDefinition)['blocks'][7]['layout'] === document_element_defaults($type));
}
$badLayouts = [
    'items block' => ['type' => 'items', 'layout' => ['height' => 50, 'elements' => []]],
    'unknown key' => ['type' => 'heading', 'layout' => ['height' => 50, 'elements' => [['key' => 'script', 'x' => 0, 'y' => 0, 'w' => 10]]]],
    'key from other block' => ['type' => 'totals', 'layout' => ['height' => 50, 'elements' => [['key' => 'business', 'x' => 0, 'y' => 0, 'w' => 10]]]],
    'duplicate key' => ['type' => 'totals', 'layout' => ['height' => 50, 'elements' => [['key' => 'total_quantity', 'x' => 0, 'y' => 0, 'w' => 10], ['key' => 'total_quantity', 'x' => 5, 'y' => 0, 'w' => 10]]]],
    'off page' => ['type' => 'totals', 'layout' => ['height' => 50, 'elements' => [['key' => 'total_quantity', 'x' => 60, 'y' => 0, 'w' => 50]]]],
    'negative' => ['type' => 'totals', 'layout' => ['height' => 50, 'elements' => [['key' => 'total_quantity', 'x' => -1, 'y' => 0, 'w' => 10]]]],
    'fraction' => ['type' => 'totals', 'layout' => ['height' => 50, 'elements' => [['key' => 'total_quantity', 'x' => 1.5, 'y' => 0, 'w' => 10]]]],
    'css injection align' => ['type' => 'totals', 'layout' => ['height' => 50, 'elements' => [['key' => 'total_quantity', 'x' => 0, 'y' => 0, 'w' => 10, 'align' => 'left;background:url(x)']]]],
    'tiny size' => ['type' => 'totals', 'layout' => ['height' => 50, 'elements' => [['key' => 'total_quantity', 'x' => 0, 'y' => 0, 'w' => 10, 'size' => 3]]]],
    'string bool' => ['type' => 'totals', 'layout' => ['height' => 50, 'elements' => [['key' => 'total_quantity', 'x' => 0, 'y' => 0, 'w' => 10, 'bold' => 'yes']]]],
    'huge height' => ['type' => 'totals', 'layout' => ['height' => 5000, 'elements' => []]],
    'missing height' => ['type' => 'totals', 'layout' => ['elements' => []]],
    'object elements' => ['type' => 'totals', 'layout' => ['height' => 50, 'elements' => ['a' => ['key' => 'total_quantity', 'x' => 0, 'y' => 0, 'w' => 10]]]],
];
foreach ($badLayouts as $label => $block) {
    $invalid = document_defaults('pull-sheet');
    if ($block['type'] === 'items') {
        $invalid['blocks'][3]['layout'] = $block['layout'];
    } else {
        $invalid['blocks'][] = ['type' => $block['type'], 'text' => '', 'layout' => $block['layout']];
    }
    try {
        document_definition($invalid);
        doc_check('reject element layout ' . $label, false);
    } catch (InvalidArgumentException) {
        doc_check('reject element layout ' . $label, true);
    }
}
$stripped = document_defaults('pull-sheet');
$stripped['blocks'][0]['layout'] = ['height' => 60, 'extra' => '<b>', 'elements' => [['key' => 'business', 'x' => 2, 'y' => 3, 'w' => 40, 'style' => 'color:red', 'onclick' => 'x()']]];
$normalizedLayout = document_definition($stripped)['blocks'][0]['layout'];
doc_check('unknown element fields are dropped and defaults filled', $normalizedLayout === ['height' => 60, 'elements' => [['key' => 'business', 'x' => 2, 'y' => 3, 'w' => 40, 'align' => 'left', 'size' => 0, 'bold' => false, 'hidden' => false]]]);
$positioned = document_defaults('pull-sheet');
$positioned['blocks'][0]['layout'] = document_element_defaults('heading');
$positionedData = $codeData + [];
$positionedData['business'] = 'Evil <script>alert(1)</script> Co';
$positionedData['business_address'] = "1 Road\nTown";
$positionedHtml = document_render($positioned, $positionedData);
doc_check('positioned heading elements render absolutely on the grid', str_contains($positionedHtml, 'class="document-element-layout" style="position:relative;height:100px;')
    && str_contains($positionedHtml, 'class="document-element document-element-business" style="position:absolute;left:0%;top:0px;width:33%;text-align:left;line-height:1.2;font-weight:bold;"')
    && str_contains($positionedHtml, 'document-element-show" style="position:absolute;left:34%;top:0px;width:32%;text-align:center;')
    && str_contains($positionedHtml, 'document-element-address" style="position:absolute;left:0%;top:18px;'));
doc_check('positioned heading replaces legacy three-column header for that block only', !str_contains($positionedHtml, 'document-business-header') && str_contains($positionedHtml, '>Description</th>'));
doc_check('positioned element text is escaped', str_contains($positionedHtml, 'Evil &lt;script&gt;') && !str_contains($positionedHtml, '<script>') && str_contains($positionedHtml, '1 Road<br />'));
doc_check('hidden and finance-only elements are omitted', !str_contains($positionedHtml, 'document-element-reference') && !str_contains($positionedHtml, 'document-element-line_total'));
doc_check('legacy templates without element layouts never emit positioned markup', !str_contains($referenceCodeHtml, 'document-element') && !str_contains($legacyCodeHtml, 'position:absolute'));
$positioned['blocks'][] = ['type' => 'totals', 'text' => '', 'layout' => ['height' => 30, 'elements' => [['key' => 'total_quantity', 'x' => 50, 'y' => 10, 'w' => 50, 'align' => 'right', 'size' => 14, 'bold' => false, 'hidden' => false]]]];
doc_check('per-element size and alignment honoured', str_contains(document_render($positioned, $positionedData), 'left:50%;top:3px;width:50%;text-align:right;line-height:1.2;font-size:14pt;">Total quantity: 1</div>'));
if (document_pdf_available()) {
    $positionedPdf = document_pdf_bytes($positioned, $positionedData);
    doc_check('positioned layout produces real PDF', str_starts_with($positionedPdf, '%PDF-') && strlen($positionedPdf) > 1000);
}
$revisionBefore = ['project' => ['name' => 'Revision quantity fixture'], 'lines' => [
    ['asset_type_id' => 1, 'name' => 'Changed product', 'category_name' => 'Frozen', 'required_quantity' => 5, 'spare_quantity' => 2, 'rental_price' => 10],
    ['asset_type_id' => 77, 'name' => 'Removed product', 'category_name' => 'Frozen', 'required_quantity' => 3, 'spare_quantity' => 1, 'rental_price' => 987],
]];
$revisionAfter = ['project' => ['name' => 'Revision quantity fixture'], 'lines' => [
    ['asset_type_id' => 1, 'name' => 'Changed product', 'category_name' => 'Frozen', 'required_quantity' => 8, 'spare_quantity' => 1, 'rental_price' => 20],
    ['asset_type_id' => 78, 'name' => 'Added product', 'category_name' => 'Frozen', 'required_quantity' => 2, 'spare_quantity' => 0, 'rental_price' => 5],
]];
DB::insert('project_order_revisions', ['id' => 101, 'project_id' => 1, 'revision_number' => 101, 'snapshot_json' => json_encode($revisionBefore)]);
DB::insert('project_order_revisions', ['id' => 102, 'project_id' => 1, 'revision_number' => 102, 'snapshot_json' => json_encode($revisionAfter)]);
foreach (['shop-order', 'pull-sheet'] as $kind) {
    $revisionData = document_data(1, $kind, 102);
    $changedBreakdown = array_values(array_filter($revisionData['rows'], fn ($r) => $r['name'] === 'Changed product'))[0];
    $removedBreakdown = array_values(array_filter($revisionData['rows'], fn ($r) => !empty($r['removed'])))[0];
    doc_check($kind . ' frozen revised and removed rows retain accurate required/spare quantities',
        $changedBreakdown['required_quantity'] === 8 && $changedBreakdown['spare_quantity'] === 1
        && $removedBreakdown['required_quantity'] === 0 && $removedBreakdown['spare_quantity'] === 0);
    doc_check($kind . ' quantity comparison includes removed products', count($revisionData['rows']) === 3);
    doc_check($kind . ' identifies immediately preceding revision', str_contains($revisionData['reference'], 'compared with revision #101'));
    foreach (['reference', 'legacy'] as $layout) {
        $definition = document_defaults($kind);
        $definition['styles']['layout'] = $layout;
        $revisionHtml = document_render($definition, $revisionData);
        doc_check($kind . ' ' . $layout . ' shows new counts with the delta only in the quantity column (like the order page)',
            str_contains($revisionHtml, '9 (+2)') && !str_contains($revisionHtml, 'Required: 8') && !str_contains($revisionHtml, 'Spare: 1 (-1)'));
        doc_check($kind . ' ' . $layout . ' removed rows show dashes instead of costs', $layout === 'legacy' ? substr_count($revisionHtml, '>—</td>') >= 2 : substr_count($revisionHtml, '>—</td>') >= 1);
        doc_check($kind . ' ' . $layout . ' keeps removed identity at zero without historical pricing',
            str_contains($revisionHtml, 'Removed product') && str_contains($revisionHtml, '0 (-4)') && !str_contains($revisionHtml, '987'));
    }
    doc_check($kind . ' totals use only current quantities and prices', array_sum(array_column($revisionData['rows'], 'quantity')) === 11
        && array_sum(array_map(fn ($row) => $row['quantity'] * ($row['unit_cost'] ?? 0), $revisionData['rows'])) === 190.0);
}
$invoiceRows = document_data(1, 'invoice', 102)['rows'];
doc_check('invoice quantities and prices are not changed by comparison rows', count($invoiceRows) === 2 && !isset($invoiceRows[0]['quantity_label']));
doc_check('document comparison never rewrites historical snapshot', DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=101') === json_encode($revisionBefore));
$restrictedRows = document_rows([['asset_type_id' => 77, 'name' => 'Removed product', 'quantity' => 0, 'removed' => true,
    'required_quantity' => 0, 'spare_quantity' => 0, 'required_delta' => -3, 'spare_delta' => -1, 'quantity_delta' => -4, 'unit_cost' => 987]], [], false);
doc_check('removed document rows preserve financial redaction', !array_key_exists('unit_cost', $restrictedRows[0]) && $restrictedRows[0]['quantity_label'] === '0 (-4)');
$csvProcess = proc_open([PHP_BINARY, __FILE__, '--revision-csv'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $csvPipes, APP_ROOT);
fclose($csvPipes[0]);
$revisionCsv = stream_get_contents($csvPipes[1]);
$revisionCsvError = stream_get_contents($csvPipes[2]);
fclose($csvPipes[1]);
fclose($csvPipes[2]);
doc_check('revision CSV exports annotated counts and removed products without past prices', proc_close($csvProcess) === 0 && $revisionCsvError === ''
    && str_contains($revisionCsv, '9 (+2)') && str_contains($revisionCsv, 'Required: 8; Spare: 1')
    && str_contains($revisionCsv, 'Removed') && str_contains($revisionCsv, '0 (-4)') && !str_contains($revisionCsv, '987'));
// ---- Visual editor features: new style fields, header presets, logo, highlights, notes, preview endpoint ----
$base = document_defaults('pull-sheet');
$invalid = function (array $patch) use ($base): bool {
    $definition = $base;
    $definition['styles'] = array_replace($definition['styles'], $patch);
    try {
        document_definition($definition);
        return false;
    } catch (InvalidArgumentException) {
        return true;
    }
};
doc_check('new style fields reject bad values', $invalid(['header_style' => 'neon']) && $invalid(['logo_position' => 'top']) && $invalid(['logo_height' => 8])
    && $invalid(['logo_height' => 400]) && $invalid(['table_header_mode' => 'sometimes']) && $invalid(['show_logo' => 'yes']) && $invalid(['show_notes' => 1])
    && $invalid(['increase_color' => 'green']) && $invalid(['note_color' => '#12345']) && $invalid(['column_labels' => ['a', 'b']])
    && $invalid(['reference_labels' => ['a', 'b', 'c', 'd', str_repeat('x', 41)]]) && $invalid(['column_labels' => ['a', "b\n", 'c', 'd']]));
$custom = $base;
$custom['styles'] = array_replace($custom['styles'], ['header_style' => 'band', 'show_logo' => true, 'logo_position' => 'right', 'logo_height' => 64,
    'table_header_mode' => 'top', 'show_categories' => false, 'increase_color' => '#AABBCC', 'show_deltas' => false]);
$validated = document_definition($custom);
doc_check('new style fields accepted and colours normalised', $validated['styles']['header_style'] === 'band' && $validated['styles']['logo_height'] === 64
    && $validated['styles']['increase_color'] === '#aabbcc' && $validated['styles']['show_categories'] === false && $validated['styles']['table_header_mode'] === 'top');
$legacyStored = $base;
foreach (['header_style', 'show_logo', 'logo_position', 'logo_height', 'table_header_mode', 'show_categories', 'column_labels', 'reference_labels', 'show_deltas',
    'highlight_changes', 'increase_color', 'decrease_color', 'show_notes', 'highlight_notes', 'note_color'] as $field) {
    unset($legacyStored['styles'][$field]);
}
$legacyDefinition = document_definition($legacyStored);
doc_check('saved templates without new fields default to the legacy look', $legacyDefinition['styles']['header_style'] === 'classic' && !$legacyDefinition['styles']['show_logo']
    && !$legacyDefinition['styles']['highlight_changes'] && !$legacyDefinition['styles']['show_notes'] && !$legacyDefinition['styles']['highlight_notes'] && $legacyDefinition['styles']['show_deltas']);
$sample = document_sample_data();
doc_check('example data has an increase, a decrease, a removed row and notes', count(array_filter($sample['rows'], fn ($r) => ($r['quantity_delta'] ?? 0) > 0)) >= 1
    && count(array_filter($sample['rows'], fn ($r) => !empty($r['removed']))) === 1 && count(array_filter($sample['rows'], fn ($r) => trim((string) ($r['note'] ?? '')) !== '')) >= 1);
$legacySampleHtml = document_render($legacyDefinition, $sample);
doc_check('legacy templates show deltas but no highlights or notes', str_contains($legacySampleHtml, '6 (+2)') && !str_contains($legacySampleHtml, 'document-change-')
    && !str_contains($legacySampleHtml, 'document-has-note') && !str_contains($legacySampleHtml, 'Note:') && !str_contains($legacySampleHtml, 'document-logo'));
doc_check('normal renders carry no editor data attributes', !str_contains($legacySampleHtml, 'data-block-index') && !str_contains($legacySampleHtml, 'data-element-key')
    && !str_contains(document_render(document_defaults('shop-order'), $sample), 'data-block-'));
$hl = $base;
$hl['styles'] = array_replace($hl['styles'], ['highlight_changes' => true, 'highlight_notes' => true, 'show_notes' => true, 'alternate_rows' => false, 'row_background' => '#ffffff']);
$hlHtml = document_render($hl, $sample);
$inc = document_tint('#2fb344', '#ffffff', .15);
$dec = document_tint('#d63939', '#ffffff', .15);
$noteTint = document_tint('#206bc4', '#ffffff', .18);
doc_check('increase rows use the increase tint', (bool) preg_match('/<tr class="document-item document-change-increase">.*?background:' . preg_quote($inc, '/') . '"/s', $hlHtml));
doc_check('removed rows use the decrease tint', (bool) preg_match('/<tr class="document-item document-change-decrease">.*?background:' . preg_quote($dec, '/') . '"/s', $hlHtml));
doc_check('note highlight wins and the change becomes a left border on the first cell', str_contains($hlHtml, 'document-change-decrease document-has-note')
    && str_contains($hlHtml, 'background:' . $noteTint . ';border-left:4px solid #d63939;"') && substr_count($hlHtml, 'border-left:4px') === 1);
doc_check('notes are printed under the item when enabled and escaped', str_contains($hlHtml, 'Note: ') && !str_contains($hlHtml, '<script'));
doc_check('tints are solid hex colours for Dompdf', preg_match('/^#[0-9a-f]{6}$/', $inc) === 1 && $inc !== '#ffffff');
$plain = $hl;
$plain['styles'] = array_replace($plain['styles'], ['show_deltas' => false, 'show_notes' => false, 'highlight_changes' => false, 'highlight_notes' => false]);
$plainHtml = document_render($plain, $sample);
doc_check('show_deltas and show_notes off give plain quantities without notes', !str_contains($plainHtml, '(+2)') && !str_contains($plainHtml, '(-1)') && !str_contains($plainHtml, 'Note:')
    && !str_contains($plainHtml, 'document-change-') && str_contains($plainHtml, '>6</td>'));
$tables = $base;
$tables['styles'] = array_replace($tables['styles'], ['table_header_mode' => 'hidden', 'show_categories' => false]);
$hiddenHtml = document_render($tables, $sample);
doc_check('table header hidden and category rows off', !str_contains($hiddenHtml, '<th class="document-center"') && !str_contains($hiddenHtml, 'document-category'));
$tables['styles']['table_header_mode'] = 'top';
$tables['styles']['show_categories'] = true;
$tables['styles']['reference_labels'] = ['#', 'Code', 'Kit <b>', 'Count', 'Cost'];
$topHtml = document_render($tables, $sample);
doc_check('table header once at top with custom escaped labels', substr_count($topHtml, '<thead>') === 1 && substr_count($topHtml, '>Kit &lt;b&gt;</th>') === 1 && !str_contains($topHtml, '<b></th>'));
$tables['styles']['table_header_mode'] = 'repeat';
doc_check('table header repeated under each category', substr_count(document_render($tables, $sample), '>Kit &lt;b&gt;</th>') === 2);
foreach (document_header_styles() as $preset => $label) {
    $headed = $base;
    $headed['styles']['header_style'] = $preset;
    $presetHtml = document_render($headed, $sample);
    doc_check('header preset ' . $preset . ' renders without flex/grid', !preg_match('/display:\s*(flex|grid)/', $presetHtml)
        && ($preset === 'classic' ? str_contains($presetHtml, 'document-business-header') : str_contains($presetHtml, 'document-header-' . $preset)));
}
$png = __DIR__ . '/.test-logo.png';
$gd = function_exists('imagecreatetruecolor');
file_put_contents($png, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='));
$fake = __DIR__ . '/.test-logo-fake.png';
file_put_contents($fake, '<svg xmlns="http://www.w3.org/2000/svg"></svg>');
try {
    $uri = document_logo_uri($png);
    doc_check('logo file becomes a base64 data URI', str_starts_with($uri, 'data:image/png;base64,'));
    doc_check('non-raster logo rejected', document_logo_uri($fake) === '' && document_logo_uri(__DIR__ . '/missing.png') === '');
    $logoDef = $base;
    $logoDef['styles'] = array_replace($logoDef['styles'], ['show_logo' => true, 'logo_position' => 'center', 'logo_height' => 50]);
    $logoHtml = document_render($logoDef, $sample, ['logo_uri' => $uri]);
    doc_check('logo rendered at the top with the requested height and position', str_contains($logoHtml, 'src="' . $uri . '"') && str_contains($logoHtml, 'height:50px') && str_contains($logoHtml, 'text-align:center'));
    doc_check('untrusted logo URIs ignored', !str_contains(document_render($logoDef, $sample, ['logo_uri' => 'https://evil.test/x.png']), 'evil.test'));
    doc_check('missing logo shows placeholder only in the editor', str_contains(document_render($logoDef, $sample, ['editor' => true]), 'document-logo-placeholder')
        && !str_contains(document_render($logoDef, $sample), 'document-logo-placeholder'));
    doc_check('logo hidden when show_logo is off', !str_contains(document_render($base, $sample, ['logo_uri' => $uri]), $uri));
    $blockDef = $base;
    $blockDef['blocks'][] = ['type' => 'logo', 'text' => ''];
    $blockDef['blocks'][] = ['type' => 'spacer', 'text' => ''];
    $blockDef = document_definition($blockDef);
    $blockHtml = document_render($blockDef, $sample, ['logo_uri' => $uri]);
    doc_check('logo and spacer blocks render', str_contains($blockHtml, 'src="' . $uri . '"') && str_contains($blockHtml, 'height:24px'));
    $heading = $logoDef;
    $heading['blocks'][0]['layout'] = document_element_defaults('heading');
    $positionedLogo = document_render(document_definition($heading), $sample, ['logo_uri' => $uri, 'editor' => true]);
    doc_check('positioned heading logo is a draggable element in editor mode', str_contains($positionedLogo, 'data-element-key="logo"') && str_contains($positionedLogo, $uri));
    doc_check('positioned layouts carry no element keys outside editor mode', !str_contains(document_render(document_definition($heading), $sample, ['logo_uri' => $uri]), 'data-element-key'));
} finally {
    @unlink($png);
    @unlink($fake);
}
$editorHtml = document_render($base, $sample, ['editor' => true]);
doc_check('editor mode adds block indexes and types', str_contains($editorHtml, 'data-block-index="0"') && str_contains($editorHtml, 'data-block-type="items"'));
DB::insert('projects', ['id' => 2, 'name' => 'Noted show', 'client_id' => 1, 'start_at' => '2026-02-01', 'end_at' => '2026-02-02']);
DB::insert('project_order_lines', ['project_id' => 2, 'asset_type_id' => 1, 'required_quantity' => 2, 'spare_quantity' => 0, 'rental_price' => 10, 'notes' => 'Bring <spare> lamps']);
DB::insert('projects', ['id' => 3, 'name' => 'Unordered show', 'client_id' => 1, 'start_at' => '2026-03-01', 'end_at' => '2026-03-02']);
DB::insert('project_orders', ['project_id' => 3, 'version' => 0, 'barcode' => 'SHOW-3']);
$noted = document_data(2, 'pull-sheet');
doc_check('current order line notes reach document rows', in_array('Bring <spare> lamps', array_column($noted['rows'], 'note'), true));
$revisionNoted = $revisionAfter;
$revisionNoted['lines'][0]['notes'] = 'Revision note';
DB::insert('project_order_revisions', ['id' => 103, 'project_id' => 1, 'revision_number' => 103, 'snapshot_json' => json_encode($revisionNoted)]);
doc_check('revision snapshot notes reach document rows', in_array('Revision note', array_column(document_data(1, 'pull-sheet', 103)['rows'], 'note'), true));
$notedDef = $base;
$notedDef['styles']['show_notes'] = true;
doc_check('order notes escaped in documents', str_contains(document_render($notedDef, $noted), 'Note: Bring &lt;spare&gt; lamps'));
$revisionNotes = document_rows([['asset_type_id' => 1, 'name' => 'A', 'quantity' => 1, 'notes' => ' Fragile '], ['asset_type_id' => 1, 'name' => 'A', 'quantity' => 2, 'notes' => 'Fragile']], [], true);
doc_check('duplicate notes collapse when rows are grouped', ($revisionNotes[0]['note'] ?? '') === 'Fragile');
try {
    document_preview_payload(str_repeat(' ', 150001), 'pull-sheet', 0);
    doc_check('preview rejects oversized definitions', false);
} catch (InvalidArgumentException) {
    doc_check('preview rejects oversized definitions', true);
}
try {
    document_preview_payload(json_encode($base), 'bogus', 0);
    doc_check('preview rejects unknown kinds', false);
} catch (InvalidArgumentException) {
    doc_check('preview rejects unknown kinds', true);
}
$payload = document_preview_payload(json_encode($base), 'pull-sheet', 0);
doc_check('preview returns editor-mode example render', $payload['source'] === 'example' && str_contains($payload['html'], 'data-block-index') && str_contains($payload['html'], 'Example wash light'));
$payload = document_preview_payload(json_encode($base), 'pull-sheet', 2);
doc_check('preview loads a chosen show', $payload['source'] === 'show' && str_contains($payload['html'], 'Bring &lt;spare&gt; lamps') && $payload['notice'] === '');
$payload = document_preview_payload(json_encode($base), 'pull-sheet', 999);
doc_check('preview falls back to example data for a missing show', $payload['source'] === 'example' && str_contains($payload['notice'], 'Showing example data'));
$payload = document_preview_payload(json_encode($base), 'shop-order', 3);
doc_check('preview explains an uncreated order and keeps example data', $payload['source'] === 'example' && str_contains($payload['notice'], 'Create the shop order') && str_contains($payload['html'], 'Example wash light'));
DB::update('projects', ['deleted_at' => '2026-01-01'], ['id' => 3]);
doc_check('show picker lists non-deleted shows', !in_array(3, array_map('intval', array_column(document_preview_shows(), 'id')), true) && in_array(1, array_map('intval', array_column(document_preview_shows(), 'id')), true));
$runEndpoint = function (string $mode): array {
    $process = proc_open([PHP_BINARY, __FILE__, '--preview-endpoint=' . $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($process);
    return [json_decode($out, true), $err];
};
[$ok, $err] = $runEndpoint('ok');
doc_check('preview endpoint returns JSON html', ($ok['ok'] ?? false) === true && str_contains($ok['html'] ?? '', 'data-block-index') && $err === '');
[$show] = $runEndpoint('show');
doc_check('preview endpoint renders the chosen show', ($show['source'] ?? '') === 'show');
[$get] = $runEndpoint('get');
[$csrf] = $runEndpoint('csrf');
[$denied] = $runEndpoint('denied');
[$bad] = $runEndpoint('invalid');
doc_check('preview endpoint requires POST, CSRF and template permission', ($get['ok'] ?? null) === false && ($csrf['ok'] ?? null) === false
    && str_contains($csrf['error'] ?? '', 'session') && ($denied['ok'] ?? null) === false && !isset($denied['html']));
doc_check('preview endpoint reports validation errors', ($bad['ok'] ?? null) === false && ($bad['error'] ?? '') !== '');
[$reportDenied, $reportDeniedError] = $runEndpoint('report-denied');
doc_check('preview endpoint checks actual report dataset permissions before executing the source',
    ($reportDenied['ok'] ?? null) === false && !isset($reportDenied['html']) && $reportDeniedError === ''
    && str_contains($reportDenied['error'] ?? '', 'access'));
$report = document_report_sample_data();
$report['rows'][0]['project']['label'] = '<script>alert(1)</script>';
$report['filters'] = 'Name: <event>';
$report['note'] = 'Note <unsafe>';
$report['summary'] = [['label' => '<Summary>', 'value' => '20 & more']];
$reportDef = document_defaults('report');
$reportHtml = document_render($reportDef, $report, ['editor' => true]);
doc_check('report prints escaped link and badge labels, filters, note and summary', str_contains($reportHtml, '&lt;script&gt;alert(1)&lt;/script&gt;')
    && !str_contains($reportHtml, '<script>') && str_contains($reportHtml, 'Confirmed') && str_contains($reportHtml, 'Name: &lt;event&gt;')
    && str_contains($reportHtml, 'Note &lt;unsafe&gt;') && str_contains($reportHtml, '&lt;Summary&gt;: 20 &amp; more'));
doc_check('report table includes formatted numbers, percentage and totals', str_contains($reportHtml, '75.0%') && str_contains($reportHtml, '<tfoot>') && str_contains($reportHtml, '>20</td>'));
doc_check('report uses report labels, not equipment or barcode', str_contains($reportHtml, 'Results') && str_contains($reportHtml, 'Rows: 2') && !str_contains($reportHtml, 'Equipment quantities') && !str_contains($reportHtml, 'Show barcode'));
doc_check('report cells format dates and datetime', document_report_cell(['type' => 'date'], '2026-01-03') === e(fmt_date('2026-01-03'))
    && document_report_cell(['type' => 'datetime'], '2026-01-03 14:15:00') === e(fmt_date('2026-01-03 14:15:00', true)));
$reportDef['styles']['header_style'] = 'band';
$reportDef['styles']['show_logo'] = true;
$reportDef['styles']['cell_padding'] = 13;
$styledReport = document_render($reportDef, $report, ['editor' => true]);
doc_check('report honors header, logo placeholder, padding and editor hooks', str_contains($styledReport, 'document-header-band') && str_contains($styledReport, 'document-logo-placeholder')
    && str_contains($styledReport, 'padding:13px 13px') && str_contains($styledReport, 'data-block-type="items"'));
$reportDef['blocks'][0]['layout'] = document_element_defaults('heading');
$reportDef['blocks'][0]['layout']['elements'][0]['x'] = 10;
$positionedReport = document_render($reportDef, $report, ['editor' => true]);
doc_check('report preview and output honor free positioning and row label', str_contains($positionedReport, 'data-element-key="business"') && str_contains($positionedReport, 'left:10%')
    && str_contains($positionedReport, 'Rows: 2') && !str_contains($positionedReport, 'Total quantity'));
$reportPreview = document_preview_payload(json_encode($reportDef), 'report', 1);
doc_check('report preview uses generic example even with a show selected', $reportPreview['source'] === 'example' && str_contains($reportPreview['html'], 'Summer festival') && str_contains($reportPreview['html'], 'data-element-key="business"'));
doc_check('report cannot be used as a show document', !document_can_view('report'));
DB::insert('document_templates', ['id' => 80, 'name' => 'Report look', 'kind' => 'report', 'definition_json' => json_encode($reportDef), 'version' => 1]);
document_set_default('report', '80');
doc_check('report template kind persists and has an independent default', document_template('default:report')['kind'] === 'report' && document_default_key('report') === '80');
try {
    document_set_default('report', '60');
    doc_check('report default rejects a show template', false);
} catch (InvalidArgumentException) {
    doc_check('report default rejects a show template', true);
}
foreach (document_appearance_presets() as $key => $preset) {
    $look = document_defaults('report');
    $look['styles'] = array_replace($look['styles'], $preset['styles']);
    doc_check('appearance preset validates ' . $key, document_definition($look)['styles']['accent'] === $preset['styles']['accent']);
}
$route = static function (string $mode): array {
    $process = proc_open([PHP_BINARY, __FILE__, '--report-route=' . $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]);
    $err = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $status = proc_close($process);
    return ['data' => json_decode($out, true), 'error' => $err, 'exit' => $status];
};
$routePrint = $route('print');
$routeHtml = $routePrint['data']['html'] ?? '';
doc_check('standard report print needs no export permission and preserves sort and filters', ($routePrint['data']['status'] ?? 0) === 200
    && $routePrint['error'] === '' && str_contains($routeHtml, 'Filters:') && str_contains($routeHtml, 'Summary')
    && strpos($routeHtml, '>Zulu</td>') !== false && strpos($routeHtml, '>Alpha</td>') !== false
    && strpos($routeHtml, '>Zulu</td>') < strpos($routeHtml, '>Alpha</td>') && str_contains($routeHtml, '<tfoot>') && !str_contains($routeHtml, 'data-chart='));
doc_check('saved report templates are selectable and used for printing',
    str_contains($route('screen')['data']['html'] ?? '', '<option value="80" selected>Report look</option>')
    && str_contains($route('custom')['data']['html'] ?? '', 'Custom report heading'));
doc_check('standard report rejects invalid and cross-kind templates', ($route('invalid')['data']['status'] ?? 0) === 404 && ($route('mismatch')['data']['status'] ?? 0) === 403);
doc_check('standard report requires dataset access and PDF export permission', ($route('denied')['data']['status'] ?? 0) === 403 && ($route('pdf')['data']['status'] ?? 0) === 403);
doc_check('malformed nested export request fails closed', ($route('bad-export')['data']['status'] ?? 0) === 422);
$screenHtml = $route('screen')['data']['html'] ?? '';
doc_check('print controls use reserved export namespace', str_contains($screenHtml, 'name="export[template]"')
    && str_contains($screenHtml, 'name="export[format]"') && !str_contains($screenHtml, 'name="template"'));
$collisionDef = report_normalise('filter-collision', [
    'title' => 'Filter collision',
    'filters' => [
        ['name' => 'template', 'label' => 'Template filter', 'type' => 'text'],
        ['name' => 'export_template', 'type' => 'text'],
        ['name' => 'export_format', 'type' => 'text'],
        ['name' => 'print', 'type' => 'multiselect', 'options' => ['a' => 'A', 'b' => 'B']],
        ['name' => 'report', 'type' => 'daterange'],
        ['name' => 'report_print', 'type' => 'switch'],
    ],
    'run' => fn (array $filters) => ['columns' => ['template' => ['label' => 'Template']], 'rows' => [['template' => $filters['template']]]],
]);
$_GET = ['template' => 'Filter <value> & more', 'export_template' => 'filter template',
    'export_format' => 'filter format', 'print' => ['a', 'b'], 'print_sent' => '1',
    'report_from' => '2026-01-02', 'report_to' => '2026-02-03', 'report_print' => '1',
    'sort' => 'template', 'dir' => 'desc'];
$expectedFilters = report_filter_values($collisionDef);
$inputs = report_print_inputs($collisionDef, $expectedFilters);
$dom = new DOMDocument();
$dom->loadHTML('<!doctype html><html><body>' . $inputs . '</body></html>');
$pairs = [];
foreach ($dom->getElementsByTagName('input') as $inputNode) {
    $pairs[] = urlencode($inputNode->getAttribute('name')) . '=' . urlencode($inputNode->getAttribute('value'));
}
foreach (['print', 'pdf'] as $format) {
    parse_str(implode('&', $pairs) . '&' . http_build_query(['export' => ['format' => $format, 'template' => 'builtin:report']]), $_GET);
    $roundTrip = report_filter_values($collisionDef);
    $result = report_run($collisionDef, $roundTrip);
    doc_check($format . ' preserves formerly allowed template and print-related filter names and values',
        $roundTrip === $expectedFilters && ($_GET['export']['template'] ?? '') === 'builtin:report'
        && ($_GET['export']['format'] ?? '') === $format && ($_GET['sort'] ?? '') === 'template' && ($_GET['dir'] ?? '') === 'desc'
        && ($result['rows'][0]['template'] ?? '') === 'Filter <value> & more'
        && str_contains(report_filter_summary($collisionDef, $roundTrip), 'Template filter: Filter <value> & more'));
}
$collisionDef['filters']['template'] = ['name' => 'template', 'label' => 'Template filter', 'type' => 'multiselect',
    'options' => ['a' => 'A', 'b' => 'B'], 'default' => null];
$_GET = ['template' => ['a', 'b'], 'template_sent' => '1'];
$expectedMulti = report_filter_values($collisionDef);
$inputs = report_print_inputs($collisionDef, $expectedMulti);
$dom = new DOMDocument();
$dom->loadHTML('<!doctype html><html><body>' . $inputs . '</body></html>');
$pairs = [];
foreach ($dom->getElementsByTagName('input') as $inputNode) {
    $pairs[] = urlencode($inputNode->getAttribute('name')) . '=' . urlencode($inputNode->getAttribute('value'));
}
foreach (['print', 'pdf'] as $format) {
    parse_str(implode('&', $pairs) . '&' . http_build_query(['export' => ['format' => $format, 'template' => 'builtin:report']]), $_GET);
    doc_check($format . ' preserves a multiselect template filter separately from the output template',
        report_filter_values($collisionDef) === $expectedMulti && $_GET['template'] === ['a', 'b']
        && $_GET['export']['template'] === 'builtin:report');
}
$_GET = [];
$finance = $route('finance')['data'] ?? [];
doc_check('generic report retains financial gate while authorized standard data respects values policy',
    !str_contains($finance['restricted'] ?? '', 'Sensitive value') && str_contains($finance['authorized'] ?? '', 'Sensitive value')
    && !str_contains($finance['disabled'] ?? '', 'Sensitive value'));

// Stable columns bind all presentation to IDs, across every independent toggle.
$columnData = ['finance' => true, 'rows' => [[
    'category' => 'Layout fixture', 'name' => 'Fixture item', 'quantity' => 7, 'required_quantity' => 5, 'spare_quantity' => 2,
    'quantity_delta' => 1, 'quantity_label' => '7 (+1)', 'unit_cost' => 13, 'note' => 'Special note',
]]] + document_sample_data();
foreach (['reference', 'legacy'] as $layout) {
    foreach ([false, true] as $hasFinance) {
        for ($mask = 0; $mask < 16; $mask++) {
            $def = document_defaults('pull-sheet');
            $def['styles'] = array_replace($def['styles'], ['layout' => $layout, 'cell_padding' => 0, 'table_header_mode' => 'top',
                'show_required' => (bool) ($mask & 1), 'show_spare' => (bool) ($mask & 2),
                'show_quantity' => (bool) ($mask & 4), 'notes_column' => (bool) ($mask & 8),
                'equipment_column_order' => array_reverse(document_equipment_column_ids())]);
            $data = array_replace($columnData, ['finance' => $hasFinance]);
            $columns = document_equipment_columns(document_definition($def)['styles'], $hasFinance);
            $html = document_render($def, $data, ['editor' => true]);
            $dom = new DOMDocument();
            $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
            $xp = new DOMXPath($dom);
            $headers = $xp->query('//tr[@class="document-column-header"]/th');
            $cells = $xp->query('//tr[contains(@class,"document-item")][1]/td');
            $colNodes = $xp->query('//div[contains(@class,"document-block-items")]//col');
            $valid = $headers->length === count($columns) && $cells->length === count($columns)
                && abs(array_sum(array_column($columns, 'width')) - 100) < .001;
            foreach (array_keys($columns) as $i => $id) {
                $valid = $valid && $headers->item($i)->getAttribute('data-column-id') === $id
                    && $headers->item($i)->textContent === $columns[$id]['label']
                    && $headers->item($i)->getAttribute('class') === $cells->item($i)->getAttribute('class')
                    && str_contains($colNodes->item($i)->getAttribute('style'), 'width:' . round($columns[$id]['width'], 4) . '%');
                $expected = ['quantity' => '7 (+1)', 'required' => '5', 'spare' => '2', 'notes' => 'Special note'];
                if (isset($expected[$id])) {
                    $valid = $valid && $cells->item($i)->textContent === $expected[$id];
                }
                if ($id === 'quantity') {
                    $valid = $valid && str_contains($cells->item($i)->getAttribute('style'), 'padding-left:12px;padding-right:12px;');
                } elseif ($id === 'required' || $id === 'spare') {
                    $valid = $valid && !str_contains($cells->item($i)->textContent, '(');
                }
            }
            $valid = $valid && ($hasFinance || (!isset($columns['unit_cost'], $columns['line_total']) && !str_contains($html, '13.00')));
            $clean = static fn ($html) => preg_replace('/ data-(?:block-index|block-type|column-kind|columns|column-id)="[^"]*"/', '', $html);
            doc_check("$layout finance=" . (int) $hasFinance . " toggle mask=$mask keeps reordered values, widths, deltas and server parity",
                $valid && $clean($html) === $clean(document_render($def, $data)));
        }
    }
}
$known = ['asset_type_id' => 1, 'name' => 'Known', 'quantity' => 5, 'required_quantity' => 3, 'spare_quantity' => 2];
foreach (['reference', 'legacy'] as $layout) {
    $def = document_defaults('pull-sheet');
    $def['styles'] = array_replace($def['styles'], ['layout' => $layout, 'notes_column' => true, 'show_required' => true,
        'show_spare' => true, 'equipment_column_order' => ['notes', 'required', 'item', 'spare', 'quantity']]);
    $row = $columnData['rows'][0];
    $row['note'] = $longNote;
    $html = document_render($def, ['finance' => true, 'rows' => [$row]] + document_sample_data(), ['editor' => true]);
    $dom = new DOMDocument();
    $dom->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING);
    $xp = new DOMXPath($dom);
    $columns = document_equipment_columns(document_definition($def)['styles'], true);
    $ids = array_keys($columns);
    $notes = '';
    $valid = true;
    $rows = $xp->query('//tr[contains(@class,"document-item")]');
    foreach ($rows as $i => $item) {
        $cells = $xp->query('./td', $item);
        $notes .= $cells->item(0)->textContent;
        $valid = $valid && $cells->length === count($columns)
            && str_contains($cells->item(0)->getAttribute('style'), 'border-left:')
            && $cells->item(array_search('quantity', $ids, true))->textContent === ($i === 0 ? '7 (+1)' : '')
            && $cells->item(array_search('required', $ids, true))->textContent === ($i === 0 ? '5' : '');
    }
    doc_check("$layout reordered Notes continuations preserve all text, first-column highlights and first-row-only quantities",
        $valid && $notes === $longNote && $rows->length > 1);
}
$aggregate = document_rows([$known, $known], [], false)[0];
doc_check('required and spare aggregate independently without finance or revision comparison',
    $aggregate['quantity'] === 10 && $aggregate['required_quantity'] === 6 && $aggregate['spare_quantity'] === 4);
$unknown = ['asset_type_id' => 1, 'name' => 'Legacy / operation', 'quantity' => 2];
$mixed = document_rows([$known, $unknown], [], false)[0];
doc_check('mixed recorded and unknown breakdowns stay unknown rather than inventing counts',
    $mixed['quantity'] === 7 && $mixed['required_quantity'] === null && $mixed['spare_quantity'] === null);
$unknownDef = document_defaults('pull-sheet');
$unknownDef['styles']['show_required'] = $unknownDef['styles']['show_spare'] = true;
$unknownHtml = document_render($unknownDef, ['finance' => false, 'rows' => document_rows([$unknown], [], false)] + document_sample_data());
doc_check('unknown operation / legacy required and spare render em dashes', substr_count($unknownHtml, '>—</td>') === 2);
$initialData = document_data(1, 'shop-order', 10);
doc_check('initial frozen revision without a comparison carries its recorded required and spare',
    $initialData['rows'][0]['required_quantity'] === 3 && $initialData['rows'][0]['spare_quantity'] === 1);
$legacyChanges = document_quantity_changes([['asset_type_id' => 1, 'name' => 'Legacy', 'quantity' => 7]], ['lines' => [
    ['asset_type_id' => 1, 'name' => 'Legacy', 'quantity' => 5], ['asset_type_id' => 2, 'name' => 'Removed legacy', 'quantity' => 3],
]]);
$legacyRows = array_column(document_rows($legacyChanges, [], false), null, 'name');
doc_check('total-only frozen comparisons and removals preserve totals but never invent required/spare',
    $legacyRows['Legacy']['quantity'] === 7 && $legacyRows['Legacy']['quantity_label'] === '7 (+2)'
    && $legacyRows['Legacy']['required_quantity'] === null && $legacyRows['Legacy']['spare_quantity'] === null
    && $legacyRows['Removed legacy']['quantity'] === 0 && $legacyRows['Removed legacy']['quantity_label'] === '0 (-3)'
    && $legacyRows['Removed legacy']['required_quantity'] === null && $legacyRows['Removed legacy']['spare_quantity'] === null);
$initialLegacy = document_quantity_changes([['asset_type_id' => 1, 'quantity' => 7]], null)[0];
$knownAfterLegacy = document_quantity_changes([['asset_type_id' => 1, 'required_quantity' => 5, 'spare_quantity' => 2]],
    ['lines' => [['asset_type_id' => 1, 'quantity' => 5]]])[0];
doc_check('no-comparison total-only snapshots and mixed-era comparisons do not manufacture breakdown deltas',
    $initialLegacy['quantity'] === 7 && $initialLegacy['required_quantity'] === null && !isset($initialLegacy['quantity_delta'])
    && $knownAfterLegacy['quantity_delta'] === 2 && !isset($knownAfterLegacy['required_delta'], $knownAfterLegacy['spare_delta']));
$oldFrozen = ['lines' => [['asset_type_id' => 80, 'name' => 'Frozen total only', 'quantity' => 7, 'rental_price' => 999],
    ['asset_type_id' => 81, 'name' => 'Removed total only', 'quantity' => 3, 'rental_price' => 888]]];
$newFrozen = ['lines' => [['asset_type_id' => 80, 'name' => 'Frozen total only', 'quantity' => 9]]];
foreach ([1000 => $oldFrozen, 1001 => $newFrozen] as $number => $snapshot) {
    DB::insert('project_order_revisions', ['id' => $number, 'project_id' => 1, 'revision_number' => $number, 'snapshot_json' => json_encode($snapshot)]);
}
foreach (['shop-order', 'pull-sheet'] as $kind) {
    $fromDatabase = array_column(document_data(1, $kind, 1001)['rows'], null, 'name');
    doc_check("$kind stored legacy snapshots retain known total deltas and removal counts through comparison allowlisting",
        $fromDatabase['Frozen total only']['quantity_label'] === '9 (+2)'
        && $fromDatabase['Removed total only']['quantity_label'] === '0 (-3)'
        && $fromDatabase['Frozen total only']['required_quantity'] === null && $fromDatabase['Frozen total only']['spare_quantity'] === null
        && $fromDatabase['Removed total only']['required_quantity'] === null && $fromDatabase['Removed total only']['spare_quantity'] === null);
}
doc_check('legacy document comparison leaves stored quantities and prices immutable',
    DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=1000') === json_encode($oldFrozen));
$operationData = document_data(1, 'prep-receipt', 0, 20);
doc_check('operation allocations never borrow a current order breakdown',
    count($operationData['rows']) === 1 && count(array_filter($operationData['rows'], fn ($r) => $r['required_quantity'] !== null || $r['spare_quantity'] !== null)) === 0);
foreach ([
    ['equipment_column_order' => ['quantity', 'quantity']], ['equipment_column_order' => ['invented']],
    ['equipment_column_order' => 'quantity'], ['report_column_order' => ['x;DROP TABLE']],
    ['report_column_order' => [str_repeat('x', 65)]], ['report_column_order' => array_fill(0, 81, 'x')],
    ['show_required' => 1], ['show_spare' => 'true'], ['show_quantity' => null],
] as $patch) {
    $def = document_defaults('pull-sheet');
    $def['styles'] = array_replace($def['styles'], $patch);
    try {
        document_definition($def);
        doc_check('server rejects invalid column schema ' . json_encode($patch), false);
    } catch (InvalidArgumentException) {
        doc_check('server rejects invalid column schema ' . json_encode($patch), true);
    }
}
$legacy = document_definition(['styles' => ['font' => 'sans-serif', 'size' => 9, 'accent' => '#066fd1', 'align' => 'left'],
    'blocks' => [['type' => 'items', 'text' => '']]])['styles'];
doc_check('legacy definitions keep original order and optional columns off', $legacy['layout'] === 'legacy'
    && $legacy['equipment_column_order'] === [] && $legacy['report_column_order'] === []
    && !$legacy['show_required'] && !$legacy['show_spare'] && $legacy['show_quantity']);
$compositions = [];
foreach (document_appearance_presets() as $key => $preset) {
    $def = document_defaults('pull-sheet');
    $def['styles'] = array_replace($def['styles'], $preset['styles']);
    $def['blocks'][0]['layout'] = $preset['composition']['heading'];
    usort($def['blocks'], fn ($a, $b) => array_search($a['type'], $preset['composition']['order'], true) <=> array_search($b['type'], $preset['composition']['order'], true));
    $rendered = document_render($def, $columnData);
    $structure = json_encode([array_column($def['blocks'], 'type'), $def['blocks'][0]['layout']]);
    $compositions[$structure] = true;
    doc_check("layout $key validates and renders positioned masthead with print-safe composition",
        str_contains($rendered, 'document-element-title') && str_contains($rendered, 'Fixture item') && !preg_match('/display:\s*(flex|grid)/', $rendered));
}
doc_check('all ten layouts have different structural compositions, not recolours', count($compositions) === 10);
$reportDef = document_defaults('report');
$reportDef['styles']['report_column_order'] = ['second', 'absent', 'first'];
$reportDef['styles']['reference_widths'] = [10, 30, 20, 20, 20];
$reportDef['styles']['show_required'] = $reportDef['styles']['show_spare'] = $reportDef['styles']['notes_column'] = true;
$reportData = ['mode' => 'report', 'columns' => ['first' => ['label' => 'First'], 'second' => ['label' => 'Second']],
    'rows' => [['first' => 'VALUE_A', 'second' => 'VALUE_B']], 'totals' => ['first' => 'SUM_A', 'second' => 'SUM_B']] + document_report_sample_data();
$reportHtml = document_render($reportDef, $reportData, ['editor' => true]);
doc_check('generic report actual keys reorder headers, values and totals without equipment fabrication',
    strpos($reportHtml, '>Second</th>') < strpos($reportHtml, '>First</th>')
    && strpos($reportHtml, '>VALUE_B</td>') < strpos($reportHtml, '>VALUE_A</td>')
    && strpos($reportHtml, '>SUM_B</td>') < strpos($reportHtml, '>SUM_A</td>')
    && !str_contains($reportHtml, 'Used / Required') && !str_contains($reportHtml, '>Spare</th>') && !str_contains($reportHtml, '>Notes</th>')
    && str_contains($reportHtml, 'width:25%') && str_contains($reportHtml, 'data-column-id="second"'));
echo "$checks checks, $fail failures\n";
exit($fail ? 1 : 0);
