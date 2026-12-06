<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

if (is_post()) {
    if (!is_admin()) {
        abort(403, 'Only administrators can bulk delete products.');
    }
    $ids = ids_in('ids');
    if (!$ids || enum_in('bulk_action', ['delete'], '') !== 'delete') {
        flash('warning', 'Select some products and an action first.');
        back('assets/types');
    }
    $deleted = 0;
    $reasons = [];
    foreach ($ids as $id) {
        $reason = assets_purge_product($id);
        if ($reason === null) {
            $deleted++;
        } else {
            $reasons[] = $reason;
        }
    }
    $message = $deleted . ' product' . ($deleted === 1 ? '' : 's') . ' deleted with their stock';
    if ($reasons) {
        $message .= ', ' . count($reasons) . ' skipped: ' . implode(' ', array_slice($reasons, 0, 3))
            . (count($reasons) > 3 ? ' …and ' . (count($reasons) - 3) . ' more.' : '');
    } else {
        $message .= '.';
    }
    flash($reasons ? 'warning' : 'success', $message);
    back('assets/types');
}

$isAdmin = is_admin();
$view = enum_in('view', ['list', 'grid'], 'list', 'get');
page([
    'title'   => 'Catalogue · products / models',
    'actions' => '<div class="btn-list">'
        . '<div class="btn-group" role="group">'
        . '<a href="' . e(url_with(['view' => 'list', 'page' => null])) . '" class="btn btn-icon' . ($view === 'list' ? ' active' : '') . '" title="List view" aria-label="List view">' . icon('list') . '</a>'
        . '<a href="' . e(url_with(['view' => 'grid', 'page' => null])) . '" class="btn btn-icon' . ($view === 'grid' ? ' active' : '') . '" title="Grid view" aria-label="Grid view">' . icon('layout-grid') . '</a>'
        . '</div>'
        . btn('30-day availability', url('assets/availability'), 'calendar', 'btn-outline-primary')
        . (can('assets.create') ? btn('Import CSV', url('assets/types/import'), 'upload', 'btn-outline-primary') : '')
        . (can('assets.create') ? btn('New product / model', url('assets/types/new'), 'plus') : '')
        . '</div>',
]);

$q = trim((string) query('q', ''));
$cat = (int) query('category', 0);
$man = (int) query('manufacturer', 0);
$where = ['1 = 1'];
$params = [];
$productCodes = assets_product_code_map();
if ($q !== '') {
    $codeIds = array_keys(array_filter($productCodes, fn ($code) => stripos($code, $q) !== false));
    $where[] = '(t.name LIKE :q1 OR t.description LIKE :q2 OR m.name LIKE :q3 OR t.id IN (' . implode(',', $codeIds ?: [0]) . ')'
        . ' OR EXISTS (SELECT 1 FROM assets sa WHERE sa.asset_type_id = t.id AND sa.deleted_at IS NULL AND (sa.tag LIKE :q4 OR sa.serial LIKE :q5'
        . ' OR EXISTS (SELECT 1 FROM asset_barcodes sb WHERE sb.asset_id = sa.id AND sb.value LIKE :q6))))';
    $params += ['q1' => DB::like($q), 'q2' => DB::like($q), 'q3' => DB::like($q), 'q4' => DB::like($q), 'q5' => DB::like($q), 'q6' => DB::like($q)];
}
if ($cat > 0) {
    $where[] = 't.category_id IN (' . implode(',', assets_category_descendants($cat)) . ')';
} elseif (query('category') === 'none') {
    $where[] = 't.category_id IS NULL';
}
if ($man > 0) {
    $where[] = 't.manufacturer_id = :man';
    $params['man'] = $man;
}
$w = 'WHERE ' . implode(' AND ', $where);
$from = 'FROM asset_types t LEFT JOIN asset_categories c ON c.id = t.category_id LEFT JOIN manufacturers m ON m.id = t.manufacturer_id';
$sort = sort_sql([
    'name' => 't.name', 'category' => 'c.sort_order', 'manufacturer' => 'm.name', 'assets' => 'asset_count',
    'created' => 't.created_at',
] + (values_enabled() ? ['day_rate' => 't.day_rate', 'value' => 't.value'] : []), 'name');
$p = paginate(
    "SELECT COUNT(*) $from $w",
    "SELECT t.*, c.name AS cat, c.color, c.icon, m.name AS man,
            (SELECT COALESCE(SUM(a.quantity), 0) FROM assets a WHERE a.asset_type_id = t.id AND a.deleted_at IS NULL AND a.archived = 0) AS asset_count
       $from $w {$sort[0]}, t.name",
    $params,
    $view === 'grid' ? 24 : 25
);
$stockLimit = 50;
$stock = [];
if ($view === 'list' && $p['rows']) {
    $pageIds = implode(',', array_map(fn ($t) => (int) $t['id'], $p['rows']));
    foreach (DB::all(
        'SELECT a.id, a.asset_type_id, a.tag, a.serial, a.quantity, a.archived, l.name AS location,
                (SELECT b.value FROM asset_barcodes b WHERE b.asset_id = a.id ORDER BY b.id LIMIT 1) AS barcode, '
            . assets_flag_sql('a.id') . ' AS flag_level, ' . assets_out_now_sql('a.id') . ' AS out_now
           FROM assets a LEFT JOIN locations l ON l.id = a.storage_location_id
          WHERE a.deleted_at IS NULL AND a.asset_type_id IN (' . $pageIds . ')
          ORDER BY a.asset_type_id, a.archived, a.tag'
    ) as $a) {
        $stock[(int) $a['asset_type_id']][] = $a;
    }
}
$stockMatches = static function (array $a) use ($q): bool {
    if ($q === '') { return false; }
    foreach (['tag', 'serial', 'barcode'] as $k) {
        if ($a[$k] !== null && stripos((string) $a[$k], $q) !== false) { return true; }
    }
    return false;
};
$catOptions = ['' => 'All categories (with children)', 'none' => 'Uncategorised'] + assets_category_options();
$manOptions = ['' => 'All manufacturers'] + assets_manufacturer_options();
?>
<div class="card mb-3">
    <div class="card-body">
        <form method="get" class="row g-2 align-items-center" data-no-loader>
            <input type="hidden" name="view" value="<?= e($view) ?>">
            <div class="col-12 col-lg">
                <div class="input-icon">
                    <span class="input-icon-addon"><?= icon('search') ?></span>
                    <input type="search" name="q" value="<?= e($q) ?>" class="form-control" placeholder="Search product, code, manufacturer, or stock tag / serial / barcode…">
                </div>
            </div>
            <div class="col-sm-6 col-lg-3">
                <?= form_select('category', '', $catOptions, query('category', ''), ['autosubmit' => true, 'wrap_class' => 'mb-0']) ?>
            </div>
            <div class="col-sm-6 col-lg-3">
                <?= form_select('manufacturer', '', $manOptions, $man ?: '', ['autosubmit' => true, 'wrap_class' => 'mb-0']) ?>
            </div>
            <div class="col-auto"><button class="btn" type="submit"><?= icon('filter') ?> Filter</button></div>
            <?php if ($q !== '' || $cat || $man || query('category') === 'none'): ?>
                <div class="col-auto"><a href="<?= e(url('assets/types', ['view' => $view])) ?>" class="btn btn-link">Reset</a></div>
            <?php endif; ?>
        </form>
    </div>
</div>

<?php if (!$p['rows']): ?>
    <div class="card"><div class="card-body"><?= empty_state('No products found', $q || $cat || $man ? 'Try a different search or filter.' : 'Products describe models of equipment. Stock records describe the units or quantity you own.', 'category', can('assets.create') ? btn('New product / model', url('assets/types/new'), 'plus') : '') ?></div></div>
<?php elseif ($view === 'grid'): ?>
    <div class="row row-cards">
        <?php foreach ($p['rows'] as $t): $c = hex_color($t['color'], '#868e96'); ?>
            <div class="col-sm-6 col-lg-4 col-xl-3">
                <a href="<?= e(url('assets/types/' . (int) $t['id'])) ?>" class="card card-link card-link-pop text-reset text-decoration-none h-100">
                    <div class="card-status-top" style="background: <?= e($c) ?>"></div>
                    <div class="card-body">
                        <div class="d-flex align-items-center mb-3">
                            <?= assets_cat_avatar($t['icon'], $t['color'], 'lg') ?>
                            <div class="ms-auto text-end">
                                <div class="h2 m-0"><?= (int) $t['asset_count'] ?></div>
                                <div class="small text-secondary"><?= e($t['tracking_mode']) ?> · units owned</div>
                            </div>
                        </div>
                        <h3 class="card-title mb-1 text-truncate" title="<?= e($t['name']) ?>"><?= e($t['name']) ?></h3>
                        <div class="text-secondary small text-break"><?= e($productCodes[(int) $t['id']]) ?></div>
                        <div class="text-secondary small mb-2"><?= e($t['man'] ?: 'No manufacturer') ?></div>
                        <?= assets_cat_badge($t['cat'], $t['color'], $t['icon']) ?>
                    </div>
                    <?php if (values_enabled()): ?><div class="card-footer d-flex small text-secondary">
                        <span><?= icon('calendar-dollar', 'me-1') ?><?= e(money($t['day_rate'])) ?>/day</span>
                        <span class="ms-auto"><?= icon('shield-dollar', 'me-1') ?><?= e(money($t['value'])) ?></span>
                    </div><?php endif; ?>
                </a>
            </div>
        <?php endforeach; ?>
    </div>
    <div class="card mt-3"><?= pagination($p) ?></div>
<?php else: ?>
    <div class="card">
        <?php if ($isAdmin): ?>
        <form method="post" id="bulk-form" data-confirm="Permanently delete the selected products and all of their stock? Products in packages, components or show orders, and stock with show or maintenance history, are skipped.">
            <?= csrf_field() ?>
            <input type="hidden" name="bulk_action" value="delete">
            <div class="card-header gap-2 flex-wrap">
                <span class="text-secondary"><?= icon('checkbox', 'me-1') ?>With selected:</span>
                <button type="submit" class="btn btn-sm btn-danger"><?= icon('trash') ?> Delete selected</button>
                <span class="ms-auto text-secondary small"><?= (int) $p['total'] ?> product<?= $p['total'] === 1 ? '' : 's' ?></span>
            </div>
        <?php endif; ?>
        <div class="table-responsive">
            <table class="table table-vcenter card-table table-hover">
                <thead><tr>
                    <?php if ($isAdmin): ?><th class="w-1"><input class="form-check-input m-0 align-middle" type="checkbox" data-check-all aria-label="Select all"></th><?php endif; ?>
                    <?= sort_th('Name', 'name', $sort) ?>
                    <?= sort_th('Category', 'category', $sort) ?>
                    <?= sort_th('Manufacturer', 'manufacturer', $sort) ?>
                    <?php if (values_enabled()): ?>
                    <?= sort_th('Day rate', 'day_rate', $sort, 'text-end') ?>
                    <?= sort_th('Value', 'value', $sort, 'text-end') ?>
                    <?php endif; ?>
                    <?= sort_th('Units owned', 'assets', $sort, 'text-end') ?>
                    <th class="w-1"></th>
                </tr></thead>
                <tbody>
                <?php foreach ($p['rows'] as $t):
                    $units = $stock[(int) $t['id']] ?? [];
                    $hit = $q !== '' && array_filter($units, $stockMatches);
                ?>
                    <tr>
                        <?php if ($isAdmin): ?><td><input class="form-check-input m-0 align-middle" type="checkbox" name="ids[]" value="<?= (int) $t['id'] ?>" aria-label="Select <?= e($t['name']) ?>"></td><?php endif; ?>
                        <td><a href="<?= e(url('assets/types/' . (int) $t['id'])) ?>" class="d-flex align-items-center text-reset">
                            <span class="me-2"><?= assets_cat_avatar($t['icon'], $t['color']) ?></span>
                            <span><span class="fw-bold"><?= e($t['name']) ?></span>
                                <span class="d-block small text-secondary text-break"><?= e($productCodes[(int) $t['id']]) ?></span>
                                <?php if ($t['description']): ?><span class="d-block small text-secondary"><?= e(truncate($t['description'], 70)) ?></span><?php endif; ?></span></a></td>
                        <td><?= assets_cat_badge($t['cat'], $t['color'], $t['icon']) ?></td>
                        <td class="text-secondary"><?= e($t['man'] ?? '—') ?></td>
                        <?php if (values_enabled()): ?>
                        <td class="text-end"><?= e(money($t['day_rate'])) ?></td>
                        <td class="text-end"><?= e(money($t['value'])) ?></td>
                        <?php endif; ?>
                        <td class="text-end">
                            <?php if ($units): ?>
                                <button type="button" class="btn btn-sm btn-ghost-secondary px-2" data-stock-toggle="<?= (int) $t['id'] ?>" aria-expanded="<?= $hit ? 'true' : 'false' ?>" aria-controls="stock-<?= (int) $t['id'] ?>" title="Show stock">
                                    <span class="badge bg-green-lt me-1"><?= (int) $t['asset_count'] ?></span><?= icon('chevron-down', 'stock-toggle-icon') ?>
                                </button>
                            <?php else: ?><span class="badge bg-green-lt"><?= (int) $t['asset_count'] ?></span><?php endif; ?>
                            <div class="small text-secondary"><?= e($t['tracking_mode']) ?></div></td>
                        <td>
                            <div class="dropdown">
                                <button type="button" class="btn btn-sm btn-icon" data-bs-toggle="dropdown" aria-label="Actions"><?= icon('dots-vertical') ?></button>
                                <div class="dropdown-menu dropdown-menu-end">
                                    <a class="dropdown-item" href="<?= e(url('assets/types/' . (int) $t['id'])) ?>"><?= icon('eye', 'dropdown-item-icon') ?>Open</a>
                                    <?php if (can('assets.edit')): ?><a class="dropdown-item" href="<?= e(url('assets/types/' . (int) $t['id'] . '/edit')) ?>"><?= icon('edit', 'dropdown-item-icon') ?>Edit</a><?php endif; ?>
                                    <?php if (can('assets.create')): ?><a class="dropdown-item" href="<?= e(url('assets/items/new', ['type' => (int) $t['id']])) ?>"><?= icon('plus', 'dropdown-item-icon') ?>Add asset</a><?php endif; ?>
                                    <a class="dropdown-item" href="<?= e(url('assets/types/' . (int) $t['id'], ['tab' => 'assets'])) ?>"><?= icon('box', 'dropdown-item-icon') ?>Manage stock</a>
                                </div>
                            </div>
                        </td>
                    </tr>
                    <?php if ($units): ?>
                    <tr class="stock-row bg-body-tertiary<?= $hit ? '' : ' d-none' ?>" id="stock-<?= (int) $t['id'] ?>" data-stock-for="<?= (int) $t['id'] ?>">
                        <td colspan="<?= ($isAdmin ? 1 : 0) + 5 + (values_enabled() ? 2 : 0) ?>" class="p-0">
                            <table class="table table-sm table-vcenter mb-0 stock-subtable">
                                <thead><tr><th class="ps-5">Stock tag</th><th>Serial</th><th>Barcode</th><?php if ($t['tracking_mode'] !== 'serial'): ?><th class="text-end">Qty</th><?php endif; ?><th>Location</th><th>Status</th><th class="w-1"></th></tr></thead>
                                <tbody>
                                <?php foreach (array_slice($units, 0, $stockLimit) as $a): ?>
                                    <tr class="<?= $a['archived'] ? 'opacity-50' : '' ?><?= $stockMatches($a) ? ' table-active' : '' ?>">
                                        <td class="ps-5"><a href="<?= e(url('assets/items/' . (int) $a['id'])) ?>" class="fw-bold"><?= icon('tag', 'me-1') ?><?= e($a['tag']) ?></a></td>
                                        <td class="text-secondary"><?= e($a['serial'] ?? '—') ?></td>
                                        <td class="text-secondary font-monospace small"><?= e($a['barcode'] ?? '—') ?></td>
                                        <?php if ($t['tracking_mode'] !== 'serial'): ?><td class="text-end"><?= (int) $a['quantity'] ?></td><?php endif; ?>
                                        <td class="text-secondary"><?= e($a['location'] ?? '—') ?></td>
                                        <td><?= assets_status_badges($a) ?></td>
                                        <td class="text-nowrap">
                                            <a href="<?= e(url('assets/items/' . (int) $a['id'])) ?>" class="btn btn-sm">Open</a>
                                            <?php if (can('assets.edit')): ?><a href="<?= e(url('assets/items/' . (int) $a['id'] . '/edit')) ?>" class="btn btn-sm btn-icon btn-ghost-secondary" title="Edit stock" aria-label="Edit <?= e($a['tag']) ?>"><?= icon('edit') ?></a><?php endif; ?>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                                </tbody>
                            </table>
                            <div class="d-flex gap-2 px-5 py-2 small">
                                <?php if (count($units) > $stockLimit): ?><span class="text-secondary">Showing <?= $stockLimit ?> of <?= count($units) ?> stock records.</span><?php endif; ?>
                                <a href="<?= e(url('assets/types/' . (int) $t['id'], ['tab' => 'assets'])) ?>"><?= icon('list-check', 'me-1') ?>Manage stock</a>
                                <?php if (can('assets.create')): ?><a href="<?= e(url('assets/items/new', ['type' => (int) $t['id']])) ?>"><?= icon('plus', 'me-1') ?>Add stock</a><?php endif; ?>
                            </div>
                        </td>
                    </tr>
                    <?php endif; ?>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($isAdmin): ?></form><?php endif; ?>
        <?= pagination($p) ?>
    </div>
    <script nonce="<?= e(csp_nonce()) ?>">
    <?php if ($isAdmin): ?>
    document.addEventListener('change', function (e) {
        if (!e.target.matches('[data-check-all]')) { return; }
        document.querySelectorAll('#bulk-form input[name="ids[]"]').forEach(function (c) { c.checked = e.target.checked; });
    });
    <?php endif; ?>
    document.addEventListener('click', function (e) {
        var btn = e.target.closest('[data-stock-toggle]');
        if (!btn) { return; }
        var row = document.getElementById('stock-' + btn.getAttribute('data-stock-toggle'));
        if (!row) { return; }
        var open = row.classList.toggle('d-none') === false;
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    });
    </script>
<?php endif; ?>
