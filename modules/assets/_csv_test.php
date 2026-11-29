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
$parse = function (string $csv): array {
    $stream = fopen('php://memory', 'r+');
    fwrite($stream, $csv);
    rewind($stream);
    try { return assets_csv_parse($stream); } finally { fclose($stream); }
};
$header = "category,category,name,sku,shop_quantity,unit,default_note,description\n";
$rows = $parse("\xEF\xBB\xBF" . $header . "Lighting,Moving Heads,\"Spot, \"\"Pro\"\"\",SKU-1,0,each,\"Notes,\nsecond line\",\"Quoted description\"\nLighting,Cables,Cable,SKU-2,5,m,Keep dry,Useful\n");
$assert($rows[0]['subcategory'] === 'Moving Heads' && $rows[0]['name'] === 'Spot, "Pro"', 'BOM, duplicate categories and quoted fields');
$assert($rows[0]['default_note'] === "Notes,\nsecond line", 'multiline quoted notes');
$assert(!function_exists('assets_barcode_svg'), 'CSV parsing does not load the barcode renderer');
$assert(!$rows[0]['errors'] && $rows[0]['shop_quantity'] === '0', 'zero stock is valid');
$assert(count(assets_csv_preview($rows)) === 2 && !assets_csv_preview($rows)[0]['errors'], 'valid preview');
$assert(!function_exists('assets_barcode_svg'), 'SKU alias preview does not require barcode rendering dependencies');
$duplicates = $parse($header . "Lighting,Heads,First,SAME,1,ea,,\nLighting,Cables,Second,same,2,ea,,\nLighting,Cables,Third,UNIQUE,3,ea,,\n");
$preview = assets_csv_preview($duplicates);
$assert(str_contains(implode(' ', $preview[0]['errors']), 'rows 2, 3') && $preview[1]['errors'] && !$preview[2]['errors'], 'all duplicate SKU products rejected with row numbers; independent row valid');
$invalid = $parse($header . ",Child,,BAD,-1,ea,,\nLighting,,Bad2,BAD2,1.5,ea,,\nLighting,,Bad3,BAD3,1000001,ea,,\n");
$assert(count($invalid[0]['errors']) === 3 && $invalid[1]['errors'] && $invalid[2]['errors'], 'names, parent and stock validation');
foreach (["name,name,shop_quantity\nA,B,1\n", "name,unexpected,shop_quantity\nA,B,1\n", "category,name\nA,B\n"] as $csv) {
    try { $parse($csv); $assert(false, 'invalid headers'); }
    catch (DomainException) { $assert(true, 'invalid headers rejected'); }
}
$short = $parse("name,shop_quantity\nOnlyName\n");
$assert($short[0]['errors'] !== [], 'wrong column counts rejected');
$badQuote = $parse("name,shop_quantity,description\nBroken,1,\"Unclosed\n");
$assert(str_contains(implode(' ', $badQuote[0]['errors']), 'Malformed CSV quoting'), 'unclosed quotes rejected without silently swallowing rows');
$badSku = $parse("name,sku,shop_quantity\nControl,\"SKU\nCODE\",1\n");
$assert($badSku[0]['errors'] !== [], 'SKU barcode payload rejects newlines without invoking a renderer');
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

$route = Router::resolve('/assets/types/import');
$assert($route['file'] === __DIR__ . '/types/import.php', 'import UI is routable');
$ui = file_get_contents(__DIR__ . '/types/import.php');
$assert(str_contains($ui, "require_perm('assets.create')") && str_contains($ui, 'csrf_valid()') && str_contains($ui, 'hash_equals(') && str_contains($ui, 'skip_invalid'), 'permission, CSRF, preview token and explicit partial choice enforced');
$assert(str_contains(file_get_contents(__DIR__ . '/types/index.php'), "url('assets/types/import')"), 'product listing links import UI');
echo "$checks CSV checks passed\n";
