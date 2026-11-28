<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$module = people_module(route_id());
$moduleId = (int) $module['id'];
$self = 'people/training/' . $moduleId;
$isManager = can('training.manage');
$me = (int) auth_id();
$steps = people_steps($moduleId);
$stepIds = array_map(fn ($s) => (int) $s['id'], $steps);

if (is_post()) {
    $action = input('action');
    if ($action === 'complete' || $action === 'uncomplete') {
        $stepId = id_in('step_id');
        if (!$stepId || !in_array($stepId, $stepIds, true)) {
            abort(400);
        }
        if ($action === 'complete') {
            DB::run('INSERT IGNORE INTO training_progress (user_id, step_id) VALUES (?, ?)', [$me, $stepId]);
            $pos = array_search($stepId, $stepIds, true);
            $next = $stepIds[$pos + 1] ?? null;
            redirect($self, $next ? ['step' => $next] : ['step' => $stepId, 'done' => 1]);
        }
        DB::run('DELETE FROM training_progress WHERE user_id = ? AND step_id = ?', [$me, $stepId]);
        redirect($self, ['step' => $stepId]);
    }
    if ($action === 'certify') {
        require_perm('training.manage');
        $userId = id_in('user_id');
        if (!$userId || !DB::value('SELECT 1 FROM users WHERE id = ? AND deleted_at IS NULL', [$userId])) {
            flash('danger', 'Pick a person to certify.');
            redirect($self, ['tab' => 'certifications']);
        }
        $notes = str_in('notes', 255) ?: null;
        DB::run(
            'INSERT INTO training_certifications (module_id, user_id, certified_by, notes) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE certified_by = VALUES(certified_by), notes = VALUES(notes), created_at = NOW()',
            [$moduleId, $userId, $me, $notes]
        );
        audit('training.certify', 'training', $moduleId, ['user_id' => $userId, 'notes' => $notes]);
        flash('success', 'Certification recorded.');
        redirect($self, ['tab' => 'certifications']);
    }
    if ($action === 'revoke') {
        require_perm('training.manage');
        $userId = id_in('user_id') ?? abort(400);
        DB::run('DELETE FROM training_certifications WHERE module_id = ? AND user_id = ?', [$moduleId, $userId]);
        audit('training.revoke', 'training', $moduleId, ['user_id' => $userId]);
        flash('success', 'Certification revoked.');
        redirect($self, ['tab' => 'certifications']);
    }
    if ($action === 'delete_step') {
        require_perm('training.manage');
        $stepId = id_in('step_id');
        if (!$stepId || !in_array($stepId, $stepIds, true)) {
            abort(400);
        }
        $title = $steps[array_search($stepId, $stepIds, true)]['title'];
        DB::delete('training_steps', ['id' => $stepId]);
        audit('training.step_delete', 'training', $moduleId, ['step_id' => $stepId, 'title' => $title]);
        flash('success', 'Step deleted.');
        redirect($self, ['tab' => 'steps']);
    }
    abort(400);
}

$tabsAllowed = $isManager ? ['learn', 'steps', 'certifications', 'progress'] : ['learn', 'certifications'];
$tab = enum_in('tab', $tabsAllowed, 'learn', 'get');

$done = array_flip(array_map('intval', array_column(
    DB::all('SELECT tp.step_id FROM training_progress tp JOIN training_steps s ON s.id = tp.step_id WHERE tp.user_id = ? AND s.module_id = ?', [$me, $moduleId]),
    'step_id'
)));
$doneCount = count($done);
$pct = people_pct($doneCount, count($steps));
$certs = DB::all(
    'SELECT c.*, u.first_name, u.last_name, u.color, u.job_title, cb.first_name AS by_first, cb.last_name AS by_last
       FROM training_certifications c
       JOIN users u ON u.id = c.user_id AND u.deleted_at IS NULL
       LEFT JOIN users cb ON cb.id = c.certified_by
      WHERE c.module_id = ? ORDER BY c.created_at DESC',
    [$moduleId]
);
$certByUser = array_column($certs, null, 'user_id');
$myCert = $certByUser[$me] ?? null;

// Selected step for the learn tab: ?step=ID, else the first not-yet-completed one.
$current = null;
if ($steps) {
    $sel = id_in('step', 'get');
    foreach ($steps as $i => $s) {
        if ($sel ? (int) $s['id'] === $sel : !isset($done[(int) $s['id']])) {
            $current = $i;
            break;
        }
    }
    $current ??= 0;
}

$c = hex_color($module['color'], '#d6336c');
page([
    'title'    => $module['name'],
    'title_html' => people_icon_tile($module['icon'], $module['color'], 'sm') . ' <span class="ms-2">' . e($module['name']) . '</span>'
        . (!$module['is_visible'] ? ' <span class="badge bg-secondary-lt ms-2">' . icon('eye-off', 'me-1') . 'Hidden</span>' : ''),
    'pretitle' => 'Training',
    'back'     => url('people/training'),
    'menu'     => 'training',
    'actions'  => $isManager ? '<div class="btn-list">' . btn('Add step', url($self . '/steps/new'), 'plus', 'btn-outline-primary') . btn('Edit module', url($self . '/edit'), 'edit', 'btn-outline-secondary') . '</div>' : '',
]);

$tabs = ['learn' => ['label' => 'Learn', 'icon' => 'book-2', 'url' => url($self)]];
if ($isManager) {
    $tabs['steps'] = ['label' => 'Steps', 'icon' => 'list-numbers', 'url' => url($self, ['tab' => 'steps']), 'badge' => (string) count($steps)];
}
$tabs['certifications'] = ['label' => 'Certifications', 'icon' => 'certificate', 'url' => url($self, ['tab' => 'certifications']), 'badge' => (string) count($certs)];
if ($isManager) {
    $tabs['progress'] = ['label' => 'Progress', 'icon' => 'table', 'url' => url($self, ['tab' => 'progress'])];
}
?>
<div class="card mb-3">
    <div class="card-body">
        <div class="row align-items-center g-3">
            <div class="col">
                <?php if ($module['description']): ?><div class="text-secondary mb-2"><?= nl2br_e($module['description']) ?></div><?php endif; ?>
                <div class="d-flex justify-content-between small mb-1">
                    <span class="fw-bold">Your progress</span>
                    <span class="text-secondary"><?= $doneCount ?> of <?= count($steps) ?> steps · <?= $pct ?>%</span>
                </div>
                <?= people_progress($pct, $module['color'], '') ?>
            </div>
            <div class="col-auto">
                <?php if ($myCert): ?>
                    <span class="badge bg-green fs-4 p-2"><?= icon('rosette-discount-check', 'me-1') ?>Certified <?= e(fmt_date($myCert['created_at'])) ?></span>
                <?php elseif ($steps && $pct === 100): ?>
                    <span class="badge bg-azure-lt fs-4 p-2"><?= icon('hourglass', 'me-1') ?>Complete – awaiting sign-off</span>
                <?php else: ?>
                    <span class="badge bg-secondary-lt fs-4 p-2"><?= icon('certificate-off', 'me-1') ?>Not certified</span>
                <?php endif; ?>
            </div>
        </div>
    </div>
</div>

<div class="card">
    <div class="card-header"><?= tabs($tabs, $tab) ?></div>

<?php if ($tab === 'learn'): ?>
    <?php if (!$steps): ?>
        <div class="card-body"><?= empty_state('No steps yet', 'This module has no content yet.', 'list-numbers', $isManager ? btn('Add the first step', url($self . '/steps/new'), 'plus') : '') ?></div>
    <?php else: $step = $steps[$current]; $isDone = isset($done[(int) $step['id']]); ?>
        <div class="row g-0">
            <div class="col-md-4 border-end">
                <div class="card-body">
                    <ul class="steps steps-vertical" style="--tblr-steps-color: <?= $c ?>">
                        <?php foreach ($steps as $i => $s): $sd = isset($done[(int) $s['id']]); ?>
                            <li class="step-item<?= $i === $current ? ' active' : '' ?>">
                                <a href="<?= e(url($self, ['step' => $s['id']])) ?>" class="h4 m-0 d-flex align-items-center text-reset text-decoration-none<?= $i === $current ? '' : ' fw-normal' ?>">
                                    <?= e($s['title']) ?>
                                    <?= $sd ? icon('circle-check', 'ms-2 text-green') : '' ?>
                                </a>
                                <div class="text-secondary small">Step <?= $i + 1 ?><?= $sd ? ' · completed' : '' ?></div>
                            </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            </div>
            <div class="col-md-8">
                <div class="card-body">
                    <?php if (query('done') === '1' && $pct === 100): ?>
                        <div class="alert alert-success"><?= icon('confetti', 'me-2') ?>You have completed every step of this module<?= $myCert ? '.' : ' – a training manager can now certify you.' ?></div>
                    <?php endif; ?>
                    <div class="text-secondary text-uppercase small fw-bold">Step <?= $current + 1 ?> of <?= count($steps) ?></div>
                    <h2 class="mb-3"><?= e($step['title']) ?>
                        <?php if ($isDone): ?><span class="badge bg-green-lt ms-2 align-middle"><?= icon('check', 'me-1') ?>Completed</span><?php endif; ?>
                    </h2>
                    <div class="markdown"><?= $step['body'] ? clean_html($step['body']) : '<p class="text-secondary">This step has no content.</p>' ?></div>
                </div>
                <div class="card-footer d-flex align-items-center gap-2 flex-wrap">
                    <?php if ($current > 0): ?>
                        <?= btn('Previous', url($self, ['step' => $steps[$current - 1]['id']]), 'chevron-left', 'btn-outline-secondary') ?>
                    <?php endif; ?>
                    <form method="post" action="<?= e(url($self)) ?>" class="ms-auto">
                        <?= csrf_field() ?>
                        <input type="hidden" name="step_id" value="<?= (int) $step['id'] ?>">
                        <?php if ($isDone): ?>
                            <button type="submit" name="action" value="uncomplete" class="btn btn-outline-secondary"><?= icon('arrow-back-up') ?> Mark as not done</button>
                        <?php else: ?>
                            <button type="submit" name="action" value="complete" class="btn btn-success"><?= icon('check') ?> Mark complete<?= $current < count($steps) - 1 ? ' &amp; continue' : '' ?></button>
                        <?php endif; ?>
                    </form>
                    <?php if ($current < count($steps) - 1): ?>
                        <?= btn('Next', url($self, ['step' => $steps[$current + 1]['id']]), 'chevron-right', 'btn-outline-secondary') ?>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    <?php endif; ?>

<?php elseif ($tab === 'steps'): ?>
    <div class="card-body border-bottom d-flex align-items-center">
        <span class="text-secondary small"><?= icon('grip-vertical') ?> Drag steps to reorder them.</span>
        <?= btn('Add step', url($self . '/steps/new'), 'plus', 'btn-primary btn-sm ms-auto') ?>
    </div>
    <?php if (!$steps): ?>
        <div class="card-body"><?= empty_state('No steps yet', 'Steps are the pages people work through.', 'list-numbers') ?></div>
    <?php else: ?>
        <div class="list-group list-group-flush" data-sortable data-sort-url="<?= e(url('sort')) ?>" data-sort-table="training_steps" data-sort-scope="<?= $moduleId ?>">
            <?php foreach ($steps as $i => $s): ?>
                <div class="list-group-item" data-id="<?= (int) $s['id'] ?>">
                    <div class="row align-items-center">
                        <div class="col-auto"><span class="sortable-handle cursor-move text-secondary"><?= icon('grip-vertical') ?></span></div>
                        <div class="col-auto"><span class="avatar avatar-sm rounded" style="background-color:<?= $c ?>22;color:<?= $c ?>" data-sort-index><?= $i + 1 ?></span></div>
                        <div class="col text-truncate">
                            <a href="<?= e(url($self, ['step' => $s['id']])) ?>" class="text-reset fw-bold"><?= e($s['title']) ?></a>
                            <div class="text-secondary small text-truncate"><?= e(truncate(trim(html_entity_decode(strip_tags((string) $s['body']))), 100)) ?: 'No content' ?></div>
                        </div>
                        <div class="col-auto">
                            <div class="btn-list flex-nowrap">
                                <a href="<?= e(url($self . '/steps/' . $s['id'] . '/edit')) ?>" class="btn btn-sm btn-icon" title="Edit"><?= icon('edit') ?></a>
                                <?= post_button(url($self), '', 'trash', 'btn-sm btn-icon btn-outline-danger', ['action' => 'delete_step', 'step_id' => $s['id']], 'Delete the step “' . $s['title'] . '”?') ?>
                            </div>
                        </div>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

<?php elseif ($tab === 'certifications'): ?>
    <div class="row g-0">
        <div class="<?= $isManager ? 'col-lg-8 border-end' : 'col-12' ?>">
            <?php if (!$certs): ?>
                <div class="card-body"><?= empty_state('Nobody certified yet', 'Certified people are signed off as competent in this module.', 'certificate') ?></div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table">
                        <thead><tr><th>Person</th><th>Certified</th><th>Notes</th><?php if ($isManager): ?><th class="w-1"></th><?php endif; ?></tr></thead>
                        <tbody>
                        <?php foreach ($certs as $cert): $u = ['id' => $cert['user_id']] + $cert; ?>
                            <tr>
                                <td>
                                    <div class="d-flex align-items-center">
                                        <?= people_avatar_link($u) ?>
                                        <div class="ms-2">
                                            <a href="<?= e(url('people/directory/' . $cert['user_id'])) ?>" class="text-reset fw-bold"><?= e(full_name($cert)) ?></a>
                                            <div class="text-secondary small"><?= e($cert['job_title'] ?? '') ?></div>
                                        </div>
                                    </div>
                                </td>
                                <td>
                                    <div><?= e(fmt_date($cert['created_at'])) ?></div>
                                    <?php if ($cert['by_first']): ?><div class="text-secondary small">by <?= e(full_name(['first_name' => $cert['by_first'], 'last_name' => $cert['by_last']])) ?></div><?php endif; ?>
                                </td>
                                <td class="text-secondary"><?= e($cert['notes'] ?? '') ?></td>
                                <?php if ($isManager): ?>
                                    <td><?= post_button(url($self), 'Revoke', 'certificate-off', 'btn-sm btn-outline-danger', ['action' => 'revoke', 'user_id' => $cert['user_id']], 'Revoke the certification of ' . full_name($cert) . '?') ?></td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
        <?php if ($isManager):
            $candidates = array_diff_key(options_users(), $certByUser); ?>
            <div class="col-lg-4">
                <div class="card-body">
                    <h3 class="card-title"><?= icon('certificate', 'me-2') ?>Certify someone</h3>
                    <?php if (!$candidates): ?>
                        <div class="text-secondary">Everyone is already certified.</div>
                    <?php else: ?>
                        <form method="post" action="<?= e(url($self)) ?>">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="certify">
                            <?= form_select('user_id', 'Person', $candidates, null, ['required' => true, 'empty' => 'Choose a person…']) ?>
                            <?= form_input('notes', 'Notes', '', ['maxlength' => 255, 'placeholder' => 'e.g. Assessed on site']) ?>
                            <button type="submit" class="btn btn-success w-100"><?= icon('rosette-discount-check') ?> Certify</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>
        <?php endif; ?>
    </div>

<?php elseif ($tab === 'progress'):
    $users = DB::all('SELECT id, first_name, last_name, color, job_title FROM users WHERE deleted_at IS NULL AND is_active = 1 ORDER BY first_name, last_name');
    $matrix = [];
    if ($stepIds) {
        foreach (DB::all('SELECT user_id, step_id, completed_at FROM training_progress WHERE step_id IN (' . implode(',', $stepIds) . ')') as $r) {
            $matrix[(int) $r['user_id']][(int) $r['step_id']] = $r['completed_at'];
        }
    } ?>
    <?php if (!$steps): ?>
        <div class="card-body"><?= empty_state('No steps yet', 'Add steps to track progress.', 'table') ?></div>
    <?php else: ?>
        <div class="card-body border-bottom py-2">
            <div class="input-icon">
                <span class="input-icon-addon"><?= icon('search') ?></span>
                <input type="search" class="form-control form-control-sm" placeholder="Filter people…" data-filter="[data-progress-row]" aria-label="Filter people">
            </div>
        </div>
        <div class="table-responsive">
            <table class="table table-vcenter table-bordered card-table text-center">
                <thead>
                    <tr>
                        <th class="text-start">Person</th>
                        <?php foreach ($steps as $i => $s): ?><th class="w-1" title="<?= e($s['title']) ?>"><?= $i + 1 ?></th><?php endforeach; ?>
                        <th style="min-width:9rem">Progress</th>
                        <th class="w-1">Certified</th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($users as $u):
                    $row = $matrix[(int) $u['id']] ?? [];
                    $upct = people_pct(count($row), count($steps)); ?>
                    <tr data-progress-row>
                        <td class="text-start text-nowrap"><?= people_avatar_link($u, 'xs') ?> <a href="<?= e(url('people/directory/' . $u['id'])) ?>" class="text-reset ms-1"><?= e(full_name($u)) ?></a></td>
                        <?php foreach ($steps as $s): $at = $row[(int) $s['id']] ?? null; ?>
                            <td title="<?= e($s['title'] . ($at ? ' – ' . fmt_date($at, true) : '')) ?>"><?= $at ? icon('circle-check', 'text-green') : icon('circle', 'text-muted opacity-50') ?></td>
                        <?php endforeach; ?>
                        <td>
                            <div class="d-flex align-items-center gap-2">
                                <div class="flex-fill"><?= people_progress($upct, $module['color']) ?></div>
                                <span class="small text-secondary"><?= $upct ?>%</span>
                            </div>
                        </td>
                        <td><?= isset($certByUser[$u['id']]) ? '<span class="badge bg-green">' . icon('check') . '</span>' : '<span class="text-muted">—</span>' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
<?php endif; ?>
</div>
