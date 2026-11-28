<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';

page([
    'title'   => 'Reports',
    'actions' => btn('My custom reports', url('reports/custom'), 'adjustments') . ' ' . btn('Documents', url('reports/documents'), 'files') . ' ' . btn('Templates', url('reports/templates'), 'template') . ' ' . btn('Report library', url('reports/library'), 'books', 'btn-primary'),
]);

$reports = reports_visible();
$byCategory = [];
foreach ($reports as $r) {
    $byCategory[$r['category']][] = $r;
}
$favs = array_values(array_filter(array_map('report_get', report_favourites()), fn ($r) => $r && report_can_run($r)));
$recent = report_recent();
?>
<div class="row row-deck row-cards mb-3">
    <div class="col-sm-6 col-lg-3"><?= stat_card('Reports available', count($reports), 'chart-bar', module_color('reports'), url('reports/library')) ?></div>
    <?php foreach ($byCategory as $cat => $list): $meta = report_category_meta($cat); ?>
        <div class="col-sm-6 col-lg-3"><?= stat_card($cat, count($list), $meta['icon'], $meta['color'], url('reports/library', ['category' => $cat]), count($list) === 1 ? 'report' : 'reports') ?></div>
    <?php endforeach; ?>
</div>

<div class="row row-cards">
    <div class="col-lg-8">
        <div class="card mb-3">
            <div class="card-header">
                <h3 class="card-title"><?= icon('star', 'me-2 text-yellow') ?>Favourites</h3>
            </div>
            <?php if (!$favs): ?>
                <div class="card-body"><?= empty_state('No favourites yet', 'Open a report and click the star to pin it here.', 'star') ?></div>
            <?php else: ?>
                <div class="card-body">
                    <div class="row row-cards">
                        <?php foreach ($favs as $r): ?>
                            <div class="col-md-6"><?= report_card($r, true) ?></div>
                        <?php endforeach; ?>
                    </div>
                </div>
            <?php endif; ?>
        </div>

        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('category', 'me-2') ?>Browse by category</h3></div>
            <div class="card-body">
                <div class="row row-cards">
                    <?php foreach ($byCategory as $cat => $list): $meta = report_category_meta($cat); ?>
                        <div class="col-md-6">
                            <div class="card card-sm h-100">
                                <div class="card-status-top" style="background:<?= e($meta['color']) ?>"></div>
                                <div class="card-body">
                                    <div class="d-flex align-items-center mb-2">
                                        <span class="avatar me-2" style="background:<?= e($meta['color']) ?>1f;color:<?= e($meta['color']) ?>"><?= icon($meta['icon'], 'icon') ?></span>
                                        <a class="h3 m-0 text-reset" href="<?= e(url('reports/library', ['category' => $cat])) ?>"><?= e($cat) ?></a>
                                        <span class="badge ms-auto" style="background:<?= e($meta['color']) ?>;color:<?= e(contrast_color($meta['color'])) ?>"><?= count($list) ?></span>
                                    </div>
                                    <div class="list-group list-group-flush">
                                        <?php foreach ($list as $r): ?>
                                            <a class="list-group-item list-group-item-action px-0 d-flex align-items-center" href="<?= e(report_url($r['slug'])) ?>">
                                                <?= icon($r['icon'], 'me-2') ?><?= e($r['title']) ?>
                                                <?= in_array($r['slug'], report_favourites(), true) ? '<span class="ms-auto text-yellow">' . icon('star-filled') . '</span>' : '' ?>
                                            </a>
                                        <?php endforeach; ?>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php endforeach; ?>
                    <?php if (!$byCategory): ?>
                        <div class="col-12"><?= empty_state('No reports available', 'You do not have access to any reports yet.', 'chart-bar-off') ?></div>
                    <?php endif; ?>
                </div>
            </div>
        </div>
    </div>

    <div class="col-lg-4">
        <div class="card">
            <div class="card-header"><h3 class="card-title"><?= icon('history', 'me-2') ?>Recently run</h3></div>
            <?php if (!$recent): ?>
                <div class="card-body"><?= empty_state('Nothing yet', 'Reports you run in this session appear here.', 'history') ?></div>
            <?php else: ?>
                <div class="list-group list-group-flush">
                    <?php foreach ($recent as $r): $d = $r['def']; ?>
                        <a class="list-group-item list-group-item-action" href="<?= e(report_url($d['slug'], (array) $r['query'])) ?>">
                            <div class="d-flex align-items-center">
                                <span class="avatar avatar-sm me-2" style="background:<?= e($d['color']) ?>1f;color:<?= e($d['color']) ?>"><?= icon($d['icon']) ?></span>
                                <div class="flex-fill text-truncate">
                                    <div class="fw-medium"><?= e($d['title']) ?></div>
                                    <div class="small text-secondary text-truncate"><?= e($r['summary'] ?: 'Default filters') ?></div>
                                </div>
                                <span class="small text-secondary ms-2 text-nowrap"><?= e(time_ago($r['at'])) ?></span>
                            </div>
                        </a>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>
        </div>
    </div>
</div>
