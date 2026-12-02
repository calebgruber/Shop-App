<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$userId = route_id() ?? abort(404);
$user = DB::one(
    'SELECT u.*, r.name AS role_name, r.color AS role_color
       FROM users u LEFT JOIN roles r ON r.id = u.role_id
      WHERE u.id = ? AND u.deleted_at IS NULL',
    [$userId]
) ?? abort(404);

$jobs = can('maintenance.view') ? DB::all(
    'SELECT j.id, j.title, j.priority, j.due_at, s.name AS status_name, s.color AS status_color
       FROM maintenance_jobs j LEFT JOIN maintenance_statuses s ON s.id = j.status_id
      WHERE j.assigned_to = ? AND j.deleted_at IS NULL AND COALESCE(s.is_closed, 0) = 0
      ORDER BY j.priority, j.due_at IS NULL, j.due_at LIMIT 15',
    [$userId]
) : [];

$c = hex_color($user['color']);

page([
    'title'    => full_name($user),
    'pretitle' => 'Directory',
    'back'     => url('people/directory'),
    'menu'     => 'directory',
    'actions'  => can('admin.users') ? btn('Edit user', url('admin/users/' . $userId . '/edit'), 'edit', 'btn-outline-secondary') : '',
]);
?>
<div class="row row-cards">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-cover card-cover-blurred text-center" style="background: linear-gradient(135deg, <?= $c ?>, <?= $c ?>88);">
                <span class="avatar avatar-xl avatar-thumb rounded-circle" style="background-color:#fff;color:<?= $c ?>"><?= e(initials(full_name($user))) ?></span>
            </div>
            <div class="card-body text-center">
                <h2 class="mb-1"><?= e(full_name($user)) ?></h2>
                <div class="text-secondary"><?= e($user['job_title'] ?: 'No job title') ?></div>
                <div class="mt-2">
                    <?= $user['role_name'] ? badge($user['role_name'], $user['role_color'], false) : '' ?>
                    <?= !$user['is_active'] ? '<span class="badge bg-secondary">Inactive</span>' : '' ?>
                </div>
            </div>
            <div class="card-body">
                <div class="datagrid">
                    <div class="datagrid-item">
                        <div class="datagrid-title">Email</div>
                        <div class="datagrid-content"><a href="mailto:<?= e($user['email']) ?>"><?= icon('mail', 'me-1') ?><?= e($user['email']) ?></a></div>
                    </div>
                    <div class="datagrid-item">
                        <div class="datagrid-title">Phone</div>
                        <div class="datagrid-content"><?= $user['phone'] ? '<a href="tel:' . e(preg_replace('/[^0-9+]/', '', $user['phone'])) . '">' . icon('phone', 'me-1') . e($user['phone']) . '</a>' : '<span class="text-secondary">—</span>' ?></div>
                    </div>
                    <div class="datagrid-item">
                        <div class="datagrid-title">Last seen</div>
                        <div class="datagrid-content"><?= $user['last_login_at'] ? e(time_ago($user['last_login_at'])) : '<span class="text-secondary">Never</span>' ?></div>
                    </div>
                </div>
                <?php if ($user['bio']): ?>
                    <div class="hr-text">About</div>
                    <div class="text-secondary"><?= nl2br_e($user['bio']) ?></div>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('tool', 'me-2') ?>Open maintenance jobs</h3>
                <?php if (can('maintenance.view')): ?><div class="card-actions"><a href="<?= e(url('maintenance/jobs', ['assignee' => $userId])) ?>" class="small">View all</a></div><?php endif; ?>
            </div>
            <?php if (!$jobs): ?>
                <div class="card-body text-secondary"><?= can('maintenance.view') ? 'No open jobs assigned.' : 'You cannot view maintenance jobs.' ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($jobs as $j): ?>
                        <a href="<?= e(url('maintenance/jobs/' . $j['id'])) ?>" class="list-group-item list-group-item-action">
                            <div class="d-flex align-items-center gap-2">
                                <span class="badge bg-<?= $j['priority'] <= 3 ? 'red' : ($j['priority'] <= 6 ? 'orange' : 'azure') ?>-lt" title="Priority">P<?= (int) $j['priority'] ?></span>
                                <span class="text-truncate flex-fill text-reset">#<?= (int) $j['id'] ?> <?= e($j['title']) ?></span>
                                <?= $j['status_name'] ? badge($j['status_name'], $j['status_color']) : '' ?>
                            </div>
                            <?php if ($j['due_at']): ?><div class="small <?= strtotime($j['due_at']) < time() ? 'text-danger' : 'text-secondary' ?> mt-1"><?= icon('calendar-due', 'me-1') ?>Due <?= e(fmt_date($j['due_at'])) ?></div><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
