<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_documents.php';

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
$printExport = $_GET['export'] ?? null;
if (is_array($printExport) || in_array($printExport, ['print', 'pdf'], true)) {
    if (!is_array($printExport) || !isset($printExport['format']) || !is_string($printExport['format'])
        || !in_array($printExport['format'], ['print', 'pdf'], true)) {
        abort(422, 'Choose a supported report output.');
    }
    $format = $printExport['format'];
    if ($result === null) {
        abort(503, 'This report could not be run.');
    }
    if ($format === 'pdf') {
        require_perm('reports.export');
    }
    $key = $printExport['template'] ?? null;
    if (!is_string($key) || $key === '') {
        abort(422, 'Choose a report template.');
    }
    $template = document_template($key);
    if ($template['kind'] !== 'report') {
        abort(403, 'Choose a report template.');
    }
    header('Cache-Control: private, no-store');
    [$rows] = report_sort($result);
    $data = ['mode' => 'report', 'show' => $def['title'], 'business' => setting('business.name', 'RMS'),
        'business_address' => setting('business.address', ''), 'reference' => 'Generated ' . date('Y-m-d H:i:s'),
        'columns' => $result['columns'], 'rows' => $rows, 'totals' => $result['totals'], 'summary' => $result['summary'], 'report_money_authorized' => true,
        'filters' => $summaryText, 'note' => $result['note']];
    if ($format === 'pdf') {
        audit('report.export', 'report', null, ['slug' => $def['slug'], 'format' => 'pdf', 'filters' => $summaryText]);
        document_pdf($template['definition'], $data, $def['slug']);
    }
    page(['title' => $def['title'], 'layout' => false]);
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($def['title']) ?></title><style><?= file_get_contents(__DIR__ . '/documents.css') ?></style></head><body class="document-print">
    <div class="document-print-tools"><button type="button" id="report-print-button">Print / save as PDF</button></div>
    <?= document_render($template['definition'], $data) ?>
    <script nonce="<?= e(csp_nonce()) ?>">document.getElementById('report-print-button').addEventListener('click', () => window.print()); window.print();</script>
    </body></html>
    <?php
    return;
}
report_recent_push($def, $filterQuery, $summaryText);

$isFav = in_array($def['slug'], report_favourites(), true);
$actions = post_button(report_url($def['slug']), $isFav ? 'Favourite' : 'Add to favourites', $isFav ? 'star-filled' : 'star', $isFav ? 'btn-yellow' : 'btn-outline-yellow', ['action' => 'favourite'], null);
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
    <?php
    $reportTemplates = DB::all('SELECT id,name FROM document_templates WHERE kind=? ORDER BY name', ['report']);
    $defaultTemplate = document_default_key('report');
    ?>
    <form method="get" action="<?= e(url('reports/run')) ?>" target="_blank" class="card mb-3 d-print-none" data-no-loader>
        <div class="card-body d-flex flex-wrap gap-2 align-items-end">
            <?= report_print_inputs($def, $filters) ?>
            <div><label class="form-label" for="report-template">Print template</label><select class="form-select" id="report-template" name="export[template]"><option value="builtin:report">Built-in · Report</option><?php foreach ($reportTemplates as $template): ?><option value="<?= (int) $template['id'] ?>" <?= $defaultTemplate === (string) $template['id'] ? 'selected' : '' ?>><?= e($template['name']) ?></option><?php endforeach; ?></select></div>
            <button type="submit" class="btn" name="export[format]" value="print"><?= icon('printer') ?> Print / save PDF</button>
            <?php if (can('reports.export') && document_pdf_available()): ?><button type="submit" class="btn btn-primary" name="export[format]" value="pdf">Download PDF</button><?php endif; ?>
            <?php if (can('reports.templates')): ?><a class="btn" href="<?= e(url('reports/templates/edit', ['template' => $defaultTemplate,
                'preview_report_source' => 'standard:' . $def['slug'],
                'preview_report_filters' => json_encode($filterQuery + ['sort' => str_in('sort', 64, 'get'), 'dir' => str_in('dir', 4, 'get')], JSON_THROW_ON_ERROR)])) ?>">Edit default print layout</a><?php endif; ?>
        </div>
    </form>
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
