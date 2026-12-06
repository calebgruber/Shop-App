<?php
defined('APP_ROOT') || exit;
require_perm('admin.users');
require_once __DIR__ . '/../_lib.php';

page([
    'title'   => 'Users',
    'actions' => btn('New user', url('admin/users/new'), 'user-plus'),
]);

$q = trim(str_in('q', 100, 'get'));
$roleId = id_in('role', 'get');
$status = enum_in('status', ['', 'active', 'inactive', 'deleted'], '', 'get');
$where = [$status === 'deleted' ? 'u.deleted_at IS NOT NULL' : 'u.deleted_at IS NULL'];
$params = [];
if ($status === 'active') {
    $where[] = 'u.is_active = 1';
} elseif ($status === 'inactive') {
    $where[] = 'u.is_active = 0';
}
if ($q !== '') {
    $where[] = "(CONCAT(u.first_name, ' ', u.last_name) LIKE :q1 OR u.email LIKE :q2 OR u.job_title LIKE :q3 OR u.phone LIKE :q4)";
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q), 'q4' => DB::like($q)];
}
if ($roleId) {
    $where[] = 'u.role_id = :role';
    $params['role'] = $roleId;
}
$w = 'WHERE ' . implode(' AND ', $where);
$sort = sort_sql(['name' => 'u.first_name, u.last_name', 'email' => 'u.email', 'role' => 'r.name', 'login' => 'u.last_login_at', 'created' => 'u.created_at'], 'name');
$p = paginate(
    "SELECT COUNT(*) FROM users u $w",
    "SELECT u.*, r.name AS role_name, r.color AS role_color FROM users u LEFT JOIN roles r ON r.id = u.role_id $w {$sort[0]}",
    $params
);
$roles = admin_role_options();
$counts = DB::one('SELECT SUM(deleted_at IS NULL AND is_active = 1) AS active, SUM(deleted_at IS NULL AND is_active = 0) AS inactive, SUM(deleted_at IS NOT NULL) AS deleted, SUM(deleted_at IS NULL AND must_change_password = 1) AS pending FROM users');
?>
<div class="row row-deck row-cards mb-3">
    <div class="col-sm-6 col-lg-3"><?= stat_card('Active', (int) $counts['active'], 'user-check', '#2fb344', url('admin/users', ['status' => 'active'])) ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Inactive', (int) $counts['inactive'], 'user-off', '#f59f00', url('admin/users', ['status' => 'inactive'])) ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Awaiting password change', (int) $counts['pending'], 'key', '#4299e1') ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Deleted', (int) $counts['deleted'], 'trash', '#d63939', url('admin/users', ['status' => 'deleted'])) ?></div>
</div>
<div class="card">
    <div class="card-header">
        <form method="get" class="row g-2 w-100" data-no-loader>
            <div class="col-md">
                <div class="input-icon">
                    <span class="input-icon-addon"><?= icon('search') ?></span>
                    <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search name, email, job title…">
                </div>
            </div>
            <div class="col-md-3">
                <select name="role" class="form-select" data-submit-on-change="1" data-placeholder="All roles">
                    <option value="">All roles</option>
                    <?php foreach ($roles as $id => $r): ?>
                        <option value="<?= (int) $id ?>" data-color="<?= e(hex_color($r['color'])) ?>" <?= $roleId === (int) $id ? 'selected' : '' ?>><?= e($r['label']) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-2">
                <select name="status" class="form-select" data-submit-on-change="1">
                    <?php foreach (['' => 'All current', 'active' => 'Active', 'inactive' => 'Inactive', 'deleted' => 'Deleted'] as $k => $l): ?>
                        <option value="<?= e($k) ?>" <?= $status === $k ? 'selected' : '' ?>><?= e($l) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            <div class="col-md-auto"><button class="btn w-100" type="submit"><?= icon('filter') ?> Filter</button></div>
        </form>
    </div>
    <?php if (!$p['rows']): ?>
        <div class="card-body"><?= empty_state('No users found', $q || $roleId || $status ? 'Try different filters.' : 'Invite your team to get started.', 'users', btn('New user', url('admin/users/new'), 'user-plus')) ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr>
                    <?= sort_th('Name', 'name', $sort) ?>
                    <?= sort_th('Email', 'email', $sort) ?>
                    <?= sort_th('Role', 'role', $sort) ?>
                    <th>Status</th>
                    <?= sort_th('Last sign-in', 'login', $sort) ?>
                    <th class="w-1"></th>
                </tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $u): ?>
                    <tr>
                        <td>
                            <a href="<?= e(url('admin/users/' . $u['id'])) ?>" class="d-flex align-items-center text-reset">
                                <?= avatar($u) ?>
                                <div class="ms-2">
                                    <div class="fw-medium"><?= e(full_name($u)) ?><?= (int) $u['id'] === auth_id() ? ' <span class="badge bg-blue-lt ms-1">You</span>' : '' ?></div>
                                    <div class="small text-secondary"><?= e($u['job_title'] ?? '') ?></div>
                                </div>
                            </a>
                        </td>
                        <td class="text-secondary"><?= e($u['email']) ?></td>
                        <td><?= $u['role_name'] ? badge($u['role_name'], $u['role_color']) : '<span class="text-secondary">—</span>' ?></td>
                        <td>
                            <?php if ($u['deleted_at']): ?>
                                <?= badge('Deleted', '#d63939') ?>
                            <?php elseif ($u['is_active']): ?>
                                <span class="d-inline-flex align-items-center"><?= status_dot('#2fb344') ?><span class="ms-1">Active</span></span>
                            <?php else: ?>
                                <span class="d-inline-flex align-items-center"><?= status_dot('#868e96') ?><span class="ms-1 text-secondary">Inactive</span></span>
                            <?php endif; ?>
                            <?= $u['must_change_password'] && !$u['deleted_at'] ? '<span class="ms-1 text-azure" title="Must change password">' . icon('key') . '</span>' : '' ?>
                        </td>
                        <td class="text-secondary"><?= $u['last_login_at'] ? e(time_ago($u['last_login_at'])) : 'Never' ?></td>
                        <td><?= btn('Open', url('admin/users/' . $u['id']), '', 'btn-sm') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
