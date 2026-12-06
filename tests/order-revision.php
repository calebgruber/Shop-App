<?php
/** Run with php tests/order-revision.php. SQLite fixtures; no configured database required. */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
define('APP_ROOT', dirname(__DIR__));
require APP_ROOT . '/app/lib/DB.php';
require APP_ROOT . '/modules/projects/shows/_order_revision.php';
$checks = 0;
function revision_check(string $name, bool $condition): void
{
    global $checks;
    $checks++;
    if (!$condition) {
        throw new RuntimeException($name);
    }
}
$pdo = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
DB::setPdo($pdo);
$pdo->exec('CREATE TABLE project_order_revisions(id INTEGER PRIMARY KEY,project_id INTEGER,revision_number INTEGER,snapshot_json TEXT)');
$first = ['project' => ['name' => 'Frozen'], 'lines' => [
    ['asset_type_id' => 1, 'name' => 'Changed', 'required_quantity' => 5, 'spare_quantity' => 2, 'rental_price' => 123],
    ['asset_type_id' => 2, 'name' => 'Removed', 'required_quantity' => 3, 'spare_quantity' => 1, 'unit_cost' => 999],
    ['asset_type_id' => 3, 'name' => 'Unchanged', 'required_quantity' => 4, 'spare_quantity' => 0],
]];
$second = ['project' => ['name' => 'Frozen two'], 'lines' => [
    ['asset_type_id' => 1, 'name' => 'Changed', 'required_quantity' => 8, 'spare_quantity' => 1, 'rental_price' => 456],
    ['asset_type_id' => 3, 'name' => 'Unchanged', 'required_quantity' => 4, 'spare_quantity' => 0],
    ['asset_type_id' => 4, 'name' => 'Added', 'required_quantity' => 2, 'spare_quantity' => 3],
]];
foreach ([[1, 1, $first], [2, 1, $second], [3, 99, $second]] as [$number, $project, $snapshot]) {
    DB::insert('project_order_revisions', ['project_id' => $project, 'revision_number' => $number, 'snapshot_json' => json_encode($snapshot)]);
}
revision_check('first revision has no baseline', projects_order_revision_comparison(1, 1) === null);
$initial = projects_order_comparison_snapshot($first, 1, 1);
revision_check('first revision has no deltas', !isset($initial['quantity_changes'][0]['quantity_delta']));
$display = projects_order_comparison_snapshot($second, 1, 2);
$rows = array_column($display['quantity_changes'], null, 'asset_type_id');
revision_check('correct immediately preceding revision, scoped to show', $display['comparison']['revision_number'] === 1);
revision_check('required increase and spare decrease independent', $rows[1]['required_delta'] === 3 && $rows[1]['spare_delta'] === -1 && $rows[1]['quantity_delta'] === 2);
revision_check('unchanged quantities have zero delta', $rows[3]['quantity_delta'] === 0);
revision_check('added quantities compared with zero', $rows[4]['required_delta'] === 2 && $rows[4]['spare_delta'] === 3);
revision_check('removed products retained with zero new counts', $rows[2]['quantity'] === 0 && $rows[2]['required_delta'] === -3 && $rows[2]['spare_delta'] === -1 && $rows[2]['removed']);
revision_check('no copied price on removal or comparison', !str_contains(json_encode($display['comparison']), 'cost') && !str_contains(json_encode($display['comparison']), 'price') && !isset($rows[2]['rental_price']));
revision_check('raw snapshot lines remain unchanged', $display['lines'] === $second['lines']);
$draft = projects_order_comparison_snapshot(['lines' => []], 1);
revision_check('draft compares with latest frozen revision', $draft['comparison']['revision_number'] === 2 && count($draft['quantity_changes']) === 3);
revision_check('empty initial draft has no comparison', projects_order_revision_comparison(7) === null);
$zero = projects_order_quantity_changes([['asset_type_id' => 1, 'required_quantity' => 0, 'spare_quantity' => 0]], ['lines' => $first['lines']]);
revision_check('explicit zero line is a visible removal', $zero[0]['removed'] && $zero[0]['quantity_delta'] === -7);
$transfer = projects_order_quantity_changes([['asset_type_id' => 1, 'required_quantity' => 6, 'spare_quantity' => 1]], ['lines' => $first['lines']]);
revision_check('required/spare transfer retained even when total unchanged', $transfer[0]['quantity_delta'] === 0 && $transfer[0]['required_delta'] === 1 && $transfer[0]['spare_delta'] === -1);
foreach ([[8, 3, '8 (+3)'], [2, -3, '2 (-3)'], [5, 0, '5'], [5, null, '5'], [0, -3, '0 (-3)']] as [$quantity, $delta, $expected]) {
    revision_check('quantity label ' . $expected, projects_order_quantity_label($quantity, $delta) === $expected);
}
revision_check('database snapshot bytes stay immutable', DB::value('SELECT snapshot_json FROM project_order_revisions WHERE project_id=1 AND revision_number=1') === json_encode($first));
$third = projects_order_comparison_snapshot($first, 1, 3);
revision_check('later revisions compare with immediate predecessor, not initial order', $third['comparison']['revision_number'] === 2
    && $third['quantity_changes'][0]['required_delta'] === -3 && $third['quantity_changes'][0]['spare_delta'] === 1);
$legacy = ['lines' => [['asset_type_id' => 80, 'name' => 'Legacy total', 'quantity' => 7, 'unit_cost' => 999, 'rental_price' => 123]]];
DB::insert('project_order_revisions', ['project_id' => 80, 'revision_number' => 1, 'snapshot_json' => json_encode($legacy)]);
$legacyComparison = projects_order_revision_comparison(80, 2);
revision_check('legacy quantity survives comparison as display-only metadata', $legacyComparison['lines'][0]['quantity'] === 7
    && !isset($legacyComparison['lines'][0]['required_quantity'], $legacyComparison['lines'][0]['spare_quantity'])
    && !isset($legacyComparison['lines'][0]['unit_cost'], $legacyComparison['lines'][0]['rental_price']));
revision_check('order quantity helper never interprets legacy total as required', projects_order_quantity_changes([], $legacyComparison) === []);
revision_check('legacy stored snapshot bytes remain immutable', DB::value('SELECT snapshot_json FROM project_order_revisions WHERE project_id=80') === json_encode($legacy));
echo "All $checks order revision tests passed\n";
