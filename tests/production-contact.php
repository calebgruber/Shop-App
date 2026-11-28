<?php
/** CLI sandbox regression: php tests/production-contact.php */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require APP_ROOT . '/modules/projects/_lib.php';
require APP_ROOT . '/modules/projects/shows/_save.php';

$checks = 0;
$assert = function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed: ' . $label);
    }
    $checks++;
    echo "PASS $label\n";
};

foreach (['/projects/clients', '/projects/clients/new', '/projects/clients/99999', '/projects/clients/99999/edit'] as $path) {
    $route = Router::resolve($path);
    $assert($route['status'] === 200 && is_file($route['file']), 'legacy bookmark still resolves: ' . $path);
    $source = (string) file_get_contents($route['file']);
    $assert(str_contains($source, "require_perm('projects.view')") && str_contains($source, "redirect('projects/shows')") && !str_contains($source, 'DB::'), 'legacy route redirects without reading or mutating clients: ' . $path);
    $code = 'require ' . var_export(APP_ROOT . '/app/bootstrap.php', true) . '; $_SESSION=[]; try { require '
        . var_export($route['file'], true) . '; } catch (HttpException $e) { echo $e->status; }';
    $process = proc_open([PHP_BINARY, '-r', $code], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, APP_ROOT);
    if (!is_resource($process)) {
        throw new RuntimeException('Could not start route permission regression worker.');
    }
    fclose($pipes[0]);
    $result = stream_get_contents($pipes[1]);
    $error = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);
    $assert($exit === 0 && $result === '403' && $error === '', 'legacy route enforces project viewing permission: ' . $path);
}

$schema = (string) file_get_contents(APP_ROOT . '/database/schema.sql');
preg_match_all('/CREATE TABLE IF NOT EXISTS (\w+)/', $schema, $matches);
$prefix = 'contactreg_' . bin2hex(random_bytes(4)) . '_';
$names = array_fill_keys($matches[1], true);
$rewrite = function (string $sql) use ($prefix, $names): string {
    $sql = preg_replace_callback('/(?<!\.)\b[a-z][a-z0-9_]*\b(?!\.)/i', fn ($m) => isset($names[$m[0]]) ? $prefix . $m[0] : $m[0], $sql);
    return preg_replace('/CONSTRAINT (\w+)/', 'CONSTRAINT ' . $prefix . '$1', $sql);
};
$run = function (string $sql) use ($rewrite): void {
    foreach (DB::splitSql($rewrite($sql)) as $statement) {
        DB::pdo()->exec($statement);
    }
};
$migration = (string) file_get_contents(APP_ROOT . '/database/migrations/0007_show_contacts.sql');
try {
    $run($schema);
    $run($schema);
    $run($migration);
    $run($migration);
    $assert(DB::value('SELECT column_type FROM information_schema.columns WHERE table_schema=DATABASE() AND table_name=? AND column_name=?', [$prefix . 'projects', 'contact_name']) === 'varchar(190)', 'fresh schema and twice-run migration agree');
    DB::run('ALTER TABLE ' . $prefix . 'projects DROP COLUMN contact_name');
    $client = DB::insert($prefix . 'clients', ['name' => 'Legacy production contact']);
    $show = DB::insert($prefix . 'projects', ['name' => 'Legacy show', 'client_id' => $client]);
    $unlinked = DB::insert($prefix . 'projects', ['name' => 'No legacy client']);
    $run($migration);
    $run($migration);
    $assert(DB::value('SELECT contact_name FROM ' . $prefix . 'projects WHERE id=?', [$show]) === 'Legacy production contact', 'upgrade copies legacy client name exactly once');
    $assert(DB::value('SELECT contact_name FROM ' . $prefix . 'projects WHERE id=?', [$unlinked]) === null, 'upgrade leaves unlinked shows empty');
    DB::update($prefix . 'projects', ['contact_name' => 'Company-preferred person'], ['id' => $show]);
    $run($migration);
    $assert(DB::value('SELECT contact_name FROM ' . $prefix . 'projects WHERE id=?', [$show]) === 'Company-preferred person', 'rerun preserves edited contacts');
    DB::update($prefix . 'projects', ['contact_name' => ''], ['id' => $show]);
    $run($migration);
    $assert(DB::value('SELECT contact_name FROM ' . $prefix . 'projects WHERE id=?', [$show]) === '', 'rerun preserves deliberately cleared contacts');
    DB::update($prefix . 'projects', ['contact_name' => null], ['id' => $show]);
    $run($migration);
    $assert(DB::value('SELECT contact_name FROM ' . $prefix . 'projects WHERE id=?', [$show]) === 'Legacy production contact', 'rerun recovers a backfill interrupted after DDL');
    $assert((int) DB::value('SELECT COUNT(*) FROM ' . $prefix . 'clients') === 1 && (int) DB::value('SELECT client_id FROM ' . $prefix . 'projects WHERE id=?', [$show]) === $client, 'legacy tables and associations are preserved');
} finally {
    DB::run('SET FOREIGN_KEY_CHECKS=0');
    foreach (array_reverse($matches[1]) as $table) {
        DB::run('DROP TABLE IF EXISTS ' . $prefix . $table);
    }
    DB::run('SET FOREIGN_KEY_CHECKS=1');
}

DB::pdo()->beginTransaction();
try {
    setting_set('business.production_contact_label', '');
    $assert(ProductionContact::label() === 'Production Electrician', 'default contact label');
    setting_set('business.production_contact_label', '  Stage Manager  ');
    $assert(ProductionContact::label() === 'Stage Manager', 'company-preferred label is trimmed');
    setting_set('business.production_contact_label', '   ');
    $assert(ProductionContact::label() === 'Production Electrician', 'whitespace label falls back');
    $_POST = ['name' => 'Contact regression show', 'contact_name' => '  Chris <Production>  ', 'client_id' => '99999999'];
    [$data, $errors] = projects_form_data();
    $assert(!$errors && $data['contact_name'] === 'Chris <Production>' && !array_key_exists('client_id', $data), 'free text saves without requiring a client lookup');
    $id = DB::insert('projects', $data);
    $show = projects_load($id);
    $assert($show['contact_name'] === 'Chris <Production>' && $show['client_name'] === $show['contact_name'], 'show loader and legacy snapshot alias use new contact');
    $_GET = ['contact' => 'Chris', 'q' => 'Contact regression show'];
    ob_start();
    try {
        (static function (): void { require APP_ROOT . '/modules/projects/shows/index.php'; })();
        $html = (string) ob_get_contents();
    } finally {
        ob_end_clean();
        $_GET = [];
    }
    $assert(str_contains($html, 'Chris &lt;Production&gt;') && !str_contains($html, 'All clients'), 'combined show search and free-text contact filter work with native prepares');
    $_POST['contact_name'] = '';
    [$data, $errors] = projects_form_data($id);
    DB::update('projects', $data, ['id' => $id]);
    $assert(!$errors && projects_load($id)['contact_name'] === '', 'editing can explicitly clear a contact');
    $_POST['contact_name'] = '0';
    [$data, $errors] = projects_form_data();
    $assert(!$errors && $data['contact_name'] === '0', 'zero is a valid free-text contact');
    $_POST['contact_name'] = str_repeat('x', 191);
    [, $errors] = projects_form_data();
    $assert(isset($errors['contact_name']), 'oversized contacts are rejected');
    $_POST['contact_name'] = ['bad'];
    [, $errors] = projects_form_data();
    $assert(isset($errors['contact_name']), 'array contacts are rejected');
    $parent = DB::insert('locations', ['name' => 'Inline parent regression']);
    $_POST = ['name' => '  Studio <A>  ', 'parent_id' => (string) $parent, 'address' => 'Dock 2', 'notes' => 'Keep unsaved edits', 'phone' => '+44 123'];
    [$location, $errors] = projects_location_creation_data();
    $assert(!$errors && $location['name'] === 'Studio <A>' && $location['parent_id'] === $parent, 'inline location validates and normalizes its fields');
    $locationId = DB::insert('locations', $location);
    $assert(projects_location_options(null, $locationId)[$locationId]['label'] === 'Inline parent regression › Studio <A>', 'created location uses normal advanced-select tree label');
    $_POST = ['name' => '0', 'parent_id' => ''];
    [$location, $errors] = projects_location_creation_data();
    $assert(!$errors && $location['name'] === '0', 'zero is a valid location name');
    foreach ([
        ['name' => '', 'field' => 'name'],
        ['name' => ['bad'], 'field' => 'name'],
        ['name' => str_repeat('x', 191), 'field' => 'name'],
        ['name' => 'Valid', 'parent_id' => '1 OR 1=1', 'field' => 'parent_id'],
        ['name' => 'Valid', 'parent_id' => '99999999999', 'field' => 'parent_id'],
        ['name' => 'Valid', 'notes' => ['bad'], 'field' => 'notes'],
    ] as $case) {
        $_POST = $case;
        [, $errors] = projects_location_creation_data();
        $assert(isset($errors[$case['field']]), 'inline location rejects invalid ' . $case['field']);
    }
    DB::update('locations', ['archived' => 1], ['id' => $parent]);
    $_POST = ['name' => 'Valid', 'parent_id' => (string) $parent];
    [, $errors] = projects_location_creation_data();
    $assert(isset($errors['parent_id']), 'inline location rejects archived parents');
    $assert(!(bool) DB::pdo()->getAttribute(PDO::ATTR_EMULATE_PREPARES), 'location persistence uses native PDO prepares');
} finally {
    DB::pdo()->rollBack();
    setting('__flush__');
    $_POST = [];
}
echo "All $checks contact and location regressions passed\n";
