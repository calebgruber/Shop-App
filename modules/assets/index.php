<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';

// A shared product code must not arbitrarily select one stock row.
$find = str_in('find', 120, 'get');
if ($find !== '') {
    $hits = DB::all(
        'SELECT DISTINCT a.id,a.asset_type_id,t.tracking_mode,(a.serial = :q0) AS serial_match
           FROM assets a JOIN asset_types t ON t.id=a.asset_type_id LEFT JOIN asset_barcodes b ON b.asset_id = a.id
          WHERE a.deleted_at IS NULL AND (a.tag = :q1 OR a.serial = :q2 OR b.value = :q3)
          ORDER BY a.id',
        ['q0'=>$find, 'q1' => $find, 'q2' => $find, 'q3' => $find]
    );
    if (count($hits) === 1) {
        redirect('assets/items/' . (int)$hits[0]['id']);
    }
    if (count($hits)>1 && count(array_unique(array_column($hits,'asset_type_id')))===1
        && !in_array('serial',array_column($hits,'tracking_mode'),true)
        && !array_filter($hits,fn($hit)=>(bool)$hit['serial_match'])) {
        redirect('assets/types/' . (int)$hits[0]['asset_type_id']);
    }
    redirect('assets/items', ['q' => $find, 'state'=>'all']);
}

$color = module_color('assets');
page([
    'title'   => 'Inventory overview',
    'libs'    => ['apexcharts'],
    'actions' => '<div class="btn-list">'
        . btn('30-day availability', url('assets/availability'), 'calendar', 'btn-outline-primary')
        . (can('assets.create') ? btn('New product / model', url('assets/types/new'), 'category-plus', 'btn-outline-primary') . btn('Add stock', url('assets/items/new'), 'plus') : '')
        . '</div>',
]);

$typeCount = (int) DB::value('SELECT COUNT(*) FROM asset_types');
$assetCount = (int) DB::value('SELECT COALESCE(SUM(quantity), 0) FROM assets WHERE deleted_at IS NULL AND archived = 0');
$totalValue = (float) DB::value(
    'SELECT COALESCE(SUM(x.eff_value * x.quantity), 0) FROM (SELECT a.quantity, ' . asset_rate_sql() . '
       FROM assets a JOIN asset_types t ON t.id = a.asset_type_id
      WHERE a.deleted_at IS NULL AND a.archived = 0) x'
);
$outNow = (int) DB::value('SELECT COUNT(*) FROM assets a WHERE a.deleted_at IS NULL AND ' . assets_out_now_sql('a.id'));
$flagged = (int) DB::value('SELECT COUNT(*) FROM assets a WHERE a.deleted_at IS NULL AND COALESCE(' . assets_flag_sql('a.id') . ', 0) > 0');

$byCat = DB::all(
    'SELECT COALESCE(c.name, \'Uncategorised\') AS name, COALESCE(c.color, \'#868e96\') AS color, COALESCE(c.icon, \'box\') AS icon,
            SUM(a.quantity) AS n, COALESCE(SUM(COALESCE(a.value, t.value) * a.quantity), 0) AS value
       FROM assets a JOIN asset_types t ON t.id = a.asset_type_id
  LEFT JOIN asset_categories c ON c.id = t.category_id
      WHERE a.deleted_at IS NULL AND a.archived = 0
   GROUP BY c.id, c.name, c.color, c.icon, c.sort_order
   ORDER BY c.sort_order IS NULL, c.sort_order, c.name'
);
$donut = [
    'chart'  => ['type' => 'donut', 'height' => 300],
    'series' => array_map(fn ($r) => (int) $r['n'], $byCat),
    'labels' => array_column($byCat, 'name'),
    'colors' => array_map(fn ($r) => hex_color($r['color'], '#868e96'), $byCat),
    'legend' => ['position' => 'bottom'],
    'dataLabels' => ['enabled' => true],
    'plotOptions' => ['pie' => ['donut' => ['size' => '65%', 'labels' => ['show' => true, 'total' => ['show' => true, 'label' => 'Assets']]]]],
];
$bar = [
    'chart'  => ['type' => 'bar', 'height' => 300],
    'series' => [['name' => 'Replacement value', 'data' => array_map(fn ($r) => round((float) $r['value'], 2), $byCat)]],
    'xaxis'  => ['categories' => array_column($byCat, 'name')],
    'colors' => array_map(fn ($r) => hex_color($r['color'], '#868e96'), $byCat),
    'plotOptions' => ['bar' => ['distributed' => true, 'borderRadius' => 4, 'columnWidth' => '55%']],
    'legend' => ['show' => false],
];

$recent = DB::all(
    'SELECT a.id, a.tag, a.serial, a.created_at, t.name AS type_name, c.name AS cat, c.color, c.icon
       FROM assets a JOIN asset_types t ON t.id = a.asset_type_id
  LEFT JOIN asset_categories c ON c.id = t.category_id
      WHERE a.deleted_at IS NULL ORDER BY a.created_at DESC, a.id DESC LIMIT 8'
);
$topTypes = DB::all(
    'SELECT t.id, t.name, c.color, c.icon, SUM(a.quantity) AS n
       FROM asset_types t LEFT JOIN asset_categories c ON c.id = t.category_id
       JOIN assets a ON a.asset_type_id = t.id AND a.deleted_at IS NULL AND a.archived = 0
   GROUP BY t.id, t.name, c.color, c.icon ORDER BY n DESC, t.name LIMIT 6'
);
$maxTop = $topTypes ? max(array_map(fn ($r) => (int) $r['n'], $topTypes)) : 1;
?>
<div class="row row-cards">
    <div class="col-12">
        <div class="card card-md" style="background: linear-gradient(135deg, <?= e($color) ?>22, transparent)">
            <div class="card-body">
                <div class="row align-items-center g-3">
                    <div class="col-md-5">
                        <h2 class="mb-1"><?= icon('scan', 'me-2') ?>Find an asset</h2>
                        <div class="text-secondary">Type or scan a tag, serial number or barcode to jump straight to it.</div>
                    </div>
                    <div class="col-md-7">
                        <form method="get" action="<?= e(url('assets')) ?>">
                            <div class="input-group input-group-lg input-group-flat">
                                <span class="input-group-text"><?= icon('barcode') ?></span>
                                <input type="search" name="find" class="form-control" placeholder="e.g. <?= e(next_asset_tag()) ?>" autofocus required maxlength="120">
                                <button class="btn btn-primary" type="submit"><?= icon('arrow-right') ?> Go</button>
                            </div>
                        </form>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>
<div class="row row-deck row-cards mt-0">
    <div class="col-sm-6 col-lg-4 col-xxl"><?= stat_card('Products / models', $typeCount, 'category', $color, url('assets/types')) ?></div>
    <div class="col-sm-6 col-lg-4 col-xxl"><?= stat_card('Individual assets', $assetCount, 'box', '#4299e1', url('assets/items')) ?></div>
    <?php if (values_enabled()): ?><div class="col-sm-6 col-lg-4 col-xxl"><?= stat_card('Total value', money($totalValue), 'cash', '#ae3ec9', '', 'Replacement value of active assets') ?></div><?php endif; ?>
    <div class="col-sm-6 col-lg-4 col-xxl"><?= stat_card('Out on projects', $outNow, 'truck-delivery', '#f76707', '', 'Right now') ?></div>
    <div class="col-sm-6 col-lg-4 col-xxl"><?= stat_card('Flagged by maintenance', $flagged, 'flag', '#d63939', can('maintenance.view') ? url('maintenance/jobs') : '') ?></div>
</div>
<div class="row row-deck row-cards mt-0">
    <div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('chart-donut', 'me-2') ?>Assets by category</h3></div>
            <div class="card-body">
                <?php if (!$byCat): ?>
                    <?= empty_state('No stock yet', 'Add products and stock to see the breakdown.', 'chart-donut') ?>
                <?php else: ?>
                    <div data-chart='<?= e(json_encode($donut)) ?>'></div>
                <?php endif; ?>
            </div>
        </div>
    </div>
    <?php if (values_enabled()): ?><div class="col-lg-6">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('chart-bar', 'me-2') ?>Value by category</h3></div>
            <div class="card-body">
                <?php if (!$byCat): ?>
                    <?= empty_state('Nothing to chart', 'Asset values will appear here.', 'chart-bar') ?>
                <?php else: ?>
                    <div data-chart='<?= e(json_encode($bar)) ?>'></div>
                <?php endif; ?>
            </div>
        </div>
    </div><?php endif; ?>

    <div class="col-lg-7">
        <div class="card">
            <div class="card-header">
                <h3 class="card-title"><?= icon('clock', 'me-2') ?>Recently added</h3>
                <div class="card-actions"><a href="<?= e(url('assets/items', ['sort' => 'created', 'dir' => 'desc'])) ?>" class="btn btn-sm">View all</a></div>
            </div>
            <?php if (!$recent): ?>
                <div class="card-body"><?= empty_state('No stock yet', 'Create a product / model, then add individual units or bulk quantity.', 'box', can('assets.create') ? btn('Add stock', url('assets/items/new'), 'plus') : '') ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($recent as $r): ?>
                        <a href="<?= e(url('assets/items/' . (int) $r['id'])) ?>" class="list-group-item list-group-item-action">
                            <div class="row align-items-center">
                                <div class="col-auto"><?= assets_cat_avatar($r['icon'], $r['color']) ?></div>
                                <div class="col text-truncate">
                                    <div class="fw-bold"><?= e($r['tag']) ?> <span class="fw-normal text-secondary">· <?= e($r['type_name']) ?></span></div>
                                    <div class="small text-secondary"><?= $r['serial'] ? 'S/N ' . e($r['serial']) . ' · ' : '' ?>added <?= e(time_ago($r['created_at'])) ?></div>
                                </div>
                                <div class="col-auto"><?= assets_cat_badge($r['cat'], $r['color'], $r['icon']) ?></div>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('trophy', 'me-2') ?>Largest stock</h3></div>
            <?php if (!$topTypes): ?>
                <div class="card-body"><?= empty_state('No stock yet', 'Products with the most stock appear here.', 'category') ?></div>
            <?php else: ?>
                <div class="card-body">
                    <?php foreach ($topTypes as $t): $pct = (int) round((int) $t['n'] / $maxTop * 100); ?>
                        <div class="mb-3">
                            <div class="d-flex mb-1">
                                <a href="<?= e(url('assets/types/' . (int) $t['id'])) ?>" class="text-reset"><?= icon($t['icon'] ?: 'box', 'me-1') ?><?= e($t['name']) ?></a>
                                <span class="ms-auto fw-bold"><?= (int) $t['n'] ?></span>
                            </div>
                            <div class="progress progress-sm"><div class="progress-bar" style="width: <?= $pct ?>%; background-color: <?= e(hex_color($t['color'], '#2fb344')) ?>" role="progressbar" aria-valuenow="<?= $pct ?>" aria-valuemin="0" aria-valuemax="100"></div></div>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
