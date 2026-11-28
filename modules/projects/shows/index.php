<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

page([
    'title'   => 'Shows & projects',
    'actions' => (can('projects.create') ? btn('New project', url('projects/shows/new'), 'plus') : '')
        . btn('Calendar', url('projects/calendar'), 'calendar', 'btn-outline-primary'),
]);

$q = trim((string) query('q', ''));
$archived = query('archived') === '1';
$status = (int) query('status', 0);
$type = (int) query('type', 0);
$client = (int) query('client', 0);
$manager = (int) query('manager', 0);
$from = projects_date_query('from');
$to = projects_date_query('to');
$when = enum_in('when', ['', 'upcoming', 'current', 'past'], '', 'get');

$where = ['p.deleted_at IS NULL', 'p.archived = :archived'];
$params = ['archived' => $archived ? 1 : 0];
if ($q !== '') {
    $where[] = '(p.name LIKE :q1 OR c.name LIKE :q2 OR l.name LIKE :q3 OR p.description LIKE :q4)';
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q), 'q4' => DB::like($q)];
}
foreach (['status' => [$status, 'p.status_id'], 'type' => [$type, 'p.type_id'], 'client' => [$client, 'p.client_id'], 'manager' => [$manager, 'p.manager_id']] as $k => [$val, $col]) {
    if ($val > 0) {
        $where[] = "$col = :f_$k";
        $params["f_$k"] = $val;
    }
}
if ($from) {
    $where[] = 'p.end_at >= :from';
    $params['from'] = $from . ' 00:00:00';
}
if ($to) {
    $where[] = 'p.start_at <= :to';
    $params['to'] = $to . ' 23:59:59';
}
$now = date('Y-m-d H:i:s');
if ($when === 'upcoming') {
    $where[] = 'p.start_at > :now1';
    $params['now1'] = $now;
} elseif ($when === 'current') {
    $where[] = 'p.start_at <= :now1 AND p.end_at >= :now2';
    $params += ['now1' => $now, 'now2' => $now];
} elseif ($when === 'past') {
    $where[] = 'p.end_at < :now1';
    $params['now1'] = $now;
}
$w = 'WHERE ' . implode(' AND ', $where);
$from_sql = 'FROM projects p
   LEFT JOIN project_statuses s ON s.id = p.status_id
   LEFT JOIN project_types t ON t.id = p.type_id
   LEFT JOIN clients c ON c.id = p.client_id
   LEFT JOIN locations l ON l.id = p.location_id
   LEFT JOIN users m ON m.id = p.manager_id';
$sort = sort_sql([
    'name'    => 'p.name',
    'start'   => 'p.start_at',
    'client'  => 'c.name',
    'status'  => 's.sort_order',
    'type'    => 't.name',
    'manager' => 'm.first_name',
    'assets'  => 'asset_count',
], 'start', 'desc');
$p = paginate(
    "SELECT COUNT(*) $from_sql $w",
    "SELECT p.id, p.name, p.start_at, p.end_at, p.archived, s.name AS status_name, s.color AS status_color, t.name AS type_name, t.color AS type_color,
            c.name AS client_name, l.name AS location_name, m.id AS manager_id, m.first_name, m.last_name, m.color,
            (SELECT COUNT(*) FROM project_assets pa WHERE pa.project_id = p.id) AS asset_count,
            (SELECT COUNT(*) FROM project_crew pc WHERE pc.project_id = p.id) AS crew_count
     $from_sql $w {$sort[0]}, p.id DESC",
    $params
);

$statusOpts = projects_status_options();
$typeOpts = options_lookup('project_types');
$clientOpts = projects_client_options(true);
$userOpts = options_users(false);
$filtersActive = $status || $type || $client || $manager || $from || $to || $when || $q !== '';
?>
<div class="card">
    <div class="card-header d-block">
        <form method="get" data-no-loader>
            <div class="row g-2 align-items-center">
                <div class="col-12 col-lg">
                    <div class="input-icon">
                        <span class="input-icon-addon"><?= icon('search') ?></span>
                        <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search name, client, location…">
                    </div>
                </div>
                <div class="col-6 col-md-3 col-lg-2"><?= projects_filter_select('status', $statusOpts, $status ?: '', 'All statuses') ?></div>
                <div class="col-6 col-md-3 col-lg-2"><?= projects_filter_select('type', $typeOpts, $type ?: '', 'All types') ?></div>
                <div class="col-6 col-md-3 col-lg-2"><?= projects_filter_select('client', $clientOpts, $client ?: '', 'All clients') ?></div>
                <div class="col-6 col-md-3 col-lg-2"><?= projects_filter_select('manager', $userOpts, $manager ?: '', 'All managers') ?></div>
            </div>
            <div class="row g-2 align-items-center mt-1">
                <div class="col-auto">
                    <div class="btn-group" role="group">
                        <?php foreach (['' => 'All', 'upcoming' => 'Upcoming', 'current' => 'On now', 'past' => 'Past'] as $k => $lbl): ?>
                            <a href="<?= e(url_with(['when' => $k ?: null, 'page' => null])) ?>" class="btn btn-sm <?= $when === $k ? 'btn-primary' : '' ?>"><?= e($lbl) ?></a>
                        <?php endforeach; ?>
                    </div>
                </div>
                <div class="col-auto d-flex align-items-center gap-2">
                    <div class="input-icon" style="max-width:11rem">
                        <span class="input-icon-addon"><?= icon('calendar') ?></span>
                        <input type="text" name="from" value="<?= e($from) ?>" class="form-control form-control-sm" data-bs-toggle="datepicker" data-bs-date-format="iso" placeholder="From" autocomplete="off">
                    </div>
                    <span class="text-secondary">–</span>
                    <div class="input-icon" style="max-width:11rem">
                        <span class="input-icon-addon"><?= icon('calendar') ?></span>
                        <input type="text" name="to" value="<?= e($to) ?>" class="form-control form-control-sm" data-bs-toggle="datepicker" data-bs-date-format="iso" placeholder="To" autocomplete="off">
                    </div>
                </div>
                <div class="col-auto">
                    <a href="<?= e(url_with(['archived' => $archived ? null : '1', 'page' => null])) ?>" class="btn btn-sm <?= $archived ? 'btn-secondary' : 'btn-ghost-secondary' ?>">
                        <?= icon($archived ? 'archive-off' : 'archive') ?> <?= $archived ? 'Showing archived' : 'Show archived' ?>
                    </a>
                </div>
                <?php if ($archived): ?><input type="hidden" name="archived" value="1"><?php endif; ?>
                <?php if ($when): ?><input type="hidden" name="when" value="<?= e($when) ?>"><?php endif; ?>
                <div class="col-auto ms-auto btn-list">
                    <button class="btn btn-sm" type="submit"><?= icon('filter') ?> Filter</button>
                    <?php if ($filtersActive || $archived): ?><a href="<?= e(url('projects/shows')) ?>" class="btn btn-sm btn-ghost-secondary"><?= icon('x') ?> Clear</a><?php endif; ?>
                </div>
            </div>
        </form>
    </div>
    <?php if (!$p['rows']): ?>
        <div class="card-body"><?= empty_state(
            $filtersActive ? 'No projects match' : ($archived ? 'No archived projects' : 'No projects yet'),
            $filtersActive ? 'Try removing some filters.' : 'Create your first show to start adding kit and crew.',
            'confetti',
            can('projects.create') && !$filtersActive ? btn('New project', url('projects/shows/new'), 'plus') : ''
        ) ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr>
                    <?= sort_th('Project', 'name', $sort) ?>
                    <?= sort_th('Dates', 'start', $sort) ?>
                    <?= sort_th('Client', 'client', $sort) ?>
                    <?= sort_th('Type', 'type', $sort) ?>
                    <?= sort_th('Status', 'status', $sort) ?>
                    <?= sort_th('Manager', 'manager', $sort) ?>
                    <?= sort_th('Kit', 'assets', $sort, 'text-end') ?>
                    <th class="w-1"></th>
                </tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $r):
                    $isNow = $r['start_at'] && $r['end_at'] && $r['start_at'] <= $now && $r['end_at'] >= $now; ?>
                    <tr>
                        <td>
                            <a href="<?= e(url('projects/shows/' . $r['id'])) ?>" class="text-reset fw-medium d-flex align-items-center">
                                <span class="me-2"><?= status_dot($r['status_color'], $isNow) ?></span><?= e($r['name']) ?>
                            </a>
                            <?php if ($r['location_name']): ?><div class="small text-secondary"><?= icon('map-pin') ?> <?= e($r['location_name']) ?></div><?php endif; ?>
                        </td>
                        <td class="text-secondary text-nowrap">
                            <?= e(projects_date_range($r['start_at'], $r['end_at'])) ?>
                            <?php if ($r['start_at']): ?><div class="small"><?= e(time_ago($r['start_at'])) ?></div><?php endif; ?>
                        </td>
                        <td><?= $r['client_name'] ? e($r['client_name']) : '<span class="text-secondary">—</span>' ?></td>
                        <td><?= $r['type_name'] ? badge($r['type_name'], $r['type_color']) : '' ?></td>
                        <td><?= projects_status_badge($r['status_name'], $r['status_color']) ?></td>
                        <td>
                            <?php if ($r['manager_id']): ?>
                                <div class="d-flex align-items-center"><?= avatar($r, 'xs') ?><span class="ms-2"><?= e(full_name($r)) ?></span></div>
                            <?php else: ?><span class="text-secondary">—</span><?php endif; ?>
                        </td>
                        <td class="text-end text-nowrap">
                            <span class="badge bg-green-lt" title="Assets"><?= icon('package') ?> <?= (int) $r['asset_count'] ?></span>
                            <span class="badge bg-pink-lt" title="Crew"><?= icon('users') ?> <?= (int) $r['crew_count'] ?></span>
                        </td>
                        <td><?= btn('Open', url('projects/shows/' . $r['id']), '', 'btn-sm') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
