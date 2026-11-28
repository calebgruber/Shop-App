<?php
defined('APP_ROOT') || exit;
require_perm('admin.users');
require_once __DIR__ . '/../_lib.php';

$user = DB::one('SELECT u.*, r.name AS role_name, r.color AS role_color, r.permissions AS role_permissions FROM users u LEFT JOIN roles r ON r.id = u.role_id WHERE u.id = ?', [route_id()]) ?? abort(404);
$self = (int) $user['id'] === auth_id();
$here = 'admin/users/' . $user['id'];

if (is_post()) {
    $action = input('action');
    $isLast = admin_is_last_full_user($user);
    switch ($action) {
        case 'deactivate':
        case 'delete':
            if ($self) {
                flash('danger', 'You cannot ' . $action . ' your own account.');
                redirect($here);
            }
            if ($isLast) {
                flash('danger', 'This is the last active user with full access. Give someone else full access first.');
                redirect($here);
            }
            if ($action === 'delete') {
                DB::update('users', ['deleted_at' => date('Y-m-d H:i:s'), 'is_active' => 0], ['id' => $user['id']]);
                audit('user.delete', 'user', $user['id'], ['email' => $user['email']]);
                flash('success', full_name($user) . ' was deleted. They can be restored from the Deleted filter.');
                redirect('admin/users');
            }
            DB::update('users', ['is_active' => 0], ['id' => $user['id']]);
            audit('user.deactivate', 'user', $user['id']);
            flash('success', full_name($user) . ' can no longer sign in.');
            redirect($here);
        case 'activate':
            DB::update('users', ['is_active' => 1], ['id' => $user['id']]);
            audit('user.activate', 'user', $user['id']);
            flash('success', full_name($user) . ' can sign in again.');
            redirect($here);
        case 'restore':
            DB::update('users', ['deleted_at' => null, 'is_active' => 0], ['id' => $user['id']]);
            audit('user.restore', 'user', $user['id']);
            flash('success', full_name($user) . ' was restored (inactive). Activate them when ready.');
            redirect($here);
        case 'positions':
            $valid = array_map('intval', array_column(DB::all('SELECT id FROM positions'), 'id'));
            $ids = array_values(array_intersect(ids_in('positions'), $valid));
            DB::transaction(function () use ($user, $ids) {
                DB::run('DELETE FROM user_positions WHERE user_id = ?', [$user['id']]);
                foreach ($ids as $pid) {
                    DB::insert('user_positions', ['user_id' => $user['id'], 'position_id' => $pid]);
                }
            });
            audit('user.positions', 'user', $user['id'], ['positions' => $ids]);
            flash('success', 'Positions saved.');
            redirect($here, ['tab' => 'positions']);
    }
    abort(400);
}

$tab = enum_in('tab', ['profile', 'positions', 'logins', 'audit'], 'profile', 'get');
$actions = [];
if ($user['deleted_at']) {
    $actions[] = post_button(url($here), 'Restore', 'restore', 'btn-success', ['action' => 'restore'], 'Restore this user? They will be inactive until you activate them.');
} else {
    $actions[] = btn('Edit', url($here . '/edit'), 'edit', 'btn-primary');
    if (!$self) {
        $actions[] = $user['is_active']
            ? post_button(url($here), 'Deactivate', 'user-off', 'btn-outline-warning', ['action' => 'deactivate'], 'Deactivate this user? They will be signed out and unable to sign in.')
            : post_button(url($here), 'Activate', 'user-check', 'btn-outline-success', ['action' => 'activate'], null);
        $actions[] = post_button(url($here), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete this user? Their history is kept and they can be restored later.');
    }
}
page([
    'title'   => full_name($user),
    'back'    => url('admin/users'),
    'menu'    => 'users',
    'actions' => implode(' ', $actions),
]);

$positions = DB::all('SELECT p.* FROM positions p JOIN user_positions up ON up.position_id = p.id WHERE up.user_id = ? ORDER BY p.sort_order, p.name', [$user['id']]);
$loginCount = (int) DB::value('SELECT COUNT(*) FROM login_attempts WHERE email = ?', [$user['email']]);
$auditCount = (int) DB::value('SELECT COUNT(*) FROM audit_log WHERE user_id = ?', [$user['id']]);
$perms = admin_role_perms(['permissions' => $user['role_permissions']]);
?>
<div class="row row-cards">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-status-top" style="background:<?= e(hex_color($user['color'])) ?>"></div>
            <div class="card-body text-center">
                <div class="mb-3"><?= avatar($user, 'xl') ?></div>
                <h3 class="m-0"><?= e(full_name($user)) ?></h3>
                <div class="text-secondary"><?= e($user['job_title'] ?? '') ?></div>
                <div class="mt-2 d-flex flex-wrap justify-content-center gap-1">
                    <?= $user['role_name'] ? badge($user['role_name'], $user['role_color']) : badge('No role', '#868e96') ?>
                    <?= $user['deleted_at'] ? badge('Deleted', '#d63939') : ($user['is_active'] ? badge('Active', '#2fb344') : badge('Inactive', '#868e96')) ?>
                    <?= $user['must_change_password'] ? badge('Must change password', '#4299e1') : '' ?>
                    <?= $self ? badge('You', '#066fd1') : '' ?>
                </div>
            </div>
            <div class="list-group list-group-flush">
                <a class="list-group-item" data-no-loader href="mailto:<?= e($user['email']) ?>"><?= icon('mail', 'me-2') ?><?= e($user['email']) ?></a>
                <?php if ($user['phone']): ?><a class="list-group-item" data-no-loader href="tel:<?= e($user['phone']) ?>"><?= icon('phone', 'me-2') ?><?= e($user['phone']) ?></a><?php endif; ?>
                <div class="list-group-item"><?= icon('login', 'me-2') ?>Last sign-in: <?= $user['last_login_at'] ? e(fmt_date($user['last_login_at'], true)) : 'never' ?></div>
                <div class="list-group-item"><?= icon('calendar-plus', 'me-2') ?>Created <?= e(fmt_date($user['created_at'])) ?></div>
                <?php if ($user['deleted_at']): ?><div class="list-group-item text-danger"><?= icon('trash', 'me-2') ?>Deleted <?= e(fmt_date($user['deleted_at'], true)) ?></div><?php endif; ?>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <?= tabs([
                    'profile'   => ['label' => 'Profile', 'url' => url_with(['tab' => 'profile']), 'icon' => 'id'],
                    'positions' => ['label' => 'Positions', 'url' => url_with(['tab' => 'positions']), 'icon' => 'id-badge-2', 'badge' => count($positions)],
                    'logins'    => ['label' => 'Sign-ins', 'url' => url_with(['tab' => 'logins']), 'icon' => 'login', 'badge' => $loginCount],
                    'audit'     => ['label' => 'Activity', 'url' => url_with(['tab' => 'audit']), 'icon' => 'history', 'badge' => $auditCount],
                ], $tab) ?>
            </div>

            <?php if ($tab === 'profile'): ?>
                <div class="card-body">
                    <div class="datagrid">
                        <div class="datagrid-item"><div class="datagrid-title">First name</div><div class="datagrid-content"><?= e($user['first_name']) ?></div></div>
                        <div class="datagrid-item"><div class="datagrid-title">Last name</div><div class="datagrid-content"><?= e($user['last_name']) ?: '—' ?></div></div>
                        <div class="datagrid-item"><div class="datagrid-title">Email</div><div class="datagrid-content"><?= e($user['email']) ?></div></div>
                        <div class="datagrid-item"><div class="datagrid-title">Phone</div><div class="datagrid-content"><?= e($user['phone'] ?? '') ?: '—' ?></div></div>
                        <div class="datagrid-item"><div class="datagrid-title">Job title</div><div class="datagrid-content"><?= e($user['job_title'] ?? '') ?: '—' ?></div></div>
                        <div class="datagrid-item"><div class="datagrid-title">Colour</div><div class="datagrid-content"><span class="avatar avatar-xs rounded me-1" style="background:<?= e(hex_color($user['color'])) ?>"></span><?= e(hex_color($user['color'])) ?></div></div>
                        <div class="datagrid-item"><div class="datagrid-title">Theme</div><div class="datagrid-content"><?= e(ucfirst($user['theme'])) ?></div></div>
                        <div class="datagrid-item"><div class="datagrid-title">Emergency contact</div><div class="datagrid-content"><?= e($user['emergency_contact'] ?? '') ?: '—' ?></div></div>
                    </div>
                    <?php if ($user['bio']): ?><div class="mt-3 text-secondary"><?= nl2br_e($user['bio']) ?></div><?php endif; ?>
                    <h4 class="mt-4">Permissions from role <?= $user['role_name'] ? badge($user['role_name'], $user['role_color']) : '' ?></h4>
                    <?php if (in_array('*', $perms, true)): ?>
                        <div class="alert alert-warning mb-0"><?= icon('crown', 'me-2') ?>Full access: this user can do everything.</div>
                    <?php elseif (!$perms): ?>
                        <p class="text-secondary mb-0">No permissions.</p>
                    <?php else: ?>
                        <div class="d-flex flex-wrap gap-1"><?php foreach ($perms as $perm): ?><span class="badge bg-secondary-lt"><?= e($perm) ?></span><?php endforeach; ?></div>
                    <?php endif; ?>
                </div>

            <?php elseif ($tab === 'positions'): ?>
                <div class="card-body">
                    <?php $allPositions = options_lookup('positions'); ?>
                    <?php if (!$allPositions): ?>
                        <?= empty_state('No positions defined', 'Positions are managed in People › Positions.', 'id-badge-2') ?>
                    <?php else: ?>
                        <form method="post">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="positions">
                            <?= form_select('positions', 'Positions held', $allPositions, array_column($positions, 'id'), ['multiple' => true, 'placeholder' => 'Choose positions…', 'hint' => 'Positions describe what someone is qualified to do on a show.']) ?>
                            <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save positions</button>
                        </form>
                    <?php endif; ?>
                </div>

            <?php elseif ($tab === 'logins'): ?>
                <?php $logins = DB::all('SELECT * FROM login_attempts WHERE email = ? ORDER BY id DESC LIMIT 50', [$user['email']]); ?>
                <?php if (!$logins): ?>
                    <div class="card-body"><?= empty_state('No sign-in attempts', 'Sign-in attempts for ' . $user['email'] . ' appear here.', 'login') ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><th>When</th><th>Result</th><th>IP address</th></tr></thead>
                            <tbody>
                            <?php foreach ($logins as $l): ?>
                                <tr>
                                    <td><?= e(fmt_date($l['created_at'], true)) ?> <span class="text-secondary small">(<?= e(time_ago($l['created_at'])) ?>)</span></td>
                                    <td><?= $l['success'] ? badge('Success', '#2fb344') : badge('Failed', '#d63939') ?></td>
                                    <td class="text-secondary font-monospace"><?= e($l['ip']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if ($loginCount > 50): ?><div class="card-footer text-secondary small">Showing the latest 50 of <?= $loginCount ?>.</div><?php endif; ?>
                <?php endif; ?>

            <?php else: ?>
                <?php $events = DB::all('SELECT * FROM audit_log WHERE user_id = ? ORDER BY id DESC LIMIT 50', [$user['id']]); ?>
                <?php if (!$events): ?>
                    <div class="card-body"><?= empty_state('No activity', 'Changes made by this user appear here.', 'history') ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><th>When</th><th>Action</th><th>Item</th><th>IP</th></tr></thead>
                            <tbody>
                            <?php foreach ($events as $a): $link = admin_entity_url($a['entity_type'], $a['entity_id'] ? (int) $a['entity_id'] : null); ?>
                                <tr>
                                    <td class="text-nowrap"><?= e(fmt_date($a['created_at'], true)) ?></td>
                                    <td><?= badge($a['action'], admin_action_color($a['action'])) ?></td>
                                    <td><?php if ($a['entity_type']): ?><?= $link ? '<a href="' . e($link) . '">' : '' ?><?= e($a['entity_type']) ?><?= $a['entity_id'] ? ' #' . (int) $a['entity_id'] : '' ?><?= $link ? '</a>' : '' ?><?php endif; ?></td>
                                    <td class="text-secondary font-monospace small"><?= e($a['ip']) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                    <?php if (can('admin.audit')): ?><div class="card-footer"><a href="<?= e(url('admin/audit', ['user' => $user['id']])) ?>">Open in the audit log <?= icon('arrow-right') ?></a></div><?php endif; ?>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
