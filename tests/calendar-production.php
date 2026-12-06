<?php
/** CLI regression for show dates, calendar feed and production calendar uploads: php tests/calendar-production.php */
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
require dirname(__DIR__) . '/app/bootstrap.php';
require_once APP_ROOT . '/app/lib/ProductionCalendar.php';
require_once APP_ROOT . '/modules/projects/shows/_dates.php';

$checks = 0;
$assert = function (bool $ok, string $label) use (&$checks): void {
    if (!$ok) {
        throw new RuntimeException('Failed: ' . $label);
    }
    $checks++;
    echo "PASS $label\n";
};

// Migration and schema agree and are re-runnable.
$migration = (string) file_get_contents(APP_ROOT . '/database/migrations/0012_calendar_production.sql');
$schema = (string) file_get_contents(APP_ROOT . '/database/schema.sql');
$assert(str_contains($migration, 'CREATE TABLE IF NOT EXISTS project_dates') && !preg_match('/CREATE TABLE (?!IF NOT EXISTS)/', $migration), 'migration only uses re-runnable DDL');
$assert(str_contains($schema, trim($migration)), 'schema.sql mirrors the project_dates migration');
$assert(str_contains($migration, 'REFERENCES projects (id) ON DELETE CASCADE'), 'project dates cascade with their show');

// Additional date validation.
$_POST = ['pd_label' => 'Load-in', 'pd_start' => ['date' => '2026-12-01', 'time' => ''], 'pd_end' => ['date' => '', 'time' => ''], 'pd_notes' => ''];
[$data, $errors] = projects_date_form_data();
$assert(!$errors && $data['start_at'] === '2026-12-01 00:00:00' && $data['end_at'] === '2026-12-01 23:59:00' && $data['notes'] === null, 'date without times becomes an all-day item');
$_POST = ['pd_label' => 'Rehearsal', 'pd_start' => ['date' => '2026-12-02', 'time' => '09:30'], 'pd_end' => ['date' => '2026-12-02', 'time' => '17:00'], 'pd_notes' => 'Bring radios'];
[$data, $errors] = projects_date_form_data();
$assert(!$errors && $data['start_at'] === '2026-12-02 09:30:00' && $data['end_at'] === '2026-12-02 17:00:00' && $data['notes'] === 'Bring radios', 'timed date keeps its start and end');
$_POST = ['pd_label' => '', 'pd_start' => ['date' => '', 'time' => '']];
[, $errors] = projects_date_form_data();
$assert(isset($errors['pd_label'], $errors['pd_start']), 'label and start are required');
$_POST = ['pd_label' => 'Pickup', 'pd_start' => ['date' => '2026-12-05', 'time' => '10:00'], 'pd_end' => ['date' => '2026-12-04', 'time' => '10:00']];
[, $errors] = projects_date_form_data();
$assert(isset($errors['pd_end']), 'end before start is rejected');
$_POST = [];

// Feed event shape.
$event = projects_date_event(['id' => 7, 'project_id' => 3, 'project_name' => 'Panto', 'label' => 'Load-in', 'start_at' => '2026-12-01 00:00:00', 'end_at' => '2026-12-02 23:59:00', 'notes' => null, 'manager_name' => 'Sam Lee'], '#066fd1');
$assert($event['title'] === 'Panto — Load-in' && $event['allDay'] === true && $event['start'] === '2026-12-01' && $event['end'] === '2026-12-03', 'all-day date is a separate labelled event with an exclusive end');
$event = projects_date_event(['id' => 8, 'project_id' => 3, 'project_name' => 'Panto', 'label' => 'Rehearsal', 'start_at' => '2026-12-02 09:30:00', 'end_at' => '2026-12-02 17:00:00', 'notes' => 'x'], '#066fd1');
$assert($event['allDay'] === false && $event['start'] === '2026-12-02T09:30:00' && $event['id'] === 'date-8', 'timed date keeps its times');

// Feed and calendar use the manager, never repeat a named parameter in one query, and keep permissions.
$feed = (string) file_get_contents(APP_ROOT . '/modules/projects/calendar/feed.php');
$assert(str_contains($feed, 'manager_name') && !str_contains($feed, 'contact_name'), 'feed titles use the assigned manager');
$assert(str_contains($feed, 'FROM project_dates d') && str_contains($feed, 'projects_date_event('), 'feed includes additional dates');
$index = (string) file_get_contents(APP_ROOT . '/modules/projects/calendar/index.php');
$assert(str_contains($index, 'threeMonth') && str_contains($index, "duration: {months: 3}") && !str_contains($index, 'contact_name'), 'calendar offers a 3-month view and lists managers');
foreach (['feed' => $feed, 'index' => $index] as $name => $source) {
    preg_match_all("/DB::all\\(\\s*'(.*?)',\\s*\\\$params/s", $source, $queries);
    foreach ($queries[1] as $sql) {
        preg_match_all('/:([a-z_]+)/', $sql, $named);
        $assert(count($named[1]) === count(array_unique($named[1])), $name . ' query has no repeated named parameter');
    }
}
$dates = (string) file_get_contents(APP_ROOT . '/modules/projects/shows/_dates.php');
$assert(str_contains($dates, "require_perm('projects.edit')") && str_contains($dates, 'AND project_id = ?'), 'date changes require show edit permission and stay within the show');
$view = (string) file_get_contents(APP_ROOT . '/modules/projects/shows/view.php');
$assert(str_contains($view, "projects_dates_handle(") && str_contains($view, 'csrf_field()'), 'show view handles date actions with CSRF-protected forms');

// Additional dates live in their own deep-linkable show tab, with add / edit / remove.
$assert(str_contains($view, "\$tabs['dates']") && !str_contains($view, 'id="show-dates"'), 'additional dates moved from the page header into a Dates tab');
$assert(str_contains($view, "'date_update'") && str_contains($dates, "\$action === 'date_update'") && str_contains($dates, "['tab' => 'dates']"), 'date edits are handled and every date action returns to the Dates tab');
$actions = (string) file_get_contents(APP_ROOT . '/modules/projects/shows/_actions.php');
$assert(str_contains($actions, "'overview', 'dates',"), 'show actions accept the dates tab as a return tab');
$_SESSION = $_SESSION ?? [];
$renderTab = static function (array $extraDates, int $edit = 0): string {
    $_GET = $edit ? ['tab' => 'dates', 'edit' => (string) $edit] : ['tab' => 'dates'];
    $pid = 7;
    $here = url('projects/shows/7');
    $canEdit = true;
    ob_start();
    require APP_ROOT . '/modules/projects/shows/_tab_dates.php';
    return (string) ob_get_clean();
};
$rows = [
    ['id' => 3, 'label' => 'Load-in', 'start_at' => '2026-12-01 00:00:00', 'end_at' => '2026-12-01 23:59:00', 'notes' => null],
    ['id' => 4, 'label' => 'Rehearsal', 'start_at' => '2026-12-02 09:30:00', 'end_at' => '2026-12-02 17:00:00', 'notes' => 'Bring radios'],
];
$html = $renderTab($rows);
$assert(str_contains($html, 'value="date_add"') && str_contains($html, 'value="date_delete"') && str_contains($html, 'edit=4'), 'dates tab lists dates with add, edit and remove controls');
$html = $renderTab($rows, 4);
$assert(str_contains($html, 'value="date_update"') && str_contains($html, 'name="date_id" value="4"') && str_contains($html, 'value="Rehearsal"') && str_contains($html, 'value="09:30"'), 'edit link pre-fills the date form for updating');
$html = $renderTab($rows, 3);
$assert(str_contains($html, 'value="2026-12-01"') && !str_contains($html, 'value="00:00"') && !str_contains($html, 'value="23:59"'), 'editing an all-day date leaves the times empty');
$_GET = [];

// Production calendar upload validation.
$assert(ProductionCalendar::validName('production-calendar-0123456789abcdef.pdf') && !ProductionCalendar::validName('../production-calendar-0123456789abcdef.pdf') && !ProductionCalendar::validName('production-calendar-0123456789abcdef.php'), 'only generated file names are accepted');
$scratch = APP_ROOT . '/storage/cache/production-calendar-test-' . bin2hex(random_bytes(4));
try {
    file_put_contents($scratch, "%PDF-1.4\n1 0 obj << /Type /Catalog >> endobj\ntrailer << /Root 1 0 R >>\n%%EOF\n");
    $assert(ProductionCalendar::validate(['tmp_name' => $scratch, 'error' => UPLOAD_ERR_OK, 'size' => filesize($scratch)], false) === ['pdf', null], 'PDF accepted by finfo MIME');
    $png = imagecreatetruecolor(20, 20);
    imagepng($png, $scratch);
    $assert(ProductionCalendar::validate(['tmp_name' => $scratch, 'error' => UPLOAD_ERR_OK, 'size' => filesize($scratch)], false) === ['png', null], 'PNG accepted by finfo MIME');
    file_put_contents($scratch, '<?php echo "hi";');
    $assert(ProductionCalendar::validate(['tmp_name' => $scratch, 'error' => UPLOAD_ERR_OK, 'size' => filesize($scratch)], false)[0] === null, 'scripts are rejected even when renamed');
    $assert(ProductionCalendar::validate(['tmp_name' => $scratch, 'error' => UPLOAD_ERR_OK, 'size' => ProductionCalendar::MAX_BYTES + 1], false)[0] === null, 'files over 10 MB are rejected');
    $assert(ProductionCalendar::validate(['tmp_name' => $scratch, 'error' => UPLOAD_ERR_OK, 'size' => 10], true)[0] === null, 'non-uploaded files are rejected');
} finally {
    @unlink($scratch);
}
$pdf = APP_ROOT . '/storage/cache/production-calendar-test.pdf';
file_put_contents($pdf, '%PDF-1.4');
$headers = implode("\n", ProductionCalendar::headers($pdf));
@unlink($pdf);
$assert(str_contains($headers, 'Content-Type: application/pdf') && str_contains($headers, 'Content-Disposition: inline') && str_contains($headers, 'X-Content-Type-Options: nosniff'), 'served inline with MIME type and nosniff');
$home = (string) file_get_contents(APP_ROOT . '/app/pages/home.php');
$front = (string) file_get_contents(APP_ROOT . '/app/front.php');
$assert(str_contains($home, 'ProductionCalendar::serve()') && preg_match("/\\\$public = in_array\\(\\\$first, \\[([^\\]]*)\\]/", $front, $public) === 1 && !str_contains($public[1], "''") && !str_contains($public[1], "'home'"), 'production calendar is served from the signed-in dashboard');

echo "$checks checks passed\n";
