<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';

$def = report_get(str_in('r', 80, 'get')) ?? abort(404, 'That report does not exist.');
if (!report_can_run($def)) {
    abort(403);
}

if (is_post() && input('action') === 'favourite') {
    if (!csrf_valid()) {
        abort(419);
    }
    $on = report_toggle_favourite($def['slug']);
    flash('success', $on ? 'Added to your favourites.' : 'Removed from your favourites.');
    back('reports/run?r=' . $def['slug']);
}

$filters = report_filter_values($def);
$filterQuery = report_filter_query($def, $filters);
$summaryText = report_filter_summary($def, $filters);
try {
    $result = report_run($def, $filters);
} catch (Throwable $e) {
    error_log('Report ' . $def['slug'] . ' failed: ' . $e->getMessage());
    $result = null;
}

if ($result !== null && query('export') === 'csv') {
    audit('report.export', 'report', null, ['slug' => $def['slug'], 'filters' => $summaryText]);
    report_export_csv($def, $result);
}
report_recent_push($def, $filterQuery, $summaryText);

$isFav = in_array($def['slug'], report_favourites(), true);
$actions = post_button(report_url($def['slug']), $isFav ? 'Favourite' : 'Add to favourites', $isFav ? 'star-filled' : 'star', $isFav ? 'btn-yellow' : 'btn-outline-yellow', ['action' => 'favourite'], null)
    . ' <a href="#" class="btn" data-print>' . icon('printer') . ' Print</a>';
if (can('reports.export') && $result !== null) {
    $actions .= ' ' . btn('Export CSV', url_with(['export' => 'csv']), 'file-spreadsheet', 'btn-primary', ['data-no-loader' => true]);
}
page([
    'title'    => $def['title'],
    'pretitle' => 'Reports · ' . $def['category'],
    'subtitle' => $def['description'],
    'back'     => url('reports/library'),
    'menu'     => 'library',
    'libs'     => ['apexcharts'],
    'actions'  => $actions,
]);
?>
<?php if ($def['filters']): ?>
    <div class="card mb-3 d-print-none">
        <div class="card-status-top" style="background:<?= e($def['color']) ?>"></div>
        <form method="get" action="<?= e(url('reports/run')) ?>">
            <input type="hidden" name="r" value="<?= e($def['slug']) ?>">
            <div class="card-body pb-0"><?= report_filter_fields($def, $filters) ?></div>
            <div class="card-footer d-flex">
                <a href="<?= e(report_url($def['slug'])) ?>" class="btn btn-link">Reset</a>
                <button type="submit" class="btn btn-primary ms-auto"><?= icon('player-play') ?> Run report</button>
            </div>
        </form>
    </div>
<?php endif; ?>

<div class="d-none d-print-block mb-3">
    <div class="text-secondary"><?= e(setting('business.name', 'RMS')) ?> · generated <?= e(fmt_date(date('Y-m-d H:i:s'), true)) ?></div>
    <?php if ($summaryText !== ''): ?><div><?= e($summaryText) ?></div><?php endif; ?>
</div>

<?php if ($result === null): ?>
    <div class="alert alert-danger"><?= icon('alert-triangle', 'me-2') ?>This report could not be run. The error has been logged. Please tell an administrator.</div>
<?php else: ?>
    <?php if ($result['summary']): ?>
        <div class="row row-deck row-cards mb-3">
            <?php foreach ($result['summary'] as $s): ?>
                <div class="col-sm-6 col-lg"><?= stat_card((string) ($s['label'] ?? $s[0] ?? ''), (string) ($s['value'] ?? $s[1] ?? ''), (string) ($s['icon'] ?? $s[2] ?? 'chart-bar'), (string) ($s['color'] ?? $s[3] ?? $def['color'])) ?></div>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($result['chart'] && $result['rows']): ?>
        <div class="card mb-3">
            <div class="card-body"><div data-chart="<?= e(json_encode($result['chart'], JSON_UNESCAPED_UNICODE)) ?>"></div></div>
        </div>
    <?php endif; ?>

    <div class="card">
        <div class="card-header">
            <h3 class="card-title"><?= icon($def['icon'], 'me-2') ?>Results</h3>
            <div class="card-actions"><span class="badge bg-secondary-lt"><?= count($result['rows']) ?> row<?= count($result['rows']) === 1 ? '' : 's' ?></span></div>
        </div>
        <?= report_table($result) ?>
        <?php if ($result['note'] !== ''): ?>
            <div class="card-footer text-secondary small"><?= icon('info-circle', 'me-1') ?><?= e($result['note']) ?></div>
        <?php endif; ?>
    </div>
<?php endif; ?>
