<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

$start = date('Y-m-d');
$end = date('Y-m-d', strtotime($start . ' +29 days'));
$q = str_in('q', 120, 'get');
$category = id_in('category', 'get');
$product = id_in('product', 'get');
$show = id_in('show', 'get');
$tracking = enum_in('tracking', array_keys(assets_tracking_modes()), '', 'get');
$params = [];
$where = ['1 = 1'];
$productCodes = assets_product_code_map();
if ($q !== '') {
    $codeIds = array_map('intval', array_keys(array_filter($productCodes, fn ($code) => stripos($code, $q) !== false)));
    $where[] = '(t.name LIKE :q1 OR t.description LIKE :q2 OR t.id IN (' . implode(',', $codeIds ?: [0]) . ') OR EXISTS (SELECT 1 FROM assets sa LEFT JOIN asset_barcodes sb ON sb.asset_id = sa.id WHERE sa.asset_type_id = t.id AND sa.deleted_at IS NULL AND (sa.tag LIKE :q3 OR sa.serial LIKE :q4 OR sb.value LIKE :q5)))';
    foreach (range(1, 5) as $i) { $params['q' . $i] = DB::like($q); }
}
if ($category) {
    $where[] = 't.category_id IN (' . implode(',', assets_category_descendants($category)) . ')';
}
if ($product) {
    $where[] = 't.id = :product';
    $params['product'] = $product;
}
if ($tracking !== '') {
    $where[] = 't.tracking_mode = :tracking';
    $params['tracking'] = $tracking;
}
if ($show) {
    $where[] = '(EXISTS (SELECT 1 FROM project_order_lines ol WHERE ol.project_id = :show1 AND ol.asset_type_id = t.id) OR EXISTS (SELECT 1 FROM project_assets pa JOIN assets a ON a.id = pa.asset_id WHERE pa.project_id = :show2 AND a.asset_type_id = t.id))';
    $params += ['show1' => $show, 'show2' => $show];
}
$w = 'WHERE ' . implode(' AND ', $where);
$p = paginate("SELECT COUNT(*) FROM asset_types t $w",
    "SELECT t.id, t.name, t.tracking_mode, c.name AS category
       FROM asset_types t LEFT JOIN asset_categories c ON c.id = t.category_id $w ORDER BY c.sort_order, t.name, t.id", $params, 20);
$ids = array_map('intval', array_column($p['rows'], 'id'));
$stock = [];
$allocations = [];
$shows = DB::all(
    'SELECT p.id, p.name FROM projects p LEFT JOIN project_statuses ps ON ps.id = p.status_id
     WHERE (p.deleted_at IS NULL AND COALESCE(ps.is_cancelled, 0) = 0 AND COALESCE(ps.assets_released, 0) = 0
       AND ((p.start_at <= ? AND p.end_at >= ?) OR p.start_at IS NULL OR p.end_at IS NULL))
       OR EXISTS (SELECT 1 FROM project_assets held WHERE held.project_id = p.id
                  AND (held.prepared_quantity > held.returned_quantity OR held.picked_quantity > held.returned_quantity))
     ORDER BY p.start_at, p.name',
    [$end . ' 23:59:59', $start . ' 00:00:00']
);
if ($ids) {
    $in = implode(',', $ids);
    $stock = array_column(DB::all(
        'SELECT a.asset_type_id, SUM(a.quantity) AS total,
                SUM(CASE WHEN COALESCE(' . assets_flag_sql('a.id') . ', 0) = 2 THEN a.quantity ELSE 0 END) AS blocked
         FROM assets a WHERE a.deleted_at IS NULL AND a.archived = 0 AND a.asset_type_id IN (' . $in . ') GROUP BY a.asset_type_id'
    ), null, 'asset_type_id');
    $allocations = DB::all(
        'SELECT d.project_id, d.asset_type_id, p.name AS show_name, p.start_at, p.end_at,
                SUM(d.planned) AS planned, SUM(d.allocated) AS allocated, SUM(d.held) AS held,
                CASE WHEN p.deleted_at IS NULL AND COALESCE(ps.is_cancelled, 0) = 0 AND COALESCE(ps.assets_released, 0) = 0 THEN 1 ELSE 0 END AS live
           FROM (
               SELECT ol.project_id, ol.asset_type_id, ol.required_quantity + ol.spare_quantity AS planned, 0 AS allocated, 0 AS held
                 FROM project_order_lines ol WHERE ol.asset_type_id IN (' . $in . ')
               UNION ALL
               SELECT pa.project_id, a.asset_type_id, 0 AS planned, GREATEST(pa.quantity - pa.returned_quantity, 0) AS allocated,
                      GREATEST(pa.prepared_quantity, pa.picked_quantity) - LEAST(pa.returned_quantity, GREATEST(pa.prepared_quantity, pa.picked_quantity)) AS held
                 FROM project_assets pa JOIN assets a ON a.id = pa.asset_id WHERE a.asset_type_id IN (' . $in . ')
           ) d JOIN projects p ON p.id = d.project_id LEFT JOIN project_statuses ps ON ps.id = p.status_id
          WHERE (p.deleted_at IS NULL AND COALESCE(ps.is_cancelled, 0) = 0 AND COALESCE(ps.assets_released, 0) = 0
            AND ((p.start_at <= ? AND p.end_at >= ?) OR p.start_at IS NULL OR p.end_at IS NULL)) OR d.held > 0
          GROUP BY d.project_id, d.asset_type_id, p.name, p.start_at, p.end_at, p.deleted_at, ps.is_cancelled, ps.assets_released ORDER BY p.start_at, p.name',
        [$end . ' 23:59:59', $start . ' 00:00:00']
    );
}
$days = [];
for ($i = 0; $i < 30; $i++) { $days[] = date('Y-m-d', strtotime($start . ' +' . $i . ' days')); }
page(['title' => '30-day availability', 'menu' => 'availability', 'actions' => btn('Products / models', url('assets/types'), 'category', 'btn-outline-primary')]);
?>
<div id="availability-panel">
<div class="d-flex align-items-center justify-content-between gap-2 mb-3 availability-toolbar">
    <h3 class="mb-0">Daily stock forecast</h3>
    <div class="btn-list">
        <button type="button" class="btn btn-outline-secondary availability-filter-toggle" id="availability-filter-toggle" aria-controls="availability-filters" aria-expanded="false"><?= icon('filter') ?> Filters</button>
        <button type="button" class="btn btn-outline-secondary" id="availability-fullscreen" aria-controls="availability-panel" aria-pressed="false"><?= icon('arrows-maximize') ?><span>Full screen</span></button>
    </div>
</div>
<div class="card mb-3 availability-filters" id="availability-filters"><div class="card-body">
    <form method="get" class="row g-2 align-items-end">
        <div class="col-md-4"><?= form_input('q', 'Search products, tags, serials or barcodes', $q, ['type' => 'search']) ?></div>
        <div class="col-md-4"><?= form_select('category', 'Category (including children)', assets_category_options(), $category, ['empty' => 'All categories']) ?></div>
        <div class="col-md-4"><?= form_select('product', 'Product / model', assets_type_options(), $product, ['empty' => 'All products']) ?></div>
        <div class="col-md-4"><?= form_select('tracking', 'Tracking', assets_tracking_modes(), $tracking, ['empty' => 'All tracking modes']) ?></div>
        <div class="col-md-4"><?= form_select('show', 'Products used on show', array_column($shows, 'name', 'id'), $show, ['empty' => 'All shows']) ?></div>
        <div class="col-md-4 mb-3"><button class="btn btn-primary" type="submit">Filter</button> <a class="btn btn-link" href="<?= e(url('assets/availability')) ?>">Reset</a></div>
    </form>
    <p class="text-secondary mb-0 availability-explainer">Daily forecast from <?= e($start) ?> to <?= e($end) ?>. Each cell shows available quantity and show allocations. Maintenance-blocked stock is excluded. During show dates, demand is the greater of planned (required + spare) and outstanding allocations, never both added together. Prepared / picked stock remains occupied on all days until actually returned, even outside show dates. All shows contribute even when filtering. Untracked products are unlimited. Dates are inclusive; this is a conservative day-level forecast, not hourly scheduling.</p>
</div></div>
<div class="card availability-grid">
<?php if (!$p['rows']): ?>
    <div class="card-body"><?= empty_state('No products found', 'Try a different search or filter.', 'calendar') ?></div>
<?php else: ?>
    <div class="table-responsive">
        <table class="table table-vcenter card-table table-bordered">
            <thead><tr><th>Product / model</th><th>Usable stock</th><?php foreach ($days as $day): ?><th style="min-width:140px"><?= e(date('D j M', strtotime($day))) ?></th><?php endforeach; ?></tr></thead>
            <tbody>
            <?php foreach ($p['rows'] as $type):
                $total = (int) ($stock[$type['id']]['total'] ?? 0);
                $blocked = (int) ($stock[$type['id']]['blocked'] ?? 0);
                $usable = $total - $blocked;
                $untracked = $type['tracking_mode'] === 'untracked';
                $rows = array_filter($allocations, fn ($r) => (int) $r['asset_type_id'] === (int) $type['id']);
                ?>
                <tr>
                    <td><div class="small font-monospace text-break"><?= e($productCodes[(int) $type['id']] ?? '') ?></div><a href="<?= e(url('assets/types/' . $type['id'])) ?>"><?= e($type['name']) ?></a><div class="small text-secondary"><?= e($type['category'] ?: 'Uncategorised') ?> · <?= e($type['tracking_mode']) ?></div></td>
                    <td><?= $untracked ? 'Unlimited' : $usable ?><div class="small text-secondary"><?= $total ?> owned · <?= $blocked ?> blocked</div></td>
                    <?php foreach ($days as $day):
                        $demand = assets_day_allocations($rows, $day);
                        $occupied = array_sum(array_column($demand, 'occupied'));
                        $available = $usable - $occupied;
                        ?>
                        <td class="align-top">
                            <strong class="<?= !$untracked && $available < 0 ? 'text-danger' : 'text-success' ?>"><?= $untracked ? 'Unlimited' : $available ?> available</strong>
                            <div class="small text-secondary"><?= $occupied ?> allocated / planned</div>
                            <?php foreach ($demand as $allocation): ?>
                                <div class="small"><a href="<?= e(url('projects/shows/' . (int) $allocation['project_id'], ['tab' => 'order'])) ?>"><?= e($allocation['show_name']) ?></a> × <?= (int) $allocation['occupied'] ?></div>
                            <?php endforeach; ?>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <div class="card-footer"><?= pagination($p) ?></div>
<?php endif; ?>
</div>
</div>
    <script nonce="<?= e(csp_nonce()) ?>">
    (function () {
        var panel = document.getElementById('availability-panel');
        var button = document.getElementById('availability-fullscreen');
        var filterButton = document.getElementById('availability-filter-toggle');
        var previousOverflow = '';
        function active() {
            return document.fullscreenElement === panel || panel.classList.contains('availability-fullscreen-fallback');
        }
        function update() {
            var expanded = active();
            panel.classList.toggle('availability-expanded', expanded);
            button.setAttribute('aria-pressed', expanded ? 'true' : 'false');
            button.querySelector('span').textContent = expanded ? 'Exit full screen' : 'Full screen';
            button.querySelector('i').className = 'ti ti-arrows-' + (expanded ? 'minimize' : 'maximize');
            filterButton.setAttribute('aria-expanded', expanded && panel.classList.contains('availability-show-filters') ? 'true' : 'false');
        }
        function fallback(enabled) {
            if (enabled) {
                previousOverflow = document.body.style.overflow;
                document.body.style.overflow = 'hidden';
            } else {
                document.body.style.overflow = previousOverflow;
            }
            panel.classList.toggle('availability-fullscreen-fallback', enabled);
            update();
        }
        button.addEventListener('click', async function () {
            if (panel.classList.contains('availability-fullscreen-fallback')) {
                fallback(false);
            } else if (document.fullscreenElement === panel) {
                await document.exitFullscreen();
            } else if (panel.requestFullscreen) {
                try { await panel.requestFullscreen(); update(); }
                catch (error) { fallback(true); }
            } else {
                fallback(true);
            }
        });
        filterButton.addEventListener('click', function () {
            panel.classList.toggle('availability-show-filters');
            update();
        });
        document.addEventListener('fullscreenchange', update);
        document.addEventListener('keydown', function (event) {
            if (event.key === 'Escape' && panel.classList.contains('availability-fullscreen-fallback')) {
                fallback(false);
                button.focus();
            }
        });
    })();
    </script>
