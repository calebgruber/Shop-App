<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

if (is_post()) {
    $ids = ids_in('ids');
    $action = enum_in('bulk_action', ['archive', 'unarchive', 'group', 'delete'], '');
    if ($action === 'delete' && !is_admin()) {
        abort(403, 'Only administrators can bulk delete stock.');
    }
    if (!$ids || !$action) {
        flash('warning', 'Select some assets and an action first.');
        back('assets/items');
    }
    $ids = array_map('intval', array_column(DB::all('SELECT id FROM assets WHERE deleted_at IS NULL AND id IN (' . implode(',', $ids) . ')'), 'id'));
    if ($action === 'group') {
        require_perm('assets.edit');
        $group = DB::one('SELECT * FROM asset_groups WHERE id = ?', [id_in('group_id') ?? 0]);
        if (!$group) {
            flash('danger', 'Choose a package to add the stock to.');
            back('assets/items');
        }
        $added = 0;
        foreach ($ids as $aid) {
            $added += DB::run('INSERT IGNORE INTO asset_group_items (group_id, asset_id) VALUES (?, ?)', [(int) $group['id'], $aid])->rowCount();
        }
        audit('asset_group.add_assets', 'asset_group', (int) $group['id'], ['assets' => $ids]);
        flash('success', $added . ' asset' . ($added === 1 ? '' : 's') . ' added to ' . $group['name'] . '.');
    } elseif ($action === 'delete') {
        $selected = count(ids_in('ids'));
        $deleted = 0;
        foreach ($ids as $aid) {
            $deleted += assets_change_stock_state($aid, 'delete') ? 1 : 0;
        }
        $skipped = $selected - $deleted;
        flash($skipped ? 'warning' : 'success', $deleted . ' stock record' . ($deleted === 1 ? '' : 's') . ' deleted'
            . ($skipped ? ', ' . $skipped . ' skipped (already deleted, or still prepared / picked on a show).' : '.'));
    } else {
        require_perm('assets.delete');
        $changed = 0;
        foreach ($ids as $aid) {
            $changed += assets_change_stock_state($aid, $action) ? 1 : 0;
        }
        flash($changed === count($ids) ? 'success' : 'warning', $changed . ' stock record(s) ' . $action . 'd. Prepared / picked stock must be returned before archiving.');
    }
    back('assets/items');
}

page([
    'title'   => 'Stock',
    'actions' => btn('30-day availability', url('assets/availability'), 'calendar', 'btn-outline-primary') . (can('assets.create') ? btn('Add stock', url('assets/items/new'), 'plus') : ''),
]);

$q = trim((string) query('q', ''));
$cat = (int) query('category', 0);
$typeId = (int) query('type', 0);
$loc = (int) query('location', 0);
$state = enum_in('state', ['active', 'archived', 'all'], 'active', 'get');
$where = ['a.deleted_at IS NULL'];
$params = [];
if ($state !== 'all') {
    $where[] = 'a.archived = ' . ($state === 'archived' ? 1 : 0);
}
if ($q !== '') {
    $where[] = '(a.tag LIKE :q1 OR a.serial LIKE :q2 OR t.name LIKE :q3 OR EXISTS (SELECT 1 FROM asset_barcodes b WHERE b.asset_id = a.id AND b.value LIKE :q4))';
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q), 'q4' => DB::like($q)];
}
if ($cat > 0) {
    $where[] = 't.category_id IN (' . implode(',', assets_category_descendants($cat)) . ')';
}
if ($typeId > 0) {
    $where[] = 'a.asset_type_id = :type';
    $params['type'] = $typeId;
}
if ($loc > 0) {
    $where[] = 'a.storage_location_id = :loc';
    $params['loc'] = $loc;
}
$w = 'WHERE ' . implode(' AND ', $where);
$from = 'FROM assets a JOIN asset_types t ON t.id = a.asset_type_id LEFT JOIN asset_categories c ON c.id = t.category_id LEFT JOIN locations l ON l.id = a.storage_location_id';
$sort = sort_sql([
    'tag' => 'a.tag', 'type' => 't.name', 'category' => 'c.sort_order', 'location' => 'l.name',
    'created' => 'a.created_at',
] + (values_enabled() ? ['day_rate' => 'eff_day_rate', 'value' => 'eff_value'] : []), 'tag');
$p = paginate(
    "SELECT COUNT(*) $from $w",
    'SELECT a.id, a.tag, a.serial, a.quantity, a.archived, a.created_at, t.tracking_mode, t.id AS type_id, t.name AS type_name, c.name AS cat, c.color, c.icon, l.name AS location, '
        . asset_rate_sql() . ', ' . assets_flag_sql('a.id') . ' AS flag_level, ' . assets_out_now_sql('a.id') . " AS out_now
       $from $w {$sort[0]}, a.tag",
    $params
);
$isAdmin = is_admin();
$canBulk = can('assets.edit') || can('assets.delete') || $isAdmin;
$groups = assets_group_options();
$filters = $q !== '' || $cat || $typeId || $loc || $state !== 'active';
?>
<div class="card mb-3">
    <div class="card-body">
        <form method="get" class="row g-2 align-items-center" data-no-loader>
            <div class="col-12 col-xl-4">
                <div class="input-icon">
                    <span class="input-icon-addon"><?= icon('search') ?></span>
                    <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search tag, serial, product or barcode…">
                </div>
            </div>
            <div class="col-sm-6 col-xl"><?= form_select('category', '', ['' => 'All categories (with children)'] + assets_category_options(), $cat ?: '', ['autosubmit' => true, 'wrap_class' => 'mb-0']) ?></div>
            <div class="col-sm-6 col-xl"><?= form_select('type', '', ['' => 'All products'] + assets_type_options(), $typeId ?: '', ['autosubmit' => true, 'wrap_class' => 'mb-0']) ?></div>
            <div class="col-sm-6 col-xl"><?= form_select('location', '', ['' => 'All locations'] + assets_location_options(), $loc ?: '', ['autosubmit' => true, 'wrap_class' => 'mb-0']) ?></div>
            <div class="col-sm-6 col-xl-auto"><?= form_select('state', '', ['active' => 'Active', 'archived' => 'Archived', 'all' => 'All'], $state, ['autosubmit' => true, 'wrap_class' => 'mb-0']) ?></div>
            <div class="col-auto"><button class="btn" type="submit"><?= icon('filter') ?> Filter</button></div>
            <?php if ($filters): ?><div class="col-auto"><a class="btn btn-link" href="<?= e(url('assets/items')) ?>">Reset</a></div><?php endif; ?>
        </form>
    </div>
</div>

<div class="card">
    <?php if (!$p['rows']): ?>
        <div class="card-body"><?= empty_state('No stock found', $filters ? 'Try a different search or filter.' : 'Add individual units or bulk quantity using the product’s tracking mode.', 'box', can('assets.create') ? btn('Add stock', url('assets/items/new'), 'plus') : '') ?></div>
    <?php else: ?>
        <form method="post" id="bulk-form">
            <?= csrf_field() ?>
            <?php if ($canBulk): ?>
                <div class="card-header gap-2 flex-wrap">
                    <span class="text-secondary"><?= icon('checkbox', 'me-1') ?>With selected:</span>
                    <div style="min-width: 12rem">
                        <select name="bulk_action" class="form-select form-select-sm" data-no-ts aria-label="Bulk action">
                            <option value="">Choose action…</option>
                            <?php if (can('assets.edit') && $groups): ?><option value="group">Add to package</option><?php endif; ?>
                            <?php if (can('assets.delete')): ?><option value="archive">Archive</option><option value="unarchive">Unarchive</option><?php endif; ?>
                            <?php if ($isAdmin): ?><option value="delete">Delete (admin)</option><?php endif; ?>
                        </select>
                    </div>
                    <?php if (can('assets.edit') && $groups): ?>
                        <div style="min-width: 14rem"><?= form_select('group_id', '', $groups, null, ['empty' => 'Package…', 'wrap_class' => 'mb-0']) ?></div>
                    <?php endif; ?>
                    <button type="submit" class="btn btn-sm btn-primary"><?= icon('player-play') ?> Apply</button>
                    <span class="ms-auto text-secondary small"><?= (int) $p['total'] ?> asset<?= $p['total'] === 1 ? '' : 's' ?></span>
                </div>
            <?php endif; ?>
            <div class="table-responsive">
                <table class="table table-vcenter card-table table-hover">
                    <thead><tr>
                        <?php if ($canBulk): ?><th class="w-1"><input class="form-check-input m-0 align-middle" type="checkbox" data-check-all aria-label="Select all"></th><?php endif; ?>
                        <?= sort_th('Tag', 'tag', $sort) ?>
                        <?= sort_th('Product / model', 'type', $sort) ?>
                        <?= sort_th('Category', 'category', $sort) ?>
                        <?= sort_th('Location', 'location', $sort) ?>
                        <th>Status</th>
                        <?php if (values_enabled()): ?>
                        <?= sort_th('Day rate', 'day_rate', $sort, 'text-end') ?>
                        <?= sort_th('Value', 'value', $sort, 'text-end') ?>
                        <?php endif; ?>
                        <th class="w-1"></th>
                    </tr></thead>
                    <tbody>
                    <?php foreach ($p['rows'] as $a): ?>
                        <tr class="<?= $a['archived'] ? 'opacity-75' : '' ?>">
                            <?php if ($canBulk): ?><td><input class="form-check-input m-0 align-middle" type="checkbox" name="ids[]" value="<?= (int) $a['id'] ?>" aria-label="Select <?= e($a['tag']) ?>"></td><?php endif; ?>
                            <td><a href="<?= e(url('assets/items/' . (int) $a['id'])) ?>" class="d-flex align-items-center text-reset">
                                <span class="me-2"><?= assets_cat_avatar($a['icon'], $a['color']) ?></span>
                                <span><span class="fw-bold"><?= e($a['tag']) ?></span><?php if ($a['serial']): ?><span class="d-block small text-secondary">S/N <?= e($a['serial']) ?></span><?php endif; ?></span></a></td>
                            <td><a href="<?= e(url('assets/types/' . (int) $a['type_id'])) ?>" class="text-reset"><?= e($a['type_name']) ?></a><div class="small text-secondary"><?= e($a['tracking_mode']) ?> · <?= (int) $a['quantity'] ?> units</div></td>
                            <td><?= assets_cat_badge($a['cat'], $a['color'], $a['icon']) ?></td>
                            <td class="text-secondary"><?= e($a['location'] ?? '—') ?></td>
                            <td><?= assets_status_badges($a) ?></td>
                            <?php if (values_enabled()): ?>
                            <td class="text-end"><?= e(money($a['eff_day_rate'])) ?></td>
                            <td class="text-end"><?= e(money($a['eff_value'])) ?></td>
                            <?php endif; ?>
                            <td><?= btn('Open', url('assets/items/' . (int) $a['id']), '', 'btn-sm') ?></td>
                        </tr>
                    <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </form>
        <?= pagination($p) ?>
    <?php endif; ?>
</div>
<?php if ($canBulk): ?>
<script nonce="<?= e(csp_nonce()) ?>">
document.addEventListener('change', function (e) {
    if (!e.target.matches('[data-check-all]')) { return; }
    document.querySelectorAll('#bulk-form input[name="ids[]"]').forEach(function (c) { c.checked = e.target.checked; });
});
<?php if ($isAdmin): ?>
(function () {
    var form = document.getElementById('bulk-form');
    if (!form) { return; }
    form.addEventListener('submit', function (e) {
        if (form.elements.bulk_action.value !== 'delete' || form.dataset.confirmed) { return; }
        e.preventDefault();
        e.stopPropagation();
        var n = form.querySelectorAll('input[name="ids[]"]:checked').length;
        var message = 'Delete ' + n + ' selected stock record' + (n === 1 ? '' : 's') + '? Stock still out on a show is skipped.';
        var go = function () {
            form.dataset.confirmed = '1';
            if (window.App && App.loader) { App.loader.show(); }
            form.submit();
        };
        if (window.App && App.confirm) { App.confirm(message, go); } else if (window.confirm(message)) { go(); }
    });
})();
<?php endif; ?>
</script>
<?php endif; ?>
