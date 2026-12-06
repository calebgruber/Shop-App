<?php
/** Run with php tests/operation-revision.php. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/modules/projects/shows/_operation_sessions.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
DB::setPdo($db);
$db->exec('CREATE TABLE project_orders (project_id INTEGER PRIMARY KEY, latest_revision_id INTEGER);
CREATE TABLE project_order_revisions (id INTEGER PRIMARY KEY, project_id INTEGER, revision_number INTEGER);
INSERT INTO project_orders VALUES (1, NULL), (2, 20), (3, 20);
INSERT INTO project_order_revisions VALUES (20, 2, 4);');
if (projects_operation_revision_label(1) !== 'Current order · no saved revision'
    || projects_operation_revision_label(2) !== 'Current order · latest saved revision 4 · may include newer draft changes'
    || projects_operation_revision_label(3) !== 'Current order · no saved revision') {
    throw new RuntimeException('Incorrect operation revision label');
}
$db->exec('INSERT INTO project_order_revisions VALUES (21, 2, 5); UPDATE project_orders SET latest_revision_id=21 WHERE project_id=2');
if (projects_operation_revision_label(2) !== 'Current order · latest saved revision 5 · may include newer draft changes') {
    throw new RuntimeException('Updated revision label was not refreshed');
}
echo "Operation revision labels passed\n";
