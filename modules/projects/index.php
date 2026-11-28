<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';

page([
    'title'    => 'Projects',
    'subtitle' => 'Overview of shows, hires and crew',
    'libs'     => ['apexcharts'],
    'actions'  => btn('Calendar', url('projects/calendar'), 'calendar', 'btn-outline-primary')
        . (can('projects.create') ? ' ' . btn('New project', url('projects/shows/new'), 'plus') : ''),
]);

$now = date('Y-m-d H:i:s');
$weekStart = date('Y-m-d 00:00:00', strtotime('monday this week'));
$weekEnd = date('Y-m-d 23:59:59', strtotime('sunday this week'));
$live = 'p.deleted_at IS NULL AND p.archived = 0 AND COALESCE(s.is_cancelled, 0) = 0';
$from = 'FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id';

$active = (int) DB::value("SELECT COUNT(*) $from WHERE $live AND (p.end_at IS NULL OR p.end_at >= ?)", [$now]);
$thisWeek = (int) DB::value("SELECT COUNT(*) $from WHERE $live AND p.start_at <= ? AND COALESCE(p.end_at, p.start_at) >= ?", [$weekEnd, $weekStart]);
$openVacancies = (int) DB::value(
    "SELECT COUNT(*) FROM crew_vacancies v JOIN projects p ON p.id = v.project_id LEFT JOIN project_statuses s ON s.id = p.status_id
      WHERE v.is_open = 1 AND (v.deadline IS NULL OR v.deadline >= ?) AND $live AND (p.end_at IS NULL OR p.end_at >= ?)",
    [$now, $now]
);

$finance = can('projects.finance');
$outstanding = 0.0;
$owing = 0;
if ($finance) {
    $rows = DB::all(
        "SELECT p.* $from LEFT JOIN project_types t ON t.id = p.type_id
          WHERE $live AND COALESCE(t.uses_finance, 1) = 1 AND (p.end_at IS NULL OR p.end_at >= ?) LIMIT 500",
        [date('Y-m-d H:i:s', strtotime('-90 days'))]
    );
    foreach ($rows as $r) {
        $o = (float) (project_finance($r)['outstanding'] ?? 0);
        if ($o > 0.005) {
            $outstanding += $o;
            $owing++;
        }
    }
}

$upcoming = DB::all(
    "SELECT p.id, p.name, p.start_at, p.end_at, s.name AS status_name, s.color AS status_color, c.name AS client_name,
            l.name AS location_name, u.id AS uid, u.first_name, u.last_name, u.color
       $from LEFT JOIN clients c ON c.id = p.client_id LEFT JOIN locations l ON l.id = p.location_id
       LEFT JOIN users u ON u.id = p.manager_id
      WHERE $live AND COALESCE(p.end_at, p.start_at) >= ?
   ORDER BY p.start_at IS NULL, p.start_at LIMIT 8",
    [$now]
);

$byStatus = DB::all(
    'SELECT COALESCE(s.name, \'No status\') AS name, COALESCE(s.color, \'#868e96\') AS color, COUNT(p.id) AS n
       FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id
      WHERE p.deleted_at IS NULL AND p.archived = 0
   GROUP BY s.id, s.name, s.color, s.sort_order ORDER BY s.sort_order IS NULL, s.sort_order'
);
$chart = [
    'chart'  => ['type' => 'donut', 'height' => 280],
    'labels' => array_column($byStatus, 'name'),
    'series' => array_map('intval', array_column($byStatus, 'n')),
    'colors' => array_map(fn ($c) => hex_color($c), array_column($byStatus, 'color')),
    'legend' => ['position' => 'bottom'],
    'dataLabels' => ['enabled' => false],
    'plotOptions' => ['pie' => ['donut' => ['labels' => ['show' => true, 'total' => ['show' => true, 'label' => 'Projects']]]]],
];

$activity = DB::all(
    "SELECT a.action, a.details, a.created_at, a.entity_id, p.name AS project_name, p.deleted_at,
            u.id AS uid, u.first_name, u.last_name, u.color
       FROM audit_log a LEFT JOIN projects p ON p.id = a.entity_id LEFT JOIN users u ON u.id = a.user_id
      WHERE a.entity_type = 'project' ORDER BY a.id DESC LIMIT 12"
);
$user = fn (array $r) => $r['uid'] ? ['id' => $r['uid'], 'first_name' => $r['first_name'], 'last_name' => $r['last_name'], 'color' => $r['color']] : null;
?>
<div class="row row-deck row-cards mb-3">
    <div class="col-sm-6 col-lg-3"><?= stat_card('Active projects', $active, 'briefcase', '#066fd1', url('projects/shows')) ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('This week', $thisWeek, 'calendar-week', '#ae3ec9', url('projects/calendar'), date('j M', strtotime($weekStart)) . ' – ' . date('j M', strtotime($weekEnd))) ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Open vacancies', $openVacancies, 'user-search', '#2fb344', url('projects/vacancies')) ?></div>
    <?php if ($finance): ?>
        <div class="col-sm-6 col-lg-3"><?= stat_card('Outstanding balance', money($outstanding), 'cash', $outstanding > 0 ? '#d63939' : '#0ca678', url('projects/shows'), $owing . ' project' . ($owing === 1 ? '' : 's') . ' owing') ?></div>
    <?php endif; ?>
</div>

<div class="row row-cards">
    <div class="col-lg-8">
        <div class="card mb-3">
            <div class="card-header">
                <h3 class="card-title"><?= icon('calendar-event', 'me-2') ?>Upcoming projects</h3>
                <div class="card-actions"><a href="<?= e(url('projects/shows', ['when' => 'upcoming'])) ?>" class="btn btn-sm btn-ghost-primary">View all</a></div>
            </div>
            <?php if (!$upcoming): ?>
                <div class="card-body"><?= empty_state('No upcoming projects', 'Nothing is booked in yet.', 'calendar-off', can('projects.create') ? btn('New project', url('projects/shows/new'), 'plus') : '') ?></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table table-hover">
                        <thead><tr><th>Project</th><th>Dates</th><th>Status</th><th class="w-1">Manager</th></tr></thead>
                        <tbody>
                        <?php foreach ($upcoming as $p): $on = $p['start_at'] && strtotime($p['start_at']) <= time(); ?>
                            <tr>
                                <td>
                                    <a href="<?= e(url('projects/shows/' . $p['id'])) ?>" class="fw-medium text-reset"><?= e($p['name']) ?></a>
                                    <div class="small text-secondary"><?= e(implode(' · ', array_filter([$p['client_name'], $p['location_name']]))) ?: '&nbsp;' ?></div>
                                </td>
                                <td class="text-nowrap">
                                    <?= e(projects_date_range($p['start_at'], $p['end_at'])) ?>
                                    <div class="small <?= $on ? 'text-green' : 'text-secondary' ?>"><?= $on ? status_dot('#2fb344', true) . ' On now' : e(time_ago($p['start_at'])) ?></div>
                                </td>
                                <td><?= projects_status_badge($p['status_name'], $p['status_color']) ?></td>
                                <td><?= $p['uid'] ? avatar($user($p)) : '<span class="text-secondary">—</span>' ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('activity', 'me-2') ?>Recent activity</h3></div>
            <?php if (!$activity): ?>
                <div class="card-body"><?= empty_state('No activity yet', 'Changes to projects will appear here.', 'activity') ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($activity as $a): [$label, $ic, $col] = projects_audit_meta($a['action']); $det = projects_audit_details($a['details']); ?>
                        <div class="list-group-item">
                            <div class="row align-items-center g-3">
                                <div class="col-auto"><span class="avatar avatar-sm" style="background:<?= e($col) ?>22;color:<?= e($col) ?>"><?= icon($ic) ?></span></div>
                                <div class="col text-truncate">
                                    <div class="text-truncate">
                                        <strong><?= e(trim(($a['first_name'] ?? '') . ' ' . ($a['last_name'] ?? '')) ?: 'System') ?></strong>
                                        <span class="text-secondary"><?= e(lcfirst($label)) ?></span>
                                        <?php if ($a['project_name'] !== null && !$a['deleted_at']): ?>
                                            <a href="<?= e(url('projects/shows/' . $a['entity_id'])) ?>"><?= e($a['project_name']) ?></a>
                                        <?php else: ?>
                                            <span class="text-secondary text-decoration-line-through"><?= e($a['project_name'] ?? ('#' . $a['entity_id'])) ?></span>
                                        <?php endif; ?>
                                    </div>
                                    <?php if ($det !== ''): ?><div class="small text-secondary text-truncate"><?= $det ?></div><?php endif; ?>
                                </div>
                                <div class="col-auto small text-secondary" title="<?= e($a['created_at']) ?>"><?= e(time_ago($a['created_at'])) ?></div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card mb-3">
            <div class="card-header"><h3 class="card-title"><?= icon('chart-donut', 'me-2') ?>Projects by status</h3></div>
            <div class="card-body">
                <?php if (array_sum($chart['series']) === 0): ?>
                    <?= empty_state('No projects', '', 'chart-donut') ?>
                <?php else: ?>
                    <div data-chart="<?= e(json_encode($chart)) ?>"></div>
                <?php endif; ?>
            </div>
        </div>
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('link', 'me-2') ?>Quick links</h3></div>
            <div class="list-group list-group-flush">
                <a class="list-group-item list-group-item-action" href="<?= e(url('projects/shows')) ?>"><?= icon('list', 'me-2') ?>All projects</a>
                <a class="list-group-item list-group-item-action" href="<?= e(url('projects/calendar')) ?>"><?= icon('calendar', 'me-2') ?>Calendar</a>
                <a class="list-group-item list-group-item-action" href="<?= e(url('projects/vacancies')) ?>"><?= icon('user-search', 'me-2') ?>Vacancies</a>
                <a class="list-group-item list-group-item-action" href="<?= e(url('projects/clients')) ?>"><?= icon('building', 'me-2') ?>Clients</a>
                <a class="list-group-item list-group-item-action" href="<?= e(url('projects/locations')) ?>"><?= icon('map-pin', 'me-2') ?>Locations</a>
                <?php if (can('projects.settings')): ?><a class="list-group-item list-group-item-action" href="<?= e(url('projects/settings')) ?>"><?= icon('settings', 'me-2') ?>Settings</a><?php endif; ?>
            </div>
        </div>
    </div>
</div>
