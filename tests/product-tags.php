<?php
/** CLI MySQL sandbox regression: php tests/product-tags.php */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/modules/assets/_lib.php';
require APP_ROOT . '/modules/assets/types/_save.php';
require APP_ROOT . '/modules/projects/_lib.php';
require APP_ROOT . '/modules/projects/shows/_order.php';

$checks = 0;
$assert = function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) { throw new RuntimeException('Failed: ' . $label); }
    $checks++;
    echo "PASS $label\n";
};
$assert(assets_tag_input(' lx12 ', 'Lighting') === 'LX12', 'explicit ASCII tag normalised');
foreach (['LX-SUB', 'LX SUB', 'é', '你好', '<script>', str_repeat('A', 31), ['LX'], "LX\nSUB", "LX\0"] as $invalid) {
    try { assets_tag_input($invalid, 'Lighting'); $assert(false, 'invalid tag rejected'); }
    catch (DomainException) { $assert(true, 'invalid explicit tag rejected'); }
}
$assert(assets_tag_input('', 'Moving Head Lights') === 'MHL', 'blank generates abbreviation');
foreach (['你好', '🎭', 'Éclairage théâtre', "\xff"] as $name) {
    $assert((bool) preg_match('/^[A-Z0-9]{1,30}$/D', assets_tag_input('', $name, 'CAT42')), 'Unicode/malformed name has safe fallback');
}
$categories = [
    ['id' => 1, 'parent_id' => null, 'name' => 'Lighting', 'tag' => 'LX'],
    ['id' => 2, 'parent_id' => 1, 'name' => 'Category', 'tag' => 'CAT'],
    ['id' => 3, 'parent_id' => 2, 'name' => 'Subcategory', 'tag' => 'SUB'],
];
$types = [['id' => 12, 'name' => 'Product', 'tag' => 'PRODUCT', 'category_id' => 3]];
$assert(assets_product_code_map($types, $categories)[12] === 'LX-CAT-SUB-PRODUCT-12', 'every category and product tag precedes stable ID');
$assert(assets_product_code_map([['id' => 12, 'name' => 'Product', 'category_id' => null]], [])[12] === 'PRO-12', 'uncategorised fallback code');
for ($i = 4; $i <= 100; $i++) {
    $categories[] = ['id' => $i, 'parent_id' => $i - 1, 'name' => 'Nested', 'tag' => 'N' . $i];
}
$types[0]['category_id'] = 100;
$types[] = $types[0];
$types[1]['id'] = 13;
$codes = assets_product_code_map($types, $categories);
$assert(count(explode('-', $codes[12])) === 102 && $codes[12] !== $codes[13], 'deep hierarchy includes every ancestor and IDs guarantee uniqueness');
$broken = [['id' => 1, 'parent_id' => 2, 'name' => 'A', 'tag' => 'A'], ['id' => 2, 'parent_id' => 1, 'name' => 'B', 'tag' => 'B'], ['id' => 3, 'parent_id' => 99, 'name' => 'C', 'tag' => null]];
$paths = assets_category_path_map($broken);
$assert(count($paths[1]['tags']) === 2 && $paths[3]['path'] === 'C', 'cycles and missing parents stop safely');

$_POST = ['name' => 'Product', 'tag' => ' pr42 ', 'tracking_mode' => 'bulk'];
[$data, $errors] = asset_type_form_data();
$assert(!$errors && $data['tag'] === 'PR42', 'product form saves explicit tag');
foreach (['PR-42', str_repeat('P', 31), ['bad']] as $tag) {
    $_POST['tag'] = $tag;
    [, $errors] = asset_type_form_data();
    $assert(isset($errors['tag']), 'product form rejects invalid tag without truncating');
}
$_POST['tag'] = '';
[$data, $errors] = asset_type_form_data();
$assert(!$errors && $data['tag'] === 'PRO', 'product form blank tag generates default');
$_SESSION['_csrf'] = 'tag-regression-token';
$_POST = ['_csrf' => 'bad'];
$assert(!csrf_valid(), 'invalid CSRF denied');
$_POST = [];
$assert(!csrf_valid(), 'missing CSRF denied');
$_POST = ['_csrf' => $_SESSION['_csrf']];
$assert(csrf_valid(), 'valid CSRF accepted');
$assert(str_contains(assets_modal('tag-test', 'Tags', '/', assets_modal_input('tag', 'Tag', 'LX', 'tag')), 'name="_csrf"'), 'category modal includes CSRF token');
$_POST = [];

$schema = (string) file_get_contents(APP_ROOT . '/database/schema.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)/', $schema, $matches);
$prefix = 'tagreg_' . bin2hex(random_bytes(4)) . '_';
$names = array_fill_keys($matches[1], true);
$rewrite = function (string $sql) use ($prefix, $names): string {
    $sql = preg_replace_callback('/(?<!\.)\b[a-z][a-z0-9_]*\b(?!\.)/i', fn ($m) => isset($names[$m[0]]) ? $prefix . $m[0] : $m[0], $sql);
    return preg_replace('/CONSTRAINT (\w+)/', 'CONSTRAINT ' . $prefix . '$1', $sql);
};
$run = function (string $sql) use ($rewrite): void {
    foreach (DB::splitSql($rewrite($sql)) as $statement) { DB::pdo()->exec($statement); }
};
$migration = (string) file_get_contents(APP_ROOT . '/database/migrations/0008_product_tags.sql');
try {
    $run($schema);
    $run($schema);
    $run($migration);
    $run($migration);
    foreach (['asset_categories', 'asset_types'] as $table) {
        $assert(DB::value('SELECT column_type FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$prefix . $table, 'tag']) === 'varchar(30)', 'fresh schema and rerun migration agree: ' . $table);
        DB::run('ALTER TABLE ' . $prefix . $table . ' DROP COLUMN tag');
    }
    $category = DB::insert($prefix . 'asset_categories', ['name' => '你好', 'short_name' => 'Human']);
    $type = DB::insert($prefix . 'asset_types', ['name' => '🎭', 'category_id' => $category]);
    $asset = DB::insert($prefix . 'assets', ['asset_type_id' => $type, 'tag' => 'STOCK-OLD', 'serial' => 'SERIAL-OLD']);
    DB::insert($prefix . 'asset_barcodes', ['asset_id' => $asset, 'value' => 'BARCODE-OLD', 'type' => 'CODE_128']);
    $run($migration);
    $run($migration);
    $assert(DB::value('SELECT tag FROM ' . $prefix . 'asset_categories WHERE id=?', [$category]) === 'CAT' . $category, 'upgrade safely backfills Unicode category');
    $assert(DB::value('SELECT tag FROM ' . $prefix . 'asset_types WHERE id=?', [$type]) === 'PRODUCT' . $type, 'upgrade safely backfills Unicode product');
    DB::update($prefix . 'asset_categories', ['tag' => 'LX'], ['id' => $category]);
    DB::update($prefix . 'asset_types', ['tag' => ''], ['id' => $type]);
    $run($migration);
    $assert(DB::value('SELECT tag FROM ' . $prefix . 'asset_categories WHERE id=?', [$category]) === 'LX' && DB::value('SELECT tag FROM ' . $prefix . 'asset_types WHERE id=?', [$type]) === '', 'rerun preserves edited and deliberately blank tags');
    $assert(DB::value('SELECT short_name FROM ' . $prefix . 'asset_categories WHERE id=?', [$category]) === 'Human', 'paperwork abbreviation preserved');
    $stock = DB::one('SELECT tag,serial FROM ' . $prefix . 'assets WHERE id=?', [$asset]);
    $assert($stock['tag'] === 'STOCK-OLD' && $stock['serial'] === 'SERIAL-OLD' && DB::value('SELECT value FROM ' . $prefix . 'asset_barcodes WHERE asset_id=?', [$asset]) === 'BARCODE-OLD', 'stock tag serial and barcode unchanged');
} finally {
    DB::run('SET FOREIGN_KEY_CHECKS=0');
    foreach (array_reverse($matches[1]) as $table) { DB::run('DROP TABLE IF EXISTS ' . $prefix . $table); }
    DB::run('SET FOREIGN_KEY_CHECKS=1');
}

DB::pdo()->beginTransaction();
try {
    $user = DB::one("SELECT u.id,u.password_hash FROM users u JOIN roles r ON r.id=u.role_id WHERE u.is_active=1 AND u.deleted_at IS NULL AND r.permissions LIKE '%\"*\"%' LIMIT 1");
    $_SESSION = ['user_id' => $user['id'], 'pw_fingerprint' => password_fingerprint($user['password_hash'])];
    $cat = DB::insert('asset_categories', ['name' => 'Tag regression category', 'tag' => 'LX']);
    $type = DB::insert('asset_types', ['name' => 'Tag regression product', 'tag' => 'PRODUCT', 'category_id' => $cat]);
    $pid = DB::insert('projects', ['name' => 'Tag regression show']);
    DB::insert('project_order_lines', ['project_id' => $pid, 'asset_type_id' => $type, 'required_quantity' => 1]);
    $project = projects_load($pid);
    $snapshot = projects_order_snapshot($project);
    $oldCode = 'LX-PRODUCT-' . $type;
    $assert($snapshot['lines'][0]['product_code'] === $oldCode, 'new snapshot captures code');
    $revision = DB::insert('project_order_revisions', ['project_id' => $pid, 'revision_number' => 1, 'snapshot_json' => json_encode($snapshot)]);
    DB::update('asset_types', ['tag' => 'EDITED'], ['id' => $type]);
    $assert(json_decode(DB::value('SELECT snapshot_json FROM project_order_revisions WHERE id=?', [$revision]), true)['lines'][0]['product_code'] === $oldCode, 'tag edit leaves stored snapshot code immutable');
    unset($snapshot['lines'][0]['product_code']);
    $assert(!isset(projects_order_public_snapshot($snapshot)['lines'][0]['product_code']), 'old snapshot never gains unpredictable live code');
    $newCode = 'LX-EDITED-' . $type;
    $_GET = ['q' => $newCode];
    ob_start();
    try { (static function (): void { require APP_ROOT . '/modules/assets/types/index.php'; })(); $html = (string) ob_get_contents(); }
    finally { ob_end_clean(); }
    $assert(str_contains($html, $newCode) && str_contains($html, 'Tag regression product'), 'catalogue searches complete product code with native prepares');
    ob_start();
    try { (static function (): void { require APP_ROOT . '/app/pages/search.php'; })(); $html = (string) ob_get_contents(); }
    finally { ob_end_clean(); }
    $assert(str_contains($html, $newCode) && str_contains($html, 'Products / models'), 'global search finds zero-stock product code');
    $_GET = ['tab' => 'categories'];
    ob_start();
    try { (static function (): void { require APP_ROOT . '/modules/assets/settings/index.php'; })(); $html = (string) ob_get_contents(); }
    finally { ob_end_clean(); }
    $assert(str_contains($html, 'name="tag"') && str_contains($html, 'name="short_name"') && str_contains($html, 'pattern="[A-Za-z0-9]{1,30}"') && str_contains($html, 'name="_csrf"'), 'category editor separates editable tag and short name with validation and CSRF');
    ob_start();
    try { (static function (): void { $type = ['name' => 'Example', 'tag' => 'LX']; require APP_ROOT . '/modules/assets/types/_form.php'; })(); $html = (string) ob_get_contents(); }
    finally { ob_end_clean(); }
    $assert(str_contains($html, 'name="tag"') && str_contains($html, 'name="_csrf"') && str_contains($html, 'pattern="[A-Za-z0-9]{1,30}"'), 'product form exposes editable tag with client validation and CSRF');
} finally {
    $_GET = $_POST = [];
    DB::pdo()->rollBack();
}
echo "All $checks product tag checks passed.\n";
