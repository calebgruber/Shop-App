<?php
/** Live updates endpoint helpers, passive session polling and audit pruning: php tests/live-endpoint.php */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

define('APP_ROOT', dirname(__DIR__));
foreach (['DB', 'helpers', 'Auth', 'Modules', 'Live'] as $lib) {
    require APP_ROOT . '/app/lib/' . $lib . '.php';
}
$GLOBALS['APP_CONFIG'] = ['security' => ['session_idle_mins' => 10, 'session_name' => 'live_test']];

$checks = 0;
$assert = static function (bool $ok, string $name) use (&$checks): void {
    $checks++;
    if (!$ok) {
        throw new RuntimeException('Failed: ' . $name);
    }
};

/* -- Session idle timeout: passive polls never extend it ------------------ */
final class MemorySessions implements SessionHandlerInterface, SessionUpdateTimestampHandlerInterface
{
    public static array $data = [];
    public function open(string $path, string $name): bool { return true; }
    public function close(): bool { return true; }
    public function read(string $id): string|false { return self::$data[$id] ?? ''; }
    public function write(string $id, string $data): bool { self::$data[$id] = $data; return true; }
    public function destroy(string $id): bool { unset(self::$data[$id]); return true; }
    public function gc(int $max): int|false { return 0; }
    public function validateId(string $id): bool { return true; }
    public function updateTimestamp(string $id, string $data): bool { return true; }
}
ini_set('session.use_cookies', '0');
session_set_save_handler(new MemorySessions(), true);
$boot = static function (string $mode, int $last) {
    if ($mode === '') {
        unset($_SERVER['HTTP_X_LIVE_POLL']);
    } else {
        $_SERVER['HTTP_X_LIVE_POLL'] = $mode;
    }
    MemorySessions::$data = [];
    session_id('livetestsession0000000000000000000000000000000000');
    session_start();
    $_SESSION = ['user_id' => 7, '_last' => $last];
    session_write_close();
    session_boot();
    $state = $_SESSION;
    session_write_close();
    return $state;
};
$now = time();
$s = $boot('passive', $now - 300);
$assert($s['_last'] === $now - 300 && ($s['user_id'] ?? 0) === 7, 'passive poll keeps the idle clock');
$_SESSION = $s;
$assert(abs(session_expires_in() - 300) <= 1, 'expires_in counts down from the last activity');
$s = $boot('active', $now - 300);
$assert($s['_last'] >= $now, 'active poll counts as activity');
$s = $boot('', $now - 300);
$assert($s['_last'] >= $now, 'normal requests count as activity');
$s = $boot('passive', $now - 601);
$assert(!isset($s['user_id']), 'passive poll still enforces expiry');
$_SESSION = ['_last' => $now - 900];
$assert(session_expires_in() === 0, 'expires_in never negative');

/* -- Database fixture ---------------------------------------------------- */
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
DB::setPdo($pdo);
$pdo->exec(<<<'SQL'
CREATE TABLE settings (`key` TEXT PRIMARY KEY, `value` TEXT);
CREATE TABLE roles (id INTEGER PRIMARY KEY, name TEXT, permissions TEXT, color TEXT);
CREATE TABLE users (id INTEGER PRIMARY KEY, role_id INTEGER, password_hash TEXT, is_active INTEGER, deleted_at TEXT, first_name TEXT, last_name TEXT);
CREATE TABLE audit_log (id INTEGER PRIMARY KEY, user_id INTEGER, action TEXT, entity_type TEXT, entity_id INTEGER, details TEXT, ip TEXT, created_at TEXT);
CREATE TABLE project_asset_operations (id INTEGER PRIMARY KEY, project_id INTEGER, asset_id INTEGER, created_by INTEGER);
INSERT INTO roles VALUES (2, 'Crew', '["projects.view"]', '#123456');
INSERT INTO users VALUES (3, 2, 'fixture-hash', 1, NULL, 'Crew', 'Member');
SQL);
$_SESSION = ['user_id' => 3, 'pw_fingerprint' => password_fingerprint('fixture-hash')];

/* -- Module mapping ------------------------------------------------------ */
foreach ([
    'project' => 'projects', 'project_settings' => 'projects', 'location' => 'projects', 'project_statuses' => 'projects',
    'asset' => 'assets', 'asset_type' => 'assets', 'asset_group' => 'assets', 'asset_category' => 'assets', 'barcode' => 'assets',
    'manufacturer' => 'assets', 'assignment_status' => 'assets', 'maintenance' => 'maintenance', 'maintenance_status' => 'maintenance',
    'user' => 'admin', 'role' => 'admin', 'audit' => 'admin', 'setting' => 'admin', 'settings' => 'admin', 'cms' => 'people',
    'document_template' => 'reports', 'report' => 'reports', 'custom_report' => 'reports', 'mystery' => 'global',
] as $type => $module) {
    $assert(live_entity_module($type) === $module, "$type maps to $module");
}
$assert(live_entity_module(null) === 'global', 'no entity is global');
$assert(live_ignored_action('auth.login') && live_ignored_action('user.passkey_add') && live_ignored_action('document.export'), 'noise ignored');
$assert(!live_ignored_action('user.update'), 'user changes are not noise');

/* -- Change feed --------------------------------------------------------- */
$rows = [
    [1, 9, 'project.update', 'project', 5],
    [2, 9, 'asset.update', 'asset', 1],
    [3, 9, 'maintenance.update', 'maintenance', 2],
    [4, 9, 'settings.update', 'settings', null],
    [5, 9, 'user.update', 'user', 3],
    [6, 9, 'user.update', 'user', 4],
    [7, 3, 'auth.login', null, null],
    [8, 3, 'user.passkey_add', 'user', 3],
    [9, 3, 'project.note_add', 'project', 5],
    [10, 9, 'system.migrations', null, null],
    [11, 9, 'role.update', 'role', 2],
];
foreach ($rows as [$id, $uid, $action, $type, $eid]) {
    DB::run("INSERT INTO audit_log VALUES (?, ?, ?, ?, ?, '{\"secret\":1}', '192.0.2.1', '2026-01-01 00:00:00')", [$id, $uid, $action, $type, $eid]);
}
DB::run('INSERT INTO project_asset_operations VALUES (1, 5, 1, 3), (2, 6, 1, 9)');

$feed = live_changes(0, 0);
$assert($feed['cursor'] === 11 && $feed['op_cursor'] === 2 && $feed['changes'] === [], 'no cursor: only cursors');
$feed = live_changes(11, 2);
$assert($feed['changes'] === [], 'nothing new');
$feed = live_changes(1, 1);
$actions = array_map(fn ($c) => $c['action'] . ':' . $c['entity_id'], $feed['changes']);
$assert($actions === ['settings.update:', 'user.update:3', 'project.note_add:5', 'system.migrations:', 'role.update:2', 'project.operation:6'], 'visible changes only: ' . implode(',', $actions));
$assert($feed['cursor'] === 11 && $feed['op_cursor'] === 2, 'cursors advance');
foreach ($feed['changes'] as $c) {
    $assert(array_keys($c) === ['action', 'entity_type', 'entity_id', 'module', 'user_id', 'self'], 'no details or ip leak');
}
$assert($feed['changes'][2]['self'] === true && $feed['changes'][0]['self'] === false, 'self flag');
$feed = live_changes(1, 0, 3);
$assert($feed['cursor'] === 4 && $feed['op_cursor'] === 2, 'limited batches resume from the last row');

/* -- Audit pruning ------------------------------------------------------- */
$pdo->exec('DELETE FROM audit_log');
$t = strtotime('2026-06-15 12:00:00');
$stmt = $pdo->prepare("INSERT INTO audit_log (user_id, action, created_at) VALUES (1, 'x', ?)");
for ($i = 0; $i < 5003; $i++) {
    $stmt->execute([date('Y-m-d H:i:s', $t - 8 * 86400)]);
}
$stmt->execute([date('Y-m-d H:i:s', $t - 6 * 86400)]);
$stmt->execute([date('Y-m-d H:i:s', $t - 60)]);
$assert(audit_retention_days() === 7, 'default retention 7 days');
$assert(audit_prune(false, $t) === 5003, 'old rows deleted in batches');
$assert((int) DB::value('SELECT COUNT(*) FROM audit_log') === 2, 'recent rows kept');
$assert((string) setting('audit.last_pruned_at') === (string) $t, 'last run recorded');
$stmt->execute([date('Y-m-d H:i:s', $t - 10 * 86400)]);
$assert(audit_prune(false, $t + 3600) === 0, 'at most once a day');
$assert(audit_prune(true, $t + 3600) === 1, 'forced prune ignores the daily limit');
$pdo->exec("INSERT OR REPLACE INTO settings VALUES ('audit.retention_days', '5')");
setting('__flush__');
$assert(audit_retention_days() === 5, 'custom retention');
$assert(audit_prune(false, $t + 2 * 86400) === 1, 'runs again after a day with the new retention');
$pdo->exec("INSERT OR REPLACE INTO settings VALUES ('audit.retention_days', '0')");
setting('__flush__');
$assert(audit_retention_days() === 7, 'invalid retention falls back to 7');
$pdo->exec('DROP TABLE audit_log');
$assert(audit_prune(true, $t + 5 * 86400) === 0, 'failures never throw');

echo "live endpoint: {$checks} checks ok\n";
