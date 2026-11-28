<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_lib.php';

page(['title' => 'Report library', 'actions' => btn('My custom reports', url('reports/custom'), 'adjustments')]);

$reports = reports_visible();
$favs = report_favourites();
$only = str_in('category', 60, 'get');
$byCategory = [];
foreach ($reports as $r) {
    if ($only === '' || $r['category'] === $only) {
        $byCategory[$r['category']][] = $r;
    }
}
$categories = array_unique(array_column($reports, 'category'));
?>
<div class="card mb-3">
    <div class="card-body">
        <div class="row g-2 align-items-center">
            <div class="col-md">
                <div class="input-icon">
                    <span class="input-icon-addon"><?= icon('search') ?></span>
                    <input type="search" class="form-control" placeholder="Search <?= count($reports) ?> reports…" data-filter=".report-item" autofocus>
                </div>
            </div>
            <div class="col-md-auto">
                <div class="btn-list">
                    <a href="<?= e(url('reports/library')) ?>" class="btn <?= $only === '' ? 'btn-primary' : '' ?>">All</a>
                    <?php foreach ($categories as $cat): $meta = report_category_meta($cat); ?>
                        <a href="<?= e(url('reports/library', ['category' => $cat])) ?>" class="btn <?= $only === $cat ? 'btn-primary' : '' ?>">
                            <?= icon($meta['icon'], 'me-1') ?><span style="<?= $only === $cat ? '' : 'color:' . e($meta['color']) ?>"><?= e($cat) ?></span>
                        </a>
                    <?php endforeach; ?>
                </div>
            </div>
        </div>
    </div>
</div>

<?php if (!$byCategory): ?>
    <div class="card"><div class="card-body"><?= empty_state('No reports', 'There are no reports here that you can run.', 'chart-bar-off', btn('Show all', url('reports/library'), '', 'btn')) ?></div></div>
<?php endif; ?>

<?php foreach ($byCategory as $cat => $list): $meta = report_category_meta($cat); ?>
    <div class="d-flex align-items-center mb-2 mt-3">
        <span class="avatar avatar-sm me-2" style="background:<?= e($meta['color']) ?>;color:<?= e(contrast_color($meta['color'])) ?>"><?= icon($meta['icon']) ?></span>
        <h3 class="m-0"><?= e($cat) ?></h3>
        <span class="text-secondary ms-2"><?= count($list) ?></span>
    </div>
    <div class="row row-cards mb-3">
        <?php foreach ($list as $r): ?>
            <div class="col-md-6 col-xl-4 report-item"><?= report_card($r, in_array($r['slug'], $favs, true)) ?></div>
        <?php endforeach; ?>
    </div>
<?php endforeach; ?>
