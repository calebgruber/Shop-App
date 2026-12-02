<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$type = DB::one(
    'SELECT t.*, c.name AS cat, c.color, c.icon, m.name AS man, m.website AS man_website
       FROM asset_types t LEFT JOIN asset_categories c ON c.id = t.category_id
  LEFT JOIN manufacturers m ON m.id = t.manufacturer_id WHERE t.id = ?',
    [route_id()]
) ?? abort(404);
$typeId = (int) $type['id'];

if (is_post() && in_array(input('action'), ['component_save', 'component_remove'], true)) {
    require_perm('assets.edit');
    $componentId = id_in('component_type_id');
    $qty = int_in('quantity');
    if (!$componentId || $componentId === $typeId || !DB::value('SELECT 1 FROM asset_types WHERE id = ?', [$componentId])
        || (input('action') === 'component_save' && ($qty === null || $qty < 1 || $qty > 1000000))) {
        flash('danger', 'Choose another product and a quantity between 1 and 1,000,000.');
        redirect('assets/types/' . $typeId, ['tab' => 'components']);
    }
    $action = input('action');
    $ok = DB::transaction(function () use ($action, $typeId, $componentId, $qty) {
        DB::all('SELECT id FROM asset_types ORDER BY id FOR UPDATE');
        if ($action === 'component_remove') {
            DB::delete('asset_type_components', ['type_id' => $typeId, 'component_type_id' => $componentId]);
        } else {
            $edges = DB::all('SELECT type_id, component_type_id FROM asset_type_components');
            $edges[] = ['type_id' => $typeId, 'component_type_id' => $componentId];
            if (!assets_valid_components($edges)) { return false; }
            DB::run('INSERT INTO asset_type_components (type_id, component_type_id, quantity) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE quantity = VALUES(quantity)', [$typeId, $componentId, $qty]);
        }
        audit('asset_type.' . $action, 'asset_type', $typeId, ['component_type_id' => $componentId, 'quantity' => $qty]);
        return true;
    });
    flash($ok ? 'success' : 'danger', $ok ? 'Components updated.' : 'Components cannot form a cycle.');
    redirect('assets/types/' . $typeId, ['tab' => 'components']);
}

if (is_post() && input('action') === 'barcode_type') {
    require_perm('assets.edit');
    $posted = input('barcode_type', '');
    try {
        if (!is_string($posted) || ($posted !== '' && !isset(assets_barcode_types()[$posted]))) {
            throw new DomainException('Choose a valid barcode type.');
        }
        $result = assets_change_product_barcode_type($typeId, $posted === '' ? null : $posted);
        flash('success', 'Barcode type set to ' . assets_barcode_types()[$result['to']] . '; ' . $result['barcodes'] . ' stock barcode' . ($result['barcodes'] === 1 ? '' : 's') . ' updated.');
    } catch (DomainException $ex) {
        flash('danger', $ex->getMessage());
    }
    redirect('assets/types/' . $typeId);
}

if (is_post() && input('action') === 'delete') {
    require_perm('assets.delete');
    $error = assets_delete_product($typeId);
    if ($error) {
        flash('danger', $error);
        redirect('assets/types/' . $typeId);
    }
    flash('success', 'Product deleted.');
    redirect('assets/types');
}

$tab = enum_in('tab', ['assets', 'projects', 'components', 'files'], 'assets', 'get');
$actions = btn('Print product stock labels', url('assets/barcodes/labels', ['product' => $typeId]), 'printer', 'btn-outline-primary');
if (can('assets.create')) {
    $actions .= btn('Add asset', url('assets/items/new', ['type' => $typeId]), 'plus', 'btn-primary');
}
if (can('assets.edit')) {
    $actions .= btn('Edit', url('assets/types/' . $typeId . '/edit'), 'edit', 'btn-outline-primary');
}
if (can('assets.delete')) {
    $actions .= post_button(url('assets/types/' . $typeId), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete this product? Delete its stock first; previously deleted stock without history is removed with it.');
}
page([
    'title'    => $type['name'],
    'pretitle' => assets_product_code($type, assets_category_path_map()),
    'back'     => url('assets/types'),
    'menu'     => 'types',
    'actions'  => '<div class="btn-list">' . $actions . '</div>',
]);

$assets = DB::all(
    'SELECT a.*, l.name AS location, ' . assets_flag_sql('a.id') . ' AS flag_level, ' . assets_out_now_sql('a.id') . ' AS out_now,
            (SELECT b.value FROM asset_barcodes b WHERE b.asset_id = a.id ORDER BY b.id LIMIT 1) AS barcode
       FROM assets a LEFT JOIN locations l ON l.id = a.storage_location_id
      WHERE a.asset_type_id = ? AND a.deleted_at IS NULL ORDER BY a.archived, a.tag',
    [$typeId]
);
$active = array_sum(array_map(fn ($a) => !$a['archived'] ? (int) $a['quantity'] : 0, $assets));
$components = DB::all('SELECT t.id, t.name, t.tracking_mode, c.quantity FROM asset_type_components c JOIN asset_types t ON t.id = c.component_type_id WHERE c.type_id = ? ORDER BY t.name', [$typeId]);
$usedBy = DB::all('SELECT t.id, t.name, c.quantity FROM asset_type_components c JOIN asset_types t ON t.id = c.type_id WHERE c.component_type_id = ? ORDER BY t.name', [$typeId]);
$packages = DB::all('SELECT g.id, g.name, gp.quantity FROM asset_group_products gp JOIN asset_groups g ON g.id = gp.group_id WHERE gp.asset_type_id = ? ORDER BY g.name', [$typeId]);
$projects = DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, s.name AS status, s.color AS status_color, COUNT(pa.id) AS n
       FROM project_assets pa JOIN assets a ON a.id = pa.asset_id
       JOIN projects p ON p.id = pa.project_id
  LEFT JOIN project_statuses s ON s.id = p.status_id
      WHERE a.asset_type_id = ? AND p.deleted_at IS NULL
   GROUP BY p.id, p.name, p.start_at, p.end_at, s.name, s.color
   ORDER BY p.start_at DESC LIMIT 25',
    [$typeId]
);
$fields = assets_custom_fields($type['custom_fields']);
$isAdmin = is_admin();
$canBulk = can('assets.edit') || can('assets.delete') || $isAdmin;
$groups = $canBulk ? assets_group_options() : [];
$c = hex_color($type['color'], '#868e96');
?>
<div class="row row-cards">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-status-top" style="background: <?= e($c) ?>"></div>
            <div class="card-body text-center">
                <div class="mb-3"><?= assets_cat_avatar($type['icon'], $type['color'], 'xl') ?></div>
                <h3 class="m-0"><?= e($type['name']) ?></h3>
                <div class="text-secondary mt-1"><?= e($type['man'] ?? 'No manufacturer') ?></div>
                <div class="mt-2"><?= assets_cat_badge($type['cat'], $type['color'], $type['icon']) ?></div>
            </div>
            <div class="d-flex border-top">
                <div class="flex-fill text-center p-3 border-end"><div class="h2 m-0"><?= $active ?></div><div class="small text-secondary">units owned</div></div>
                <div class="flex-fill text-center p-3"><div class="h2 m-0"><?= count($projects) ?></div><div class="small text-secondary">recent projects</div></div>
            </div>
            <div class="card-body border-top">
                <div class="datagrid">
                    <?php if (values_enabled()): ?><div class="datagrid-item"><div class="datagrid-title">Day rate</div><div class="datagrid-content"><?= e(money($type['day_rate'])) ?></div></div><?php endif; ?>
                    <div class="datagrid-item"><div class="datagrid-title">Tracking</div><div class="datagrid-content"><?= e(assets_tracking_modes()[$type['tracking_mode']]) ?></div></div>
                    <?php if (values_enabled()): ?>
                    <div class="datagrid-item"><div class="datagrid-title">Week rate</div><div class="datagrid-content"><?= e(money($type['week_rate'])) ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Value</div><div class="datagrid-content"><?= e(money($type['value'])) ?></div></div>
                    <?php endif; ?>
                    <div class="datagrid-item"><div class="datagrid-title">Barcode type</div><div class="datagrid-content">
                        <?= e(assets_barcode_types()[assets_effective_barcode_format($type['barcode_type'] ?? null, assets_barcode_format())]) ?><?php if (($type['barcode_type'] ?? null) === null): ?> <span class="text-secondary small">(default)</span><?php endif; ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Mass</div><div class="datagrid-content"><?= e(rtrim(rtrim(number_format((float) $type['mass_kg'], 3), '0'), '.')) ?> kg</div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Manufacturer</div><div class="datagrid-content">
                        <?php if ($type['man_website']): ?><a href="<?= e($type['man_website']) ?>" target="_blank" rel="noopener"><?= e($type['man']) ?></a><?php else: ?><?= e($type['man'] ?? '—') ?><?php endif; ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Product link</div><div class="datagrid-content">
                        <?php if ($type['product_link']): ?><a href="<?= e($type['product_link']) ?>" target="_blank" rel="noopener"><?= icon('external-link', 'me-1') ?>Open</a><?php else: ?>—<?php endif; ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Custom fields</div><div class="datagrid-content">
                        <?php if (!$fields): ?>—<?php else: foreach ($fields as $f): ?><span class="badge bg-secondary-lt me-1 mb-1"><?= e($f) ?></span><?php endforeach; endif; ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Added</div><div class="datagrid-content"><?= e(fmt_date($type['created_at'])) ?></div></div>
                </div>
            </div>
            <?php if (can('assets.edit')): ?>
            <form method="post" class="card-body border-top">
                <?= csrf_field() ?><input type="hidden" name="action" value="barcode_type">
                <?= form_select('barcode_type', 'Stock barcode type', assets_barcode_types(), $type['barcode_type'] ?? null, ['empty' => 'Organisation default (' . assets_barcode_types()[assets_barcode_format()] . ')', 'hint' => 'Retypes this product\'s generated stock barcodes after checking every value; SKU aliases are unchanged.']) ?>
                <button type="submit" class="btn btn-outline-primary btn-sm"><?= icon('barcode', 'me-1') ?>Change barcode type</button>
            </form>
            <?php endif; ?>
            <?php if ($type['description']): ?><div class="card-body border-top text-secondary"><?= nl2br_e($type['description']) ?></div><?php endif; ?>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <?= tabs([
                    'assets'   => ['label' => 'Assets', 'url' => url_with(['tab' => 'assets']), 'icon' => 'box', 'badge' => count($assets)],
                    'projects' => ['label' => 'Projects', 'url' => url_with(['tab' => 'projects']), 'icon' => 'confetti', 'badge' => count($projects)],
                    'files'    => ['label' => 'Files', 'url' => url_with(['tab' => 'files']), 'icon' => 'paperclip'],
                    'components' => ['label' => 'Components & packages', 'url' => url_with(['tab' => 'components']), 'icon' => 'stack-2'],
                ], $tab) ?>
            </div>
            <?php if ($tab === 'components'): ?>
                <div class="card-body">
                    <h3>Product components</h3>
                    <p class="text-secondary">Reusable product composition; quantities describe one parent product. No physical stock is duplicated or automatically allocated.</p>
                    <?php if (can('assets.edit')): ?>
                        <form method="post" class="row g-2 align-items-end mb-3">
                            <?= csrf_field() ?><input type="hidden" name="action" value="component_save">
                            <div class="col-md-7"><?= form_select('component_type_id', 'Component product', array_diff_key(assets_type_options(), [$typeId => true]), null, ['required' => true, 'empty' => '— Choose product —']) ?></div>
                            <div class="col-md-3"><?= form_input('quantity', 'Quantity per parent', '1', ['type' => 'number', 'min' => 1, 'max' => 1000000, 'required' => true]) ?></div>
                            <div class="col-md-2 mb-3"><button class="btn btn-primary" type="submit">Add / update</button></div>
                        </form>
                    <?php endif; ?>
                    <?php if (!$components): ?><p class="text-secondary">No components yet.</p><?php endif; ?>
                    <?php foreach ($components as $component): ?>
                        <div class="d-flex align-items-center gap-2 border-bottom py-2">
                            <a href="<?= e(url('assets/types/' . $component['id'])) ?>"><?= e($component['name']) ?></a>
                            <span class="badge bg-secondary-lt">× <?= (int) $component['quantity'] ?></span>
                            <?php if (can('assets.edit')): ?><span class="ms-auto"><?= post_button(url('assets/types/' . $typeId), 'Remove', 'x', 'btn-sm btn-ghost-danger', ['action' => 'component_remove', 'component_type_id' => $component['id']], 'Remove component?') ?></span><?php endif; ?>
                        </div>
                    <?php endforeach; ?>
                    <h4 class="mt-3">Component of</h4>
                    <?php foreach ($usedBy as $parent): ?><div><a href="<?= e(url('assets/types/' . $parent['id'], ['tab' => 'components'])) ?>"><?= e($parent['name']) ?></a> × <?= (int) $parent['quantity'] ?></div><?php endforeach; ?>
                    <h4 class="mt-3">Packages containing this product</h4>
                    <?php foreach ($packages as $package): ?><div><a href="<?= e(url('assets/groups/' . $package['id'])) ?>"><?= e($package['name']) ?></a> × <?= (int) $package['quantity'] ?></div><?php endforeach; ?>
                    <a class="btn btn-outline-primary mt-3" href="<?= e(url('assets/groups')) ?>">Manage packages</a>
                </div>
            <?php elseif ($tab === 'files'): ?>
                <div class="card-body"><?= files_panel('asset_type', $typeId) ?></div>
            <?php elseif ($tab === 'projects'): ?>
                <?php if (!$projects): ?>
                    <div class="card-body"><?= empty_state('Not used on any project yet', 'Projects using assets of this type will be listed here.', 'confetti') ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><th>Project</th><th>Dates</th><th>Status</th><th class="text-end">Assets used</th></tr></thead>
                            <tbody>
                            <?php foreach ($projects as $p): ?>
                                <tr>
                                    <td><a href="<?= e(url('projects/shows/' . (int) $p['id'])) ?>"><?= e($p['name']) ?></a></td>
                                    <td class="text-secondary"><?= e(fmt_date($p['start_at'])) ?> – <?= e(fmt_date($p['end_at'])) ?></td>
                                    <td><?= badge($p['status'] ?? 'No status', $p['status_color']) ?></td>
                                    <td class="text-end"><span class="badge bg-green-lt"><?= (int) $p['n'] ?></span></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>
            <?php elseif (!$assets): ?>
                <div class="card-body"><?= empty_state('No stock for this product', 'Add individual units or bulk stock using this product’s tracking mode.', 'box', can('assets.create') ? btn('Add stock', url('assets/items/new', ['type' => $typeId]), 'plus') : '') ?></div>
            <?php else: ?>
                <div class="card-body border-bottom py-2 d-flex gap-2 align-items-center">
                    <div class="input-icon flex-fill"><span class="input-icon-addon"><?= icon('search') ?></span>
                        <input type="search" class="form-control form-control-sm" placeholder="Filter this stock by tag, serial, barcode or location…" data-filter="#type-assets tbody tr"></div>
                    <?php if (can('assets.create')): ?><?= btn('Add stock', url('assets/items/new', ['type' => $typeId]), 'plus', 'btn-sm btn-primary') ?><?php endif; ?>
                </div>
                <?php if ($canBulk): ?>
                <form method="post" action="<?= e(url('assets/items')) ?>" id="bulk-form">
                    <?= csrf_field() ?>
                    <div class="card-body border-bottom py-2 d-flex flex-wrap gap-2 align-items-center">
                        <span class="text-secondary small"><?= icon('checkbox', 'me-1') ?>With selected stock:</span>
                        <div style="min-width: 11rem">
                            <select name="bulk_action" class="form-select form-select-sm" data-no-ts aria-label="Bulk action">
                                <option value="">Choose action…</option>
                                <?php if (can('assets.edit') && $groups): ?><option value="group">Add to package</option><?php endif; ?>
                                <?php if (can('assets.delete')): ?><option value="archive">Archive</option><option value="unarchive">Unarchive</option><?php endif; ?>
                                <?php if ($isAdmin): ?><option value="delete">Delete (admin)</option><?php endif; ?>
                            </select>
                        </div>
                        <?php if (can('assets.edit') && $groups): ?>
                            <div style="min-width: 13rem"><?= form_select('group_id', '', $groups, null, ['empty' => 'Package…', 'wrap_class' => 'mb-0']) ?></div>
                        <?php endif; ?>
                        <button type="submit" class="btn btn-sm btn-primary"><?= icon('player-play') ?> Apply</button>
                    </div>
                <?php endif; ?>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table table-hover" id="type-assets">
                        <thead><tr>
                            <?php if ($canBulk): ?><th class="w-1"><input class="form-check-input m-0 align-middle" type="checkbox" data-check-all aria-label="Select all stock"></th><?php endif; ?>
                            <th>Tag</th><th>Serial</th><th>Barcode</th><?php if ($type['tracking_mode'] !== 'serial'): ?><th class="text-end">Qty</th><?php endif; ?><th>Storage location</th><th>Status</th><th class="w-1"></th>
                        </tr></thead>
                        <tbody>
                        <?php foreach ($assets as $a): ?>
                            <tr class="<?= $a['archived'] ? 'opacity-50' : '' ?>">
                                <?php if ($canBulk): ?><td><input class="form-check-input m-0 align-middle" type="checkbox" name="ids[]" value="<?= (int) $a['id'] ?>" aria-label="Select <?= e($a['tag']) ?>"></td><?php endif; ?>
                                <td><a href="<?= e(url('assets/items/' . (int) $a['id'])) ?>" class="fw-bold"><?= icon('tag', 'me-1') ?><?= e($a['tag']) ?></a></td>
                                <td class="text-secondary"><?= e($a['serial'] ?? '—') ?></td>
                                <td class="text-secondary font-monospace small"><?= e($a['barcode'] ?? '—') ?></td>
                                <?php if ($type['tracking_mode'] !== 'serial'): ?><td class="text-end"><?= (int) $a['quantity'] ?></td><?php endif; ?>
                                <td><?= $a['location'] ? icon('map-pin', 'me-1') . e($a['location']) : '<span class="text-secondary">—</span>' ?></td>
                                <td><?= assets_status_badges($a) ?></td>
                                <td class="text-nowrap">
                                    <?= btn('Open', url('assets/items/' . (int) $a['id']), '', 'btn-sm') ?>
                                    <?php if (can('assets.edit')): ?><a href="<?= e(url('assets/items/' . (int) $a['id'] . '/edit')) ?>" class="btn btn-sm btn-icon btn-ghost-secondary" title="Edit stock" aria-label="Edit <?= e($a['tag']) ?>"><?= icon('edit') ?></a><?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($canBulk): ?>
                </form>
                <script nonce="<?= e(csp_nonce()) ?>">
                (function () {
                    var form = document.getElementById('bulk-form');
                    if (!form) { return; }
                    form.addEventListener('change', function (e) {
                        if (!e.target.matches('[data-check-all]')) { return; }
                        form.querySelectorAll('input[name="ids[]"]').forEach(function (c) {
                            if (!c.closest('tr').classList.contains('d-none')) { c.checked = e.target.checked; }
                        });
                    });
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
                </script>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
