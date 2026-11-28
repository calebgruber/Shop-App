<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$uid = (int) auth_id();
$isManager = can('projects.crew');
$openSql = "v.is_open = 1 AND (v.deadline IS NULL OR v.deadline >= NOW())
            AND p.deleted_at IS NULL AND p.archived = 0 AND (p.end_at IS NULL OR p.end_at >= NOW())
            AND COALESCE(s.is_cancelled, 0) = 0";

if (is_post()) {
    $action = enum_in('action', ['apply', 'withdraw']) ?? abort(400);
    $vid = id_in('vacancy_id') ?? abort(404);
    $vac = DB::one(
        "SELECT v.*, p.name AS project_name, p.id AS pid FROM crew_vacancies v
           JOIN projects p ON p.id = v.project_id LEFT JOIN project_statuses s ON s.id = p.status_id
          WHERE v.id = ? AND p.deleted_at IS NULL",
        [$vid]
    ) ?? abort(404);
    $mine = DB::one('SELECT * FROM crew_applications WHERE vacancy_id = ? AND user_id = ?', [$vid, $uid]);

    if ($action === 'withdraw') {
        if (!$mine || $mine['status'] !== 'pending') {
            flash('warning', 'Only pending applications can be withdrawn.');
            redirect('projects/vacancies');
        }
        DB::delete('crew_applications', ['id' => $mine['id']]);
        audit('project.withdraw', 'project', (int) $vac['pid'], ['role' => $vac['role_name']]);
        flash('success', 'Application withdrawn.');
        redirect('projects/vacancies');
    }

    $stillOpen = DB::value(
        "SELECT 1 FROM crew_vacancies v JOIN projects p ON p.id = v.project_id LEFT JOIN project_statuses s ON s.id = p.status_id
          WHERE v.id = ? AND $openSql",
        [$vid]
    );
    if (!$stillOpen) {
        flash('warning', 'This vacancy is no longer accepting applications.');
        redirect('projects/vacancies');
    }
    if ($mine) {
        flash('info', 'You have already applied for this role.');
        redirect('projects/vacancies');
    }
    DB::insert('crew_applications', [
        'vacancy_id' => $vid,
        'user_id'    => $uid,
        'message'    => text_in('message', 5000) ?: null,
        'status'     => 'pending',
    ]);
    audit('project.apply', 'project', (int) $vac['pid'], ['role' => $vac['role_name']]);
    flash('success', 'Thanks! Your application for ' . $vac['role_name'] . ' on ' . $vac['project_name'] . ' has been sent.');
    redirect('projects/vacancies');
}

$q = trim((string) query('q', ''));
$params = ['uid' => $uid];
$extra = '';
if ($q !== '') {
    $extra = ' AND (v.role_name LIKE :q1 OR p.name LIKE :q2 OR v.description LIKE :q3)';
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q)];
}
$vacancies = DB::all(
    "SELECT v.*, p.name AS project_name, p.start_at, p.end_at, p.id AS pid,
            s.name AS status_name, s.color AS status_color, t.color AS type_color, t.name AS type_name,
            l.name AS location_name, c.name AS client_name,
            (SELECT COUNT(*) FROM crew_applications a WHERE a.vacancy_id = v.id) AS n_apps,
            (SELECT COUNT(*) FROM crew_applications a WHERE a.vacancy_id = v.id AND a.status = 'pending') AS n_pending,
            (SELECT COUNT(*) FROM crew_applications a WHERE a.vacancy_id = v.id AND a.status = 'accepted') AS n_accepted,
            ma.status AS my_status, ma.id AS my_app
       FROM crew_vacancies v
       JOIN projects p ON p.id = v.project_id
  LEFT JOIN project_statuses s ON s.id = p.status_id
  LEFT JOIN project_types t ON t.id = p.type_id
  LEFT JOIN locations l ON l.id = p.location_id
  LEFT JOIN clients c ON c.id = p.client_id
  LEFT JOIN crew_applications ma ON ma.vacancy_id = v.id AND ma.user_id = :uid
      WHERE $openSql $extra
   ORDER BY p.start_at IS NULL, p.start_at, v.sort_order, v.id",
    $params
);
$myApps = DB::all(
    'SELECT a.*, v.role_name, v.is_open, v.deadline, p.id AS pid, p.name AS project_name, p.start_at, p.end_at
       FROM crew_applications a JOIN crew_vacancies v ON v.id = a.vacancy_id JOIN projects p ON p.id = v.project_id
      WHERE a.user_id = ? AND p.deleted_at IS NULL ORDER BY a.created_at DESC LIMIT 50',
    [$uid]
);

page([
    'title'    => 'Vacancies',
    'subtitle' => 'Open crew roles on upcoming projects',
]);
?>
<div class="row row-cards">
    <div class="col-lg-8">
        <form method="get" class="mb-3" data-no-loader>
            <div class="input-icon">
                <span class="input-icon-addon"><?= icon('search') ?></span>
                <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search roles or projects…">
            </div>
        </form>
        <?php if (!$vacancies): ?>
            <div class="card"><div class="card-body"><?= empty_state('No open vacancies', $q ? 'Nothing matches your search.' : 'When managers post crew roles they will appear here.', 'user-search') ?></div></div>
        <?php else: ?>
            <div class="row row-cards">
                <?php foreach ($vacancies as $v):
                    $filled = (int) $v['n_accepted'];
                    $slots = max(1, (int) $v['slots']);
                ?>
                    <div class="col-md-6">
                        <div class="card h-100">
                            <div class="card-status-top" style="background:<?= e(hex_color($v['type_color'] ?: $v['status_color'], '#066fd1')) ?>"></div>
                            <div class="card-body">
                                <div class="d-flex align-items-start mb-2">
                                    <span class="avatar me-3 bg-blue-lt"><?= icon('user-search') ?></span>
                                    <div class="flex-fill">
                                        <h3 class="card-title mb-1"><?= e($v['role_name']) ?></h3>
                                        <a href="<?= e(url('projects/shows/' . $v['pid'])) ?>" class="text-secondary"><?= e($v['project_name']) ?></a>
                                    </div>
                                    <?php if ($v['my_status']): ?><?= projects_application_badge($v['my_status']) ?><?php endif; ?>
                                </div>
                                <div class="small text-secondary mb-2">
                                    <div><?= icon('calendar', 'me-1') ?><?= e(projects_date_range($v['start_at'], $v['end_at'], true)) ?></div>
                                    <?php if ($v['location_name']): ?><div><?= icon('map-pin', 'me-1') ?><?= e($v['location_name']) ?></div><?php endif; ?>
                                    <?php if ($v['deadline']): ?><div class="text-warning"><?= icon('clock', 'me-1') ?>Apply by <?= e(fmt_date($v['deadline'], true)) ?></div><?php endif; ?>
                                </div>
                                <?php if ($v['description']): ?><p class="mb-2"><?= nl2br_e(truncate($v['description'], 300)) ?></p><?php endif; ?>
                                <div class="d-flex align-items-center small text-secondary">
                                    <span><?= $filled ?> of <?= $slots ?> filled</span>
                                    <div class="progress progress-sm ms-2 flex-fill"><div class="progress-bar bg-green" style="width:<?= min(100, round($filled / $slots * 100)) ?>%"></div></div>
                                </div>
                            </div>
                            <div class="card-footer d-flex align-items-center">
                                <?php if ($isManager): ?>
                                    <a href="<?= e(url('projects/shows/' . $v['pid'], ['tab' => 'vacancies'])) ?>" class="text-secondary small">
                                        <?= icon('inbox') ?> <?= (int) $v['n_apps'] ?> application<?= (int) $v['n_apps'] === 1 ? '' : 's' ?><?= $v['n_pending'] ? ' · <span class="text-warning">' . (int) $v['n_pending'] . ' pending</span>' : '' ?>
                                    </a>
                                <?php endif; ?>
                                <div class="ms-auto btn-list">
                                    <?php if (!$v['my_status']): ?>
                                        <button type="button" class="btn btn-primary btn-sm" <?= projects_fill_attrs('#applyModal', ['vacancy_id' => (int) $v['id'], 'message' => ''], 'Apply: ' . $v['role_name'] . ' – ' . $v['project_name']) ?>><?= icon('send') ?> Apply</button>
                                    <?php elseif ($v['my_status'] === 'pending'): ?>
                                        <?= post_button(url('projects/vacancies'), 'Withdraw', 'arrow-back-up', 'btn-sm btn-outline-secondary', ['action' => 'withdraw', 'vacancy_id' => $v['id']], 'Withdraw your application?') ?>
                                    <?php endif; ?>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>
    </div>
    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('clipboard-list', 'me-2') ?>My applications</h3></div>
            <?php if (!$myApps): ?>
                <div class="card-body text-secondary">You haven't applied for anything yet.</div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($myApps as $a): ?>
                        <div class="list-group-item">
                            <div class="d-flex align-items-center">
                                <div class="flex-fill">
                                    <div class="fw-medium"><?= e($a['role_name']) ?></div>
                                    <div class="small text-secondary"><?= e($a['project_name']) ?> · <?= e(projects_date_range($a['start_at'], $a['end_at'])) ?></div>
                                    <div class="small text-secondary">Applied <?= e(time_ago($a['created_at'])) ?></div>
                                </div>
                                <?= projects_application_badge($a['status']) ?>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>

<div class="modal modal-blur fade" id="applyModal" tabindex="-1" aria-hidden="true" data-fill-modal>
    <div class="modal-dialog modal-dialog-centered">
        <form method="post" action="<?= e(url('projects/vacancies')) ?>" class="modal-content">
            <?= csrf_field() ?>
            <input type="hidden" name="action" value="apply">
            <input type="hidden" name="vacancy_id" value="">
            <div class="modal-header"><h5 class="modal-title" data-fill-title>Apply</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>
            <div class="modal-body">
                <?= form_textarea('message', 'Message to the project manager', '', ['rows' => 4, 'placeholder' => 'Availability, relevant experience…', 'hint' => 'Optional']) ?>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-link" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary"><?= icon('send') ?> Send application</button>
            </div>
        </form>
    </div>
</div>
<?= projects_modal_fill_script() ?>
