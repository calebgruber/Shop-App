<?php
defined('APP_ROOT') || exit;

$user = auth_user();
$hour = (int) date('G');
$greeting = $hour < 12 ? 'Good morning' : ($hour < 18 ? 'Good afternoon' : 'Good evening');
page(['title' => $greeting . ', ' . $user['first_name'], 'pretitle' => date('l j F Y')]);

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
    $stats[] = ['Assets', (int) DB::value('SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL AND archived = 0'), $mods['assets']['icon'], $mods['assets']['color'], url('assets/items')];
}
if (isset($mods['maintenance'])) {
    $stats[] = ['Open maintenance jobs', (int) DB::value(
        'SELECT COUNT(*) FROM maintenance_jobs j LEFT JOIN maintenance_statuses s ON s.id = j.status_id
          WHERE j.deleted_at IS NULL AND COALESCE(s.is_closed, 0) = 0'
    ), $mods['maintenance']['icon'], $mods['maintenance']['color'], url('maintenance/jobs')];
}
if (isset($mods['people'])) {
    $stats[] = ['Team members', (int) DB::value('SELECT COUNT(*) FROM users WHERE deleted_at IS NULL AND is_active = 1'), $mods['people']['icon'], $mods['people']['color'], url('people/directory')];
}

$upcoming = isset($mods['projects']) ? DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, s.name AS status, s.color AS status_color, c.name AS client
       FROM projects p
       LEFT JOIN project_statuses s ON s.id = p.status_id
       LEFT JOIN clients c ON c.id = p.client_id
      WHERE p.deleted_at IS NULL AND p.archived = 0 AND COALESCE(s.is_cancelled, 0) = 0
        AND (p.end_at IS NULL OR p.end_at >= :n)
      ORDER BY p.start_at IS NULL, p.start_at LIMIT 8',
    ['n' => $now]
) : [];

$myCrew = isset($mods['projects']) ? DB::all(
    'SELECT p.id, p.name, p.start_at, pc.role_name FROM project_crew pc JOIN projects p ON p.id = pc.project_id
      WHERE pc.user_id = :u AND p.deleted_at IS NULL AND (p.end_at IS NULL OR p.end_at >= :n) ORDER BY p.start_at LIMIT 6',
    ['u' => (int) $user['id'], 'n' => $now]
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
        <div class="col-lg-8">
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
                                        <div class="text-secondary small"><?= e($p['client'] ?? 'No client') ?> · <?= e(fmt_date($p['start_at'])) ?> → <?= e(fmt_date($p['end_at'])) ?></div>
                                    </div>
                                    <div class="col-auto"><?= badge($p['status'] ?? 'No status', $p['status_color'] ?? null) ?></div>
                                </div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            </div>
        </div>
        <div class="col-lg-4">
            <div class="card">
                <div class="card-header"><h3 class="card-title"><?= icon('users-group', 'me-2') ?>I'm crewing</h3></div>
                <?php if (!$myCrew): ?>
                    <div class="card-body"><?= empty_state('No crew roles', 'Check the vacancies board for opportunities.', 'user-search', btn('Vacancies', url('projects/vacancies'), 'briefcase', 'btn-outline-primary')) ?></div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($myCrew as $c): ?>
                            <a class="list-group-item list-group-item-action" href="<?= e(url('projects/shows/' . (int) $c['id'])) ?>">
                                <div class="fw-bold"><?= e($c['name']) ?></div>
                                <div class="small text-secondary"><?= e($c['role_name']) ?> · <?= e(fmt_date($c['start_at'])) ?></div>
                            </a>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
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
