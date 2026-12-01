<?php
defined('APP_ROOT') || exit;

require_once APP_ROOT . '/app/lib/ProductionCalendar.php';

if (query('production_calendar') === '1') {
    ProductionCalendar::serve();
}

$user = auth_user();
$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
page([
    'title'      => $greeting . ', ' . $user['first_name'],
    'title_html' => '<span class="display-6 fw-bold">' . e($greeting . ', ' . $user['first_name']) . '</span>',
    'pretitle'   => date('l j F Y'),
]);
$productionCalendar = ProductionCalendar::path();

$mods = visible_modules();
$now = date('Y-m-d H:i:s');
$stats = [];
if (isset($mods['projects'])) {
    $stats[] = ['Active projects', (int) DB::value(
        'SELECT COUNT(*) FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id
          WHERE p.deleted_at IS NULL AND p.archived = 0 AND COALESCE(s.is_cancelled, 0) = 0 AND (p.end_at IS NULL OR p.end_at >= :n)',
        ['n' => $now]
    ), $mods['projects']['icon'], $mods['projects']['color'], url('projects/shows')];
}
if (isset($mods['assets'])) {
    $stats[] = ['Assets', (int) DB::value('SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL AND archived = 0'), $mods['assets']['icon'], $mods['assets']['color'], url('assets/types')];
}
if (isset($mods['maintenance'])) {
    $stats[] = ['Open maintenance jobs', (int) DB::value(
        'SELECT COUNT(*) FROM maintenance_jobs j LEFT JOIN maintenance_statuses s ON s.id = j.status_id
          WHERE j.deleted_at IS NULL AND COALESCE(s.is_closed, 0) = 0'
    ), $mods['maintenance']['icon'], $mods['maintenance']['color'], url('maintenance/jobs')];
}
if (isset($mods['operations'])) {
    $stats[] = ['Awaiting QC', (int) DB::value('SELECT COALESCE(SUM(returned_quantity-qc_quantity),0) FROM project_assets'), $mods['operations']['icon'], $mods['operations']['color'], url('operations/qc')];
}

$upcoming = isset($mods['projects']) ? DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, s.name AS status, s.color AS status_color, p.contact_name
       FROM projects p
       LEFT JOIN project_statuses s ON s.id = p.status_id
      WHERE p.deleted_at IS NULL AND p.archived = 0 AND COALESCE(s.is_cancelled, 0) = 0
        AND (p.end_at IS NULL OR p.end_at >= :n)
      ORDER BY p.start_at IS NULL, p.start_at LIMIT 8',
    ['n' => $now]
) : [];

$myJobs = isset($mods['maintenance']) ? DB::all(
    'SELECT j.id, j.title, j.priority, j.due_at, s.name AS status, s.color AS status_color
       FROM maintenance_jobs j LEFT JOIN maintenance_statuses s ON s.id = j.status_id
      WHERE j.deleted_at IS NULL AND COALESCE(s.is_closed, 0) = 0 AND j.assigned_to = :u
      ORDER BY j.priority, j.due_at IS NULL, j.due_at LIMIT 6',
    ['u' => (int) $user['id']]
) : [];

$wiki = can('cms.view') ? DB::all('SELECT id, title, icon, body FROM cms_pages WHERE is_visible = 1 AND show_on_dashboard = 1 ORDER BY sort_order, title') : [];
?>
<div class="row row-deck row-cards">
    <?php foreach ($stats as [$label, $value, $ico, $color, $href]): ?>
        <div class="col-sm-6 col-lg-3"><?= stat_card($label, $value, $ico, $color, $href) ?></div>
    <?php endforeach; ?>

    <div class="col-12">
        <div class="row row-cards">
            <?php foreach ($mods as $m): ?>
                <div class="col-6 col-md-4 col-xl-2">
                    <a href="<?= e(url($m['key'])) ?>" class="card card-sm card-link card-link-pop card-gradient text-reset text-decoration-none" style="--tblr-card-gradient: <?= e($m['color']) ?>, <?= e($m['color']) ?>88">
                        <div class="card-body text-center">
                            <span class="avatar avatar-md mb-2" style="background: <?= e($m['color']) ?>; color: #fff"><?= icon($m['icon'], 'icon') ?></span>
                            <div class="fw-bold"><?= e($m['label']) ?></div>
                        </div>
                    </a>
                </div>
            <?php endforeach; ?>
        </div>
    </div>

    <?php if (isset($mods['projects'])): ?>
        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title"><?= icon('calendar-event', 'me-2') ?>Upcoming projects</h3>
                    <div class="card-actions"><a href="<?= e(url('projects/calendar')) ?>" class="btn btn-sm"><?= icon('calendar') ?> Calendar</a></div>
                </div>
                <?php if (!$upcoming): ?>
                    <div class="card-body"><?= empty_state('Nothing coming up', 'New projects will appear here.', 'calendar-off', can('projects.create') ? btn('New project', url('projects/shows/new'), 'plus') : '') ?></div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($upcoming as $p): ?>
                            <a href="<?= e(url('projects/shows/' . (int) $p['id'])) ?>" class="list-group-item list-group-item-action">
                                <div class="row align-items-center">
                                    <div class="col-auto"><?= status_dot($p['status_color'] ?? '#868e96', true) ?></div>
                                    <div class="col text-truncate">
                                        <div class="fw-bold text-truncate"><?= e($p['name']) ?></div>
                                        <div class="text-secondary small"><?= e($p['contact_name'] ?: 'No '.ProductionContact::label()) ?> · <?= e(fmt_date($p['start_at'])) ?> → <?= e(fmt_date($p['end_at'])) ?></div>
                                    </div>
                                    <div class="col-auto"><?= badge($p['status'] ?? 'No status', $p['status_color'] ?? null) ?></div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($productionCalendar):
        $calendarUrl = url('', ['production_calendar' => 1, 'v' => substr(md5(basename($productionCalendar)), 0, 8)]);
        ?>
        <div class="col-12">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title"><?= icon('calendar-stats', 'me-2') ?>Production calendar</h3>
                    <div class="card-actions"><a href="<?= e($calendarUrl) ?>" class="btn btn-sm" target="_blank" rel="noopener"><?= icon('external-link') ?> Open</a></div>
                </div>
                <div class="card-body p-2">
                    <?php if (ProductionCalendar::isPdf($productionCalendar)): ?>
                        <iframe src="<?= e($calendarUrl) ?>" title="Production calendar" class="w-100 border-0 rounded" style="height:70vh;min-height:24rem" loading="lazy"></iframe>
                        <div class="small text-secondary mt-2">If the preview does not load, <a href="<?= e($calendarUrl) ?>" target="_blank" rel="noopener">open the PDF</a>.</div>
                    <?php else: ?>
                        <a href="<?= e($calendarUrl) ?>" target="_blank" rel="noopener"><img src="<?= e($calendarUrl) ?>" alt="Production calendar" class="img-fluid rounded d-block mx-auto" loading="lazy"></a>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

    <?php if (isset($mods['maintenance'])): ?>
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header"><h3 class="card-title"><?= icon('tool', 'me-2') ?>My maintenance jobs</h3></div>
                <?php if (!$myJobs): ?>
                    <div class="card-body"><?= empty_state('All clear', 'No open jobs are assigned to you.', 'circle-check') ?></div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($myJobs as $j): ?>
                            <a class="list-group-item list-group-item-action" href="<?= e(url('maintenance/jobs/' . (int) $j['id'])) ?>">
                                <div class="d-flex align-items-center">
                                    <div class="text-truncate"><div class="fw-bold"><?= e($j['title']) ?></div>
                                        <div class="small text-secondary">Priority <?= (int) $j['priority'] ?> · due <?= e(fmt_date($j['due_at'])) ?></div></div>
                                    <div class="ms-auto"><?= badge($j['status'] ?? 'Open', $j['status_color'] ?? null) ?></div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
    <?php endif; ?>

    <?php foreach ($wiki as $w): ?>
        <div class="col-lg-6">
            <div class="card">
                <div class="card-header">
                    <h3 class="card-title"><?= icon($w['icon'], 'me-2') ?><?= e($w['title']) ?></h3>
                    <div class="card-actions"><a href="<?= e(url('people/wiki/' . (int) $w['id'])) ?>" class="btn btn-sm">Open</a></div>
                </div>
                <div class="card-body wiki-content"><?= clean_html($w['body']) ?></div>
            </div>
        </div>
    <?php endforeach; ?>
</div>
