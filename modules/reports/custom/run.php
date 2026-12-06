<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_custom.php';
if (!can('reports.view')) {
    abort(403);
}
$report = custom_report_get(!empty($GLOBALS['APP_ROUTE']['ids']) ? route_id() : (int_in('id', null, 'get') ?? abort(400)));
$result = null;
$error = '';
try {
    $result = custom_report_run($report['definition']);
    if (count($result['columns']) < count($report['definition']['fields'])) {
        $result['note'] = trim($result['note'] . ' Unavailable financial columns were omitted; the saved definition is unchanged.');
    }
    if (!isset(custom_report_templates()[$report['definition']['template']])) {
        throw new InvalidArgumentException('The selected template is unavailable. Restore permission before running this report.');
    }
    $template = document_template($report['definition']['template']);
    $data = custom_report_document($result, $report['name']);
} catch (InvalidArgumentException $ex) {
    $error = $ex->getMessage();
    $result = null;
} catch (Throwable $ex) {
    error_log('Custom report failed: ' . $ex->getMessage());
    $error = 'This report could not be run. Check that database migrations are installed.';
    $result = null;
}
if (is_post()) {
    if (!csrf_valid()) {
        abort(419);
    }
    if (!can('reports.export')) {
        abort(403);
    }
    if (!$result || !in_array(input('action'), ['csv', 'pdf', 'print'], true)) {
        abort(422, 'This report is not currently available for export.');
    }
    audit('custom-report.export', 'custom_report', $report['id'], ['format' => input('action')]);
    if (input('action') === 'csv') {
        report_export_csv(['title' => $report['name'], 'slug' => 'custom-' . $report['id']], $result);
    }
    if (input('action') === 'pdf') {
        document_pdf($template['definition'], $data, 'custom-' . $report['id']);
    }
    page(['title' => $report['name'], 'layout' => false]);
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8"><title><?= e($report['name']) ?></title><style><?= file_get_contents(__DIR__ . '/../documents.css') ?></style></head><body class="document-print"><?= document_render($template['definition'], $data) ?><script nonce="<?= e(csp_nonce()) ?>">window.print();</script></body></html>
    <?php
    return;
}
page(['title' => $report['name'], 'pretitle' => 'Custom reports', 'menu' => 'custom', 'back' => url('reports/custom'),
    'actions' => can('reports.templates') ? btn('Edit definition', url('reports/custom/' . $report['id'] . '/edit'), 'edit') : '']);
?>
<?php if ($error): ?><div class="alert alert-warning"><?= e($error) ?> The saved definition has not been changed.</div><?php else: ?>
<?php if ($result['note']): ?><div class="alert alert-warning"><?= e($result['note']) ?></div><?php endif; ?>
<?php if (can('reports.export')): ?><form method="post" target="_blank" class="btn-list mb-3" data-no-loader><?= csrf_field() ?><button class="btn" name="action" value="csv">Export CSV</button><button class="btn" name="action" value="print">Print / save PDF</button><?php if (document_pdf_available()): ?><button class="btn btn-primary" name="action" value="pdf">Download PDF</button><?php endif; ?></form><?php endif; ?>
<div class="card mb-3"><?= report_table($result) ?></div>
<h2>Selected template preview · <?= e($template['name']) ?></h2>
<?php if (can('reports.templates')): ?><a class="btn mb-2" href="<?= e(url('reports/templates/edit', [
    'template' => $template['kind'] === 'report' ? $report['definition']['template'] : 'builtin:report',
    'preview_report_source' => 'custom:' . $report['id']])) ?>"><?= $template['kind'] === 'report' ? 'Edit print layout with these report columns' : 'Create Report layout with these columns' ?></a>
<?php if ($template['kind'] !== 'report'): ?><p class="small text-secondary">Save the Report layout, then choose it in this custom report's definition. The existing template is unchanged.</p><?php endif; ?>
<?php endif; ?>
<style><?= file_get_contents(__DIR__ . '/../documents.css') ?></style>
<p class="small text-secondary">Scroll sideways through the letter-sized preview pages.</p>
<div class="document-preview-viewport" role="region" aria-label="Document preview; scroll sideways through pages" tabindex="0"><div class="document-preview-pages"><?= document_render($template['definition'], $data) ?></div></div>
<script nonce="<?= e(csp_nonce()) ?>"><?= file_get_contents(__DIR__ . '/../preview-pages.js') ?></script>
<?php endif; ?>
