<?php
/** php modules/assets/_csv_test.php — isolated, in-memory CSV import regression. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/app/bootstrap.php';
require __DIR__ . '/_csv.php';
require __DIR__ . '/items/_save.php';

final class AssetsCsvTestPdo extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace(' FOR UPDATE', '', $query);
        $query = str_replace('ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', 'ON CONFLICT (`key`) DO UPDATE SET `value`=excluded.`value`', $query);
        $query = str_replace('ON DUPLICATE KEY UPDATE `value` = `value`', 'ON CONFLICT (`key`) DO NOTHING', $query);
        return parent::prepare($query, $options);
    }
}
$pdo = new AssetsCsvTestPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
DB::setPdo($pdo);
$pdo->exec('CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE asset_categories (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, parent_id INTEGER, tag TEXT);
CREATE TABLE asset_types (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, category_id INTEGER, tag TEXT, tracking_mode TEXT, description TEXT, custom_fields TEXT);
CREATE TABLE assets (id INTEGER PRIMARY KEY AUTOINCREMENT, asset_type_id INTEGER, tag TEXT, serial TEXT, quantity INTEGER, notes TEXT, custom_values TEXT, deleted_at TEXT, archived INTEGER DEFAULT 0);
CREATE TABLE asset_barcodes (id INTEGER PRIMARY KEY AUTOINCREMENT, asset_id INTEGER, location_id INTEGER, value TEXT, type TEXT, notes TEXT);
CREATE TABLE project_orders (project_id INTEGER, barcode TEXT);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, details TEXT, ip TEXT);
CREATE TABLE locations (id INTEGER);
INSERT INTO settings VALUES ("assets.barcode_format","CODE_128");');
$checks = 0;
$assert = function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) { throw new RuntimeException('FAIL: ' . $label); }
    $checks++;
};
$read = function (string $csv): array {
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $csv);
    rewind($stream);
    try { return assets_csv_read($stream); } finally { fclose($stream); }
};
$parse = function (string $csv, ?array $mapping = null): array {
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $csv);
    rewind($stream);
    try { return assets_csv_parse($stream, $mapping); } finally { fclose($stream); }
};
if (in_array($argv[1] ?? '', ['--ui', '--ui-denied'], true)) {
    $pdo->exec('CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, permissions TEXT, color TEXT);
    CREATE TABLE users (id INTEGER PRIMARY KEY, role_id INTEGER, password_hash TEXT, is_active INTEGER, deleted_at TEXT);');
    DB::insert('roles', ['id' => 1, 'name' => 'CSV importer', 'permissions' => ($argv[1] === '--ui-denied' ? '[]' : '["assets.create"]'), 'color' => '#000000']);
    DB::insert('users', ['id' => 1, 'role_id' => 1, 'password_hash' => 'csv-test-not-a-password', 'is_active' => 1]);
    $_SESSION = ['user_id' => 1, 'pw_fingerprint' => password_fingerprint('csv-test-not-a-password'), '_csrf' => 'csv-test-csrf'];
    $request = function (array $post, string $method = 'POST'): array {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_POST = $post;
        ob_start();
        $status = 200;
        try { include __DIR__ . '/types/import.php'; }
        catch (HttpException $ex) { $status = $ex->status; }
        finally { $html = ob_get_clean(); }
        return [$status, $html];
    };
    if ($argv[1] === '--ui-denied') {
        foreach (['upload', 'map', 'import'] as $action) {
            [$status] = $request(['action' => $action, '_csrf' => 'csv-test-csrf']);
            $assert($status === 403, "$action requires assets.create");
        }
        echo "$checks CSV permission checks passed\n";
        exit;
    }
    foreach (['upload', 'map', 'import'] as $action) {
        [$status] = $request(['action' => $action, '_csrf' => ['bad']]);
        $assert($status === 419, "$action requires valid CSRF");
    }
    $raw = $read("name,sku,category,shop_quantity,\"<script>header</script>\",\nFirst,SAME,0,,\"<img src=x onerror=alert(1)>\",\nSecond,SAME,0,,unused\n");
    $_SESSION['assets_csv_upload'] = ['raw' => $raw, 'mapping' => assets_csv_detect_mapping($raw['headers']), 'token' => 'upload-one', 'expires' => time() + 1800];
    [, $html] = $request(['action' => 'map', '_csrf' => 'csv-test-csrf', 'upload_token' => 'upload-one', 'mapping' => ['name', 'sku', 'category', 'shop_quantity', '', '']]);
    $assert(isset($_SESSION['assets_csv_preview']) && count($_SESSION['assets_csv_preview']['rows']) === 2, 'map POST saves validated rows without writing inventory');
    $assert((int) DB::value('SELECT COUNT(*) FROM assets') === 0 && str_contains($html, 'Duplicate SKU/tag') && str_contains($html, 'Ignore'), 'duplicate SKUs warned in preview, no automatic combining');
    $assert(str_contains($html, '&lt;script&gt;header&lt;/script&gt;') && str_contains($html, '&lt;img src=x onerror=alert(1)&gt;') && !str_contains($html, '<script>header'), 'original headers and samples rendered with escaping');
    $assert(substr_count($html, '<select ') === 6 && substr_count($html, '<option ') === 60 && str_contains($html, '(blank header)'), 'one positional selector per column with all nine fields plus Ignore');
    $assert(str_contains($html, '<td>0</td>'), 'literal zero category is visible in preview');
    $oldPreview = $_SESSION['assets_csv_preview']['token'];
    $uploadToken = $_SESSION['assets_csv_upload']['token'];
    [, $html] = $request(['action' => 'map', '_csrf' => 'csv-test-csrf', 'upload_token' => $uploadToken, 'mapping' => ['name', '', 'category', '', '', '']]);
    $newPreview = $_SESSION['assets_csv_preview']['token'];
    $assert($newPreview !== $oldPreview && !str_contains($html, 'Duplicate SKU/tag') && str_contains($html, 'Confirm import of 2 products'), 'remap ignores duplicate SKU, defaults stock to zero and creates a new confirmation');
    [, $html] = $request(['action' => 'map', '_csrf' => 'csv-test-csrf', 'upload_token' => $uploadToken, 'mapping' => ['name', 'sku', 'category', '', '', '']]);
    $assert(str_contains($html, 'upload expired or changed') && $_SESSION['assets_csv_preview']['token'] === $newPreview, 'stale mapping form cannot invalidate a newer preview');
    [, $html] = $request(['action' => 'import', '_csrf' => 'csv-test-csrf', 'preview_token' => $oldPreview]);
    $assert(str_contains($html, 'preview expired or changed') && (int) DB::value('SELECT COUNT(*) FROM assets') === 0, 'stale confirmation cannot import remapped data');
    [, $html] = $request(['action' => 'import', '_csrf' => 'csv-test-csrf', 'preview_token' => ['bad']]);
    $assert(str_contains($html, 'preview expired or changed'), 'nested confirmation token fails safely');
    [, $html] = $request(['action' => 'map', '_csrf' => 'csv-test-csrf', 'upload_token' => $_SESSION['assets_csv_upload']['token'], 'mapping' => ['name', ['sku'], '', '', '', '']]);
    $assert(!isset($_SESSION['assets_csv_preview']) && str_contains($html, 'supported field or Ignore'), 'malformed current remapping invalidates prior confirmation without fatal errors');
    [, $html] = $request(['action' => 'map', '_csrf' => 'csv-test-csrf', 'upload_token' => $_SESSION['assets_csv_upload']['token'], 'mapping' => ['name', '', 'category', '', '', '']]);
    $expiredPreview = $_SESSION['assets_csv_preview']['token'];
    $_SESSION['assets_csv_upload']['expires'] = time() - 1;
    [, $html] = $request(['action' => 'import', '_csrf' => 'csv-test-csrf', 'preview_token' => $expiredPreview]);
    $assert(!isset($_SESSION['assets_csv_upload']) && str_contains($html, 'preview expired or changed') && (int) DB::value('SELECT COUNT(*) FROM assets') === 0, 'expired upload prevents confirmation');
    $_SESSION['assets_csv_upload'] = ['raw' => $raw, 'mapping' => assets_csv_detect_mapping($raw['headers']), 'token' => 'upload-two', 'expires' => time() + 1800];
    [, $html] = $request(['action' => 'map', '_csrf' => 'csv-test-csrf', 'upload_token' => 'upload-two', 'mapping' => ['name', '', 'category', '', '', '']]);
    $beforeUpload = $_SESSION['assets_csv_preview']['token'];
    [, $html] = $request(['action' => 'upload', '_csrf' => 'csv-test-csrf']);
    $assert(!isset($_SESSION['assets_csv_preview'], $_SESSION['assets_csv_upload']) && str_contains($html, 'Choose a CSV file'), 'even a failed replacement upload invalidates old mapping and preview');
    [, $html] = $request(['action' => 'import', '_csrf' => 'csv-test-csrf', 'preview_token' => $beforeUpload]);
    $assert(str_contains($html, 'preview expired or changed') && (int) DB::value('SELECT COUNT(*) FROM assets') === 0, 'confirmation after replacement upload fails');
    $_SESSION['assets_csv_upload'] = ['raw' => $raw, 'mapping' => assets_csv_detect_mapping($raw['headers']), 'token' => 'upload-three', 'expires' => time() + 1800];
    $request(['action' => 'map', '_csrf' => 'csv-test-csrf', 'upload_token' => 'upload-three', 'mapping' => ['name', '', 'category', '', '', '']]);
    $oldUpload = $_SESSION['assets_csv_upload']['token'];
    $oldPreview = $_SESSION['assets_csv_preview']['token'];
    [, $html] = $request([], 'GET');
    $assert(!isset($_SESSION['assets_csv_upload']) && !isset($_SESSION['assets_csv_preview']) && !str_contains($html, 'Map CSV columns'), 'fresh visit clears the mapping and preview');
    [, $html] = $request(['action' => 'map', '_csrf' => 'csv-test-csrf', 'upload_token' => $oldUpload, 'mapping' => ['name', '', 'category', '', '', '']]);
    $assert(str_contains($html, 'upload expired or changed'), 'mapping from before a fresh visit is rejected');
    [, $html] = $request(['action' => 'import', '_csrf' => 'csv-test-csrf', 'preview_token' => $oldPreview]);
    $assert(str_contains($html, 'preview expired or changed') && (int) DB::value('SELECT COUNT(*) FROM assets') === 0, 'preview from before a fresh visit cannot import');
    echo "$checks CSV POST checks passed\n";
    exit;
}
$header = "category,category,name,sku,shop_quantity,unit,default_note,description\n";
$rows = $parse("\xEF\xBB\xBF" . $header . "Lighting,Moving Heads,\"Spot, \"\"Pro\"\"\",SKU-1,0,each,\"Notes,\nsecond line\",\"Quoted description\"\nLighting,Cables,Cable,SKU-2,5,m,Keep dry,Useful\n");
$assert($rows[0]['subcategory'] === 'Moving Heads' && $rows[0]['name'] === 'Spot, "Pro"', 'BOM, duplicate categories and quoted fields');
$assert($rows[0]['default_note'] === "Notes,\nsecond line", 'multiline quoted notes');
$assert(!function_exists('assets_barcode_svg'), 'CSV parsing does not load the barcode renderer');
$assert(!$rows[0]['errors'] && $rows[0]['shop_quantity'] === '0', 'zero stock is valid');
$zipProbe = tempnam(sys_get_temp_dir(), 'shop-sheet-');
file_put_contents($zipProbe, "PK\x03\x04test");
$assert(assets_csv_is_zip_archive($zipProbe), 'ZIP workbook detection uses its file signature');
file_put_contents($zipProbe, 'not a workbook');
$assert(!assets_csv_is_zip_archive($zipProbe), 'non-ZIP spreadsheet is not treated as an archive');
unlink($zipProbe);
try {
    assets_csv_read_workbook(__FILE__, 'unsupported');
    $assert(false, 'unsupported workbook extension');
} catch (DomainException $error) {
    $assert(str_contains($error->getMessage(), 'supported spreadsheet'), 'unsupported workbook types are rejected clearly');
}
$tabStream = fopen('php://memory', 'r+');
fwrite($tabStream, "Product Name\tQty\tNotes\nAmp\t2\tChecked\n");
rewind($tabStream);
$tabRows = assets_csv_parse($tabStream, null, "\t");
fclose($tabStream);
$assert($tabRows[0]['name'] === 'Amp' && $tabRows[0]['shop_quantity'] === '2' && $tabRows[0]['default_note'] === 'Checked', 'TSV spreadsheet values auto-map by header');
$assert(count(assets_csv_preview($rows)) === 2 && !assets_csv_preview($rows)[0]['errors'], 'valid preview');
$assert(!function_exists('assets_barcode_svg'), 'SKU alias preview does not require barcode rendering dependencies');
$duplicates = $parse($header . "Lighting,Heads,First,SAME,1,ea,,\nLighting,Cables,Second,same,2,ea,,\nLighting,Cables,Third,UNIQUE,3,ea,,\n");
$preview = assets_csv_preview($duplicates);
$assert(str_contains(implode(' ', $preview[0]['errors']), 'rows 2, 3') && $preview[1]['errors'] && !$preview[2]['errors'], 'all duplicate SKU products rejected with row numbers; independent row valid');
$invalid = $parse($header . ",Child,,BAD,-1,ea,,\nLighting,,Bad2,BAD2,1.5,ea,,\nLighting,,Bad3,BAD3,1000001,ea,,\n");
$assert(count($invalid[0]['errors']) === 3 && $invalid[1]['errors'] && $invalid[2]['errors'], 'names, parent and stock validation');
$raw = $read("Product Name,Odd,Odd,,Qty,category,category,SKU,SKU\nMapped,a,b,c,,Lighting,Heads,ALIAS,unused\n");
$assert($raw['headers'] === ['Product Name', 'Odd', 'Odd', '', 'Qty', 'category', 'category', 'SKU', 'SKU'], 'original unknown, blank and duplicate headers retained by position');
$mapping = assets_csv_detect_mapping($raw['headers']);
$assert($mapping === ['name', '', '', '', 'shop_quantity', 'category', 'subcategory', 'sku', ''], 'aliases suggested, unknown and later duplicate destinations ignored');
$mapped = assets_csv_map($raw, $mapping);
$assert(!$mapped[0]['errors'] && $mapped[0]['shop_quantity'] === '0' && $mapped[0]['subcategory'] === 'Heads', 'positional automatic mapping defaults blank stock to zero');
$assert(assets_csv_detect_mapping(['category', 'category', 'subcategory', 'name']) === ['category', '', 'subcategory', 'name'], 'explicit subcategory wins over repeated category suggestion');
$reordered = $parse("Notes,Stock Qty,SKU,Item Name,Sub Category,Parent Category,Unit of Measure,Product Description,Asset Tag\nKeep,7,ORDER-SKU,Ordered,Child,Parent,each,Text,ORDER-TAG\n");
$assert(!$reordered[0]['errors'] && $reordered[0]['name'] === 'Ordered' && $reordered[0]['shop_quantity'] === '7' && $reordered[0]['default_note'] === 'Keep' && $reordered[0]['tag'] === 'ORDER-TAG', 'reordered aliases cover all nine destinations');
$manual = $parse("Odd,Odd,,Quantity\nManual,Other,SKU-DROP,not a number\n", ['name', 'description', '', '']);
$assert(!$manual[0]['errors'] && $manual[0]['name'] === 'Manual' && $manual[0]['description'] === 'Other' && $manual[0]['sku'] === '' && $manual[0]['shop_quantity'] === '0', 'arbitrary duplicate headers can be mapped and ignored invalid stock is not validated');
$ignored = $parse("name,unknown,sku,shop_quantity\nIgnored,\"" . str_repeat('X', 6000) . "\xFF\x01\",\"SKU\nBAD\",invalid\n", ['name', '', '', '']);
$assert(!$ignored[0]['errors'], 'ignored UTF-8, length, control character and SKU/quantity validation skipped');
$empty = $parse("name,category,subcategory,sku,shop_quantity,unit,default_note,description,tag\nOptional,,,,,,,,\n");
$assert(!$empty[0]['errors'] && $empty[0]['shop_quantity'] === '0', 'all optional cells may be empty');
$assert(!$parse("category,name\nShared,First\nShared,Second\n")[1]['errors'], 'name is the only required mapping and categories may repeat');
$assert($parse("name,shop_quantity\n,0\n")[0]['errors'] === ['Product name is required.'], 'blank mapped name remains a row error');
foreach ([null, 'name', [], ['name'], [1 => 'name', 0 => ''], ['name', ['sku']], ['name', 1], ['name', 'unknown'], ['name', 'name'], ['', 'sku']] as $badMap) {
    try { assets_csv_map($read("A,B\nFirst,Second\n"), $badMap); $assert(false, 'invalid mapping'); }
    catch (DomainException) { $assert(true, 'malformed, duplicate, unknown or missing name mappings rejected'); }
}
foreach (["unexpected,blank\nA,B\n", str_repeat('unknown,', 100) . "name\nA\n", "name\n" . str_repeat("Product\n", 1001), "\"name\nUnclosed"] as $csv) {
    try { $parse($csv); $assert(false, 'invalid file'); }
    catch (DomainException) { $assert(true, 'missing name destination, column/row limits and malformed header rejected'); }
}
$short = $parse("name,shop_quantity\nOnlyName\n");
$assert(!$short[0]['errors'] && $short[0]['shop_quantity'] === '0', 'missing trailing cells treated as blank');
$assert($parse("name\nExtra,cell\n")[0]['errors'] !== [], 'extra cells rejected');
$badQuote = $parse("name,shop_quantity,description\nBroken,1,\"Unclosed\n");
$assert(str_contains(implode(' ', $badQuote[0]['errors']), 'Malformed CSV quoting'), 'unclosed quotes rejected without silently swallowing rows');
$badSku = $parse("name,sku,shop_quantity\nControl,\"SKU\nCODE\",1\n");
$assert($badSku[0]['errors'] !== [], 'SKU barcode payload rejects newlines without invoking a renderer');
$assert($parse("name,sku\nIgnored,\"Unclosed\n", ['name', ''])[0]['errors'] !== [], 'malformed quoting still rejected in ignored columns');
$assert(assets_csv_import($rows) === 2, 'import creates products');
$stock = DB::one('SELECT * FROM assets WHERE id=1');
$assert((int) $stock['quantity'] === 0 && $stock['notes'] === "Notes,\nsecond line", 'zero quantity and notes persisted');
$assert(assets_custom_values($stock['custom_values']) === ['Unit' => 'each', 'SKU' => 'SKU-1'], 'unit and SKU metadata persisted');
$_POST = ['asset_type_id' => (string) $stock['asset_type_id'], 'quantity' => '0', 'tag' => $stock['tag']];
[, $errors] = asset_form_data($stock);
$assert(!$errors, 'imported zero stock remains editable without increasing quantity');
$_POST = [];
$assert((int) DB::value('SELECT COUNT(*) FROM asset_categories') === 3, 'parent reused and child categories created');
$assert((int) DB::value('SELECT COUNT(*) FROM asset_barcodes WHERE asset_id=1') === 2 && (int) DB::value("SELECT asset_id FROM asset_barcodes WHERE value='SKU-1'") === 1, 'SKU scan alias exists alongside generated barcode');
$assert(assets_csv_preview($rows)[0]['errors'] !== [], 'reimport never silently overwrites');
try { assets_csv_import($rows); $assert(false, 'reimport fails'); }
catch (DomainException) { $assert((int) DB::value('SELECT COUNT(*) FROM assets') === 2, 'reimport rollback'); }
$partial = array_values(array_filter($preview, fn ($row) => !$row['errors']));
$assert(assets_csv_import($partial) === 1 && (int) DB::value("SELECT COUNT(*) FROM asset_types WHERE name='First' OR name='Second'") === 0, 'explicit valid-row selection skips every duplicate');
$pdo->exec('INSERT INTO project_orders VALUES (1,"SHOW-1"); INSERT INTO asset_barcodes (location_id,value,type) VALUES (1,"LOCATION-1","QR_CODE");');
foreach (['SHOW-1', 'LOCATION-1', $stock['tag'], 'SKU-1'] as $code) {
    $conflict = assets_csv_preview($parse("name,sku,shop_quantity\nConflict,$code,1\n"));
    $assert($conflict[0]['errors'] !== [], 'existing namespace identifier rejected');
}
$tagged = $parse("name,sku,shop_quantity,tag\nCustom,NEW-SKU,1,CUSTOM-TAG\n");
$assert(assets_csv_import($tagged) === 1 && DB::value("SELECT tag FROM assets WHERE tag='CUSTOM-TAG'") === 'CUSTOM-TAG', 'custom stock tag and SKU alias coexist');
$futureBarcode = assets_generated_barcode((int) DB::value('SELECT MAX(id) FROM asset_barcodes') + 3, 'CODE_128');
$reserved = $parse("name,sku,shop_quantity\nReserved,A-0007,1\nAnother,$futureBarcode,1\n");
$assert(assets_csv_import($reserved) === 2, 'generated tags and barcodes skip all reserved CSV SKUs');

// The same production SQL is exercised with only MySQL lock/upsert syntax adapted.
$pdo->exec('DELETE FROM assets; DELETE FROM asset_barcodes; DELETE FROM asset_types; DELETE FROM asset_categories;
INSERT OR REPLACE INTO settings VALUES ("assets.structured_tags","1");');
$structured = $parse($header . "Lighting,Heads,Structured,STRUCT-SKU,0,ea,,\n");
$assert(assets_csv_import($structured) === 1, 'structured import creates zero-stock record');
$id = (int) DB::value('SELECT id FROM assets');
$tag = DB::value('SELECT tag FROM assets');
$assert(ctype_digit($tag) && (int) DB::value('SELECT COUNT(*) FROM asset_barcodes WHERE asset_id=?', [$id]) === 2, 'numeric tag and SKU alias coexist in structured mode');
$assert(!assets_can_remove_barcode(DB::one('SELECT * FROM asset_barcodes WHERE notes IS NULL')) && assets_can_remove_barcode(DB::one("SELECT * FROM asset_barcodes WHERE notes='Inventory CSV SKU alias'")), 'SKU alias cannot permit deleting the last structured barcode');
$plan = assets_structured_plan('CODE_128');
$assert(count($plan[$id]['barcodes']) === 1 && $plan[$id]['barcodes'][0]['value'] === $tag, 'SKU aliases excluded only from regeneration, not namespace checks');
$pdo->exec('UPDATE asset_types SET tag="99";');
assets_rebuild_tags();
$assert(DB::value("SELECT value FROM asset_barcodes WHERE notes='Inventory CSV SKU alias'") === 'STRUCT-SKU', 'SKU alias survives structured regeneration');
$assert(DB::value('SELECT value FROM asset_barcodes WHERE notes IS NULL') === DB::value('SELECT tag FROM assets'), 'structured barcode still matches generated tag');
$noCategory = assets_csv_preview($parse("name,shop_quantity\nNo category,1\n"));
$assert($noCategory[0]['errors'] !== [], 'structured category requirement previewed');
$customStructured = assets_csv_preview($parse("category,name,shop_quantity,tag\nLighting,Custom structured,1,TAG\n"));
$assert($customStructured[0]['errors'] !== [], 'structured import cannot override protected tag');
$pdo->exec('UPDATE asset_types SET tag="bad";');
$before = (int) DB::value('SELECT COUNT(*) FROM asset_types');
try { assets_csv_import($parse($header . "Lighting,Heads,Rollback,ROLLBACK,1,ea,,\n")); $assert(false, 'invalid existing structured data'); }
catch (DomainException) { $assert((int) DB::value('SELECT COUNT(*) FROM asset_types') === $before && !DB::value("SELECT 1 FROM asset_barcodes WHERE value='ROLLBACK'"), 'incompatible structured labels roll back entire import'); }

$pdo->exec('INSERT OR REPLACE INTO settings VALUES ("assets.structured_tags","0");');
$ignoredDuplicates = $parse("Product Name,SKU,Category,Qty,Notes,Description\nMapped one,SAME,Shared,,0,0\nMapped two,SAME,Shared\n", ['name', '', 'category', 'shop_quantity', 'default_note', 'description']);
$before = (int) DB::value('SELECT COUNT(*) FROM assets');
$assert(assets_csv_import($ignoredDuplicates) === 2 && (int) DB::value('SELECT COUNT(*) FROM assets') === $before + 2, 'ignored duplicate SKUs import separate products with blank/missing stock defaulted to zero');
$assert((int) DB::value("SELECT COUNT(*) FROM asset_categories WHERE name='Shared'") === 1 && (int) DB::value("SELECT COUNT(*) FROM asset_barcodes WHERE value='SAME'") === 0, 'repeated category reused without importing ignored SKU aliases');
$zeroText = DB::one("SELECT a.quantity, a.notes, t.description FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE t.name='Mapped one'");
$assert((int) $zeroText['quantity'] === 0 && $zeroText['notes'] === '0' && $zeroText['description'] === '0', 'literal zero optional text persisted rather than discarded');
$zeroTag = $parse("name,tag\nZero tag,0\n");
$assert(assets_csv_import($zeroTag) === 1 && DB::value("SELECT tag FROM assets WHERE tag='0'") === '0', 'literal zero stock tag preserved');

$route = Router::resolve('/assets/types/import');
$assert($route['file'] === __DIR__ . '/types/import.php', 'import UI is routable');
$ui = file_get_contents(__DIR__ . '/types/import.php');
$assert(str_contains($ui, "require_perm('assets.create')") && str_contains($ui, 'csrf_valid()') && str_contains($ui, 'assets_csv_session_valid(') && str_contains($ui, 'skip_invalid'), 'permission, CSRF, preview token and explicit partial choice enforced');
$assert(str_contains(file_get_contents(__DIR__ . '/types/index.php'), "url('assets/types/import')"), 'product listing links import UI');
foreach (['--ui', '--ui-denied'] as $mode) {
    $process = proc_open([PHP_BINARY, __FILE__, $mode], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (!is_resource($process)) { throw new RuntimeException('Could not run CSV POST checks.'); }
    $output = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $assert(proc_close($process) === 0 && str_contains($output, 'checks passed'), "CSV POST regression $mode: $stderr");
    echo $output;
}
echo "$checks CSV checks passed\n";
