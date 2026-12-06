<?php
/**
 * Inventory regression tests (after composer install): php modules/assets/_inventory_test.php
 * Uses an in-memory SQLite fixture; never changes an installed database.
 */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__, 2) . '/app/bootstrap.php';
require __DIR__ . '/_lib.php';
require __DIR__ . '/items/_save.php';
require __DIR__ . '/types/_save.php';
require __DIR__ . '/barcodes/_render.php';

$checks = 0;
$failures = 0;
$check = function (string $label, bool $ok) use (&$checks, &$failures): void {
    $checks++;
    if (!$ok) { $failures++; fwrite(STDERR, "FAIL: $label\n"); }
};
$check('multi-word abbreviation', assets_abbreviation('Moving Head Lights') === 'MHL');
$check('single-word abbreviation', assets_abbreviation('Lighting') === 'LIG');
$check('Unicode abbreviation', assets_abbreviation('Éclairage théâtre') === 'ÉT');
$check('valid hierarchy', assets_valid_hierarchy([1 => null, 2 => 1, 3 => 2]));
$check('self-parent rejected', !assets_valid_hierarchy([1 => 1]));
$check('indirect cycle rejected', !assets_valid_hierarchy([1 => 3, 2 => 1, 3 => 2]));
$check('missing parent rejected', !assets_valid_hierarchy([1 => 99]));
$check('component DAG valid', assets_valid_components([['type_id' => 1, 'component_type_id' => 2], ['type_id' => 1, 'component_type_id' => 3], ['type_id' => 3, 'component_type_id' => 2]]));
$check('self component rejected', !assets_valid_components([['type_id' => 1, 'component_type_id' => 1]]));
$check('component cycle rejected', !assets_valid_components([['type_id' => 1, 'component_type_id' => 2], ['type_id' => 2, 'component_type_id' => 1]]));
foreach ([1 => true, 100 => true, 101 => true, 300 => true, 301 => false, 0 => false] as $qty => $valid) {
    $check('serial creation batch ' . $qty, asset_creation_quantity_valid($qty, 'serial') === $valid);
}
$check('invalid creation quantity rejected', !asset_creation_quantity_valid(null, 'serial'));
$check('bulk creation limit unchanged', asset_creation_quantity_valid(1000000, 'bulk') && !asset_creation_quantity_valid(1000001, 'bulk'));
$check('supplied batch serial belongs only to first stock unit', asset_batch_serial('MANUFACTURER-1', 0) === 'MANUFACTURER-1'
    && asset_batch_serial('MANUFACTURER-1', 1) === null && asset_batch_serial('MANUFACTURER-1', 2) === null);
$check('EAN-13 checksum', assets_generated_barcode(400638133393, 'EAN_13') === '4006381333931');
$check('EAN-8 checksum', assets_generated_barcode(9638507, 'EAN_8') === '96385074');
$check('UPC-A checksum', assets_generated_barcode(3600029145, 'UPC_A') === '036000291452');
$check('UPC-E eight digits', strlen(assets_generated_barcode(12345, 'UPC_E')) === 8);
$check('Codabar delimiters', assets_generated_barcode(42, 'CODABAR') === 'A000000000042B');
$check('ITF even length', strlen(assets_generated_barcode(42, 'ITF')) % 2 === 0);
foreach (array_keys(assets_barcode_types()) as $format) {
    $value = assets_generated_barcode(42, $format);
    $svg = assets_barcode_svg($value, $format);
    $check($format . ' produces barcode vector geometry', str_contains($svg, '<svg') && str_contains($svg, '<rect'));
}
$svg = assets_barcode_svg('<script>alert(1)</script>', 'QR_CODE');
$check('SVG payload escaped', !str_contains($svg, '<script>') && str_contains($svg, '&lt;script&gt;'));
foreach ([['bad', 'EAN_13'], ['12345678', 'UNKNOWN'], ["hello\n", 'QR_CODE']] as [$value, $format]) {
    try { assets_barcode_svg($value, $format); $check('invalid renderer input rejected', false); }
    catch (DomainException) { $check('invalid renderer input rejected', true); }
}
try {
    assets_generated_barcode(10000000, 'EAN_8');
    $check('barcode capacity enforced', false);
} catch (RuntimeException) { $check('barcode capacity enforced', true); }
$allocations = [
    ['project_id' => 1, 'planned' => 4, 'allocated' => 3, 'start_at' => '2026-11-28 10:00:00', 'end_at' => '2026-11-29 10:00:00'],
    ['project_id' => 2, 'planned' => 2, 'allocated' => 5, 'start_at' => '2026-11-29 23:59:00', 'end_at' => '2026-11-30 00:01:00'],
    ['project_id' => 3, 'planned' => 0, 'allocated' => 0, 'start_at' => '2026-11-29', 'end_at' => '2026-11-30'],
];
$day = assets_day_allocations($allocations, '2026-11-29');
$check('inclusive day overlap', count($day) === 2);
$check('planned vs physical not double-counted', array_sum(array_column($day, 'occupied')) === 9);
$check('outside dates excluded', assets_day_allocations($allocations, '2026-12-01') === []);
$held = [['project_id' => 1, 'planned' => 10, 'allocated' => 10, 'held' => 3, 'start_at' => '2026-11-28', 'end_at' => '2026-11-29']];
$check('prepared stock holds outside show dates', assets_day_allocations($held, '2026-12-01')[0]['occupied'] === 3);
$held[0]['live'] = false;
$check('released status cannot hide physically held stock', assets_day_allocations($held, '2026-11-28')[0]['occupied'] === 3);
$check('available shortage not clamped', 7 - array_sum(array_column($day, 'occupied')) === -2);

$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$pdo->sqliteCreateFunction('GREATEST', fn (...$values) => max($values), -1);
$pdo->sqliteCreateFunction('LEAST', fn (...$values) => min($values), -1);
DB::setPdo($pdo);
$pdo->exec('CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE asset_categories (id INTEGER PRIMARY KEY, name TEXT, parent_id INTEGER, short_name TEXT, sort_order INTEGER);
CREATE TABLE asset_types (id INTEGER PRIMARY KEY, name TEXT, tracking_mode TEXT, category_id INTEGER, custom_fields TEXT, barcode_type TEXT);
CREATE TABLE assets (id INTEGER PRIMARY KEY AUTOINCREMENT, asset_type_id INTEGER, tag TEXT UNIQUE, serial TEXT, quantity INTEGER, deleted_at TEXT);
CREATE TABLE asset_barcodes (id INTEGER PRIMARY KEY AUTOINCREMENT, asset_id INTEGER, value TEXT UNIQUE, type TEXT);
CREATE TABLE locations (id INTEGER PRIMARY KEY);
CREATE TABLE project_assets (id INTEGER PRIMARY KEY, asset_id INTEGER, project_id INTEGER, quantity INTEGER, prepared_quantity INTEGER DEFAULT 0, picked_quantity INTEGER DEFAULT 0, returned_quantity INTEGER DEFAULT 0);
CREATE TABLE projects (id INTEGER PRIMARY KEY, start_at TEXT, end_at TEXT, deleted_at TEXT, status_id INTEGER);
CREATE TABLE project_statuses (id INTEGER PRIMARY KEY, assets_released INTEGER, is_cancelled INTEGER);
CREATE TABLE project_orders (project_id INTEGER PRIMARY KEY, barcode TEXT);
INSERT INTO asset_categories VALUES (1, "Lighting", NULL, "LIG", 1), (2, "Moving Heads", 1, "MH", 2), (3, "Spot", 2, "SPO", 3);
INSERT INTO asset_types VALUES (1, "Serial fixture", "serial", 3, NULL, NULL), (2, "Bulk cable", "bulk", 1, NULL, NULL), (3, "Labour", "untracked", NULL, NULL, NULL);
INSERT INTO assets (asset_type_id, tag, serial, quantity) VALUES (1, "A-0001", "Original-serial", 1);');
setting('__flush__');
$check('hierarchical picker labels', assets_category_options()[3] === 'Lighting / Moving Heads / Spot');
$check('category descendants include nested children', assets_category_descendants(1) === [1, 2, 3]);
$check('tag increments without collisions', assets_increment_tag('A-0000') === 'A-0002');
$check('long tag preserves changing suffix', strlen(assets_increment_tag(str_repeat('X', 60))) === 60);
foreach (array_keys(assets_barcode_types()) as $format) {
    $pdo->prepare('INSERT OR REPLACE INTO settings (`key`, `value`) VALUES (?, ?)')->execute(['assets.barcode_format', $format]);
    setting('__flush__');
    assets_attach_generated_barcode(1);
}
$check('all formats generate registered barcodes', (int) DB::value('SELECT COUNT(*) FROM asset_barcodes') === 12);
$check('no placeholder barcode persisted', (int) DB::value("SELECT COUNT(*) FROM asset_barcodes WHERE value LIKE 'pending-%'") === 0);
$check('existing serial preserved', DB::value('SELECT serial FROM assets WHERE id = 1') === 'Original-serial');
$firstSerial = asset_batch_serial('BATCH-SERIAL', 0);
$check('first supplied serial is available', !assets_identifier_collision($firstSerial));
$pdo->exec('INSERT INTO assets (asset_type_id,tag,serial,quantity) VALUES (1,"BATCH-1","BATCH-SERIAL",1)');
$nextSerial = asset_batch_serial('BATCH-SERIAL', 1);
$check('next batch unit does not reuse already inserted manufacturer serial', $nextSerial === null);
$pdo->exec('DELETE FROM assets WHERE tag="BATCH-1"');
$pdo->exec('INSERT INTO project_orders VALUES (1, "SHOW-EXISTING");
INSERT INTO asset_barcodes (asset_id,value,type) VALUES (1,"A-0002","CODE_128");');
$check('show barcode collision detected', assets_identifier_collision('SHOW-EXISTING'));
$check('foreign stock barcode collision detected', assets_identifier_collision('A-0002'));
$check('same-stock barcode/tag alias allowed', !assets_identifier_collision('A-0002', 1));
$check('automatic tags skip barcode namespace', assets_increment_tag('A-0001') === 'A-0003');
$_POST = ['name' => 'New bulk model', 'tracking_mode' => 'bulk'];
[$data, $errors] = asset_type_form_data();
$check('new product validates without route ID', !$errors && $data['tracking_mode'] === 'bulk');
$_POST = ['name' => 'Serial fixture', 'tracking_mode' => 'bulk'];
[$data, $errors] = asset_type_form_data(['id' => 1, 'tracking_mode' => 'serial']);
$check('populated tracking mode cannot change', isset($errors['tracking_mode']));
$_POST = ['asset_type_id' => '2', 'quantity' => '40'];
[$data, $errors] = asset_form_data();
$check('bulk quantity retained and blank tag generated', !$errors && $data['quantity'] === 40 && $data['tag'] !== '');
$_POST = ['asset_type_id' => '1', 'quantity' => '40', 'tag' => 'NEW'];
[$data, $errors] = asset_form_data();
$check('serial stock row always one unit', !$errors && $data['quantity'] === 1);
$_POST = ['asset_type_id' => '2', 'quantity' => '-1', 'tag' => 'NEW'];
[$data, $errors] = asset_form_data();
$check('negative bulk stock rejected', isset($errors['quantity']));
$_POST = ['asset_type_id' => '2', 'quantity' => 'not-a-number', 'tag' => 'NEW'];
[$data, $errors] = asset_form_data();
$check('malformed bulk stock rejected', isset($errors['quantity']));
$_POST = ['asset_type_id' => '2', 'quantity' => '1000001', 'tag' => 'NEW'];
[$data, $errors] = asset_form_data();
$check('excessive bulk stock rejected', isset($errors['quantity']));
$_POST = ['asset_type_id' => '3', 'quantity' => '12', 'tag' => 'SERVICE'];
[$data, $errors] = asset_form_data();
$check('untracked informational quantity retained', !$errors && $data['quantity'] === 12);
$_POST = ['asset_type_id' => '2', 'quantity' => '4', 'tag' => 'A-0001'];
[$data, $errors] = asset_form_data(['id' => 1, 'asset_type_id' => 1, 'quantity' => 1, 'custom_values' => null]);
$check('allocated history cannot move products', isset($errors['asset_type_id']));
$pdo->exec('INSERT INTO assets (id, asset_type_id, tag, quantity) VALUES (2, 2, "BULK", 10);
INSERT INTO projects (id, start_at, end_at) VALUES (1, "2000-01-01", "2000-01-02");
INSERT INTO project_assets (id, asset_id, project_id, quantity, prepared_quantity, picked_quantity) VALUES (1, 2, 1, 10, 10, 10);');
$_POST = ['asset_type_id' => '2', 'quantity' => '1', 'tag' => 'BULK'];
$existing = ['id' => 2, 'asset_type_id' => 2, 'quantity' => 10, 'custom_values' => null];
[, $errors] = asset_form_data($existing);
$check('past-ended picked stock cannot be reduced', isset($errors['quantity']));
$pdo->exec('UPDATE project_assets SET picked_quantity = 0 WHERE id = 1');
[, $errors] = asset_form_data($existing);
$check('past-ended prepared stock cannot be reduced', isset($errors['quantity']));
$pdo->exec('UPDATE project_assets SET returned_quantity = 10 WHERE id = 1');
[, $errors] = asset_form_data($existing);
$check('returned past stock permits reduction', !isset($errors['quantity']));
$pdo->exec('INSERT INTO projects (id) VALUES (2);
INSERT INTO project_assets (id, asset_id, project_id, quantity) VALUES (2, 2, 2, 4);');
[, $errors] = asset_form_data($existing);
$check('undated legacy reservation cannot be reduced below demand', isset($errors['quantity']));
$_POST['quantity'] = '4';
[, $errors] = asset_form_data($existing);
$check('undated reservation permits sufficient quantity', !isset($errors['quantity']));
$migration = DB::splitSql((string) file_get_contents(APP_ROOT . '/database/migrations/0003_inventory.sql'));
$check('migration statements split with enum quoting intact', count($migration) === 18 && str_contains($migration[8], "''serial''"));

echo "$checks inventory checks; $failures failures\n";
exit($failures ? 1 : 0);
