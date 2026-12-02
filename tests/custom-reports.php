<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/lib/DB.php';
require APP_ROOT . '/app/lib/helpers.php';
require APP_ROOT . '/app/lib/Auth.php';
require APP_ROOT . '/app/lib/Domain.php';
require APP_ROOT . '/app/lib/View.php';
require APP_ROOT . '/app/lib/Modules.php';
require APP_ROOT . '/app/lib/Router.php';
require APP_ROOT . '/modules/reports/_custom.php';
function csp_nonce(): string { return 'report-test-nonce'; }
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
DB::setPdo($pdo);
$pdo->exec("CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE roles(id INTEGER PRIMARY KEY,name TEXT,permissions TEXT,color TEXT);
CREATE TABLE users(id INTEGER PRIMARY KEY,role_id INTEGER,is_active INTEGER,deleted_at TEXT,password_hash TEXT);
INSERT INTO roles VALUES(1,'Tester','[\"*\"]','#066fd1');
INSERT INTO users VALUES(1,1,1,NULL,'fixture');
CREATE TABLE asset_categories(id INTEGER PRIMARY KEY,name TEXT);
INSERT INTO asset_categories VALUES(1,'Lighting');
CREATE TABLE locations(id INTEGER PRIMARY KEY,name TEXT);
INSERT INTO locations VALUES(1,'Warehouse');
CREATE TABLE asset_types(id INTEGER PRIMARY KEY,name TEXT,category_id INTEGER,tracking_mode TEXT,mass_kg REAL,day_rate REAL,week_rate REAL,value REAL);
INSERT INTO asset_types VALUES(1,'Wash light',1,'serial',2,25,100,777.25),(2,'Speaker',1,'bulk',4,30,120,888.25),(3,' =SUM(A1)',1,'bulk',6,0,0,999.25);
CREATE TABLE assets(id INTEGER PRIMARY KEY,tag TEXT,asset_type_id INTEGER,storage_location_id INTEGER,serial TEXT,quantity INTEGER,archived INTEGER,deleted_at TEXT,value REAL,day_rate REAL,week_rate REAL);
INSERT INTO assets VALUES(1,'L-1',1,1,'SERIAL',2,0,NULL,NULL,NULL,NULL);
CREATE TABLE project_statuses(id INTEGER PRIMARY KEY,name TEXT);
INSERT INTO project_statuses VALUES(1,'Confirmed');
CREATE TABLE projects(id INTEGER PRIMARY KEY,name TEXT,contact_name TEXT,status_id INTEGER,location_id INTEGER,start_at TEXT,end_at TEXT,archived INTEGER,deleted_at TEXT);
INSERT INTO projects VALUES(1,'Festival','Alex',1,1,'2026-01-01 10:00:00','2026-01-02 10:00:00',0,NULL);
CREATE TABLE maintenance_statuses(id INTEGER PRIMARY KEY,name TEXT);
INSERT INTO maintenance_statuses VALUES(1,'Open');
CREATE TABLE maintenance_jobs(id INTEGER PRIMARY KEY,title TEXT,status_id INTEGER,priority INTEGER,due_at TEXT,created_at TEXT,block_assets INTEGER,deleted_at TEXT);
INSERT INTO maintenance_jobs VALUES(1,'Repair wash',1,5,'2026-01-03 10:00:00','2026-01-01 10:00:00',1,NULL);
CREATE TABLE document_templates(id INTEGER PRIMARY KEY,name TEXT,kind TEXT,definition_json TEXT,version INTEGER);
CREATE TABLE custom_reports(id INTEGER PRIMARY KEY,name TEXT,definition_json TEXT,version INTEGER,created_by INTEGER,updated_at TEXT);");
$_SESSION = ['user_id' => 1, 'pw_fingerprint' => password_fingerprint('fixture')];
$_SERVER['REQUEST_METHOD'] = 'GET';
function report_test_toggle(bool $enabled): void
{
    DB::run('INSERT OR REPLACE INTO settings (`key`,`value`) VALUES (?,?)', ['business.values_enabled', $enabled ? '1' : '0']);
    setting('__flush__');
}
$base = ['dataset' => 'products', 'logic' => 'ALL', 'fields' => ['name', 'value'], 'conditions' => [], 'limit' => 500, 'template' => 'builtin:pull-sheet'];
if (in_array('--restricted', $argv, true)) {
    DB::update('roles', ['permissions' => '["reports.view","reports.templates"]'], ['id' => 1]);
}
if (in_array('--csv-disabled', $argv, true)) {
    report_test_toggle(false);
}
if (in_array('--csv', $argv, true) || in_array('--csv-disabled', $argv, true)) {
    report_export_csv(['slug' => 'test-custom'], custom_report_run($base));
}
$failed = 0;
$checks = 0;
function report_check(string $name, bool $ok): void {
    global $failed, $checks;
    $checks++;
    if (!$ok) $failed++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
}
function report_reject(string $name, callable $call): void {
    try { $call(); report_check($name, false); }
    catch (InvalidArgumentException) { report_check($name, true); }
}
if (($sourceMode = array_values(preg_grep('/^--preview-source=/', $argv))[0] ?? null) !== null) {
    $sourceMode = substr($sourceMode, strlen('--preview-source='));
    if (in_array($sourceMode, ['dataset-denied', 'templates-denied', 'custom-dataset-denied', 'custom-finance-denied'], true)) {
        $permissions = ['reports.view'];
        if ($sourceMode !== 'templates-denied') $permissions[] = 'reports.templates';
        if (in_array($sourceMode, ['templates-denied', 'custom-finance-denied'], true)) $permissions[] = 'assets.view';
        DB::update('roles', ['permissions' => json_encode($permissions)], ['id' => 1]);
    }
    if (in_array($sourceMode, ['money-disabled', 'financial-source-disabled'], true)) report_test_toggle(false);
    require APP_ROOT . '/modules/reports/_document_sources.php';
    $pdo->exec("ALTER TABLE asset_categories ADD COLUMN color TEXT;
        ALTER TABLE asset_categories ADD COLUMN sort_order INTEGER;
        ALTER TABLE project_statuses ADD COLUMN is_cancelled INTEGER DEFAULT 0;
        CREATE TABLE project_assets(project_id INTEGER,asset_id INTEGER);
        INSERT INTO project_assets VALUES(1,1);");
    $pdo->sqliteCreateFunction('DATEDIFF', fn ($a, $b) => (int) floor((strtotime($a) - strtotime($b)) / 86400));
    $pdo->sqliteCreateFunction('LEAST', fn (...$values) => min($values));
    $pdo->sqliteCreateFunction('GREATEST', fn (...$values) => max($values));
    $custom = array_replace($base, ['template' => 'builtin:report']);
    if ($sourceMode === 'equipment-template') $custom['template'] = 'builtin:pull-sheet';
    if ($sourceMode === 'cap') {
        for ($i = 4; $i <= 150; $i++) {
            DB::insert('asset_types', ['id' => $i, 'name' => 'Preview product ' . $i, 'tracking_mode' => 'bulk']);
        }
    }
    $restrictedCustom = array_replace($custom, ['conditions' => [['field' => 'value', 'operator' => 'gt', 'value' => '1']]]);
    foreach ([2 => [1, $custom], 3 => [2, $custom], 4 => [1, $restrictedCustom]] as $id => [$owner, $definition]) {
        DB::insert('custom_reports', ['id' => $id, 'name' => 'Source ' . $id, 'definition_json' => json_encode($definition), 'version' => 1, 'created_by' => $owner]);
    }
    $_GET = ['unrelated' => 'preserve'];
    $source = match ($sourceMode) {
        'custom', 'custom-dataset-denied', 'money-disabled', 'cap', 'equipment-template' => 'custom:2',
        'owner-denied' => 'custom:3', 'custom-finance-denied' => 'custom:4',
        'financial-source-disabled' => 'standard:asset-value-by-category',
        'malformed' => 'standard:../../users',
        default => 'standard:asset-utilisation',
    };
    try {
        $filters = json_encode(['period_from' => '2026-01-01', 'period_to' => '2026-01-31', 'category' => '1']);
        if ($sourceMode === 'empty') $filters = '{"period_from":"2027-01-01","period_to":"2027-01-31"}';
        if ($sourceMode === 'bad-filters') $filters = '{"period_from":';
        if ($sourceMode === 'large-filters') $filters = str_repeat(' ', 10001);
        $definition = document_defaults('report');
        $definition['styles']['report_column_order'] = ['utilisation', 'type', 'value', 'name'];
        $preview = document_preview_payload(json_encode($definition), 'report', 0, $source, $filters);
        $queryRestored = $_GET;
        $editorHtml = '';
        $customHtml = '';
        if ($sourceMode === 'standard') {
            $_GET = ['template' => 'builtin:report', 'preview_report_source' => $source, 'preview_report_filters' => $filters];
            ob_start();
            require APP_ROOT . '/modules/reports/templates/edit.php';
            $editorHtml = ob_get_clean();
        }
        if (in_array($sourceMode, ['custom', 'equipment-template'], true)) {
            $_GET = ['id' => 2];
            ob_start();
            require APP_ROOT . '/modules/reports/custom/run.php';
            $customHtml = ob_get_clean();
        }
        echo json_encode(['status' => 200, 'preview' => $preview, 'query' => $queryRestored, 'sources' => document_report_sources(), 'editor' => $editorHtml, 'customPage' => $customHtml,
            'definition' => DB::value('SELECT definition_json FROM custom_reports WHERE id=2')]);
    } catch (HttpException $ex) {
        echo json_encode(['status' => $ex->status]);
    } catch (InvalidArgumentException $ex) {
        echo json_encode(['status' => 422]);
    }
    exit;
}
if (in_array('--restricted', $argv, true)) {
    foreach (custom_report_datasets() as $key => $dataset) {
        report_reject('denied dataset ' . $key, fn () => custom_report_query($base + ['dataset' => $key]));
    }
    exit($failed ? 1 : 0);
}
foreach (custom_report_datasets() as $key => $dataset) {
    $definition = array_replace($base, ['dataset' => $key, 'fields' => array_keys($dataset['fields'])]);
    $result = custom_report_run($definition);
    report_check('whitelisted dataset ' . $key, count($result['rows']) > 0 && count($result['columns']) === count($dataset['fields']));
}
$condition = ['field' => 'name', 'operator' => 'contains', 'value' => "x%' OR 1=1 --"];
$query = custom_report_query(array_replace($base, ['conditions' => [$condition]]));
report_check('SQL injection remains a bound value', !str_contains($query['sql'], 'OR 1=1') && $query['params'] === ["%x!%' OR 1=1 --%"]);
report_check('wildcard escaping is literal', custom_report_query(array_replace($base, ['conditions' => [array_replace($condition, ['value' => '%_!'])]]))['params'] === ['%!%!_!!%']);
$conditions = [['field' => 'mass_kg', 'operator' => 'gte', 'value' => '4'], ['field' => 'name', 'operator' => 'starts', 'value' => 'Wash']];
report_check('ALL combines predicates', count(custom_report_run(array_replace($base, ['conditions' => $conditions]))['rows']) === 0);
report_check('ANY combines predicates', count(custom_report_run(array_replace($base, ['logic' => 'ANY', 'conditions' => $conditions]))['rows']) === 3);
report_check('cap is applied with explicit notice', count(custom_report_run(array_replace($base, ['limit' => 1]))['rows']) === 1 && custom_report_run(array_replace($base, ['limit' => 1]))['note'] !== '');
report_reject('reject unknown SQL field', fn () => custom_report_definition(array_replace($base, ['fields' => ['name;DROP TABLE users']])));
report_reject('reject invalid dataset', fn () => custom_report_definition(array_replace($base, ['dataset' => 'users'])));
report_reject('reject duplicate fields', fn () => custom_report_definition(array_replace($base, ['fields' => ['name', 'name']])));
report_reject('reject raw numeric predicate', fn () => custom_report_definition(array_replace($base, ['conditions' => [['field' => 'value', 'operator' => 'gt', 'value' => '0 OR 1=1']]])));
report_reject('reject text operator on numeric field', fn () => custom_report_definition(array_replace($base, ['conditions' => [['field' => 'value', 'operator' => 'contains', 'value' => '1']]])));
report_reject('reject impossible date', fn () => custom_report_definition(array_replace($base, ['dataset' => 'shows', 'fields' => ['name'], 'conditions' => [['field' => 'start_at', 'operator' => 'gt', 'value' => '2026-02-30 00:00:00']]])));
report_reject('reject too many predicates', fn () => custom_report_definition(array_replace($base, ['conditions' => array_fill(0, 13, $condition)])));
report_reject('reject invalid row cap', fn () => custom_report_definition(array_replace($base, ['limit' => 2001])));
report_check('CSV injection includes leading whitespace', report_csv_safe(' =SUM(A1)') === "' =SUM(A1)");
$financialCondition = array_replace($base, ['conditions' => [['field' => 'value', 'operator' => 'gt', 'value' => '777.25']]]);
DB::insert('custom_reports', ['id' => 1, 'name' => 'Restricted report', 'definition_json' => json_encode($financialCondition), 'version' => 1, 'created_by' => 1]);
DB::insert('document_templates', ['id' => 1, 'name' => 'Private financial template', 'kind' => 'invoice', 'definition_json' => json_encode(document_defaults('invoice')), 'version' => 1]);
$stored = DB::one('SELECT definition_json FROM custom_reports WHERE id=1')['definition_json'];
report_test_toggle(false);
$off = custom_report_run($base);
report_check('disabled selected columns omitted from SQL and payload', array_keys($off['columns']) === ['name'] && !array_key_exists('value', $off['rows'][0]) && !str_contains(custom_report_query($base)['sql'], 't.value'));
report_reject('disabled financial predicates rejected to prevent inference', fn () => custom_report_run($financialCondition));
report_check('financial built-in reports disappear from library and history', !isset(reports_visible()['asset-value-by-category']) && !report_can_run(report_get('asset-value-by-category')));
report_check('financial templates omitted from selection', !isset(custom_report_templates()['1']) && !isset(document_visible_kinds()['invoice']));
$_GET = ['id' => 1];
ob_start(); require APP_ROOT . '/modules/reports/custom/edit.php'; $html = ob_get_clean();
report_check('disabled edit reveals no predicate or raw definition', str_contains($html, 'Restore the necessary permissions') && !str_contains($html, '777.25') && !str_contains($html, 'conditions['));
report_check('saved definitions preserved', DB::one('SELECT definition_json FROM custom_reports WHERE id=1')['definition_json'] === $stored);
$_GET = ['template' => 'builtin:pull-sheet'];
ob_start(); require APP_ROOT . '/modules/reports/templates/edit.php'; $html = ob_get_clean();
preg_match('/id="document-editor-data">(.*?)<\/script>/s', $html, $match);
$sample = json_decode($match[1] ?? '', true);
$livePreview = preg_match('/id="document-live-preview".*?<\/section>/s', $html, $previewMatch) ? $previewMatch[0] : '';
report_check('disabled editor sample has no money/currency payload', is_array($sample) && ($sample['finance'] ?? null) === false && !isset($sample['data'])
    && $livePreview !== '' && str_contains($livePreview, 'Example wash light') && !str_contains($livePreview, 'Item Cost') && !preg_match('/\d\.\d\d</', $livePreview));
report_check('disabled editor has no monetary width controls', !str_contains($html, 'id="style-column-2"') && !str_contains($html, 'id="style-reference-column-4"'));
$selected = custom_report_document($off, 'Stock names');
$template = document_defaults('pull-sheet');
$template['blocks'][0]['text'] = 'Chosen layout {{show}}';
$rendered = document_render($template, $selected);
report_check('generic template honors selected fields and title', str_contains($rendered, 'Chosen layout Stock names') && str_contains($rendered, 'Wash light') && !str_contains($rendered, 'Unit cost') && !str_contains($rendered, 'Item Cost') && !str_contains($rendered, '777.25'));
report_check('generic renderer does not manufacture equipment quantities', !str_contains($rendered, 'Total quantity') && str_contains($rendered, 'Rows: 3'));
$legacyTemplate = $template;
$legacyTemplate['styles']['layout'] = 'legacy';
$legacyTemplate['styles']['header_box'] = true;
$legacyTemplate['styles']['header_background'] = '#abc123';
$legacy = document_render($legacyTemplate, $selected);
report_check('generic renderer honors chosen layout and styling', str_contains($legacy, 'document-legacy') && str_contains($legacy, '#abc123') && $legacy !== $rendered);
if (document_pdf_available()) {
    $pdf = document_pdf_bytes($template, $selected);
    report_check('generic report creates genuine PDF with selected columns', str_starts_with($pdf, '%PDF-') && strlen($pdf) > 1000);
}
report_test_toggle(true);
report_check('re-enabling restores saved report fields and predicates', count(custom_report_run($base)['columns']) === 2 && count(custom_report_run($financialCondition)['rows']) === 2);
foreach (['--csv', '--csv-disabled'] as $mode) {
    $process = proc_open([PHP_BINARY, __FILE__, $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
    fclose($pipes[0]); $csv = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    $lines = explode("\n", trim(substr($csv, 3)));
    $header = str_getcsv($lines[0] ?? '');
    report_check('CSV payload and columns ' . $mode, $exit === 0 && $error === '' && count($header) === ($mode === '--csv' ? 2 : 1)
        && ($mode === '--csv' ? str_contains($csv, '777.25') : !str_contains($csv, '777.25')));
    report_check('CSV neutralizes formulas ' . $mode, str_contains($csv, "' =SUM(A1)"));
}
foreach (['standard', 'custom', 'dataset-denied', 'templates-denied', 'custom-dataset-denied', 'owner-denied',
    'custom-finance-denied', 'money-disabled', 'financial-source-disabled', 'malformed', 'bad-filters', 'large-filters', 'empty', 'cap', 'equipment-template'] as $mode) {
    $process = proc_open([PHP_BINARY, __FILE__, '--preview-source=' . $mode], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
    fclose($pipes[0]); $output = stream_get_contents($pipes[1]); $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    $exit = proc_close($process);
    $response = json_decode($output, true);
    $expected = match ($mode) {
        'standard', 'custom', 'money-disabled', 'empty', 'cap', 'equipment-template' => 200,
        'owner-denied' => 404,
        'custom-finance-denied', 'malformed', 'bad-filters', 'large-filters' => 422,
        default => 403,
    };
    report_check('actual report preview authorization ' . $mode, $exit === 0 && $error === '' && ($response['status'] ?? null) === $expected);
    $preview = $response['preview']['html'] ?? '';
    if ($mode === 'standard') {
        report_check('actual Asset utilisation fields and filtered rows are reorderable, not sample aliases',
            str_contains($preview, 'data-column-id="asset_days"') && str_contains($preview, 'data-column-id="utilisation"')
            && str_contains($preview, 'Wash light') && str_contains($preview, '6.5%')
            && !str_contains($preview, 'Summer festival') && strpos($preview, '>Utilisation</th>') < strpos($preview, '>Asset type</th>')
            && ($response['query'] ?? null) === ['unrelated' => 'preserve']);
        report_check('source picker includes permitted standard and owner-scoped custom sources only',
            isset($response['sources']['standard:asset-utilisation'], $response['sources']['custom:2'])
            && !isset($response['sources']['custom:3']));
        report_check('linked editor starts with actual source and preserves report filter context',
            str_contains($response['editor'], 'value="standard:asset-utilisation" selected')
            && str_contains($response['editor'], 'data-column-id="asset_days"')
            && str_contains($response['editor'], 'id="document-report-filters" value="{&quot;period_from&quot;:&quot;2026-01-01&quot;')
            && str_contains($response['editor'], 'Wash light'));
    }
    if ($mode === 'custom') {
        report_check('custom report previews reorder actual owned fields with real values',
            str_contains($preview, 'Wash light') && str_contains($preview, '777.25')
            && strpos($preview, '>Replacement value</th>') < strpos($preview, '>Product</th>')
            && str_contains($response['customPage'], 'Edit print layout with these report columns')
            && str_contains($response['customPage'], 'preview_report_source=custom%3A2'));
    }
    if ($mode === 'money-disabled') {
        report_check('custom preview omits disabled money without altering saved fields or offering restricted predicates',
            str_contains($preview, 'Wash light') && !str_contains($preview, '777.25') && !str_contains($preview, 'data-column-id="value"')
            && in_array('value', json_decode($response['definition'], true)['fields'], true)
            && !isset($response['sources']['custom:4'], $response['sources']['standard:asset-value-by-category']));
    }
    if ($mode === 'empty') {
        report_check('empty actual reports retain their real column metadata without sample substitutions',
            str_contains($preview, 'data-column-id="asset_days"') && str_contains($preview, 'No matching records.')
            && !str_contains($preview, 'Summer festival') && !str_contains($preview, 'Wash light'));
    }
    if ($mode === 'cap') {
        preg_match('/<tbody>(.*?)<\/tbody>/s', $preview, $body);
        report_check('custom preview caps actual rows without changing saved report limits',
            substr_count($body[1] ?? '', '<tr>') === 100 && json_decode($response['definition'], true)['limit'] === 500);
    }
    if ($mode === 'equipment-template') {
        report_check('custom equipment templates are never silently replaced when opening a report layout',
            str_contains($response['customPage'], 'Create Report layout with these columns')
            && str_contains($response['customPage'], 'The existing template is unchanged.')
            && json_decode($response['definition'], true)['template'] === 'builtin:pull-sheet');
    }
}
echo "$checks checks, $failed failures\n";
exit($failed ? 1 : 0);
