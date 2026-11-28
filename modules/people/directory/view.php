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
$self = 'people/directory/' . $userId;

if (is_post()) {
    if (input('action') === 'positions') {
        require_perm('training.manage');
        $ids = array_values(array_intersect(ids_in('positions'), array_keys(people_positions())));
        $before = array_map('intval', array_column(DB::all('SELECT position_id FROM user_positions WHERE user_id = ?', [$userId]), 'position_id'));
        DB::transaction(function () use ($userId, $ids) {
            DB::run('DELETE FROM user_positions WHERE user_id = ?', [$userId]);
            foreach ($ids as $pid) {
                DB::insert('user_positions', ['user_id' => $userId, 'position_id' => $pid]);
            }
        });
        sort($before);
        sort($ids);
        if ($before !== $ids) {
            audit('user.positions', 'user', $userId, ['positions' => $ids]);
        }
        flash('success', 'Positions updated.');
        redirect($self);
    }
    abort(400);
}

$positions = people_user_positions([$userId])[$userId] ?? [];
$certs = DB::all(
    'SELECT c.*, m.name, m.color, m.icon, cb.first_name AS by_first, cb.last_name AS by_last
       FROM training_certifications c
       JOIN training_modules m ON m.id = c.module_id
       LEFT JOIN users cb ON cb.id = c.certified_by
      WHERE c.user_id = ? ORDER BY c.created_at DESC',
    [$userId]
);
$progress = people_module_progress($userId);
$certified = array_column($certs, null, 'module_id');
$inTraining = DB::all('SELECT * FROM training_modules WHERE is_visible = 1 ORDER BY sort_order, name');
$inTraining = array_values(array_filter($inTraining, fn ($m) => !isset($certified[$m['id']]) && ($progress[$m['id']]['done'] ?? 0) > 0));

$crewSql = 'SELECT pc.role_name, pc.comment, p.id, p.name, p.start_at, p.end_at, s.name AS status_name, s.color AS status_color
              FROM project_crew pc
              JOIN projects p ON p.id = pc.project_id AND p.deleted_at IS NULL
              LEFT JOIN project_statuses s ON s.id = p.status_id
             WHERE pc.user_id = ?';
$upcoming = DB::all($crewSql . ' AND COALESCE(p.end_at, p.start_at, NOW()) >= NOW() ORDER BY p.start_at IS NULL, p.start_at LIMIT 20', [$userId]);
$history = DB::all($crewSql . ' AND COALESCE(p.end_at, p.start_at, NOW()) < NOW() ORDER BY p.start_at DESC LIMIT 20', [$userId]);
$crewCount = (int) DB::value('SELECT COUNT(DISTINCT pc.project_id) FROM project_crew pc JOIN projects p ON p.id = pc.project_id AND p.deleted_at IS NULL WHERE pc.user_id = ?', [$userId]);

$jobs = can('maintenance.view') ? DB::all(
    'SELECT j.id, j.title, j.priority, j.due_at, s.name AS status_name, s.color AS status_color
       FROM maintenance_jobs j LEFT JOIN maintenance_statuses s ON s.id = j.status_id
      WHERE j.assigned_to = ? AND j.deleted_at IS NULL AND COALESCE(s.is_closed, 0) = 0
      ORDER BY j.priority, j.due_at IS NULL, j.due_at LIMIT 15',
    [$userId]
) : [];

$c = hex_color($user['color']);
$isManager = can('training.manage');

page([
    'title'    => full_name($user),
    'pretitle' => 'Directory',
    'back'     => url('people/directory'),
    'menu'     => 'directory',
    'actions'  => can('admin.users') ? btn('Edit user', url('admin/users/' . $userId . '/edit'), 'edit', 'btn-outline-secondary') : '',
]);

$crewList = function (array $rows, string $emptyText): string {
    if (!$rows) {
        return '<div class="card-body text-secondary">' . e($emptyText) . '</div>';
    }
    $h = '<div class="list-group list-group-flush">';
    foreach ($rows as $r) {
        $h .= '<a href="' . e(url('projects/' . (int) $r['id'])) . '" class="list-group-item list-group-item-action"><div class="row align-items-center">'
            . '<div class="col-auto">' . status_dot($r['status_color'] ?? '#868e96') . '</div>'
            . '<div class="col text-truncate"><div class="text-reset fw-bold">' . e($r['name']) . '</div>'
            . '<div class="text-secondary small">' . e($r['role_name']) . ($r['comment'] ? ' · ' . e($r['comment']) : '') . '</div></div>'
            . '<div class="col-auto text-end small"><div>' . e(fmt_date($r['start_at'])) . ($r['end_at'] && fmt_date($r['end_at']) !== fmt_date($r['start_at']) ? ' – ' . e(fmt_date($r['end_at'])) : '') . '</div>'
            . ($r['status_name'] ? badge($r['status_name'], $r['status_color']) : '') . '</div>'
            . '</div></a>';
    }
    return $h . '</div>';
};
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
                        <div class="datagrid-title">Projects crewed</div>
                        <div class="datagrid-content"><?= $crewCount ?></div>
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

        <div class="card mt-3">
            <div class="card-header">
                <h3 class="card-title"><?= icon('id-badge-2', 'me-2') ?>Positions</h3>
            </div>
            <div class="card-body">
                <?php if ($positions): ?>
                    <div class="d-flex flex-wrap gap-1"><?php foreach ($positions as $p): ?><?= people_position_badge($p) ?><?php endforeach; ?></div>
                <?php else: ?>
                    <div class="text-secondary">No positions assigned.</div>
                <?php endif; ?>
                <?php if ($isManager): ?>
                    <form method="post" action="<?= e(url($self)) ?>" class="mt-3">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="positions">
                        <?php
                        $opts = [];
                        foreach (people_positions() as $p) {
                            $opts[$p['id']] = ['label' => $p['name'], 'color' => $p['color']];
                        }
                        echo form_select('positions', 'Assign positions', $opts, array_map(fn ($p) => (int) $p['id'], $positions), ['multiple' => true, 'placeholder' => 'Choose positions…']);
                        ?>
                        <button type="submit" class="btn btn-primary w-100"><?= icon('device-floppy') ?> Save positions</button>
                    </form>
                <?php endif; ?>
            </div>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="row row-cards">
            <div class="col-md-6">
                <div class="card h-100">
                    <div class="card-header"><h3 class="card-title"><?= icon('certificate', 'me-2') ?>Training certifications</h3></div>
                    <?php if (!$certs && !$inTraining): ?>
                        <div class="card-body text-secondary">No certifications yet.</div>
                    <?php else: ?>
                        <div class="list-group list-group-flush">
                            <?php foreach ($certs as $cert): ?>
                                <a href="<?= e(url('people/training/' . $cert['module_id'])) ?>" class="list-group-item list-group-item-action">
                                    <div class="row align-items-center">
                                        <div class="col-auto"><?= people_icon_tile($cert['icon'], $cert['color'], 'sm') ?></div>
                                        <div class="col text-truncate">
                                            <div class="fw-bold text-reset"><?= e($cert['name']) ?></div>
                                            <div class="text-secondary small">Certified <?= e(fmt_date($cert['created_at'])) ?><?= $cert['by_first'] ? ' by ' . e(full_name(['first_name' => $cert['by_first'], 'last_name' => $cert['by_last']])) : '' ?></div>
                                        </div>
                                        <div class="col-auto"><span class="badge bg-green-lt"><?= icon('rosette-discount-check', 'me-1') ?>Certified</span></div>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                            <?php foreach ($inTraining as $m): $pr = $progress[$m['id']]; $pct = people_pct($pr['done'], $pr['steps']); ?>
                                <a href="<?= e(url('people/training/' . $m['id'])) ?>" class="list-group-item list-group-item-action">
                                    <div class="row align-items-center">
                                        <div class="col-auto"><?= people_icon_tile($m['icon'], $m['color'], 'sm') ?></div>
                                        <div class="col">
                                            <div class="fw-bold text-reset"><?= e($m['name']) ?></div>
                                            <?= people_progress($pct, $m['color']) ?>
                                        </div>
                                        <div class="col-auto text-secondary small"><?= $pct ?>%</div>
                                    </div>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>
            </div>
            <div class="col-md-6">
                <div class="card h-100">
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
            <div class="col-12">
                <div class="card">
                    <div class="card-header"><h3 class="card-title"><?= icon('calendar-event', 'me-2') ?>Upcoming crew</h3><div class="card-actions"><span class="badge bg-pink-lt"><?= count($upcoming) ?></span></div></div>
                    <?= $crewList($upcoming, 'Not crewed on any upcoming projects.') ?>
                </div>
            </div>
            <div class="col-12">
                <div class="card">
                    <div class="card-header"><h3 class="card-title"><?= icon('history', 'me-2') ?>Crew history</h3></div>
                    <?= $crewList($history, 'No past crew assignments.') ?>
                </div>
            </div>
        </div>
    </div>
</div>
