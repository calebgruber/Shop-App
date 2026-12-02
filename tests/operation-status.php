<?php
/** Run with php tests/operation-status.php. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/modules/projects/shows/_operation_sessions.php';

$assert = function (bool $condition, string $message): void {
    if (!$condition) { throw new RuntimeException($message); }
};

// Pure completion checks.
$product = fn (int $expected, array $state) => ['expected' => $expected, 'state' => $state];
$assert(!projects_operation_is_complete([], 'prep'), 'empty order is never complete');
$assert(projects_operation_is_complete([$product(2, ['prepared_quantity' => 2]), $product(1, ['prepared_quantity' => 1])], 'prep'), 'prep complete');
$assert(!projects_operation_is_complete([$product(2, ['prepared_quantity' => 1])], 'prep'), 'partial prep incomplete');
$assert(projects_operation_is_complete([$product(3, ['prepared_quantity' => 2, 'returned_quantity' => 2])], 'return'), 'return compares with prepared stock');
$assert(!projects_operation_is_complete([$product(3, ['prepared_quantity' => 2, 'returned_quantity' => 1])], 'return'), 'partial return incomplete');

// Pure transition guard.
$status = fn (int $id, int $sort, int $cancelled = 0, int $released = 0) => ['id' => $id, 'sort_order' => $sort, 'is_cancelled' => $cancelled, 'assets_released' => $released];
$assert(projects_operation_status_allowed($status(3, 3), $status(4, 4), false), 'forward move allowed');
$assert(projects_operation_status_allowed(null, $status(4, 4), false), 'move from no status allowed');
$assert(!projects_operation_status_allowed($status(5, 5), $status(4, 4), false), 'never moves backwards');
$assert(!projects_operation_status_allowed($status(4, 4), $status(4, 4), false), 'same status is no change');
$assert(!projects_operation_status_allowed($status(7, 1, 1), $status(4, 4), false), 'cancelled shows are never changed');
$assert(!projects_operation_status_allowed($status(3, 3), $status(7, 7, 1), false), 'never moves to cancelled');
$assert(!projects_operation_status_allowed($status(5, 5), $status(6, 6, 0, 1), true), 'release blocked while stock is out');
$assert(projects_operation_status_allowed($status(5, 5), $status(6, 6, 0, 1), false), 'release allowed once returned');

// Rule validation.
$statuses = [['id' => 4, 'is_cancelled' => 0], ['id' => 7, 'is_cancelled' => 1]];
$rules = projects_operation_status_validate_rules(['prep' => ['start' => '4', 'finish' => ''], 'bogus' => ['start' => '4']], $statuses);
$assert($rules === ['prep' => ['start' => 4]], 'valid rules kept; unknown operations ignored');
foreach ([['prep' => ['start' => '7']], ['prep' => ['start' => '99']], ['prep' => ['start' => 'x']], ['prep' => ['start' => ['4']]]] as $bad) {
    try {
        projects_operation_status_validate_rules($bad, $statuses);
        $assert(false, 'invalid rule accepted: ' . json_encode($bad));
    } catch (InvalidArgumentException) {
    }
}

// Applying rules against a database.
$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
DB::setPdo($db);
$db->exec("CREATE TABLE project_statuses (id INTEGER PRIMARY KEY, name TEXT, sort_order INTEGER, is_cancelled INTEGER DEFAULT 0, assets_released INTEGER DEFAULT 0);
INSERT INTO project_statuses VALUES (3,'Confirmed',3,0,0),(4,'Prepping',4,0,0),(5,'Dispatched',5,0,0),(6,'Returned',6,0,1),(7,'Cancelled',7,1,0);
CREATE TABLE projects (id INTEGER PRIMARY KEY, status_id INTEGER);
INSERT INTO projects VALUES (1,3),(2,7);
CREATE TABLE project_operation_status_rules (operation TEXT, trigger_event TEXT, status_id INTEGER, PRIMARY KEY (operation, trigger_event));
INSERT INTO project_operation_status_rules VALUES ('prep','start',4),('dispatch','start',5),('return','finish',6);
CREATE TABLE project_assets (project_id INTEGER, prepared_quantity INTEGER, returned_quantity INTEGER);
INSERT INTO project_assets VALUES (1,2,0);");

$assert(projects_operation_apply_status(1, 'pick', 'start') === null, 'no rule means no change');
$change = projects_operation_apply_status(1, 'prep', 'start');
$assert($change !== null && $change['from'] === 'Confirmed' && $change['to'] === 'Prepping' && $change['automatic'] === true, 'prep start moves to Prepping');
$assert((int) DB::value('SELECT status_id FROM projects WHERE id=1') === 4, 'status stored');
$assert(projects_operation_apply_status(1, 'prep', 'start') === null, 'repeat start is a no-op');
$assert(projects_operation_apply_status(1, 'return', 'finish') === null, 'release blocked while prepared stock is out');
$db->exec('UPDATE project_assets SET returned_quantity=2');
$assert(projects_operation_apply_status(1, 'return', 'finish')['to'] === 'Returned', 'return finish releases once returned');
$assert(projects_operation_apply_status(1, 'dispatch', 'start') === null, 'never moves a returned show back to dispatched');
$assert(projects_operation_apply_status(2, 'prep', 'start') === null, 'cancelled show is never changed');
$assert((int) DB::value('SELECT status_id FROM projects WHERE id=2') === 7, 'cancelled status kept');

// Migration seeds are safe and re-runnable.
$migration = (string) file_get_contents(APP_ROOT . '/database/migrations/0013_operation_status.sql');
$assert(str_contains($migration, 'CREATE TABLE IF NOT EXISTS project_operation_status_rules') && str_contains($migration, 'INSERT IGNORE'), 'migration is re-runnable');
$assert(substr_count($migration, 'is_cancelled=0') >= 3 || substr_count($migration, 'is_cancelled = 0') >= 3, 'seeds never map to cancelled statuses');
$assert(str_contains((string) file_get_contents(APP_ROOT . '/database/schema.sql'), 'CREATE TABLE IF NOT EXISTS project_operation_status_rules'), 'schema mirrors migration');

echo "Operation status rules passed\n";
