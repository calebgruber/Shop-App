<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$group = DB::one('SELECT * FROM asset_groups WHERE id = ?', [route_id()]) ?? abort(404);
$gid = (int) $group['id'];
$self = 'assets/groups/' . $gid;

if (is_post()) {
    switch ((string) input('action')) {
        case 'product_save':
            require_perm('assets.edit');
            $productId = id_in('asset_type_id');
            $quantity = int_in('quantity');
            if (!$productId || !DB::value('SELECT 1 FROM asset_types WHERE id = ?', [$productId])
                || $quantity === null || $quantity < 1 || $quantity > 1000000) {
                flash('danger', 'Choose a product and a quantity between 1 and 1,000,000.');
                redirect($self);
            }
            DB::run('INSERT INTO asset_group_products (group_id, asset_type_id, quantity) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)', [$gid, $productId, $quantity]);
            audit('asset_group.product_save', 'asset_group', $gid, ['asset_type_id' => $productId, 'quantity' => $quantity]);
            flash('success', 'Package product saved.');
            redirect($self);
        case 'product_remove':
            require_perm('assets.edit');
            $productId = id_in('asset_type_id') ?? 0;
            DB::delete('asset_group_products', ['group_id' => $gid, 'asset_type_id' => $productId]);
            audit('asset_group.product_remove', 'asset_group', $gid, ['asset_type_id' => $productId]);
            flash('success', 'Package product removed.');
            redirect($self);
        case 'add':
            require_perm('assets.edit');
            $ids = ids_in('asset_ids');
            $valid = $ids ? array_map('intval', array_column(DB::all('SELECT id FROM assets WHERE deleted_at IS NULL AND id IN (' . implode(',', $ids) . ')'), 'id')) : [];
            $added = 0;
            foreach ($valid as $aid) {
                $added += DB::run('INSERT IGNORE INTO asset_group_items (group_id, asset_id) VALUES (?, ?)', [$gid, $aid])->rowCount();
            }
            if ($added) {
                audit('asset_group.add_assets', 'asset_group', $gid, ['assets' => $valid]);
            }
            flash($added ? 'success' : 'warning', $added ? $added . ' asset' . ($added === 1 ? '' : 's') . ' added.' : 'No new assets were added.');
            redirect($self);
        case 'remove':
            require_perm('assets.edit');
            $aid = id_in('asset_id') ?? 0;
            if (DB::delete('asset_group_items', ['group_id' => $gid, 'asset_id' => $aid])) {
                audit('asset_group.remove_asset', 'asset_group', $gid, ['asset' => $aid]);
                flash('success', 'Asset removed from the group.');
            }
            redirect($self);
        case 'delete':
            require_perm('assets.delete');
            DB::delete('asset_groups', ['id' => $gid]);
            audit('asset_group.delete', 'asset_group', $gid, ['name' => $group['name']]);
            flash('success', 'Group deleted. The assets themselves were not changed.');
            redirect('assets/groups');
    }
    redirect($self);
}

$actions = '';
if (can('assets.edit')) {
    $actions .= btn('Edit', url($self . '/edit'), 'edit', 'btn-outline-primary');
}
if (can('assets.delete')) {
    $actions .= post_button(url($self), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete this group? The assets in it are not affected.');
}
page([
    'title'    => $group['name'],
    'pretitle' => 'Package',
    'back'     => url('assets/groups'),
    'menu'     => 'groups',
    'actions'  => '<div class="btn-list">' . $actions . '</div>',
]);

$assets = DB::all(
    'SELECT a.id, a.tag, a.serial, a.quantity, a.archived, a.deleted_at, t.id AS type_id, t.name AS type_name, c.name AS cat, c.color, c.icon, l.name AS location, '
        . asset_rate_sql() . ', ' . assets_flag_sql('a.id') . ' AS flag_level, ' . assets_out_now_sql('a.id') . ' AS out_now
       FROM asset_group_items gi JOIN assets a ON a.id = gi.asset_id JOIN asset_types t ON t.id = a.asset_type_id
  LEFT JOIN asset_categories c ON c.id = t.category_id LEFT JOIN locations l ON l.id = a.storage_location_id
      WHERE gi.group_id = ? AND a.deleted_at IS NULL ORDER BY c.sort_order, t.name, a.tag',
    [$gid]
);
$value = array_sum(array_map(fn ($a) => (float) $a['eff_value'] * (int) $a['quantity'], $assets));
$mass = array_sum(array_map(fn ($a) => (float) $a['eff_mass_kg'] * (int) $a['quantity'], $assets));
$out = count(array_filter($assets, fn ($a) => $a['out_now']));
$c = hex_color($group['color'], '#2fb344');
$canEdit = can('assets.edit');
$products = DB::all('SELECT t.id, t.name, t.tracking_mode, p.quantity FROM asset_group_products p JOIN asset_types t ON t.id = p.asset_type_id WHERE p.group_id = ? ORDER BY t.name', [$gid]);
?>
<div class="card mb-3">
    <div class="card-header"><h3 class="card-title">Package product contents</h3></div>
    <div class="card-body">
        <p class="text-secondary">Reusable product quantities, separate from the tagged stock below. Packages describe contents; stock and show allocations remain independently managed.</p>
        <?php if ($canEdit): ?>
            <form method="post" class="row g-2 align-items-end">
                <?= csrf_field() ?><input type="hidden" name="action" value="product_save">
                <div class="col-md-7"><?= form_select('asset_type_id', 'Product / model', assets_type_options(), null, ['required' => true, 'empty' => '— Choose product —']) ?></div>
                <div class="col-md-3"><?= form_input('quantity', 'Quantity', '1', ['type' => 'number', 'min' => 1, 'max' => 1000000, 'required' => true]) ?></div>
                <div class="col-md-2 mb-3"><button class="btn btn-primary" type="submit">Add / update</button></div>
            </form>
        <?php endif; ?>
        <?php if (!$products): ?><p class="text-secondary">No product contents yet.</p><?php endif; ?>
        <?php foreach ($products as $product): ?>
            <div class="d-flex align-items-center gap-2 border-bottom py-2">
                <a href="<?= e(url('assets/types/' . $product['id'], ['tab' => 'components'])) ?>"><?= e($product['name']) ?></a>
                <span class="badge bg-secondary-lt">× <?= (int) $product['quantity'] ?></span>
                <?php if ($canEdit): ?><span class="ms-auto"><?= post_button(url($self), 'Remove', 'x', 'btn-sm btn-ghost-danger', ['action' => 'product_remove', 'asset_type_id' => $product['id']], 'Remove product?') ?></span><?php endif; ?>
            </div>
        <?php endforeach; ?>
    </div>
</div>
<div class="row row-deck row-cards mb-3">
    <div class="col-sm-6 col-lg-3"><?= stat_card('Units in tagged stock', array_sum(array_column($assets, 'quantity')), 'box', $c) ?></div>
    <?php if (values_enabled()): ?><div class="col-sm-6 col-lg-3"><?= stat_card('Total value', money($value), 'cash', '#2fb344') ?></div><?php endif; ?>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Total mass', rtrim(rtrim(number_format($mass, 1), '0'), '.') . ' kg', 'weight', '#4299e1') ?></div>
    <div class="col-sm-6 col-lg-3"><?= stat_card('Out now', $out, 'truck-delivery', '#f76707') ?></div>
</div>

<div class="card">
    <div class="card-status-top" style="background: <?= e($c) ?>"></div>
    <div class="card-header">
        <div>
            <h3 class="card-title"><?= icon('stack-2', 'me-2') ?>Tagged stock in this package</h3>
            <?php if ($group['description']): ?><div class="card-subtitle"><?= e($group['description']) ?></div><?php endif; ?>
        </div>
    </div>
    <?php if ($canEdit): ?>
        <div class="card-body border-bottom">
            <form method="post" class="row g-2 align-items-end">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="add">
                <div class="col"><?= form_select('asset_ids', 'Add assets', [], [], ['multiple' => true, 'remote' => assets_remote_url(), 'placeholder' => 'Search by tag, serial or type…', 'wrap_class' => 'mb-0']) ?></div>
                <div class="col-auto"><button type="submit" class="btn btn-primary"><?= icon('plus') ?> Add</button></div>
            </form>
        </div>
    <?php endif; ?>
    <?php if (!$assets): ?>
        <div class="card-body"><?= empty_state('No tagged stock in this package', 'Search above to add stock, or use bulk actions on the stock list.', 'stack-2') ?></div>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr><th>Tag</th><th>Type</th><th>Location</th><th>Status</th><?php if (values_enabled()): ?><th class="text-end">Value</th><?php endif; ?><th class="w-1"></th></tr></thead>
                <tbody>
                <?php foreach ($assets as $a): ?>
                    <tr class="<?= $a['archived'] ? 'opacity-75' : '' ?>">
                        <td><a href="<?= e(url('assets/items/' . (int) $a['id'])) ?>" class="d-flex align-items-center text-reset">
                            <span class="me-2"><?= assets_cat_avatar($a['icon'], $a['color']) ?></span><span class="fw-bold"><?= e($a['tag']) ?></span></a></td>
                        <td><a href="<?= e(url('assets/types/' . (int) $a['type_id'])) ?>" class="text-reset"><?= e($a['type_name']) ?></a>
                            <div class="small"><?= assets_cat_badge($a['cat'], $a['color'], $a['icon']) ?></div></td>
                        <td class="text-secondary"><?= e($a['location'] ?? '—') ?></td>
                        <td><?= assets_status_badges($a) ?></td>
                        <?php if (values_enabled()): ?><td class="text-end"><?= e(money($a['eff_value'])) ?></td><?php endif; ?>
                        <td><?= $canEdit ? post_button(url($self), '', 'x', 'btn-sm btn-ghost-danger btn-icon', ['action' => 'remove', 'asset_id' => $a['id']], 'Remove ' . $a['tag'] . ' from this group?') : '' ?></td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>
