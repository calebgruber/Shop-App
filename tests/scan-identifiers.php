<?php
/** Run with php tests/scan-identifiers.php. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/modules/projects/shows/_operation_sessions.php';

$db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
DB::setPdo($db);
$db->exec("CREATE TABLE assets (id INTEGER PRIMARY KEY, asset_type_id INTEGER, tag TEXT, deleted_at TEXT);
CREATE TABLE asset_barcodes (asset_id INTEGER, value TEXT, notes TEXT);
CREATE TABLE project_order_lines (project_id INTEGER, asset_type_id INTEGER);
CREATE TABLE project_assets (project_id INTEGER, asset_id INTEGER);
INSERT INTO project_order_lines VALUES (1, 1), (1, 2), (1, 3);
INSERT INTO project_assets VALUES (1, 7);
INSERT INTO assets VALUES (1,1,'TAG-1',NULL), (2,2,'TAG-2',NULL), (3,2,'TAG-3',NULL),
 (4,3,'TAG-4',NULL), (5,3,'TAG-5',NULL), (6,4,'OTHER',NULL), (7,5,'LEGACY',NULL), (8,1,'DELETED','2020-01-01');
INSERT INTO asset_barcodes VALUES (1,'SKU-1','Inventory CSV SKU alias'), (1,'QR-1',NULL),
 (4,'SKU-4','Inventory CSV SKU alias'), (5,'SKU-5','Inventory CSV SKU alias'),
 (8,'DELETED-SKU','Inventory CSV SKU alias');");
$identifiers = projects_operation_identifiers(1);
$expected = [
    1 => ['label'=>'SKU', 'value'=>'SKU-1'],
    2 => ['label'=>'Example stock tag (verify stock)', 'value'=>'TAG-2'],
    3 => ['label'=>'Example SKU (verify stock)', 'value'=>'SKU-4'],
    5 => ['label'=>'Stock tag', 'value'=>'LEGACY'],
];
if ($identifiers !== $expected) {
    throw new RuntimeException('Unexpected scan identifiers: ' . json_encode($identifiers));
}
echo "Scan identifier checks passed\n";
