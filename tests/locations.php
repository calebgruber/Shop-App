<?php
/** Dependency-free SQLite regression: php tests/locations.php */
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/modules/projects/_lib.php';
require APP_ROOT . '/modules/projects/locations/_save.php';

$checks = 0;
$assert = function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) { throw new RuntimeException('Failed: ' . $label); }
    $checks++;
    echo "PASS $label\n";
};
$pdo = new PDO('sqlite::memory:', null, null, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
DB::setPdo($pdo);
$pdo->sqliteCreateFunction('NOW', fn () => '2026-12-01 00:00:00');
$pdo->exec("CREATE TABLE locations (
    id INTEGER PRIMARY KEY, parent_id INTEGER, name TEXT, address TEXT, phone TEXT, notes TEXT, archived INTEGER DEFAULT 0
);
CREATE TABLE projects (id INTEGER PRIMARY KEY, location_id INTEGER, deleted_at TEXT, start_at TEXT, end_at TEXT);
INSERT INTO locations(id,parent_id,name,archived) VALUES
    (1,NULL,'Zebra venue',0),(2,1,'Alpha room',0),(3,2,'Grandchild',0),(4,3,'Legacy fourth',0),
    (5,NULL,'Beta venue',0),(6,999,'Orphan',0),(7,8,'Cycle A',0),(8,7,'Cycle B',0),
    (9,NULL,'Archived venue',1),(10,9,'Visible room',0);
");
$all = DB::all('SELECT * FROM locations ORDER BY name');
$byId = array_column($all, null, 'id');
$assert(projects_location_parent_error(1, 0, $byId) === null, 'root accepts a child');
$assert(projects_location_parent_error(2, 0, $byId) === null, 'child accepts a grandchild');
$assert(projects_location_parent_error(3, 0, $byId) !== null, 'grandchild rejects a fourth level');
$assert(projects_location_parent_error(4, 0, $byId) !== null, 'legacy deep parent rejects new children');
$assert(projects_location_parent_error(2, 2, $byId) !== null, 'self parent rejected');
$assert(projects_location_parent_error(4, 1, $byId) !== null, 'descendant parent rejected');
$assert(projects_location_parent_error(2, 5, $byId) === null, 'leaf moves to level three');
$assert(projects_location_parent_error(5, 2, $byId) !== null, 'move checks deepest existing descendant');
$assert(projects_location_parent_error(null, 2, $byId) === null, 'moving subtree to root can repair legacy depth');
$assert(projects_location_parent_error(6, 0, $byId) !== null, 'orphan parent rejected');
$assert(projects_location_parent_error(7, 0, $byId) !== null, 'cyclic parent rejected');
$assert(projects_location_parent_error(null, 7, $byId) === null, 'breaking legacy cycle by choosing root is permitted');
$assert(projects_location_parent_error(999, 0, $byId) !== null, 'missing parent rejected');
$assert(projects_location_depth(4, $byId) === 4 && projects_location_depth(7, $byId) === null, 'depth preserves deep and cyclic legacy distinction');

$tree = projects_location_tree($all);
$ids = array_column($tree, 'id');
$assert(count($ids) === 10 && count(array_unique($ids)) === 10, 'tree retains every deep orphan and cyclic entry exactly once');
$offset = array_search(1, $ids, true);
$assert(array_slice($ids, $offset, 4) === [1, 2, 3, 4], 'parent precedes the complete nested subtree regardless of alphabetic child name');
$treeById = array_column($tree, null, 'id');
$assert($treeById[4]['tree_warning'] !== '' && $treeById[6]['tree_warning'] !== '' && $treeById[7]['tree_warning'] !== '', 'legacy deep orphan and cycle entries have repair warnings');
$assert($treeById[3]['tree_path'] === 'Zebra venue › Alpha room › Grandchild', 'full path provides missing ancestor context');

$options = projects_location_options(null, null, true);
$assert(isset($options[1], $options[2], $options[5]) && !isset($options[3], $options[4], $options[6], $options[7], $options[8], $options[9]), 'new-parent picker excludes deep broken cyclic and archived parents');
$assert(isset(projects_location_options()[4], projects_location_options()[6], projects_location_options()[7]), 'project location picker still exposes existing deep and broken entries');
$movingOptions = projects_location_options(2, 1, true);
$assert(!empty($movingOptions[1]['disabled']) && !isset($movingOptions[2]) && !isset($movingOptions[3]) && !isset($movingOptions[4]) && !isset($movingOptions[5]), 'subtree parent choices respect subtree height');
$legacyOptions = projects_location_options(4, 3, true);
$assert(!empty($legacyOptions[3]['disabled']), 'invalid current parent stays visible but disabled');
$_SESSION = [];
$html = form_select('parent_id', 'Inside', $legacyOptions, 3, ['empty' => 'Top level']);
$assert((bool) preg_match('/<option[^>]*value="3"[^>]*selected[^>]*disabled/', $html), 'disabled current parent is rendered selected');

foreach (['3', '4', '6', '7', '999', '0', '-1', '1oops', ['bad']] as $parent) {
    $_POST = ['name' => 'Test location', 'parent_id' => $parent];
    [, $errors] = location_form_data();
    $assert(isset($errors['parent_id']), 'full creation rejects invalid parent ' . json_encode($parent));
    [, $errors] = projects_location_creation_data();
    $assert(isset($errors['parent_id']), 'inline creation rejects invalid parent ' . json_encode($parent));
}
foreach (['', '1', '2'] as $parent) {
    $_POST = ['name' => 'Test location', 'parent_id' => $parent];
    [, $errors] = location_form_data();
    $assert(!$errors, 'full creation accepts valid root child or grandchild');
    [, $errors] = projects_location_creation_data();
    $assert(!$errors, 'inline creation accepts valid root child or grandchild');
}
$_POST = ['name' => 'Move subtree', 'parent_id' => '5'];
[, $errors] = location_form_data(2);
$assert(isset($errors['parent_id']), 'full edit rejects moving whole subtree too deep');
$_POST['parent_id'] = '';
[, $errors] = location_form_data(2);
$assert(!$errors, 'full edit accepts repair move to root');
unset($_POST['parent_id']);
[, $errors] = location_form_data(4);
$assert(isset($errors['parent_id']), 'disabled legacy selection cannot silently detach on submit');
$_POST = ['name' => 'Test location', 'parent_id' => '9'];
[, $errors] = projects_location_creation_data();
$assert(isset($errors['parent_id']), 'inline creation still rejects archived parents');
$_POST = [];

$matching = array_map(fn ($row) => $row + ['location_matches' => (int) !(bool) $row['archived']], $all);
$p1 = projects_location_page($matching, 1, 5);
$p2 = projects_location_page($matching, 2, 5);
$assert($p1['total'] === 9 && count($p1['rows']) === 5 && count($p2['rows']) === 4, 'page limits and totals count only matching records');
$assert(array_merge(array_column($p1['rows'], 'id'), array_column($p2['rows'], 'id')) === array_column(array_filter(projects_location_tree($matching), fn ($row) => $row['location_matches']), 'id'), 'pagination slices global tree order, not separately sorted pages');
$filtered = array_map(fn ($row) => array_replace($row, ['location_matches' => (int) in_array((int) $row['id'], [3, 10], true)]), $all);
$p = projects_location_page($filtered, 999, 25);
$assert($p['total'] === 2 && $p['page'] === 1 && count($p['rows']) === 2, 'filtered list excludes nonmatches and clamps page');
$assert($p['rows'][0]['tree_path'] === 'Archived venue › Visible room' && $p['rows'][1]['tree_level'] === 3, 'filtered children retain archived or nonmatching ancestor context');
$assert(projects_location_page([], 2)['total'] === 0, 'empty tree pagination works');

$render = function (array $query): string {
    $_GET = $query;
    ob_start();
    try {
        (static function (): void { require APP_ROOT . '/modules/projects/locations/index.php'; })();
        return (string) ob_get_contents();
    } finally { ob_end_clean(); $_GET = []; }
};
$html = $render(['q' => 'Alpha']);
$assert(str_contains($html, 'Alpha room') && str_contains($html, 'Grandchild') && !str_contains($html, 'Legacy fourth'), 'list search matches location or immediate parent without injecting nonmatches');
$assert(str_contains($html, 'Zebra venue › Alpha room › Grandchild') && str_contains($html, 'of <span>2</span>'), 'rendered search preserves full path and matching count');
$html = $render(['archived' => '1']);
$assert(str_contains($html, 'Archived venue') && !str_contains($html, 'Visible room'), 'archived filter remains exact');
$html = $render([]);
$assert(str_contains($html, 'Legacy fourth') && str_contains($html, 'Missing location #999') && str_contains($html, 'Cycle A'), 'rendered list exposes legacy deep orphan and cycle rows');
$html = $render(['sort' => 'name', 'dir' => 'desc']);
$assert(strpos($html, 'fw-medium">Zebra venue') < strpos($html, 'fw-medium">Alpha room'), 'descending sorting never puts child above its parent');
$assert((int) DB::value('SELECT COUNT(*) FROM locations') === 10, 'all checks leave source data untouched');
echo "All $checks location checks passed\n";
