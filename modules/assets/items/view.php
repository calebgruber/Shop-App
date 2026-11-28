<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_once __DIR__ . '/../barcodes/_render.php';

$asset = DB::one(
    'SELECT a.*, t.tracking_mode, t.name AS type_name, t.custom_fields, t.category_id, c.name AS cat, c.color, c.icon, m.name AS man,
            l.name AS location, la.tag AS linked_tag, ' . asset_rate_sql() . ', ' . assets_flag_sql('a.id') . ' AS flag_level, ' . assets_out_now_sql('a.id') . ' AS out_now
       FROM assets a JOIN asset_types t ON t.id = a.asset_type_id
  LEFT JOIN asset_categories c ON c.id = t.category_id
  LEFT JOIN manufacturers m ON m.id = t.manufacturer_id
  LEFT JOIN locations l ON l.id = a.storage_location_id
  LEFT JOIN assets la ON la.id = a.linked_asset_id
      WHERE a.id = ?',
    [route_id()]
) ?? abort(404);
$id = (int) $asset['id'];
$deleted = $asset['deleted_at'] !== null;
if ($deleted && !can('assets.delete')) {
    abort(404);
}
$self = 'assets/items/' . $id;

if (is_post()) {
    $action = (string) input('action');
    if ($deleted) {
        flash('danger', 'This asset has been deleted.');
        redirect($self);
    }
    switch ($action) {
        case 'archive':
        case 'unarchive':
            require_perm('assets.delete');
            if (!assets_change_stock_state($id, $action)) {
                flash('danger', 'Return prepared / picked stock before archiving it.');
                redirect($self);
            }
            flash('success', 'Asset ' . $action . 'd.');
            redirect($self);
        case 'delete':
            require_perm('assets.delete');
            if (!assets_change_stock_state($id, 'delete')) {
                flash('danger', 'Return prepared / picked stock before deleting it.');
                redirect($self);
            }
            flash('success', 'Asset ' . $asset['tag'] . ' deleted.');
            redirect('assets/items');
        case 'barcode_add':
            require_perm('assets.edit');
            $value = str_in('value', 190);
            $type = assets_barcode_format();
            if ($value === '') {
                flash('danger', 'Enter or scan a barcode value.');
            } else {
                try { assets_barcode_svg($value, $type); }
                catch (DomainException $ex) {
                    flash('danger', $ex->getMessage());
                    redirect($self, ['tab' => 'barcodes']);
                }
                $bid = DB::transaction(function () use ($value, $type, $id) {
                    assets_lock_identifiers();
                    if (assets_barcode_collision($value, $id, $type)) { return null; }
                    $bid = DB::insert('asset_barcodes', ['value' => $value, 'type' => $type, 'asset_id' => $id, 'notes' => str_in('notes', 255) ?: null]);
                    audit('asset.barcode_add', 'asset', $id, ['barcode' => $value, 'barcode_id' => $bid]);
                    return $bid;
                });
                flash($bid ? 'success' : 'danger', $bid ? 'Barcode added.' : 'This barcode conflicts with another identifier or is already registered for this format.');
            }
            redirect($self, ['tab' => 'barcodes']);
        case 'barcode_remove':
            require_perm('assets.edit');
            $removed = DB::transaction(function () use ($id) {
                assets_lock_identifiers();
                $b = DB::one('SELECT * FROM asset_barcodes WHERE id = ? AND asset_id = ?', [id_in('barcode_id') ?? 0, $id]);
                if (!$b) { return false; }
                if (DB::value("SELECT `value` FROM settings WHERE `key`='assets.structured_tags'") === '1' && (int) DB::value('SELECT COUNT(*) FROM asset_barcodes WHERE asset_id=?', [$id]) <= 1) { return false; }
                DB::delete('asset_barcodes', ['id' => $b['id']]);
                audit('asset.barcode_remove', 'asset', $id, ['barcode' => $b['value']]);
                return true;
            });
            flash($removed ? 'success' : 'warning', $removed ? 'Barcode removed.' : 'Barcode not found or it is the last barcode for structured stock.');
            redirect($self, ['tab' => 'barcodes']);
        case 'group_add':
            require_perm('assets.edit');
            $g = DB::one('SELECT * FROM asset_groups WHERE id = ?', [id_in('group_id') ?? 0]);
            if (!$g) {
                flash('danger', 'Choose a group.');
            } else {
                DB::run('INSERT IGNORE INTO asset_group_items (group_id, asset_id) VALUES (?, ?)', [(int) $g['id'], $id]);
                audit('asset_group.add_assets', 'asset_group', (int) $g['id'], ['assets' => [$id]]);
                flash('success', 'Added to ' . $g['name'] . '.');
            }
            redirect($self, ['tab' => 'groups']);
        case 'group_remove':
            require_perm('assets.edit');
            $gid = id_in('group_id') ?? 0;
            if (DB::delete('asset_group_items', ['group_id' => $gid, 'asset_id' => $id])) {
                audit('asset_group.remove_asset', 'asset_group', $gid, ['asset' => $id]);
                flash('success', 'Removed from group.');
            }
            redirect($self, ['tab' => 'groups']);
    }
    redirect($self);
}

$tab = enum_in('tab', ['overview', 'projects', 'maintenance', 'barcodes', 'groups', 'files', 'log'], 'overview', 'get');

$actions = btn('Print stock labels', url('assets/barcodes/labels', ['asset' => $id]), 'printer', 'btn-outline-primary');
if (!$deleted) {
    if (can('assets.edit')) {
        $actions .= btn('Edit', url($self . '/edit'), 'edit', 'btn-primary');
    }
    if (can('assets.create')) {
        $actions .= btn('Add another', url('assets/items/new', ['type' => $asset['asset_type_id']]), 'copy', 'btn-outline-primary');
    }
    if (can('assets.delete')) {
        $actions .= $asset['archived']
            ? post_button(url($self), 'Unarchive', 'archive-off', 'btn-outline-secondary', ['action' => 'unarchive'], null)
            : post_button(url($self), 'Archive', 'archive', 'btn-outline-secondary', ['action' => 'archive'], 'Archive this asset? It will be hidden from lists and project pickers.');
        $actions .= post_button(url($self), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete asset ' . $asset['tag'] . '? Its history is kept but it disappears from all lists.');
    }
}
page([
    'title'    => $asset['tag'],
    'pretitle' => $asset['type_name'],
    'back'     => url('assets/items'),
    'menu'     => 'items',
    'actions'  => '<div class="btn-list">' . $actions . '</div>',
]);

$now = assets_now_sql();
$history = DB::all(
    'SELECT p.id, p.name, p.start_at, p.end_at, ps.name AS pstatus, ps.color AS pcolor, COALESCE(ps.assets_released, 0) AS released, COALESCE(ps.is_cancelled, 0) AS cancelled,
            s.name AS astatus, s.color AS acolor, pa.created_at AS added_at
       FROM project_assets pa JOIN projects p ON p.id = pa.project_id
  LEFT JOIN project_statuses ps ON ps.id = p.status_id
  LEFT JOIN assignment_statuses s ON s.id = pa.assignment_status_id
      WHERE pa.asset_id = ? AND p.deleted_at IS NULL
   ORDER BY p.start_at DESC',
    [$id]
);
$upcoming = array_values(array_filter($history, fn ($p) => !$p['released'] && !$p['cancelled'] && $p['end_at'] && $p['end_at'] >= date('Y-m-d H:i:s')));
usort($upcoming, fn ($x, $y) => strcmp((string) $x['start_at'], (string) $y['start_at']));
$openJobs = asset_open_jobs($id);
$jobs = DB::all(
    'SELECT j.id, j.title, j.created_at, j.block_assets, j.flag_assets, s.name AS status, s.color AS status_color, COALESCE(s.is_closed, 0) AS closed
       FROM maintenance_job_assets ja JOIN maintenance_jobs j ON j.id = ja.job_id
  LEFT JOIN maintenance_statuses s ON s.id = j.status_id
      WHERE ja.asset_id = ? AND j.deleted_at IS NULL ORDER BY j.created_at DESC',
    [$id]
);
$barcodes = DB::all('SELECT * FROM asset_barcodes WHERE asset_id = ? ORDER BY created_at', [$id]);
$groups = DB::all(
    'SELECT g.*, (SELECT COUNT(*) FROM asset_group_items x WHERE x.group_id = g.id) AS n
       FROM asset_group_items gi JOIN asset_groups g ON g.id = gi.group_id WHERE gi.asset_id = ? ORDER BY g.name',
    [$id]
);
$log = DB::all(
    'SELECT al.*, u.first_name, u.last_name, u.color FROM audit_log al LEFT JOIN users u ON u.id = al.user_id
      WHERE al.entity_type = ? AND al.entity_id = ? ORDER BY al.id DESC LIMIT 100',
    ['asset', $id]
);
$linkedFrom = DB::all('SELECT a.id, a.tag, t.name FROM assets a JOIN asset_types t ON t.id = a.asset_type_id WHERE a.linked_asset_id = ? AND a.deleted_at IS NULL ORDER BY a.tag', [$id]);
$fields = assets_custom_fields($asset['custom_fields']);
$values = assets_custom_values($asset['custom_values']);
$c = hex_color($asset['color'], '#868e96');
$kg = fn ($v) => rtrim(rtrim(number_format((float) $v, 3), '0'), '.') . ' kg';
$override = fn (string $k) => $asset[$k] !== null ? ' <span class="badge bg-azure-lt ms-1" title="Overrides the product default">custom</span>' : '';
$canEdit = can('assets.edit') && !$deleted;
?>
<?php if ($deleted): ?>
    <div class="alert alert-danger"><?= icon('trash', 'me-2') ?>This asset was deleted on <?= e(fmt_date($asset['deleted_at'], true)) ?>. It is kept for history only.</div>
<?php endif; ?>
<?php foreach ($openJobs as $j): ?>
    <div class="alert alert-<?= $j['block_assets'] ? 'danger' : 'warning' ?> d-flex align-items-center">
        <?= icon($j['block_assets'] ? 'ban' : 'alert-triangle', 'me-2') ?>
        <div><strong><?= $j['block_assets'] ? 'Blocked' : 'Flagged' ?> by maintenance:</strong>
            <a href="<?= e(url('maintenance/jobs/' . (int) $j['id'])) ?>" class="alert-link"><?= e($j['title']) ?></a>
            <?= badge($j['status'] ?? 'Open', $j['status_color']) ?></div>
    </div>
<?php endforeach; ?>

<div class="row row-cards">
    <div class="col-lg-4">
        <div class="card">
            <div class="card-status-top" style="background: <?= e($c) ?>"></div>
            <div class="card-body text-center">
                <div class="mb-3"><?= assets_cat_avatar($asset['icon'], $asset['color'], 'xl') ?></div>
                <h3 class="m-0"><?= icon('tag', 'me-1') ?><?= e($asset['tag']) ?></h3>
                <div class="text-secondary mt-1"><a href="<?= e(url('assets/types/' . (int) $asset['asset_type_id'])) ?>" class="text-reset"><?= e($asset['type_name']) ?></a><?= $asset['man'] ? ' · ' . e($asset['man']) : '' ?></div>
                <div class="mt-2"><?= assets_cat_badge($asset['cat'], $asset['color'], $asset['icon']) ?> <?= assets_status_badges($asset) ?></div>
            </div>
            <div class="card-body border-top">
                <div class="datagrid">
                    <?php if (values_enabled()): ?>
                    <div class="datagrid-item"><div class="datagrid-title">Day rate</div><div class="datagrid-content"><?= e(money($asset['eff_day_rate'])) ?><?= $override('day_rate') ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Week rate</div><div class="datagrid-content"><?= e(money($asset['eff_week_rate'])) ?><?= $override('week_rate') ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Value</div><div class="datagrid-content"><?= e(money($asset['eff_value'])) ?><?= $override('value') ?></div></div>
                    <?php endif; ?>
                    <div class="datagrid-item"><div class="datagrid-title">Mass</div><div class="datagrid-content"><?= e($kg($asset['eff_mass_kg'])) ?><?= $override('mass_kg') ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Serial</div><div class="datagrid-content"><?= e($asset['serial'] ?? '—') ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Tracking / quantity</div><div class="datagrid-content"><?= e($asset['tracking_mode']) ?> · <?= (int) $asset['quantity'] ?> units</div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Storage</div><div class="datagrid-content">
                        <?php if ($asset['storage_location_id']): ?><a href="<?= e(url('projects/locations/' . (int) $asset['storage_location_id'])) ?>"><?= icon('map-pin', 'me-1') ?><?= e($asset['location']) ?></a><?php else: ?>—<?php endif; ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Linked to</div><div class="datagrid-content">
                        <?php if ($asset['linked_asset_id']): ?><a href="<?= e(url('assets/items/' . (int) $asset['linked_asset_id'])) ?>"><?= icon('link', 'me-1') ?><?= e($asset['linked_tag']) ?></a><?php else: ?>—<?php endif; ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Added</div><div class="datagrid-content"><?= e(fmt_date($asset['created_at'])) ?></div></div>
                </div>
            </div>
        </div>
    </div>
    <div class="col-lg-8">
        <div class="card">
            <div class="card-header">
                <?= tabs([
                    'overview'    => ['label' => 'Overview', 'url' => url_with(['tab' => 'overview']), 'icon' => 'info-circle'],
                    'projects'    => ['label' => 'Projects', 'url' => url_with(['tab' => 'projects']), 'icon' => 'confetti', 'badge' => count($history) ?: ''],
                    'maintenance' => ['label' => 'Maintenance', 'url' => url_with(['tab' => 'maintenance']), 'icon' => 'tool', 'badge' => count($jobs) ?: ''],
                    'barcodes'    => ['label' => 'Barcodes', 'url' => url_with(['tab' => 'barcodes']), 'icon' => 'barcode', 'badge' => count($barcodes) ?: ''],
                    'groups'      => ['label' => 'Packages', 'url' => url_with(['tab' => 'groups']), 'icon' => 'stack-2', 'badge' => count($groups) ?: ''],
                    'files'       => ['label' => 'Files', 'url' => url_with(['tab' => 'files']), 'icon' => 'paperclip'],
                    'log'         => ['label' => 'Log', 'url' => url_with(['tab' => 'log']), 'icon' => 'history'],
                ], $tab) ?>
            </div>

            <?php if ($tab === 'overview'): ?>
                <div class="card-body">
                    <h4><?= icon('calendar-event', 'me-1') ?>Availability</h4>
                    <?php if (!$upcoming): ?>
                        <p class="text-secondary"><?= status_dot('#2fb344') ?> Not booked on any current or upcoming project.</p>
                    <?php else: ?>
                        <p class="text-secondary mb-2">Held by <?= count($upcoming) ?> current / upcoming project<?= count($upcoming) === 1 ? '' : 's' ?>:</p>
                        <div class="list-group list-group-flush mb-3">
                            <?php foreach ($upcoming as $p): $live = $p['start_at'] <= date('Y-m-d H:i:s'); ?>
                                <a href="<?= e(url('projects/shows/' . (int) $p['id'])) ?>" class="list-group-item list-group-item-action d-flex align-items-center px-0">
                                    <?= status_dot($live ? '#d63939' : '#f59f00', $live) ?>
                                    <span class="ms-2 flex-fill"><?= e($p['name']) ?><span class="d-block small text-secondary"><?= e(fmt_date($p['start_at'])) ?> – <?= e(fmt_date($p['end_at'])) ?></span></span>
                                    <?= $live ? badge('Out now', '#d63939') : badge('Upcoming', '#f59f00') ?>
                                    <?= $p['astatus'] ? ' ' . badge($p['astatus'], $p['acolor']) : '' ?>
                                </a>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <?php if ($fields || $values): ?>
                        <h4 class="mt-3"><?= icon('forms', 'me-1') ?>Custom fields</h4>
                        <div class="datagrid mb-3">
                            <?php foreach (array_unique(array_merge($fields, array_keys($values))) as $label): ?>
                                <div class="datagrid-item"><div class="datagrid-title"><?= e($label) ?></div><div class="datagrid-content"><?= e(($values[$label] ?? '') !== '' ? $values[$label] : '—') ?></div></div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>

                    <h4 class="mt-3"><?= icon('notes', 'me-1') ?>Notes</h4>
                    <div class="text-secondary"><?= $asset['notes'] ? nl2br_e($asset['notes']) : 'No notes.' ?></div>

                    <?php if ($linkedFrom): ?>
                        <h4 class="mt-3"><?= icon('link', 'me-1') ?>Linked assets</h4>
                        <?php foreach ($linkedFrom as $l): ?>
                            <a href="<?= e(url('assets/items/' . (int) $l['id'])) ?>" class="badge bg-green-lt me-1 mb-1"><?= e($l['tag']) ?> · <?= e($l['name']) ?></a>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>

            <?php elseif ($tab === 'projects'): ?>
                <?php if (!$history): ?>
                    <div class="card-body"><?= empty_state('No project history', 'Projects this asset is assigned to will appear here.', 'confetti') ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><th>Project</th><th>Dates</th><th>Project status</th><th>Assignment</th><th>Added</th></tr></thead>
                            <tbody>
                            <?php foreach ($history as $p): ?>
                                <tr>
                                    <td><a href="<?= e(url('projects/shows/' . (int) $p['id'])) ?>"><?= e($p['name']) ?></a></td>
                                    <td class="text-secondary"><?= e(fmt_date($p['start_at'])) ?> – <?= e(fmt_date($p['end_at'])) ?></td>
                                    <td><?= badge($p['pstatus'] ?? 'No status', $p['pcolor']) ?></td>
                                    <td><?= $p['astatus'] ? badge($p['astatus'], $p['acolor']) : '<span class="text-secondary">—</span>' ?></td>
                                    <td class="text-secondary"><?= e(time_ago($p['added_at'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

            <?php elseif ($tab === 'maintenance'): ?>
                <?php if (!$jobs): ?>
                    <div class="card-body"><?= empty_state('No maintenance history', 'Maintenance jobs that include this asset will be listed here.', 'tool', can('maintenance.create') ? btn('New job', url('maintenance/jobs/new'), 'plus') : '') ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><th>Job</th><th>Status</th><th>Effect</th><th>Opened</th></tr></thead>
                            <tbody>
                            <?php foreach ($jobs as $j): ?>
                                <tr class="<?= $j['closed'] ? 'text-secondary' : '' ?>">
                                    <td><a href="<?= e(url('maintenance/jobs/' . (int) $j['id'])) ?>"><?= e($j['title']) ?></a></td>
                                    <td><?= badge($j['status'] ?? 'Open', $j['status_color']) ?></td>
                                    <td><?php if ($j['closed']): ?>—<?php elseif ($j['block_assets']): ?><?= badge('Blocks', '#d63939') ?><?php elseif ($j['flag_assets']): ?><?= badge('Flags', '#f59f00') ?><?php else: ?>—<?php endif; ?></td>
                                    <td class="text-secondary"><?= e(fmt_date($j['created_at'])) ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

            <?php elseif ($tab === 'barcodes'): ?>
                <?php if ($canEdit): ?>
                    <div class="card-body border-bottom">
                        <form method="post" class="row g-2 align-items-end">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="barcode_add">
                            <div class="col-md-4"><label class="form-label" for="bc_value">Value</label>
                                <div class="input-icon"><span class="input-icon-addon"><?= icon('scan') ?></span><input id="bc_value" name="value" class="form-control" maxlength="190" required placeholder="Scan or type…"></div></div>
                            <div class="col-md-3"><label class="form-label" for="bc_type">Type</label>
                                <input id="bc_type" class="form-control" readonly value="<?= e(assets_barcode_types()[assets_barcode_format()]) ?>"></div>
                            <div class="col-md-3"><label class="form-label" for="bc_notes">Notes</label><input id="bc_notes" name="notes" class="form-control" maxlength="255"></div>
                            <div class="col-md-2"><button class="btn btn-primary w-100" type="submit"><?= icon('plus') ?> Add</button></div>
                        </form>
                    </div>
                <?php endif; ?>
                <?php if (!$barcodes): ?>
                    <div class="card-body"><?= empty_state('No barcodes', 'Attach barcodes or QR codes so this asset can be scanned.', 'barcode') ?></div>
                <?php else: ?>
                    <div class="table-responsive">
                        <table class="table table-vcenter card-table">
                            <thead><tr><th>Value</th><th>Type</th><th>Notes</th><th>Added</th><th class="w-1"></th></tr></thead>
                            <tbody>
                            <?php foreach ($barcodes as $b): ?>
                                <tr>
                                    <td class="font-monospace"><a href="<?= e(url('assets/barcodes/labels', ['barcode' => $b['id']])) ?>"><img src="<?= e(url('assets/barcodes/' . $b['id'] . '/svg')) ?>" alt="<?= e($b['value']) ?>" loading="lazy" style="max-width:220px;max-height:72px;background:white"></a><div><?= e($b['value']) ?></div></td>
                                    <td><?= badge($b['type'], '#2fb344') ?></td>
                                    <td class="text-secondary"><?= e($b['notes'] ?? '') ?></td>
                                    <td class="text-secondary"><?= e(fmt_date($b['created_at'])) ?></td>
                                    <td><?= $canEdit ? post_button(url($self), '', 'trash', 'btn-sm btn-ghost-danger btn-icon', ['action' => 'barcode_remove', 'barcode_id' => $b['id']], 'Remove barcode ' . $b['value'] . '?') : '' ?></td>
                                </tr>
                            <?php endforeach; ?>
                            </tbody>
                        </table>
                    </div>
                <?php endif; ?>

            <?php elseif ($tab === 'groups'): ?>
                <?php $avail = array_diff_key(assets_group_options(), array_flip(array_column($groups, 'id'))); ?>
                <?php if ($canEdit && $avail): ?>
                    <div class="card-body border-bottom">
                        <form method="post" class="row g-2 align-items-end">
                            <?= csrf_field() ?>
                            <input type="hidden" name="action" value="group_add">
                            <div class="col"><?= form_select('group_id', 'Add to group', $avail, null, ['empty' => 'Choose a group…', 'required' => true, 'wrap_class' => 'mb-0']) ?></div>
                            <div class="col-auto"><button class="btn btn-primary" type="submit"><?= icon('plus') ?> Add</button></div>
                        </form>
                    </div>
                <?php endif; ?>
                <?php if (!$groups): ?>
                    <div class="card-body"><?= empty_state('Not in any package', 'Packages collect products and tagged stock, e.g. "Rig A".', 'stack-2', can('assets.create') ? btn('New package', url('assets/groups/new'), 'plus') : '') ?></div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($groups as $g): $gc = hex_color($g['color'], '#2fb344'); ?>
                            <div class="list-group-item d-flex align-items-center">
                                <span class="avatar avatar-sm me-3" style="background-color: <?= e($gc) ?>22; color: <?= e($gc) ?>"><?= icon('stack-2') ?></span>
                                <div class="flex-fill"><a href="<?= e(url('assets/groups/' . (int) $g['id'])) ?>" class="fw-bold text-reset"><?= e($g['name']) ?></a>
                                    <div class="small text-secondary"><?= (int) $g['n'] ?> asset<?= (int) $g['n'] === 1 ? '' : 's' ?><?= $g['description'] ? ' · ' . e($g['description']) : '' ?></div></div>
                                <?= $canEdit ? post_button(url($self), '', 'x', 'btn-sm btn-ghost-danger btn-icon', ['action' => 'group_remove', 'group_id' => $g['id']], 'Remove from ' . $g['name'] . '?') : '' ?>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>

            <?php elseif ($tab === 'files'): ?>
                <div class="card-body"><?= files_panel('asset', $id) ?></div>

            <?php else: ?>
                <?php if (!$log): ?>
                    <div class="card-body"><?= empty_state('No activity', 'Changes to this asset are logged here.', 'history') ?></div>
                <?php else: ?>
                    <div class="list-group list-group-flush">
                        <?php foreach ($log as $l): ?>
                            <div class="list-group-item">
                                <div class="row align-items-center">
                                    <div class="col-auto"><?= $l['user_id'] ? avatar($l) : '<span class="avatar avatar-sm">' . icon('robot') . '</span>' ?></div>
                                    <div class="col">
                                        <div><strong><?= e($l['user_id'] ? full_name($l) : 'System') ?></strong> <span class="badge bg-green-lt"><?= e($l['action']) ?></span></div>
                                        <?php if ($l['details']): ?><div class="small text-secondary text-break"><?= e(truncate($l['details'], 300)) ?></div><?php endif; ?>
                                    </div>
                                    <div class="col-auto text-secondary small" title="<?= e(fmt_date($l['created_at'], true)) ?>"><?= e(time_ago($l['created_at'])) ?></div>
                                </div>
                            </div>
                        <?php endforeach; ?>
                    </div>
                <?php endif; ?>
            <?php endif; ?>
        </div>
    </div>
</div>
