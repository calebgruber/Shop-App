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

if (is_post() && input('action') === 'delete') {
    require_perm('assets.delete');
    $n = (int) DB::value('SELECT COUNT(*) FROM assets WHERE asset_type_id = ?', [$typeId]);
    if ($n > 0) {
        flash('danger', 'This type still has ' . $n . ' asset' . ($n === 1 ? '' : 's') . ' (including deleted ones) and cannot be deleted.');
        redirect('assets/types/' . $typeId);
    }
    DB::delete('asset_types', ['id' => $typeId]);
    audit('asset_type.delete', 'asset_type', $typeId, ['name' => $type['name']]);
    flash('success', 'Asset type deleted.');
    redirect('assets/types');
}

$tab = enum_in('tab', ['assets', 'projects', 'files'], 'assets', 'get');
$actions = '';
if (can('assets.create')) {
    $actions .= btn('Add asset', url('assets/items/new', ['type' => $typeId]), 'plus', 'btn-primary');
}
if (can('assets.edit')) {
    $actions .= btn('Edit', url('assets/types/' . $typeId . '/edit'), 'edit', 'btn-outline-primary');
}
if (can('assets.delete')) {
    $actions .= post_button(url('assets/types/' . $typeId), 'Delete', 'trash', 'btn-outline-danger', ['action' => 'delete'], 'Delete this asset type? This is only possible when it has no assets.');
}
page([
    'title'    => $type['name'],
    'pretitle' => $type['cat'] ?? 'Catalogue',
    'back'     => url('assets/types'),
    'menu'     => 'types',
    'actions'  => '<div class="btn-list">' . $actions . '</div>',
]);

$assets = DB::all(
    'SELECT a.*, l.name AS location, ' . assets_flag_sql('a.id') . ' AS flag_level, ' . assets_out_now_sql('a.id') . ' AS out_now
       FROM assets a LEFT JOIN locations l ON l.id = a.storage_location_id
      WHERE a.asset_type_id = ? AND a.deleted_at IS NULL ORDER BY a.archived, a.tag',
    [$typeId]
);
$active = count(array_filter($assets, fn ($a) => !$a['archived']));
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
                <div class="flex-fill text-center p-3 border-end"><div class="h2 m-0"><?= $active ?></div><div class="small text-secondary">active assets</div></div>
                <div class="flex-fill text-center p-3"><div class="h2 m-0"><?= count($projects) ?></div><div class="small text-secondary">recent projects</div></div>
            </div>
            <div class="card-body border-top">
                <div class="datagrid">
                    <div class="datagrid-item"><div class="datagrid-title">Day rate</div><div class="datagrid-content"><?= e(money($type['day_rate'])) ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Week rate</div><div class="datagrid-content"><?= e(money($type['week_rate'])) ?></div></div>
                    <div class="datagrid-item"><div class="datagrid-title">Value</div><div class="datagrid-content"><?= e(money($type['value'])) ?></div></div>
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
                ], $tab) ?>
            </div>
            <?php if ($tab === 'files'): ?>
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
                <div class="card-body"><?= empty_state('No assets of this type', 'Add the individual items you own, each with its own tag.', 'box', can('assets.create') ? btn('Add asset', url('assets/items/new', ['type' => $typeId]), 'plus') : '') ?></div>
            <?php else: ?>
                <div class="card-body border-bottom py-2">
                    <div class="input-icon"><span class="input-icon-addon"><?= icon('search') ?></span>
                        <input type="search" class="form-control form-control-sm" placeholder="Filter these assets…" data-filter="#type-assets tbody tr"></div>
                </div>
                <div class="table-responsive">
                    <table class="table table-vcenter card-table table-hover" id="type-assets">
                        <thead><tr><th>Tag</th><th>Serial</th><th>Storage location</th><th>Status</th><th class="w-1"></th></tr></thead>
                        <tbody>
                        <?php foreach ($assets as $a): ?>
                            <tr class="<?= $a['archived'] ? 'opacity-50' : '' ?>">
                                <td><a href="<?= e(url('assets/items/' . (int) $a['id'])) ?>" class="fw-bold"><?= icon('tag', 'me-1') ?><?= e($a['tag']) ?></a></td>
                                <td class="text-secondary"><?= e($a['serial'] ?? '—') ?></td>
                                <td><?= $a['location'] ? icon('map-pin', 'me-1') . e($a['location']) : '<span class="text-secondary">—</span>' ?></td>
                                <td><?= assets_status_badges($a) ?></td>
                                <td><?= btn('Open', url('assets/items/' . (int) $a['id']), '', 'btn-sm') ?></td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
