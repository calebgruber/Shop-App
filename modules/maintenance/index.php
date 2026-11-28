<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';

page([
    'title'   => 'Maintenance overview',
    'libs'    => ['apexcharts'],
    'actions' => can('maintenance.create') ? btn('Report a fault', url('maintenance/jobs/new'), 'plus') : '',
]);

$me = (int) auth_id();
$now = date('Y-m-d H:i:s');
$color = module_color('maintenance');
$open = 'j.deleted_at IS NULL AND COALESCE(s.is_closed, 0) = 0';
$from = 'FROM maintenance_jobs j LEFT JOIN maintenance_statuses s ON s.id = j.status_id';

$openCount = (int) DB::value("SELECT COUNT(*) $from WHERE $open");
$overdue = (int) DB::value("SELECT COUNT(*) $from WHERE $open AND j.due_at IS NOT NULL AND j.due_at < :n", ['n' => $now]);
$mine = (int) DB::value("SELECT COUNT(*) $from WHERE $open AND j.assigned_to = :u", ['u' => $me]);
$blocking = (int) DB::value(
    "SELECT COUNT(DISTINCT ja.asset_id) FROM maintenance_job_assets ja JOIN maintenance_jobs j ON j.id = ja.job_id
       LEFT JOIN maintenance_statuses s ON s.id = j.status_id WHERE $open AND j.block_assets = 1"
);

$byStatus = DB::all(
    'SELECT s.name, s.color, COUNT(j.id) AS n FROM maintenance_statuses s
       LEFT JOIN maintenance_jobs j ON j.status_id = s.id AND j.deleted_at IS NULL
      GROUP BY s.id, s.name, s.color, s.sort_order ORDER BY s.sort_order, s.name'
);
$noStatus = (int) DB::value('SELECT COUNT(*) FROM maintenance_jobs WHERE deleted_at IS NULL AND status_id IS NULL');
if ($noStatus) {
    $byStatus[] = ['name' => 'No status', 'color' => '#868e96', 'n' => $noStatus];
}
$chart = [
    'chart'       => ['type' => 'bar', 'height' => 280],
    'series'      => [['name' => 'Jobs', 'data' => array_map(fn ($r) => (int) $r['n'], $byStatus)]],
    'xaxis'       => ['categories' => array_column($byStatus, 'name')],
    'colors'      => array_map(fn ($r) => hex_color($r['color']), $byStatus),
    'plotOptions' => ['bar' => ['distributed' => true, 'borderRadius' => 4, 'columnWidth' => '55%']],
    'legend'      => ['show' => false],
    'dataLabels'  => ['enabled' => true],
    'yaxis'       => ['labels' => ['precision' => 0], 'forceNiceScale' => true],
];
$byPriority = DB::pairs("SELECT j.priority, COUNT(*) $from WHERE $open GROUP BY j.priority ORDER BY j.priority");

$select = "SELECT j.id, j.title, j.priority, j.due_at, j.updated_at, j.created_at, s.name AS status_name, s.color AS status_color,
                  COALESCE(s.is_closed, 0) AS is_closed, u.first_name, u.last_name, u.color
             $from LEFT JOIN users u ON u.id = j.assigned_to";
$myJobs = DB::all("$select WHERE $open AND j.assigned_to = :u ORDER BY j.priority, j.due_at IS NULL, j.due_at LIMIT 8", ['u' => $me]);
$recent = DB::all("$select WHERE j.deleted_at IS NULL ORDER BY COALESCE(j.updated_at, j.created_at) DESC LIMIT 8");

$jobRow = function (array $j, bool $showAssignee): string {
    $html = '<a href="' . e(url('maintenance/jobs/' . (int) $j['id'])) . '" class="list-group-item list-group-item-action"><div class="row align-items-center g-2">'
        . '<div class="col-auto">' . maint_priority_badge((int) $j['priority']) . '</div>'
        . '<div class="col text-truncate"><div class="fw-bold text-truncate">' . e($j['title']) . '</div>'
        . '<div class="small text-secondary">#' . (int) $j['id'] . ' · ' . ($showAssignee ? e(full_name($j) ?: 'Unassigned') . ' · ' : '')
        . 'updated ' . e(time_ago($j['updated_at'] ?? $j['created_at'])) . '</div></div>'
        . '<div class="col-auto text-end">' . maint_status_badge($j['status_name'], $j['status_color'])
        . '<div class="small mt-1">' . maint_due_html($j['due_at'], (bool) $j['is_closed']) . '</div></div>'
        . '</div></a>';
    return $html;
};
?>
<div class="row row-deck row-cards">
    <div class="col-sm-6 col-lg-3"><?= stat_card('Open jobs', $openCount, 'tool', $color, url('maintenance/jobs')) ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Overdue', $overdue, 'alarm', '#d63939', url('maintenance/jobs', ['state' => 'overdue'])) ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Assigned to me', $mine, 'user-check', '#066fd1', url('maintenance/jobs', ['mine' => 1])) ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Blocked assets', $blocking, 'lock', '#ae3ec9', url('maintenance/jobs', ['blocking' => 1]), 'Unavailable for projects') ?></div>

    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('chart-bar', 'me-2') ?>Jobs by status</h3></div>
            <div class="card-body">
                <?php if (array_sum(array_column($byStatus, 'n')) === 0): ?>
                    <?= empty_state('No jobs yet', 'Reported faults will be charted here.', 'chart-bar-off') ?>
                <?php else: ?>
                    <div data-chart='<?= e(json_encode($chart)) ?>'></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('flag', 'me-2') ?>Open jobs by priority</h3></div>
            <div class="card-body">
                <?php if (!$byPriority): ?>
                    <?= empty_state('All clear', 'There are no open jobs.', 'mood-happy') ?>
                <?php else: $max = max($byPriority); ?>
                    <?php foreach ($byPriority as $prio => $n): $c = maint_priority_color((int) $prio); ?>
                        <div class="d-flex align-items-center mb-2">
                            <div class="me-2" style="width:3rem"><?= maint_priority_badge((int) $prio) ?></div>
                            <div class="flex-fill">
                                <div class="progress progress-sm"><div class="progress-bar" style="width: <?= (int) round($n / $max * 100) ?>%; background-color: <?= e($c) ?>" role="progressbar"></div></div>
                            </div>
                            <div class="ms-2 fw-bold"><?= (int) $n ?></div>
                        </div>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><?= icon('user-check', 'me-2') ?>My jobs</h3>
                <div class="card-actions"><a class="btn btn-sm" href="<?= e(url('maintenance/jobs', ['mine' => 1])) ?>">View all</a></div>
            </div>
            <?php if (!$myJobs): ?>
                <div class="card-body"><?= empty_state('Nothing assigned to you', 'Jobs assigned to you will show up here.', 'mood-happy') ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($myJobs as $j): ?><?= $jobRow($j, false) ?><?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><?= icon('history', 'me-2') ?>Recently updated</h3>
                <div class="card-actions"><a class="btn btn-sm" href="<?= e(url('maintenance/jobs', ['state' => 'all', 'sort' => 'updated', 'dir' => 'desc'])) ?>">View all</a></div>
            </div>
            <?php if (!$recent): ?>
                <div class="card-body"><?= empty_state('No jobs yet', 'Report a fault to get started.', 'tool', can('maintenance.create') ? btn('Report a fault', url('maintenance/jobs/new'), 'plus') : '') ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($recent as $j): ?><?= $jobRow($j, true) ?><?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
