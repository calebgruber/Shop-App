<?php
/** Run with php tests/order-import.php. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/modules/projects/shows/_order_import.php';

$assert = function (bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
};
$throws = function (callable $fn, string $class, string $message) use ($assert): void {
    try { $fn(); } catch (Throwable $e) { $assert($e instanceof $class, $message . ': ' . get_class($e)); return; }
    $assert(false, $message . ': no exception');
};

// Destinations: price is only offered with finance permission.
$assert(isset(projects_order_import_fields(true)['price']) && !isset(projects_order_import_fields(false)['price']), 'price is finance-only');
$headers = ['SKU', 'Product Name', 'Category', 'Qty', 'Unit Price', 'Notes', 'Supplier', 'qty'];
$assert(projects_order_import_detect_mapping($headers, true) === ['sku', 'name', 'category', 'quantity', 'price', 'notes', '', ''], 'aliases detected, repeats ignored');
$assert(projects_order_import_detect_mapping($headers, false)[4] === '', 'price not suggested without finance');

// Mapping validation is positional and allowlisted.
$throws(fn () => projects_order_import_validate_mapping(['sku', 'name'], 3, true), DomainException::class, 'every column needs a destination');
$throws(fn () => projects_order_import_validate_mapping(['sku', 'quantity', 'sku'], 3, true), DomainException::class, 'destinations used once');
$throws(fn () => projects_order_import_validate_mapping(['sku', 'quantity', 'price'], 3, false), DomainException::class, 'price rejected without finance');
$throws(fn () => projects_order_import_validate_mapping(['sku', 'status', ''], 3, true), DomainException::class, 'unknown destinations rejected');
$throws(fn () => projects_order_import_validate_mapping(['sku', 'name', ''], 3, true), DomainException::class, 'quantity required');
$throws(fn () => projects_order_import_validate_mapping(['category', 'quantity', ''], 3, true), DomainException::class, 'sku or name required');
$assert(projects_order_import_validate_mapping(['name', 'quantity', ''], 3, true) === ['name', 'quantity', ''], 'valid mapping');

// Shared CSV reader from modules/assets/_csv.php.
$csv = fopen('php://memory', 'w+');
fwrite($csv, "sku,name,category,qty,price,notes\nSKU-1,,,2,10,Front\n,Speaker,Audio - Speakers,3,,\n,Speaker,,1,,\n,Cable,,x,,\n,Mystery,,1,,\nTAG9,,,1,,\n");
rewind($csv);
$raw = assets_csv_read($csv);
fclose($csv);
$rows = projects_order_import_map($raw, ['sku', 'name', 'category', 'quantity', 'price', 'notes'], true);
$assert(count($rows) === 6 && $rows[0]['sku'] === 'SKU-1' && $rows[0]['quantity'] === '2', 'rows mapped');
$assert($rows[3]['errors'] !== [], 'invalid quantity flagged');

$catalog = [
    ['id' => 10, 'name' => 'Speaker', 'tag' => '', 'product_code' => 'P10', 'category_name' => 'Audio - Speakers'],
    ['id' => 11, 'name' => 'Speaker', 'tag' => '', 'product_code' => 'P11', 'category_name' => 'Video - Monitors'],
    ['id' => 12, 'name' => 'Cable', 'tag' => '', 'product_code' => 'P12', 'category_name' => null],
    ['id' => 13, 'name' => 'Light', 'tag' => '', 'product_code' => 'P13', 'category_name' => 'Lighting'],
];
// SKU aliases are asset_barcodes values; TAG9 resolves to a product outside the catalog.
$matched = projects_order_import_match($rows, $catalog, ['sku-1' => [13], 'tag9' => [99]]);
$assert(array_column($matched, 'status') === ['matched', 'matched', 'ambiguous', 'invalid', 'unmatched', 'unmatched'], 'match statuses: ' . json_encode(array_column($matched, 'status')));
$assert($matched[0]['asset_type_id'] === 13 && $matched[1]['asset_type_id'] === 10, 'SKU and name + category matches');
$byCode = projects_order_import_match([['row' => 2, 'errors' => [], 'sku' => 'p12', 'name' => '', 'category' => '', 'quantity' => '1', 'price' => '', 'notes' => '']], $catalog, []);
$assert($byCode[0]['asset_type_id'] === 12, 'product code matched case-insensitively');
$leaf = projects_order_import_match([['row' => 2, 'errors' => [], 'sku' => '', 'name' => 'speaker', 'category' => 'Monitors', 'quantity' => '1', 'price' => '', 'notes' => '']], $catalog, []);
$assert($leaf[0]['asset_type_id'] === 11, 'subcategory leaf disambiguates');

// Merge into the draft: replace or add; other draft lines are untouched.
$draft = [
    ['asset_type_id' => 13, 'required_quantity' => 5, 'spare_quantity' => 1, 'notes' => 'Old', 'rental_price' => '4.00'],
    ['asset_type_id' => 12, 'required_quantity' => 1, 'spare_quantity' => 0, 'notes' => '', 'rental_price' => '1.00'],
];
$replace = array_column(projects_order_import_merge($draft, $matched, 'replace', true), null, 'asset_type_id');
$assert($replace[13]['required_quantity'] === '2' && $replace[13]['spare_quantity'] === '1' && $replace[13]['notes'] === 'Front' && $replace[13]['rental_price'] === 10.0, 'replace mode');
$assert($replace[12]['required_quantity'] === '1' && $replace[10]['required_quantity'] === '3', 'untouched and new lines');
$add = array_column(projects_order_import_merge($draft, $matched, 'add', false), null, 'asset_type_id');
$assert($add[13]['required_quantity'] === '7' && $add[13]['notes'] === "Old\nFront" && !isset($add[13]['rental_price']), 'add mode, no prices without finance');
$dupes = projects_order_import_merge([], [$matched[1], $matched[1]], 'replace', true);
$assert(count($dupes) === 1 && $dupes[0]['required_quantity'] === '6', 'repeated rows are summed');
$throws(fn () => projects_order_import_merge([], $matched, 'merge', true), InvalidArgumentException::class, 'unknown mode rejected');
$throws(fn () => projects_order_import_merge([['asset_type_id' => 10, 'required_quantity' => 99999, 'spare_quantity' => 0, 'notes' => '']], [$matched[1]], 'add', true), InvalidArgumentException::class, 'quantity limit enforced');

// The confirm step reuses the order save validation, version check, CSRF and permissions.
$page = (string) file_get_contents(APP_ROOT . '/modules/projects/shows/order-import.php');
foreach (["require_perm('projects.assets')", 'csrf_valid()', 'projects_order_save_lines(', 'assets_csv_session_valid(', "'draft_version'", 'random_bytes(24)'] as $needle) {
    $assert(str_contains($page, $needle), "import page uses $needle");
}
echo "Order import tests passed\n";
