<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

page([
    'title'   => 'Maintenance jobs',
    'actions' => can('maintenance.create') ? btn('New job', url('maintenance/jobs/new'), 'plus') : '',
]);

$q = trim((string) query('q', ''));
$state = enum_in('state', ['open', 'closed', 'overdue', 'all'], 'open', 'get');
$statusId = id_in('status', 'get');
$assignee = query('assignee', '');
$priority = int_in('priority', null, 'get');
$mine = query('mine') === '1' || $assignee === 'me';
$blocking = query('blocking') === '1';

$where = ['j.deleted_at IS NULL'];
$params = [];
if ($q !== '') {
    $or = ['j.title LIKE :q1', 'j.description LIKE :q2', 'EXISTS (SELECT 1 FROM maintenance_job_assets ja JOIN assets a ON a.id = ja.asset_id WHERE ja.job_id = j.id AND a.tag LIKE :q3)'];
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q)];
    $qid = ltrim($q, '#');
    if (ctype_digit($qid) && strlen($qid) <= 9) {
        $or[] = 'j.id = :qid';
        $params['qid'] = (int) $qid;
    }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
if ($state === 'open' || $state === 'overdue') {
    $where[] = 'COALESCE(s.is_closed, 0) = 0';
}
if ($state === 'closed') {
    $where[] = 's.is_closed = 1';
}
if ($state === 'overdue') {
    $where[] = 'j.due_at IS NOT NULL AND j.due_at < :now';
    $params['now'] = date('Y-m-d H:i:s');
}
if ($statusId) {
    $where[] = 'j.status_id = :status';
    $params['status'] = $statusId;
}
if ($mine) {
    $where[] = 'j.assigned_to = :me';
    $params['me'] = (int) auth_id();
} elseif ($assignee === 'none') {
    $where[] = 'j.assigned_to IS NULL';
} elseif (is_string($assignee) && ctype_digit($assignee) && (int) $assignee > 0) {
    $where[] = 'j.assigned_to = :assignee';
    $params['assignee'] = (int) $assignee;
}
if ($priority !== null && $priority >= 1 && $priority <= 10) {
    $where[] = 'j.priority = :priority';
    $params['priority'] = $priority;
}
if ($blocking) {
    $where[] = 'j.block_assets = 1';
}
$w = 'WHERE ' . implode(' AND ', $where);
$from = 'FROM maintenance_jobs j LEFT JOIN maintenance_statuses s ON s.id = j.status_id LEFT JOIN users u ON u.id = j.assigned_to';
$sort = sort_sql([
    'id'       => 'j.id',
    'title'    => 'j.title',
    'status'   => 's.sort_order',
    'priority' => 'j.priority',
    'assignee' => 'u.first_name',
    'due'      => 'j.due_at IS NULL, j.due_at',
    'updated'  => 'COALESCE(j.updated_at, j.created_at)',
], 'priority');
$p = paginate(
    "SELECT COUNT(*) $from $w",
    "SELECT j.*, s.name AS status_name, s.color AS status_color, COALESCE(s.is_closed, 0) AS is_closed,
            u.first_name, u.last_name, u.color,
            (SELECT COUNT(*) FROM maintenance_job_assets ja WHERE ja.job_id = j.id) AS asset_count,
            (SELECT COUNT(*) FROM maintenance_messages m WHERE m.job_id = j.id) AS message_count
       $from $w {$sort[0]}, j.id DESC",
    $params
);
$statuses = maint_status_options();
$users = options_users();
$filtered = $q !== '' || $statusId || $mine || $blocking || $priority || $assignee !== '' || $state !== 'open';
?>
<div class="card">
    <div class="card-header">
        <form method="get" class="row g-2 w-100 align-items-center" data-no-loader>
            <div class="col-12 col-xl-3">
                <div class="input-icon">
                    <span class="input-icon-addon"><?= icon('search') ?></span>
                    <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search jobs, #id or asset tag…">
                </div>
            </div>
            <div class="col-6 col-md">
                <select name="state" class="form-select" data-submit-on-change="1" aria-label="State">
                    <?php foreach (['open' => 'Open', 'overdue' => 'Overdue', 'closed' => 'Closed', 'all' => 'All jobs'] as $k => $l): ?>
                        <option value="<?= e($k) ?>" <?= $state === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md">
                <select name="status" class="form-select" data-submit-on-change="1" aria-label="Status">
                    <option value="">Any status</option>
                    <?php foreach ($statuses as $sid => $s): ?>
                        <option value="<?= (int) $sid ?>" data-color="<?= e(hex_color($s['color'])) ?>" <?= $statusId === $sid ? 'selected' : '' ?>><?= e($s['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md">
                <select name="assignee" class="form-select" data-submit-on-change="1" aria-label="Assignee">
                    <option value="">Anyone</option>
                    <option value="me" data-icon="user-check" <?= $mine ? 'selected' : '' ?>>Assigned to me</option>
                    <option value="none" data-icon="user-off" <?= $assignee === 'none' ? 'selected' : '' ?>>Unassigned</option>
                    <?php foreach ($users as $uid => $u): ?>
                        <option value="<?= (int) $uid ?>" data-color="<?= e(hex_color($u['color'])) ?>" <?= !$mine && (string) $assignee === (string) $uid ? 'selected' : '' ?>><?= e($u['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-6 col-md">
                <select name="priority" class="form-select" data-submit-on-change="1" aria-label="Priority">
                    <option value="">Any priority</option>
                    <?php for ($i = 1; $i <= 10; $i++): ?>
                        <option value="<?= $i ?>" data-color="<?= e(maint_priority_color($i)) ?>" <?= $priority === $i ? 'selected' : '' ?>>P<?= $i ?> – <?= e(maint_priority_label($i)) ?></option>
                    <?php endfor; ?>
                </select>
            </div>
            <?php if ($blocking): ?><input type="hidden" name="blocking" value="1"><?php endif; ?>
            <div class="col-auto btn-list">
                <button class="btn" type="submit"><?= icon('filter') ?> Filter</button>
                <?php if ($filtered): ?><a class="btn btn-ghost-secondary" href="<?= e(url('maintenance/jobs')) ?>"><?= icon('x') ?> Reset</a><?php endif; ?>
            </div>
        </form>
    </div>
    <?php if ($blocking): ?>
        <div class="card-body py-2 border-bottom"><span class="badge bg-purple-lt"><?= icon('lock', 'me-1') ?>Only jobs blocking assets</span></div>
    <?php endif; ?>
    <?php if (!$p['rows']): ?>
        <div class="card-body"><?= empty_state('No jobs found', $filtered ? 'Try different filters.' : 'Report a fault to get started.', 'tool', can('maintenance.create') ? btn('New job', url('maintenance/jobs/new'), 'plus') : '') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr>
                    <?= sort_th('#', 'id', $sort, 'w-1') ?>
                    <?= sort_th('Priority', 'priority', $sort, 'w-1') ?>
                    <?= sort_th('Job', 'title', $sort) ?>
                    <?= sort_th('Status', 'status', $sort) ?>
                    <?= sort_th('Assigned to', 'assignee', $sort) ?>
                    <?= sort_th('Due', 'due', $sort) ?>
                    <?= sort_th('Updated', 'updated', $sort) ?>
                    <th class="w-1"></th>
                </tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $j): ?>
                    <tr>
                        <td class="text-secondary">#<?= (int) $j['id'] ?></td>
                        <td><?= maint_priority_badge((int) $j['priority']) ?></td>
                        <td>
                            <a href="<?= e(url('maintenance/jobs/' . $j['id'])) ?>" class="fw-bold text-reset"><?= e($j['title']) ?></a>
                            <div class="small text-secondary">
                                <?php if ($j['asset_count']): ?><span class="me-2"><?= icon('box') ?> <?= (int) $j['asset_count'] ?></span><?php endif; ?>
                                <?php if ($j['message_count']): ?><span class="me-2"><?= icon('message') ?> <?= (int) $j['message_count'] ?></span><?php endif; ?>
                                <?php if ($j['block_assets']): ?><span class="text-purple me-2" title="Blocks assets"><?= icon('lock') ?> blocking</span><?php endif; ?>
                                <?php if ($j['flag_assets']): ?><span class="text-warning" title="Flags assets"><?= icon('flag') ?></span><?php endif; ?>
                            </div>
                        </td>
                        <td><?= maint_status_badge($j['status_name'], $j['status_color']) ?></td>
                        <td>
                            <?php if ($j['assigned_to']): ?>
                                <div class="d-flex align-items-center"><?= avatar($j, 'xs') ?><span class="ms-2"><?= e(full_name($j)) ?></span></div>
                            <?php else: ?><span class="text-secondary">Unassigned</span><?php endif; ?>
                        </td>
                        <td><?= maint_due_html($j['due_at'], (bool) $j['is_closed']) ?></td>
                        <td class="text-secondary"><?= e(time_ago($j['updated_at'] ?? $j['created_at'])) ?></td>
                        <td><?= btn('Open', url('maintenance/jobs/' . $j['id']), '', 'btn-sm') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
