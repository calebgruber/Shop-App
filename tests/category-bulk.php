<?php
/** Category bulk colour / icon editing: php tests/category-bulk.php (requires PDO SQLite) */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_ROOT', dirname(__DIR__));
function csp_nonce(): string
{
    return 'category-bulk-test-nonce';
}
foreach (['DB', 'helpers', 'ProductionContact', 'Auth', 'Modules', 'View', 'Files', 'Domain', 'Router'] as $lib) {
    require APP_ROOT . '/app/lib/' . $lib . '.php';
}
require APP_ROOT . '/modules/assets/_lib.php';

final class MysqlishPdo extends PDO
{
    public function prepare(string $query, array $options = []): PDOStatement|false
    {
        return parent::prepare((string) preg_replace('/\s+FOR UPDATE\b/', '', $query), $options);
    }
}

$pdo = new MysqlishPdo('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
DB::setPdo($pdo);
$pdo->exec(<<<'SQL'
CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, permissions TEXT, color TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY, role_id INTEGER, password_hash TEXT, is_active INTEGER, deleted_at TEXT,
    first_name TEXT, last_name TEXT, color TEXT, email TEXT);
CREATE TABLE asset_categories (id INTEGER PRIMARY KEY, name TEXT, tag TEXT, parent_id INTEGER, sort_order INTEGER, color TEXT, icon TEXT, short_name TEXT);
CREATE TABLE asset_types (id INTEGER PRIMARY KEY, name TEXT, category_id INTEGER);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, details TEXT, ip TEXT, created_at TEXT);
INSERT INTO roles VALUES (1, 'Administrator', '["*"]', '#123456'), (2, 'Crew', '["assets.view","assets.edit"]', '#654321');
INSERT INTO users VALUES (1, 1, 'fixture-hash', 1, NULL, 'Test', 'Admin', '#123456', 'admin@example.invalid'),
    (2, 2, 'fixture-hash', 1, NULL, 'Test', 'Crew', '#654321', 'crew@example.invalid');
INSERT INTO asset_categories VALUES (1, 'Lighting', NULL, NULL, 1, '#111111', 'bulb', NULL),
    (2, 'Moving heads', NULL, 1, 2, '#222222', 'bulb', NULL),
    (3, 'Sound', NULL, NULL, 3, '#333333', 'speaker', NULL);
SQL);
$_SESSION = ['user_id' => 1, 'pw_fingerprint' => password_fingerprint('fixture-hash')];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/assets/settings';
$GLOBALS['APP_ROUTE'] = ['ids' => []];

/** Child mode: run one POST through the real page handler, then report flashes and rows on exit (redirect() exits). */
if (($argv[1] ?? '') === 'post') {
    $_SESSION['user_id'] = (int) $argv[2];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_POST = json_decode((string) $argv[3], true);
    register_shutdown_function(static function (): void {
        echo json_encode(['flash' => $_SESSION['_flash'] ?? [], 'rows' => DB::all('SELECT id, color, icon FROM asset_categories ORDER BY id'),
            'audits' => (int) DB::value("SELECT COUNT(*) FROM audit_log WHERE action = 'asset_category.update'")]);
    });
    try {
        require APP_ROOT . '/modules/assets/settings/index.php';
    } catch (HttpException $e) {
        $_SESSION['_flash'][] = ['type' => 'http', 'message' => (string) $e->status];
    }
    exit(0);
}

$checks = 0;
$assert = static function (bool $ok, string $name) use (&$checks): void {
    $checks++;
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . "\n";
    if (!$ok) {
        exit(1);
    }
};
$post = static function (int $user, array $data): array {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' post ' . $user . ' ' . escapeshellarg(json_encode($data));
    $out = (string) shell_exec($cmd);
    return json_decode(substr($out, (int) strrpos($out, '{"flash"')), true) ?? ['raw' => $out];
};

// Page UI: selection checkboxes, select-all, bulk colour/icon form.
ob_start();
try {
    require APP_ROOT . '/modules/assets/settings/index.php';
    $html = (string) ob_get_contents();
} finally {
    ob_end_clean();
}
$assert(str_contains($html, 'id="category-bulk"') && str_contains($html, 'value="category_bulk_style"') && str_contains($html, 'name="_csrf"'), 'categories page has a CSRF-protected bulk style form');
$assert(substr_count($html, 'data-category-select aria-label=') === 3 && str_contains($html, 'name="ids[]" value="2" form="category-bulk"'), 'every category (including children) has a selection checkbox tied to the bulk form');
$assert(str_contains($html, 'id="category-select-all"') && str_contains($html, 'name="bulk_color"') && str_contains($html, 'name="bulk_icon"'), 'select all plus colour and icon fields are shown');
$assert(str_contains($html, 'nonce="category-bulk-test-nonce"') && !preg_match('/\son(?:click|submit|change|input)=/i', $html), 'bulk script uses the CSP nonce and no inline handlers');

// Helper validation mirrors the single edit form.
foreach ([
    [[], '#ff0000', '', 'Select at least one'],
    [[1], '', '', 'Choose a colour or an icon'],
    [[1], 'red', '', 'Colour must be'],
    [[1], '#12345', '', 'Colour must be'],
    [[1], '', 'bad icon!', 'Icon must be'],
    [[1], '', str_repeat('a', 61), 'Icon must be'],
    [[1, 99], '#ff0000', '', 'no longer exist'],
] as [$ids, $color, $icon, $message]) {
    try {
        assets_category_bulk_style($ids, $color, $icon);
        $assert(false, 'rejects ' . $message);
    } catch (InvalidArgumentException $e) {
        $assert(str_contains($e->getMessage(), $message), 'rejects: ' . $message);
    }
}
$assert(DB::value("SELECT COUNT(*) FROM asset_categories WHERE color IN ('#111111','#222222','#333333')") === 3, 'rejected requests change nothing');

$assert(assets_category_bulk_style([1, 2], '#AABBCC', '') === 2, 'colour only updates the selected categories');
$rows = DB::pairs('SELECT id, color FROM asset_categories');
$assert($rows[1] === '#aabbcc' && $rows[2] === '#aabbcc' && $rows[3] === '#333333', 'colour normalised to lowercase; unselected category untouched');
$assert(DB::value('SELECT icon FROM asset_categories WHERE id = 1') === 'bulb', 'blank icon keeps the existing icon');
$assert(assets_category_bulk_style([2, 3], '', 'TI-Speaker') === 1 && DB::value('SELECT icon FROM asset_categories WHERE id = 2') === 'speaker', 'icon only update accepts Tabler names (ti- prefix stripped)');
$assert(DB::value('SELECT color FROM asset_categories WHERE id = 3') === '#333333', 'blank colour keeps the existing colour');
$assert(assets_category_bulk_style([1], '#aabbcc', 'bulb') === 0, 'unchanged categories are not rewritten');
$assert((int) DB::value("SELECT COUNT(*) FROM audit_log WHERE action = 'asset_category.update' AND details LIKE '%\"bulk\":true%'") === 3, 'each changed category is audited');

// Full request path (child processes): permission gate and flash feedback.
$result = $post(1, ['action' => 'category_bulk_style', 'ids' => ['1', '3'], 'bulk_color' => '#00ff00', 'bulk_icon' => 'star']);
$assert(($result['flash'][0]['type'] ?? '') === 'success' && $result['rows'][0]['color'] === '#00ff00' && $result['rows'][2]['icon'] === 'star' && $result['rows'][1]['color'] === '#222222', 'admin bulk POST applies colour and icon to the selection');
$result = $post(1, ['action' => 'category_bulk_style', 'ids' => ['1'], 'bulk_color' => 'javascript:x', 'bulk_icon' => '']);
$assert(($result['flash'][0]['type'] ?? '') === 'danger' && $result['audits'] === 0, 'invalid colour POST is refused with an error');
$result = $post(2, ['action' => 'category_bulk_style', 'ids' => ['1'], 'bulk_color' => '#00ff00', 'bulk_icon' => '']);
$assert(($result['flash'][0]['message'] ?? '') === '403' && $result['rows'][0]['color'] === '#111111', 'users without assets.settings are forbidden');

echo "$checks checks passed\n";
