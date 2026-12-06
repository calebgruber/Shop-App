<?php
defined('APP_ROOT') || exit;
require_perm('admin.roles');
require_once __DIR__ . '/../_lib.php';

page([
    'title'    => 'Roles',
    'subtitle' => 'Drag rows to change the order roles appear in pickers.',
    'actions'  => btn('New role', url('admin/roles/new'), 'plus'),
]);

$roles = DB::all(
    'SELECT r.*, (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id AND u.deleted_at IS NULL) AS user_count,
            (SELECT COUNT(*) FROM users u WHERE u.role_id = r.id AND u.deleted_at IS NULL AND u.is_active = 1) AS active_count
       FROM roles r ORDER BY r.sort_order, r.name'
);
$total = 0;
foreach (require APP_ROOT . '/app/config/permissions.php' as $items) {
    $total += count($items);
}
?>
<div class="card">
    <div class="table-responsive">
        <table class="table table-vcenter card-table">
            <thead>
            <tr><th class="w-1"></th><th>Role</th><th>Permissions</th><th class="text-end">Users</th><th class="w-1"></th></tr>
            </thead>
            <tbody data-sortable data-sort-url="<?= e(url('sort')) ?>" data-sort-table="roles">
            <?php foreach ($roles as $r): $perms = admin_role_perms($r); $full = in_array('*', $perms, true); ?>
                <tr data-id="<?= (int) $r['id'] ?>">
                    <td><span class="sortable-handle cursor-move text-secondary" title="Drag to reorder"><?= icon('grip-vertical') ?></span></td>
                    <td>
                        <div class="d-flex align-items-center">
                            <span class="avatar avatar-sm me-2" style="background:<?= e(hex_color($r['color'])) ?>;color:<?= e(contrast_color($r['color'])) ?>"><?= icon($full ? 'crown' : 'shield-lock') ?></span>
                            <div>
                                <a href="<?= e(url('admin/roles/' . $r['id'] . '/edit')) ?>" class="fw-bold text-reset"><?= e($r['name']) ?></a>
                                <?= $r['is_system'] ? badge('System', '#868e96') : '' ?>
                                <div class="text-secondary small"><?= e($r['description'] ?? '') ?></div>
                            </div>
                        </div>
                    </td>
                    <td>
                        <?php if ($full): ?>
                            <?= badge('Full access', '#f59f00') ?>
                        <?php else: $pct = $total ? (int) round(count($perms) / $total * 100) : 0; ?>
                            <div class="d-flex align-items-center gap-2" style="min-width:10rem">
                                <div class="progress progress-sm flex-fill"><div class="progress-bar" style="width:<?= $pct ?>%;background:<?= e(hex_color($r['color'])) ?>"></div></div>
                                <span class="text-secondary small text-nowrap"><?= count($perms) ?> / <?= $total ?></span>
                            </div>
                        <?php endif; ?>
                    </td>
                    <td class="text-end">
                        <a href="<?= e(url('admin/users', ['role' => $r['id']])) ?>" class="text-reset"><?= (int) $r['user_count'] ?></a>
                        <?php if ($r['user_count'] != $r['active_count']): ?><div class="small text-secondary"><?= (int) $r['active_count'] ?> active</div><?php endif; ?>
                    </td>
                    <td class="text-nowrap"><?= btn('Edit', url('admin/roles/' . $r['id'] . '/edit'), 'edit', 'btn-sm') ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
</div>
