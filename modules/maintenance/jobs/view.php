<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$job = maint_job(route_id());
$jobId = (int) $job['id'];
$self = 'maintenance/jobs/' . $jobId;

if (is_post()) {
    $action = input('action');
    if ($action === 'delete') {
        require_perm('maintenance.delete');
        DB::run('UPDATE maintenance_jobs SET deleted_at = NOW() WHERE id = ?', [$jobId]);
        audit('maintenance.delete', 'maintenance', $jobId, ['title' => $job['title']]);
        flash('success', 'Job deleted.');
        redirect('maintenance/jobs');
    }
    if ($action === 'message') {
        $body = text_in('body', 5000);
        if ($body === '') {
            fail_back(['body' => 'Write a message first.'], $self);
        }
        $mid = DB::insert('maintenance_messages', ['job_id' => $jobId, 'user_id' => auth_id(), 'body' => $body]);
        DB::run('UPDATE maintenance_jobs SET updated_at = NOW() WHERE id = ?', [$jobId]);
        audit('maintenance.message', 'maintenance', $jobId, ['message_id' => $mid]);
        flash('success', 'Message posted.');
        redirect($self, ['tab' => 'messages']);
    }
    if ($action === 'quick') {
        require_perm('maintenance.edit');
        $statusId = id_in('status_id');
        $assignee = id_in('assigned_to');
        $errors = [];
        if ($statusId !== null && !isset(maint_statuses()[$statusId])) {
            $errors['status_id'] = 'Pick a valid status.';
        }
        if ($assignee !== null && !DB::value('SELECT 1 FROM users WHERE id = ? AND deleted_at IS NULL', [$assignee])) {
            $errors['assigned_to'] = 'Pick a valid user.';
        }
        if ($errors) {
            fail_back($errors, $self);
        }
        $changes = [];
        if ($statusId !== (isset($job['status_id']) ? (int) $job['status_id'] : null)) {
            $changes['status_id'] = $statusId;
        }
        if ($assignee !== (isset($job['assigned_to']) ? (int) $job['assigned_to'] : null)) {
            $changes['assigned_to'] = $assignee;
        }
        if ($changes) {
            DB::update('maintenance_jobs', $changes, ['id' => $jobId]);
            $note = [];
            if (array_key_exists('status_id', $changes)) {
                $note[] = 'Status → ' . ($statusId ? maint_statuses()[$statusId]['name'] : 'none');
            }
            if (array_key_exists('assigned_to', $changes)) {
                $u = $assignee ? DB::one('SELECT first_name, last_name FROM users WHERE id = ?', [$assignee]) : null;
                $note[] = 'Assigned → ' . ($u ? full_name($u) : 'nobody');
            }
            DB::insert('maintenance_messages', ['job_id' => $jobId, 'user_id' => auth_id(), 'body' => implode("\n", $note)]);
            audit('maintenance.update', 'maintenance', $jobId, $changes);
            flash('success', 'Job updated.');
        } else {
            flash('info', 'Nothing changed.');
        }
        redirect($self);
    }
    abort(400);
}

$tab = enum_in('tab', ['messages', 'files', 'log'], 'messages', 'get');
$assets = maint_job_assets($jobId);
$messages = DB::all(
    'SELECT m.*, u.first_name, u.last_name, u.color FROM maintenance_messages m LEFT JOIN users u ON u.id = m.user_id
      WHERE m.job_id = ? ORDER BY m.created_at, m.id',
    [$jobId]
);
$fileCount = count(files_for('maintenance', $jobId));
$log = $tab === 'log' ? DB::all(
    "SELECT l.*, u.first_name, u.last_name, u.color FROM audit_log l LEFT JOIN users u ON u.id = l.user_id
      WHERE l.entity_type = 'maintenance' AND l.entity_id = ? ORDER BY l.created_at DESC, l.id DESC LIMIT 200",
    [$jobId]
) : [];

$actions = '';
if (can('maintenance.edit')) {
    $actions .= btn('Edit', url($self . '/edit'), 'edit', 'btn-primary');
}
if (can('maintenance.delete')) {
    $actions .= ' ' . post_button(url($self), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete this maintenance job?');
}
page([
    'title'      => $job['title'],
    'title_html' => e($job['title']) . ' <span class="text-secondary fw-normal">#' . $jobId . '</span>',
    'pretitle'   => 'Maintenance job',
    'back'       => url('maintenance/jobs'),
    'menu'       => 'jobs',
    'actions'    => $actions,
]);
$me = (int) auth_id();
$closed = (bool) $job['is_closed'];
?>
<div class="row row-cards">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-status-top" style="background-color: <?= e(hex_color($job['status_color'] ?? null, '#868e96')) ?>"></div>
            <div class="card-header">
                <h3 class="card-title"><?= icon('info-circle', 'me-2') ?>Details</h3>
                <div class="card-actions"><?= maint_status_badge($job['status_name'], $job['status_color']) ?></div>
            </div>
            <div class="card-body">
                <div class="datagrid">
                    <div class="datagrid-item">
                        <div class="datagrid-title">Priority</div>
                        <div class="datagrid-content"><?= maint_priority_badge((int) $job['priority'], true) ?></div>
                    </div>
                    <div class="datagrid-item">
                        <div class="datagrid-title">Due</div>
                        <div class="datagrid-content"><?= maint_due_html($job['due_at'], $closed) ?><?= $job['due_at'] ? '<div class="small text-secondary">' . e(time_ago($job['due_at'])) . '</div>' : '' ?></div>
                    </div>
                    <div class="datagrid-item">
                        <div class="datagrid-title">Assigned to</div>
                        <div class="datagrid-content">
                            <?php if ($job['assigned_to']): $a = ['first_name' => $job['a_first'], 'last_name' => $job['a_last'], 'color' => $job['a_color']]; ?>
                                <a class="d-flex align-items-center text-reset" href="<?= e(url('people/directory/' . (int) $job['assigned_to'])) ?>"><?= avatar($a, 'xs') ?><span class="ms-2"><?= e(full_name($a)) ?></span></a>
                            <?php else: ?><span class="text-secondary">Unassigned</span><?php endif; ?>
                        </div>
                    </div>
                    <div class="datagrid-item">
                        <div class="datagrid-title">Reported by</div>
                        <div class="datagrid-content">
                            <?php if ($job['created_by'] && $job['c_first'] !== null): $c = ['first_name' => $job['c_first'], 'last_name' => $job['c_last'], 'color' => $job['c_color']]; ?>
                                <div class="d-flex align-items-center"><?= avatar($c, 'xs') ?><span class="ms-2"><?= e(full_name($c)) ?></span></div>
                            <?php else: ?><span class="text-secondary">—</span><?php endif; ?>
                        </div>
                    </div>
                    <div class="datagrid-item">
                        <div class="datagrid-title">Created</div>
                        <div class="datagrid-content"><?= e(fmt_date($job['created_at'], true)) ?></div>
                    </div>
                    <div class="datagrid-item">
                        <div class="datagrid-title">Updated</div>
                        <div class="datagrid-content"><?= e(time_ago($job['updated_at'] ?? $job['created_at'])) ?></div>
                    </div>
                    <div class="datagrid-item">
                        <div class="datagrid-title">Asset flags</div>
                        <div class="datagrid-content">
                            <?= $job['flag_assets'] ? '<span class="badge bg-yellow-lt">' . icon('flag', 'me-1') . 'Flagged</span>' : '' ?>
                            <?= $job['block_assets'] ? '<span class="badge bg-purple-lt">' . icon('lock', 'me-1') . 'Blocked</span>' : '' ?>
                            <?= !$job['flag_assets'] && !$job['block_assets'] ? '<span class="text-secondary">None</span>' : '' ?>
                        </div>
                    </div>
                </div>
            </div>
            <?php if ($job['description']): ?>
                <div class="card-body border-top"><div class="text-secondary small text-uppercase fw-bold mb-1">Description</div><?= nl2br_e($job['description']) ?></div>
            <?php endif; ?>
        </div>

        <?php if (can('maintenance.edit')): ?>
            <form method="post" action="<?= e(url($self)) ?>" class="card mt-3">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="quick">
                <div class="card-header"><h3 class="card-title"><?= icon('bolt', 'me-2') ?>Quick update</h3></div>
                <div class="card-body">
                    <?= form_select('status_id', 'Status', maint_status_options(), $job['status_id'], ['empty' => '— No status —']) ?>
                    <?= form_select('assigned_to', 'Assigned to', options_users(), $job['assigned_to'], ['empty' => '— Unassigned —']) ?>
                    <?php if ($job['assigned_to'] === null || (int) $job['assigned_to'] !== $me): ?>
                        <div class="small text-secondary">Tip: pick yourself to take this job.</div>
                    <?php endif; ?>
                </div>
                <div class="card-footer text-end"><button class="btn btn-primary" type="submit"><?= icon('check') ?> Update</button></div>
            </form>
        <?php endif; ?>

        <div class="card mt-3">
            <div class="card-header">
                <h3 class="card-title"><?= icon('box', 'me-2') ?>Assets <span class="badge bg-primary-lt ms-2"><?= count($assets) ?></span></h3>
            </div>
            <?php if (!$assets): ?>
                <div class="card-body"><?= empty_state('No assets linked', 'Edit the job to link affected assets.', 'box-off') ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($assets as $a): $ac = hex_color($a['color'], '#868e96'); ?>
                        <a href="<?= e(url('assets/items/' . (int) $a['id'])) ?>" class="list-group-item list-group-item-action d-flex align-items-center">
                            <span class="avatar avatar-sm me-2" style="background-color: <?= e($ac) ?>22; color: <?= e($ac) ?>"><?= icon($a['icon'] ?: 'box') ?></span>
                            <div class="flex-fill text-truncate">
                                <div class="fw-bold"><?= e($a['tag']) ?></div>
                                <div class="small text-secondary text-truncate"><?= e($a['type_name']) ?><?= $a['serial'] ? ' · S/N ' . e($a['serial']) : '' ?></div>
                            </div>
                            <?php if ($job['block_assets'] && !$closed): ?><span class="badge bg-purple-lt" title="Blocked"><?= icon('lock') ?></span><?php endif; ?>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <?= tabs([
                    'messages' => ['label' => 'Messages', 'url' => url_with(['tab' => 'messages']), 'icon' => 'messages', 'badge' => count($messages)],
                    'files'    => ['label' => 'Files', 'url' => url_with(['tab' => 'files']), 'icon' => 'paperclip', 'badge' => $fileCount ?: ''],
                    'log'      => ['label' => 'Log', 'url' => url_with(['tab' => 'log']), 'icon' => 'history'],
                ], $tab) ?>
            </div>
            <?php if ($tab === 'files'): ?>
                <div class="card-body"><?= files_panel('maintenance', $jobId) ?></div>
            <?php elseif ($tab === 'log'): ?>
                <div class="card-body">
                    <?php if (!$log): ?>
                        <?= empty_state('No history', 'Changes to this job will be logged here.', 'history') ?>
                    <?php else: ?>
                        <ul class="timeline">
                            <?php foreach ($log as $l):
                                $act = substr($l['action'], strlen('maintenance.'));
                                $ic = ['create' => ['plus', 'bg-green-lt'], 'update' => ['edit', 'bg-blue-lt'], 'message' => ['message', 'bg-azure-lt'], 'delete' => ['trash', 'bg-red-lt']][$act] ?? ['point', 'bg-secondary-lt'];
                                $details = json_decode((string) $l['details'], true); ?>
                                <li class="timeline-event">
                                    <div class="timeline-event-icon <?= e($ic[1]) ?>"><?= icon($ic[0]) ?></div>
                                    <div class="card timeline-event-card">
                                        <div class="card-body">
                                            <div class="text-secondary float-end small" title="<?= e(fmt_date($l['created_at'], true)) ?>"><?= e(time_ago($l['created_at'])) ?></div>
                                            <h4 class="mb-1"><?= e(ucfirst($act ?: $l['action'])) ?></h4>
                                            <div class="small text-secondary mb-1"><?= e(full_name($l) ?: 'System') ?></div>
                                            <?php if (is_array($details) && $details): ?>
                                                <div class="small">
                                                    <?php foreach ($details as $k => $v): ?>
                                                        <span class="badge bg-secondary-lt me-1 mb-1"><?= e($k) ?>: <?= e(truncate(is_array($v) ? implode(', ', array_map('strval', $v)) : (string) ($v ?? '—'), 60)) ?></span>
                                                    <?php endforeach; ?>
                                                </div>
                                            <?php endif; ?>
                                        </div>
                                    </div>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            <?php else: ?>
                <div class="card-body">
                    <?php if (!$messages): ?>
                        <?= empty_state('No messages yet', 'Post updates, findings and questions about this job.', 'messages') ?>
                    <?php else: ?>
                        <div class="chat">
                            <div class="chat-bubbles">
                                <?php foreach ($messages as $m): $isMe = (int) $m['user_id'] === $me; ?>
                                    <div class="chat-item">
                                        <div class="row align-items-end<?= $isMe ? ' justify-content-end' : '' ?>">
                                            <?php if (!$isMe): ?><div class="col-auto"><?= avatar($m, 'sm') ?></div><?php endif; ?>
                                            <div class="col col-lg-8">
                                                <div class="chat-bubble<?= $isMe ? ' chat-bubble-me' : '' ?>">
                                                    <div class="chat-bubble-title">
                                                        <div class="row">
                                                            <div class="col chat-bubble-author"><?= e(full_name($m) ?: 'Former user') ?></div>
                                                            <div class="col-auto chat-bubble-date" title="<?= e(fmt_date($m['created_at'], true)) ?>"><?= e(time_ago($m['created_at'])) ?></div>
                                                        </div>
                                                    </div>
                                                    <div class="chat-bubble-body"><p class="mb-0"><?= nl2br_e($m['body']) ?></p></div>
                                                </div>
                                            </div>
                                            <?php if ($isMe): ?><div class="col-auto"><?= avatar($m, 'sm') ?></div><?php endif; ?>
                                        </div>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </div>
                <div class="card-footer">
                    <form method="post" action="<?= e(url($self)) ?>">
                        <?= csrf_field() ?>
                        <input type="hidden" name="action" value="message">
                        <div class="input-group input-group-flat">
                            <textarea name="body" class="form-control<?= error_for('body') ? ' is-invalid' : '' ?>" rows="2" maxlength="5000" data-bs-toggle="autosize" placeholder="Write a message…" required></textarea>
                            <button class="btn btn-primary" type="submit"><?= icon('send') ?> Send</button>
                        </div>
                        <?php if (error_for('body')): ?><div class="invalid-feedback d-block"><?= e(error_for('body')) ?></div><?php endif; ?>
                    </form>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
