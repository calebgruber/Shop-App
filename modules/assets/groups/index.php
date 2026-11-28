<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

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
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr>
                    <?= sort_th('Package', 'name', $sort) ?>
                    <?= sort_th('Assets', 'assets', $sort, 'text-end') ?>
                    <?php if (values_enabled()): ?><?= sort_th('Total value', 'value', $sort, 'text-end') ?><?php endif; ?>
                    <th>Created by</th>
                    <th class="w-1"></th>
                </tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $g): $c = hex_color($g['color'], '#2fb344'); ?>
                    <tr>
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
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
