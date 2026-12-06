<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

if (is_post()) {
    if (!is_admin()) {
        abort(403, 'Only administrators can bulk delete packages.');
    }
    $ids = ids_in('ids');
    if (!$ids || enum_in('bulk_action', ['delete'], '') !== 'delete') {
        flash('warning', 'Select some packages and an action first.');
        back('assets/groups');
    }
    $deleted = 0;
    foreach (DB::all('SELECT id, name FROM asset_groups WHERE id IN (' . implode(',', $ids) . ')') as $g) {
        if (DB::delete('asset_groups', ['id' => (int) $g['id']])) {
            audit('asset_group.delete', 'asset_group', (int) $g['id'], ['name' => $g['name']]);
            $deleted++;
        }
    }
    $skipped = count($ids) - $deleted;
    flash($skipped ? 'warning' : 'success', $deleted . ' package' . ($deleted === 1 ? '' : 's') . ' deleted'
        . ($skipped ? ', ' . $skipped . ' skipped (no longer exist).' : '.') . ' The stock itself was not changed.');
    back('assets/groups');
}

$isAdmin = is_admin();
page([
    'title'   => 'Packages',
    'actions' => can('assets.create') ? btn('New package', url('assets/groups/new'), 'plus') : '',
]);

$q = trim((string) query('q', ''));
$where = '';
$params = [];
if ($q !== '') {
    $where = 'WHERE (g.name LIKE :q1 OR g.description LIKE :q2)';
    $params = ['q1' => DB::like($q), 'q2' => DB::like($q)];
}
$sort = sort_sql(['name' => 'g.name', 'assets' => 'n'] + (values_enabled() ? ['value' => 'total_value'] : []), 'name');
$p = paginate(
    "SELECT COUNT(*) FROM asset_groups g $where",
    "SELECT g.*, u.first_name, u.last_name, u.color AS ucolor,
            (SELECT COALESCE(SUM(a.quantity), 0) FROM asset_group_items gi JOIN assets a ON a.id = gi.asset_id WHERE gi.group_id = g.id AND a.deleted_at IS NULL) AS n,
            (SELECT COUNT(*) FROM asset_group_products gp WHERE gp.group_id = g.id) AS product_count,
            (SELECT COALESCE(SUM(COALESCE(a.value, t.value) * a.quantity), 0) FROM asset_group_items gi JOIN assets a ON a.id = gi.asset_id JOIN asset_types t ON t.id = a.asset_type_id
              WHERE gi.group_id = g.id AND a.deleted_at IS NULL) AS total_value
       FROM asset_groups g LEFT JOIN users u ON u.id = g.created_by $where {$sort[0]}, g.name",
    $params
);
?>
<div class="card">
    <div class="card-header">
        <form method="get" class="w-100" data-no-loader>
            <div class="input-icon">
                <span class="input-icon-addon"><?= icon('search') ?></span>
                <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search packages…">
            </div>
        </form>
    </div>
    <?php if (!$p['rows']): ?>
        <div class="card-body"><?= empty_state($q !== '' ? 'No packages match' : 'No packages yet', 'Packages collect product quantities and tagged stock, e.g. a rig or touring kit.', 'stack-2', can('assets.create') ? btn('New package', url('assets/groups/new'), 'plus') : '') ?></div>
    <?php else: ?>
        <?php if ($isAdmin): ?>
        <form method="post" id="bulk-form" data-confirm="Permanently delete the selected packages? Their stock and products are not changed.">
            <?= csrf_field() ?>
            <input type="hidden" name="bulk_action" value="delete">
            <div class="card-header gap-2 flex-wrap">
                <span class="text-secondary"><?= icon('checkbox', 'me-1') ?>With selected:</span>
                <button type="submit" class="btn btn-sm btn-danger"><?= icon('trash') ?> Delete selected</button>
                <span class="ms-auto text-secondary small"><?= (int) $p['total'] ?> package<?= $p['total'] === 1 ? '' : 's' ?></span>
            </div>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr>
                    <?php if ($isAdmin): ?><th class="w-1"><input class="form-check-input m-0 align-middle" type="checkbox" data-check-all aria-label="Select all"></th><?php endif; ?>
                    <?= sort_th('Package', 'name', $sort) ?>
                    <?= sort_th('Assets', 'assets', $sort, 'text-end') ?>
                    <?php if (values_enabled()): ?><?= sort_th('Total value', 'value', $sort, 'text-end') ?><?php endif; ?>
                    <th>Created by</th>
                    <th class="w-1"></th>
                </tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $g): $c = hex_color($g['color'], '#2fb344'); ?>
                    <tr>
                        <?php if ($isAdmin): ?><td><input class="form-check-input m-0 align-middle" type="checkbox" name="ids[]" value="<?= (int) $g['id'] ?>" aria-label="Select <?= e($g['name']) ?>"></td><?php endif; ?>
                        <td><a href="<?= e(url('assets/groups/' . (int) $g['id'])) ?>" class="d-flex align-items-center text-reset">
                            <span class="avatar avatar-sm me-2" style="background-color: <?= e($c) ?>22; color: <?= e($c) ?>"><?= icon('stack-2') ?></span>
                            <span><span class="fw-bold"><?= e($g['name']) ?></span><?php if ($g['description']): ?><span class="d-block small text-secondary"><?= e(truncate($g['description'], 80)) ?></span><?php endif; ?></span></a></td>
                        <td class="text-end"><span class="badge bg-green-lt"><?= (int) $g['n'] ?> units</span><div class="small text-secondary"><?= (int) $g['product_count'] ?> products</div></td>
                        <?php if (values_enabled()): ?><td class="text-end"><?= e(money($g['total_value'])) ?></td><?php endif; ?>
                        <td><?php if ($g['created_by']): ?><?= avatar(['first_name' => $g['first_name'], 'last_name' => $g['last_name'], 'color' => $g['ucolor']], 'xs') ?> <span class="text-secondary ms-1"><?= e(full_name($g)) ?></span><?php else: ?><span class="text-secondary">—</span><?php endif; ?></td>
                        <td><?= btn('Open', url('assets/groups/' . (int) $g['id']), '', 'btn-sm') ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($isAdmin): ?></form><?php endif; ?>
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
<?php if ($isAdmin): ?>
<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('change', function (e) {
    if (!e.target.matches('[data-check-all]')) { return; }
    document.querySelectorAll('#bulk-form input[name="ids[]"]').forEach(function (c) { c.checked = e.target.checked; });
});
</script>
<?php endif; ?>
