<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$status = int_in('status', null, 'get');
$type = int_in('type', null, 'get');
$manager = int_in('manager', null, 'get');
$cancelled = query('cancelled') === '1';
$filters = array_filter(['status' => $status, 'type' => $type, 'manager' => $manager, 'cancelled' => $cancelled ? 1 : null]);

page([
    'title'    => 'Calendar',
    'subtitle' => 'Projects by date, coloured by status',
    'libs'     => ['fullcalendar'],
    'actions'  => can('projects.create') ? btn('New project', url('projects/shows/new'), 'plus') : '',
]);

$monthStart = date('Y-m-01 00:00:00');
$monthEnd = date('Y-m-t 23:59:59');
$where = ['p.deleted_at IS NULL', 'p.archived = 0', 'p.start_at <= :me', 'COALESCE(p.end_at, p.start_at) >= :ms'];
$params = ['ms' => $monthStart, 'me' => $monthEnd];
if ($status) {
    $where[] = 'p.status_id = :st';
    $params['st'] = $status;
} elseif (!$cancelled) {
    $where[] = 'COALESCE(s.is_cancelled, 0) = 0';
}
if ($type) {
    $where[] = 'p.type_id = :ty';
    $params['ty'] = $type;
}
if ($manager) {
    $where[] = 'p.manager_id = :mg';
    $params['mg'] = $manager;
}
$month = DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, s.name AS status_name, s.color AS status_color, c.name AS client_name
       FROM projects p LEFT JOIN project_statuses s ON s.id = p.status_id LEFT JOIN clients c ON c.id = p.client_id
      WHERE ' . implode(' AND ', $where) . ' ORDER BY p.start_at LIMIT 100',
    $params
);
$legend = DB::all('SELECT name, color FROM project_statuses ORDER BY sort_order, name');
?>
<div class="card mb-3">
    <div class="card-body py-2">
        <form method="get" class="row g-2 align-items-center" data-no-loader>
            <div class="col-md-3"><?= projects_filter_select('status', projects_status_options(), $status, 'All statuses') ?></div>
            <div class="col-md-3"><?= projects_filter_select('type', options_lookup('project_types'), $type, 'All types') ?></div>
            <div class="col-md-3"><?= projects_filter_select('manager', options_users(), $manager, 'All managers') ?></div>
            <div class="col-md-3 d-flex align-items-center gap-2">
                <a href="<?= e(url_with(['cancelled' => $cancelled ? null : 1])) ?>" class="btn btn-sm <?= $cancelled ? 'btn-secondary' : '' ?>"><?= icon($cancelled ? 'eye' : 'eye-off') ?> Cancelled</a>
                <?php if ($filters): ?><a href="<?= e(url('projects/calendar')) ?>" class="btn btn-sm btn-ghost-secondary"><?= icon('x') ?> Clear</a><?php endif; ?>
            </div>
        </form>
    </div>
</div>
<div class="row row-cards">
    <div class="col-xl-9">
        <div class="card">
            <div class="card-body">
                <div data-calendar data-events-url="<?= e(url('projects/calendar/feed', $filters)) ?>"></div>
            </div>
            <div class="card-footer d-flex flex-wrap gap-3 small">
                <?php foreach ($legend as $l): ?><span class="d-inline-flex align-items-center"><?= status_dot($l['color']) ?><span class="ms-1"><?= e($l['name']) ?></span></span><?php endforeach; ?>
            </div>
        </div>
    </div>
    <div class="col-xl-3">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('calendar-month', 'me-2') ?><?= e(date('F Y')) ?></h3><div class="card-actions"><span class="badge bg-blue-lt"><?= count($month) ?></span></div></div>
            <?php if (!$month): ?>
                <div class="card-body"><?= empty_state('Nothing this month', 'No projects match these filters.', 'calendar-off') ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush overflow-auto" style="max-height:42rem">
                    <?php foreach ($month as $p): $now = strtotime($p['start_at']) <= time() && strtotime($p['end_at'] ?? $p['start_at']) >= time(); ?>
                        <a href="<?= e(url('projects/shows/' . $p['id'])) ?>" class="list-group-item list-group-item-action">
                            <div class="d-flex align-items-center">
                                <span class="me-2"><?= status_dot($p['status_color'], $now) ?></span>
                                <div class="flex-fill text-truncate">
                                    <div class="fw-medium text-truncate"><?= e($p['name']) ?></div>
                                    <div class="small text-secondary"><?= e(projects_date_range($p['start_at'], $p['end_at'])) ?><?= $p['client_name'] ? ' · ' . e($p['client_name']) : '' ?></div>
                                </div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
