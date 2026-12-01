<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';
require_once __DIR__ . '/_dates.php';

$dateError = '';
$days = [];
$startInput = is_string($_GET['start'] ?? '') ? $_GET['start'] ?? '' : '';
$endInput = is_string($_GET['end'] ?? '') ? $_GET['end'] ?? '' : '';
try {
    $range = assets_availability_dates($_GET['start'] ?? '', $_GET['end'] ?? '');
    ['start' => $start, 'end' => $end, 'days' => $days] = $range;
} catch (InvalidArgumentException $error) {
    $dateError = $error->getMessage();
}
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
// Hierarchy order (parents before children, siblings by sort order) so category groups never split oddly.
$categoryPaths = assets_category_path_map();
$categoryOrder = array_map('intval', array_column(assets_category_rows(), 'id'));
$orderSql = $categoryOrder ? 't.category_id IS NULL, FIELD(t.category_id, ' . implode(',', $categoryOrder) . '), ' : 't.category_id IS NULL, ';
$p = $dateError ? ['rows' => []] : paginate("SELECT COUNT(*) FROM asset_types t $w",
    "SELECT t.id, t.name, t.tracking_mode, t.category_id, c.name AS category
       FROM asset_types t LEFT JOIN asset_categories c ON c.id = t.category_id $w ORDER BY {$orderSql}t.name, t.id", $params, 20);
$ids = array_map('intval', array_column($p['rows'], 'id'));
$stock = [];
$allocations = [];
$shows = $dateError ? [] : DB::all(
    'SELECT p.id, p.name FROM projects p LEFT JOIN project_statuses ps ON ps.id = p.status_id
     WHERE (p.deleted_at IS NULL AND COALESCE(ps.is_cancelled, 0) = 0 AND COALESCE(ps.assets_released, 0) = 0
       AND ((p.start_at <= ? AND p.end_at >= ?) OR p.start_at IS NULL OR p.end_at IS NULL))
       OR EXISTS (SELECT 1 FROM project_assets held WHERE held.project_id = p.id
                  AND (held.prepared_quantity > held.returned_quantity OR held.picked_quantity > held.returned_quantity))
     ORDER BY p.start_at, p.name',
    [$end . ' 23:59:59', $start . ' 00:00:00']
);
if ($show && !in_array($show, array_column($shows, 'id'))) {
    $shows = array_merge($shows, DB::all('SELECT id, name FROM projects WHERE id = ?', [$show]));
}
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
$today = date('Y-m-d');
$columns = count($days) + 1;
/** Cell state: unlimited, ok, low (≤ 25% of usable stock left), zero or short. */
$cellState = function (bool $untracked, int $usable, int $available): string {
    if ($untracked) {
        return 'unlimited';
    }
    if ($available < 0) {
        return 'short';
    }
    if ($available === 0) {
        return 'zero';
    }
    return $available <= max(1, (int) ceil($usable * 0.25)) ? 'low' : 'ok';
};
page(['title' => 'Stock availability', 'menu' => 'availability', 'actions' => btn('Products / models', url('assets/types'), 'category', 'btn-outline-primary')]);
?>
<div id="availability-panel" data-today="<?= e($today) ?>" data-login="<?= e(url('login', ['next' => '/assets/availability'])) ?>">
<div class="d-flex align-items-center justify-content-between gap-2 mb-3 availability-toolbar">
    <div><h3 class="mb-0">Daily stock forecast</h3><div id="availability-summary" class="text-secondary small" aria-live="polite" tabindex="-1"><?= $dateError ? 'Choose valid dates to view availability.' : e($start . ($start === $end ? '' : ' — ' . $end) . ' · ' . count($days) . (count($days) === 1 ? ' day' : ' days')) ?></div></div>
    <div class="btn-list">
        <button type="button" class="btn btn-outline-secondary availability-filter-toggle" id="availability-filter-toggle" aria-controls="availability-filters" aria-expanded="false"><?= icon('filter') ?> Filters</button>
        <button type="button" class="btn btn-outline-secondary" id="availability-fullscreen" aria-controls="availability-panel" aria-pressed="false"><?= icon('arrows-maximize') ?><span>Full screen</span></button>
    </div>
</div>
<div id="availability-status" class="alert alert-danger" role="alert" hidden></div>
<div id="availability-content" class="availability-content">
<div class="card mb-3 availability-filters" id="availability-filters"><div class="card-body">
    <?php if ($dateError): ?><div class="alert alert-danger" role="alert"><?= e($dateError) ?></div><?php endif; ?>
    <form method="get" action="<?= e(url('assets/availability')) ?>" class="row g-2 align-items-end" id="availability-filter-form">
        <div class="col-sm-6 col-lg-3"><?= form_input('start', 'Start date', $startInput, ['type' => 'date', 'min' => '0001-01-01', 'max' => '9999-12-31']) ?></div>
        <div class="col-sm-6 col-lg-3"><?= form_input('end', 'End date (inclusive)', $endInput, ['type' => 'date', 'min' => '0001-01-01', 'max' => '9999-12-31']) ?></div>
        <div class="col-lg-6 mb-3">
            <div class="form-label">Quick range from start date (or today)</div>
            <div class="btn-list" aria-label="Date range presets"><?php foreach ([30, 60, 90, 180, 365] as $length): ?><button type="button" class="btn btn-sm btn-outline-secondary" data-availability-days="<?= $length ?>"><?= $length ?> days</button><?php endforeach; ?></div>
        </div>
        <div class="col-12 text-secondary small mb-2">Start only searches one day. Leave both dates blank for the next 90 days. Maximum 366 days, including both dates.</div>
        <div class="col-md-4"><?= form_input('q', 'Search products, tags, serials or barcodes', $q, ['type' => 'search']) ?></div>
        <div class="col-md-4"><?= form_select('category', 'Category (including children)', assets_category_options(), $category, ['empty' => 'All categories', 'attrs' => ['data-no-ts' => true]]) ?></div>
        <div class="col-md-4"><?= form_select('product', 'Product / model', assets_type_options(), $product, ['empty' => 'All products', 'attrs' => ['data-no-ts' => true]]) ?></div>
        <div class="col-md-4"><?= form_select('tracking', 'Tracking', assets_tracking_modes(), $tracking, ['empty' => 'All tracking modes', 'attrs' => ['data-no-ts' => true]]) ?></div>
        <div class="col-md-4"><?= form_select('show', 'Products used on show', array_column($shows, 'name', 'id'), $show, ['empty' => 'All shows', 'attrs' => ['data-no-ts' => true]]) ?></div>
        <div class="col-md-4 mb-3"><button class="btn btn-primary" type="submit">Apply filters</button> <a class="btn btn-link" data-availability-reset href="<?= e(url('assets/availability')) ?>">Reset</a></div>
    </form>
    <details class="text-secondary availability-explainer"><summary>How to read this forecast</summary><p class="mt-2 mb-0">Products are grouped by category. Each cell shows the quantity available that day (large number) and the shows using stock. Maintenance-blocked stock is excluded. During show dates, demand is the greater of planned (required + spare) and outstanding allocations, never both added together. Prepared / picked stock remains occupied on all days until actually returned, even outside show dates. All shows contribute even when filtering. Untracked products are unlimited. Dates are inclusive; this is a conservative day-level forecast, not hourly scheduling.</p></details>
</div></div>
<style>
#availability-panel .availability-legend { display: flex; flex-wrap: wrap; gap: .35rem 1rem; align-items: center; font-size: .8125rem; }
#availability-panel .availability-legend .availability-swatch { display: inline-block; width: 1.1rem; height: 1.1rem; border-radius: 4px; vertical-align: -.2rem; margin-right: .35rem; border: 1px solid var(--tblr-border-color); }
#availability-panel .availability-grid > .table-responsive { max-height: 75vh; overflow: auto; position: relative; }
#availability-panel .availability-num { position: relative; }
#availability-panel.availability-expanded .availability-grid > .table-responsive { max-height: none; }
#availability-panel .availability-swatch.availability-weekend { background: rgba(120, 130, 150, .16); }
#availability-panel .availability-table { border-collapse: separate; border-spacing: 0; margin: 0; font-size: .8125rem; }
#availability-panel .availability-table th, #availability-panel .availability-table td { border-bottom: 1px solid var(--tblr-border-color); border-right: 1px solid var(--tblr-border-color-translucent, rgba(0,0,0,.06)); padding: .35rem .4rem; }
#availability-panel .availability-table thead th { position: sticky; top: 0; z-index: 3; background: var(--tblr-bg-surface, #fff); text-align: center; white-space: nowrap; font-weight: 600; text-transform: none; letter-spacing: 0; line-height: 1.15; min-width: 4.25rem; box-shadow: inset 0 -2px 0 var(--tblr-border-color); }
#availability-panel .availability-table thead th .availability-dow { display: block; font-size: .6875rem; color: var(--tblr-secondary); text-transform: uppercase; }
#availability-panel .availability-table thead th .availability-dom { display: block; font-size: 1rem; }
#availability-panel .availability-table thead th .availability-mon { display: block; font-size: .6875rem; color: var(--tblr-secondary); }
#availability-panel .availability-table .availability-product { position: sticky; left: 0; z-index: 2; background: var(--tblr-bg-surface, #fff); min-width: 15rem; max-width: 18rem; overflow-wrap: anywhere; box-shadow: inset -2px 0 0 var(--tblr-border-color); text-align: left; }
#availability-panel .availability-table thead th.availability-product { z-index: 4; vertical-align: bottom; }
#availability-panel .availability-table .availability-weekend { background-color: rgba(120, 130, 150, .08); }
#availability-panel .availability-table thead th.availability-weekend { background: var(--tblr-bg-surface-secondary, #f6f8fb); }
#availability-panel .availability-table .availability-week-start { border-left: 2px solid var(--tblr-border-color); }
#availability-panel .availability-table thead th.availability-today { background: var(--tblr-primary); color: #fff; }
#availability-panel .availability-table thead th.availability-today span { color: #fff; }
#availability-panel .availability-table td.availability-today { box-shadow: inset 2px 0 0 var(--tblr-primary), inset -2px 0 0 var(--tblr-primary); }
#availability-panel .availability-category th { background: var(--tblr-bg-surface-tertiary, #eef2f7); padding: .45rem .5rem; font-weight: 700; font-size: .8125rem; border-top: 2px solid var(--tblr-border-color); }
#availability-panel .availability-category .availability-category-label { position: sticky; left: .5rem; display: inline-flex; align-items: center; gap: .4rem; }
#availability-panel .availability-cell { text-align: center; vertical-align: top; min-width: 4.25rem; }
#availability-panel .availability-num { display: block; font-size: 1.05rem; font-weight: 700; line-height: 1.2; border-radius: 4px; padding: .15rem .25rem; font-variant-numeric: tabular-nums; }
#availability-panel .state-ok .availability-num, #availability-panel .availability-swatch.state-ok { background: rgba(47, 179, 68, .16); color: #1b7a2c; }
#availability-panel .state-low .availability-num, #availability-panel .availability-swatch.state-low { background: rgba(245, 159, 0, .22); color: #8a5a00; }
#availability-panel .state-zero .availability-num, #availability-panel .availability-swatch.state-zero { background: rgba(214, 57, 57, .14); color: #b02a2a; }
#availability-panel .state-short .availability-num, #availability-panel .availability-swatch.state-short { background: #d63939; color: #fff; }
#availability-panel .state-unlimited .availability-num, #availability-panel .availability-swatch.state-unlimited { background: rgba(120, 130, 150, .12); color: var(--tblr-secondary); }
[data-bs-theme="dark"] #availability-panel .state-ok .availability-num { color: #7ee08f; }
[data-bs-theme="dark"] #availability-panel .state-low .availability-num { color: #ffd166; }
[data-bs-theme="dark"] #availability-panel .state-zero .availability-num { color: #ff8a8a; }
#availability-panel .availability-use { display: block; font-size: .6875rem; color: var(--tblr-secondary); white-space: nowrap; margin-top: .15rem; }
#availability-panel .availability-shows { display: block; font-size: .6875rem; line-height: 1.25; margin-top: .15rem; text-align: left; max-width: 8rem; }
#availability-panel .availability-shows a { display: block; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
/* Up to a month: columns share the available width exactly instead of forcing a wide scroll. */
#availability-panel .availability-table.availability-fit { table-layout: fixed; width: 100%; min-width: calc(11rem + var(--availability-days, 31) * 2.1rem); }
#availability-panel .availability-fit thead th, #availability-panel .availability-fit .availability-cell { min-width: 0; }
#availability-panel .availability-fit th, #availability-panel .availability-fit td { padding: .3rem .15rem; }
#availability-panel .availability-fit col.availability-product-col { width: 13rem; }
#availability-panel .availability-fit .availability-product { min-width: 0; max-width: none; padding-left: .5rem; padding-right: .5rem; }
#availability-panel .availability-fit thead th .availability-dow, #availability-panel .availability-fit thead th .availability-mon { font-size: .625rem; overflow: hidden; text-overflow: clip; }
#availability-panel .availability-fit .availability-num { font-size: .9375rem; padding: .1rem 0; }
#availability-panel .availability-fit .availability-use, #availability-panel .availability-fit .availability-shows { max-width: 100%; overflow: hidden; text-overflow: ellipsis; }
@media print {
    #availability-panel .availability-grid > .table-responsive { max-height: none; overflow: visible; }
    #availability-panel .availability-table thead th, #availability-panel .availability-table .availability-product { position: static; }
}
</style>
<div class="card availability-grid">
<?php if ($dateError): ?>
    <div class="card-body"><?= empty_state('Dates need attention', 'Correct the dates above and apply filters.', 'calendar') ?></div>
<?php elseif (!$p['rows']): ?>
    <div class="card-body"><?= empty_state('No products found', 'Try a different search or filter.', 'calendar') ?></div>
<?php else: ?>
    <div class="card-body py-2 border-bottom availability-legend" aria-label="Legend">
        <strong>Legend:</strong>
        <span><span class="availability-swatch state-ok"></span>Available</span>
        <span><span class="availability-swatch state-low"></span>Low (≤ 25% of usable stock left)</span>
        <span><span class="availability-swatch state-zero"></span>None left</span>
        <span><span class="availability-swatch state-short"></span>Short (over-booked)</span>
        <span><span class="availability-swatch state-unlimited"></span>Untracked / unlimited</span>
        <span><span class="availability-swatch availability-weekend"></span>Weekend</span>
        <span class="text-secondary">Big number = available that day; “used” = allocated / planned.</span>
    </div>
    <div class="table-responsive">
        <?php $fit = count($days) <= 31; ?>
        <table class="table table-vcenter card-table availability-table<?= $fit ? ' availability-fit' : '' ?>"<?= $fit ? ' style="--availability-days: ' . count($days) . '"' : '' ?>>
            <?php if ($fit): ?><colgroup><col class="availability-product-col"><?php foreach ($days as $day): ?><col><?php endforeach; ?></colgroup><?php endif; ?>
            <thead><tr>
                <th class="availability-product" scope="col">Product / model<div class="small text-secondary fw-normal">Usable stock</div></th>
                <?php foreach ($days as $day):
                    $weekend = (int) date('N', strtotime($day)) >= 6;
                    $classes = trim(($weekend ? 'availability-weekend ' : '') . ($day === $today ? 'availability-today ' : '') . (date('N', strtotime($day)) === '1' ? 'availability-week-start' : ''));
                    ?>
                    <th scope="col" class="<?= e($classes) ?>" title="<?= e(date('l j F Y', strtotime($day))) ?>">
                        <span class="availability-dow"><?= e($day === $today ? 'Today' : date('D', strtotime($day))) ?></span>
                        <span class="availability-dom"><?= e(date('j', strtotime($day))) ?></span>
                        <span class="availability-mon"><?= e(date('M', strtotime($day))) ?></span>
                    </th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php $currentCategory = false;
            foreach ($p['rows'] as $type):
                $categoryId = $type['category_id'] === null ? null : (int) $type['category_id'];
                if ($categoryId !== $currentCategory):
                    $currentCategory = $categoryId;
                    $categoryLabel = $categoryId !== null ? ($categoryPaths[$categoryId]['path'] ?? ($type['category'] ?: 'Uncategorised')) : 'Uncategorised';
                    ?>
                    <tr class="availability-category"><th colspan="<?= $columns ?>" scope="colgroup"><span class="availability-category-label"><?= icon('folder') ?><?= e($categoryLabel) ?></span></th></tr>
                <?php endif;
                $total = (int) ($stock[$type['id']]['total'] ?? 0);
                $blocked = (int) ($stock[$type['id']]['blocked'] ?? 0);
                $usable = $total - $blocked;
                $untracked = $type['tracking_mode'] === 'untracked';
                $rows = array_filter($allocations, fn ($r) => (int) $r['asset_type_id'] === (int) $type['id']);
                ?>
                <tr>
                    <th scope="row" class="availability-product fw-normal">
                        <a class="fw-bold" href="<?= e(url('assets/types/' . $type['id'])) ?>"><?= e($type['name']) ?></a>
                        <div class="small font-monospace text-secondary text-break"><?= e($productCodes[(int) $type['id']] ?? '') ?></div>
                        <div class="small"><?php if ($untracked): ?><span class="badge bg-secondary-lt">Unlimited</span><?php else: ?><strong><?= $usable ?></strong> usable <span class="text-secondary">· <?= $total ?> owned · <?= $blocked ?> blocked</span><?php endif; ?> <span class="text-secondary">· <?= e($type['tracking_mode']) ?></span></div>
                    </th>
                    <?php foreach ($days as $day):
                        $demand = assets_day_allocations($rows, $day);
                        $occupied = array_sum(array_column($demand, 'occupied'));
                        $available = $usable - $occupied;
                        $state = $cellState($untracked, $usable, $available);
                        $weekend = (int) date('N', strtotime($day)) >= 6;
                        $classes = 'availability-cell state-' . $state . ($weekend ? ' availability-weekend' : '') . ($day === $today ? ' availability-today' : '') . (date('N', strtotime($day)) === '1' ? ' availability-week-start' : '');
                        $tip = date('D j M', strtotime($day)) . ': ' . ($untracked ? 'unlimited' : $available . ' available of ' . $usable) . ', ' . $occupied . ' allocated / planned';
                        foreach ($demand as $allocation) { $tip .= "\n" . $allocation['show_name'] . ' × ' . (int) $allocation['occupied']; }
                        ?>
                        <td class="<?= e($classes) ?>" title="<?= e($tip) ?>">
                            <span class="availability-num"><?= $untracked ? '∞' : $available ?><span class="visually-hidden"> available</span></span>
                            <?php if ($occupied > 0): ?><span class="availability-use"><?= $occupied ?> used</span><?php endif; ?>
                            <?php if ($demand): ?>
                                <span class="availability-shows">
                                    <?php foreach (array_slice($demand, 0, 2) as $allocation): ?>
                                        <a href="<?= e(url('projects/shows/' . (int) $allocation['project_id'], ['tab' => 'order'])) ?>"><?= e($allocation['show_name']) ?> ×<?= (int) $allocation['occupied'] ?></a>
                                    <?php endforeach; ?>
                                    <?php if (count($demand) > 2): ?><span class="text-secondary">+<?= count($demand) - 2 ?> more</span><?php endif; ?>
                                </span>
                            <?php endif; ?>
                        </td>
                    <?php endforeach; ?>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
    </div>
    <?= pagination($p) ?>
<?php endif; ?>
</div>
</div>
</div>
    <script nonce="<?= e(csp_nonce()) ?>">
    (function () {
        var panel = document.getElementById('availability-panel');
        var button = document.getElementById('availability-fullscreen');
        var filterButton = document.getElementById('availability-filter-toggle');
        var content = document.getElementById('availability-content');
        var summary = document.getElementById('availability-summary');
        var status = document.getElementById('availability-status');
        var previousOverflow = '';
        var requestId = 0;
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
        async function refresh(target) {
            var address = new URL(target, window.location.href);
            if (address.origin !== window.location.origin ||
                address.pathname.replace(/\/+$/, '') !== window.location.pathname.replace(/\/+$/, '')) { return; }
            var id = ++requestId;
            panel.setAttribute('aria-busy', 'true');
            status.hidden = true;
            try {
                var response = await fetch(address.href, {credentials: 'same-origin', redirect: 'error', headers: {'Accept': 'application/json'}});
                if (response.status === 401) {
                    var login = panel.dataset.login || '/';
                    if (login.charAt(0) !== '/' || login.charAt(1) === '/' || login.indexOf('\\') !== -1) { login = '/'; }
                    var destination = new URL(login, window.location.origin);
                    if (destination.origin !== window.location.origin) { destination = new URL('/', window.location.origin); }
                    window.location.assign(destination.href);
                    return;
                }
                if (!response.ok) { throw new Error('Request failed'); }
                var next = new DOMParser().parseFromString(await response.text(), 'text/html');
                var nextContent = next.getElementById('availability-content');
                var nextSummary = next.getElementById('availability-summary');
                if (!nextContent || !nextSummary) { throw new Error('Availability response missing'); }
                if (id !== requestId) { return; }
                nextContent.querySelectorAll('script').forEach(function (script) { script.remove(); });
                content.replaceChildren(...nextContent.childNodes);
                summary.textContent = nextSummary.textContent;
                window.history.replaceState(null, '', address.href);
                content.scrollTop = 0;
                summary.focus({preventScroll: true});
            } catch (error) {
                if (id === requestId) {
                    status.textContent = 'Could not update availability. Your previous results are unchanged. Please try again or reload the page.';
                    status.hidden = false;
                }
            } finally {
                if (id === requestId) { panel.setAttribute('aria-busy', 'false'); }
            }
        }
        panel.addEventListener('submit', function (event) {
            var form = event.target;
            if (form.id !== 'availability-filter-form' || !active()) { return; }
            event.preventDefault();
            var address = new URL(form.action, window.location.href);
            address.search = new URLSearchParams(new FormData(form)).toString();
            refresh(address.href);
        });
        panel.addEventListener('click', function (event) {
            var preset = event.target.closest('[data-availability-days]');
            if (preset) {
                var form = document.getElementById('availability-filter-form');
                var first = form.elements.namedItem('start');
                var last = form.elements.namedItem('end');
                if (!first.reportValidity()) { return; }
                var start = first.value || panel.dataset.today;
                var end = new Date(start + 'T00:00:00Z');
                end.setUTCDate(end.getUTCDate() + Number(preset.dataset.availabilityDays) - 1);
                if (!Number.isFinite(end.getTime()) || end.getUTCFullYear() > 9999) {
                    status.textContent = 'This preset goes beyond the supported end date (9999-12-31). Choose an earlier start date.';
                    status.hidden = false;
                    return;
                }
                first.value = start;
                last.value = end.toISOString().slice(0, 10);
                status.hidden = true;
                return;
            }
            var link = event.target.closest('a[data-availability-reset], .pagination a');
            if (!link || !active() || event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) { return; }
            event.preventDefault();
            if (link.closest('.disabled, .active') || link.getAttribute('href') === '#') { return; }
            refresh(link.href);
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
