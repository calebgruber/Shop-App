<?php
/** Operation card barcodes and their setting: php tests/operation-card-barcodes.php (requires PDO SQLite; geometry checks need composer install) */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_ROOT', dirname(__DIR__));
foreach (['DB', 'helpers'] as $lib) {
    require APP_ROOT . '/app/lib/' . $lib . '.php';
}
require APP_ROOT . '/modules/assets/_lib.php';
require APP_ROOT . '/modules/projects/shows/_operation_sessions.php';
if (!function_exists('projects_order_categories')) {
    function projects_order_categories(): array
    {
        return [1 => 'Lighting'];
    }
}

final class MysqlishPdo extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        $query = str_replace('ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)', 'ON CONFLICT(`key`) DO UPDATE SET `value` = excluded.`value`', $query);
        return parent::prepare($query, $options);
    }
}

$pdo = new MysqlishPdo('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
DB::setPdo($pdo);
$pdo->exec(<<<'SQL'
CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE asset_types (id INTEGER PRIMARY KEY, name TEXT, category_id INTEGER);
CREATE TABLE assets (id INTEGER PRIMARY KEY, asset_type_id INTEGER, tag TEXT, deleted_at TEXT);
CREATE TABLE asset_barcodes (asset_id INTEGER, value TEXT, notes TEXT);
CREATE TABLE project_order_lines (project_id INTEGER, asset_type_id INTEGER, required_quantity INTEGER, spare_quantity INTEGER);
CREATE TABLE project_assets (project_id INTEGER, asset_id INTEGER, quantity INTEGER, prepared_quantity INTEGER, picked_quantity INTEGER,
    dispatched_quantity INTEGER, returned_quantity INTEGER, qc_quantity INTEGER);
INSERT INTO asset_types VALUES (1, 'Spotlight', 1), (2, 'Mystery', 1);
INSERT INTO assets VALUES (1, 1, 'SPOT-001', NULL);
INSERT INTO project_order_lines VALUES (1, 1, 1, 0), (1, 2, 1, 0);
SQL);

$checks = 0;
$assert = static function (bool $ok, string $name) use (&$checks): void {
    $checks++;
    if (!$ok) {
        throw new RuntimeException('Failed: ' . $name);
    }
};
$byType = static function (): array {
    return array_column(projects_operation_products(1), null, 'asset_type_id');
};

$assert(projects_operation_card_barcodes_enabled(), 'Card barcodes default to enabled');
$products = $byType();
$assert(array_key_exists('barcode', $products[1]) && $products[2]['barcode'] === null, 'Products without a tag or SKU get no barcode');
$geometry = is_file(APP_ROOT . '/vendor/autoload.php');
if ($geometry) {
    $code = $products[1]['barcode'];
    $assert(is_array($code) && $code['value'] === 'SPOT-001' && $code['width'] > 0 && $code['height'] > 0 && !$code['matrix'], 'Enabled cards carry default Code 128 geometry for the stock tag');
    $assert(count($code['bars']) > 5 && !array_filter($code['bars'], fn ($bar) => count($bar) !== 4 || array_filter($bar, fn ($n) => !is_float($n) && !is_int($n))), 'Barcode geometry is numeric only');
    $dense = projects_operation_barcode('ABCDEFGHIJKLMNOPQRST');
    $assert(is_array($dense) && $dense['width'] / 2 > 250 && $dense['width'] > $code['width'] * 1.5,
        'A 20-character Code 128 barcode exposes its full module width rather than a fixed display width');
    $assert(projects_operation_barcode("bad\nvalue") === null && projects_operation_barcode('') === null, 'Unprintable values are rejected');
    $samples = [
        'CODE_128' => 'ABC-123', 'CODE_39' => 'ABC-123', 'QR_CODE' => 'café-123',
        'DATA_MATRIX' => 'ABC-123', 'EAN_13' => '4006381333931', 'EAN_8' => '96385074',
        'UPC_A' => '036000291452', 'UPC_E' => '01234565', 'ITF' => '123456',
        'CODABAR' => '12345', 'PDF_417' => 'ABC-123', 'AZTEC' => 'ABC-123',
    ];
    foreach ($samples as $format => $value) {
        setting_set('assets.barcode_format', $format);
        $actual = projects_operation_barcode($value);
        $assert(is_array($actual) && $actual['value'] === $value, "$format preserves its identifier");
        $svg = new DOMDocument();
        $svg->loadXML(assets_barcode_svg($value, $format), LIBXML_NONET);
        $expectedBars = [];
        foreach ($svg->getElementsByTagName('g') as $group) {
            if ($group->getAttribute('id') !== 'bars') { continue; }
            foreach ($group->getElementsByTagName('rect') as $bar) {
                $expectedBars[] = array_map(fn ($name) => (float) $bar->getAttribute($name), ['x', 'y', 'width', 'height']);
            }
        }
        $assert($actual['bars'] === $expectedBars && $actual['width'] === (float) $svg->documentElement->getAttribute('width')
            && $actual['height'] === (float) $svg->documentElement->getAttribute('height'), "$format uses the shared renderer and quiet zones");
        $assert($actual['matrix'] === in_array($format, ['QR_CODE', 'DATA_MATRIX', 'AZTEC'], true), "$format uses the appropriate display shape");
    }
    setting_set('assets.barcode_format', 'CODE_39');
    $assert(projects_operation_barcode('abc') === null && projects_operation_barcode('ABC-123') !== $code, 'Code 39 validates values and does not reuse cached Code 128 geometry');
    setting_set('assets.barcode_format', 'EAN_13');
    $assert(projects_operation_barcode('4006381333932') === null && projects_operation_barcode('ABC-123') === null, 'Retail values require valid digits and check digits');
    setting_set('assets.barcode_format', 'ITF');
    $assert(projects_operation_barcode('123') === null, 'ITF rejects odd-length values');
    setting_set('assets.barcode_format', 'CODABAR');
    $assert(projects_operation_barcode('A123B') === null, 'Codabar delimiters are not encoded as part of the scanner value');
    setting_set('assets.barcode_format', 'QR_CODE');
    $assert(projects_operation_barcode("\xff") === null && projects_operation_barcode(str_repeat('a', 191)) === null, 'Invalid UTF-8 and overlong values are rejected');
    setting_set('assets.barcode_format', 'invalid');
    $assert(projects_operation_barcode('SPOT-001') === $code, 'Unknown setting falls back to the system default Code 128');
    setting_set('assets.barcode_format', 'EAN_13');
    $products = $byType();
    $assert($products[1]['identifier']['value'] === 'SPOT-001' && $products[1]['barcode'] === null, 'Invalid identifier remains visible without a barcode');
    setting_set('assets.barcode_format', 'QR_CODE');
    $pdo->exec("INSERT INTO asset_barcodes (asset_id, value, notes) VALUES (1, 'SKU-001', 'Inventory CSV SKU alias')");
    $products = $byType();
    $assert($products[1]['identifier']['value'] === 'SKU-001' && $products[1]['barcode']['value'] === 'SKU-001'
        && $products[1]['barcode']['matrix'], 'Product cards encode the selected SKU in the configured default type');
    setting_set('assets.barcode_format', 'CODE_128');
} else {
    $assert($products[1]['barcode'] === null, 'Without composer packages cards silently omit the barcode');
}

setting_set('operations.card_barcodes', '0');
$assert(!projects_operation_card_barcodes_enabled(), 'Card barcodes can be disabled');
$assert($byType()[1]['barcode'] === null, 'Disabled setting removes barcodes from operation cards');
setting_set('operations.card_barcodes', '1');
$assert(projects_operation_card_barcodes_enabled(), 'Card barcodes can be re-enabled');
if ($geometry) {
    $assert($byType()[1]['barcode']['value'] === 'SKU-001', 'Re-enabled cards restore the selected scanner value');
}

$scan = (string) file_get_contents(APP_ROOT . '/modules/projects/shows/_tab_scan.php');
$assert(str_contains($scan, "createElementNS(ns,'rect')") && !str_contains($scan, 'innerHTML'), 'Cards draw barcodes with DOM APIs, never innerHTML');
$assert(substr_count($scan, 'barcodeGraphic(') >= 3, 'Both the card grid and the single-product view show the barcode');
$assert(str_contains($scan, 'width: max(6rem, calc(var(--barcode-modules) * 1.5px))')
    && str_contains($scan, 'width: max(3.5rem, calc(var(--barcode-modules) * 1.5px))')
    && str_contains($scan, 'overflow-x: auto') && str_contains($scan, 'height: auto')
    && str_contains($scan, "preserveAspectRatio','xMinYMid meet"), 'Barcodes scale by module count and preserve proportions with horizontal overflow');
$assert(!preg_match('/\son(?:click|submit|change|load)=/i', $scan), 'Scan view uses no inline event handlers');
$settings = (string) file_get_contents(APP_ROOT . '/modules/operations/settings/index.php');
$assert(str_contains($settings, 'Show item barcodes on operation cards') && str_contains($settings, "value=\"card_barcodes\"") && str_contains($settings, 'csrf_field()'), 'Operations settings offer the CSRF-protected toggle');
$assert(str_contains($settings, 'organisation’s default barcode type') && !str_contains($settings, 'small Code 128 barcode'), 'Help describes the configured type and invalid values');

echo "All $checks operation card barcode checks passed" . ($geometry ? '' : ' (barcode geometry skipped: run composer install)') . "\n";
