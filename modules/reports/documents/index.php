<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_documents.php';
if (!can('reports.view')) {
    abort(403);
}
// "default:<kind>" (and an omitted template) use the administrator-configured default for that action.
$key = document_resolve_key(str_in('template', 80, 'get') ?: 'default:pull-sheet');
$template = document_template($key);
if (!document_can_view($template['kind'])) {
    abort(403);
}
$projectId = int_in('project_id', 0, 'get');
$revisionId = int_in('revision_id', 0, 'get');
$operationId = int_in('operation_id', 0, 'get');
$data = $projectId ? document_data($projectId, $template['kind'], $revisionId, $operationId) : null;
if (is_post()) {
    if (!csrf_valid()) {
        abort(419);
    }
    if (!can('reports.export') || !$data || !in_array(input('action'), ['csv', 'pdf', 'print'], true)) {
        abort(403);
    }
    audit('document.export', 'project', $projectId, ['format' => input('action') === 'print' ? 'browser-print' : input('action'), 'template' => $key, 'revision_id' => $revisionId, 'operation_id' => $operationId]);
    if (input('action') === 'csv') {
        document_csv($data, $template['kind'] . '-' . $projectId);
    }
    if (input('action') === 'pdf') {
        document_pdf($template['definition'], $data, $template['kind'] . '-' . $projectId);
    }
    page(['title' => $template['name'], 'layout' => false]);
    ?>
    <!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title><?= e($template['name']) ?></title><style><?= file_get_contents(__DIR__ . '/../documents.css') ?></style></head><body class="document-print">
    <div class="document-print-tools"><button type="button" id="document-print-button">Print / save as PDF</button><p>This print view uses your browser. Use Download PDF on Documents for a server-generated file.</p></div>
    <?= document_render($template['definition'], $data) ?>
    <script nonce="<?= e(csp_nonce()) ?>">document.getElementById('document-print-button').addEventListener('click', () => window.print());</script>
    </body></html>
    <?php
    return;
}
$projects = DB::all('SELECT id,name FROM projects WHERE deleted_at IS NULL AND archived=0 ORDER BY name LIMIT 500');
$custom = array_filter(DB::all('SELECT id,name,kind FROM document_templates ORDER BY name'),
    fn ($t) => document_can_view($t['kind']));
$operationKind = document_operation_kind($template['kind']);
$revisions = $projectId && !$operationKind ? DB::all('SELECT id,revision_number,created_at FROM project_order_revisions WHERE project_id=? ORDER BY revision_number DESC', [$projectId]) : [];
$operations = $projectId && $operationKind ? DB::all('SELECT id,created_at,quantity FROM project_asset_operations WHERE project_id=? AND operation=? ORDER BY id DESC LIMIT 500', [$projectId, $operationKind]) : [];
page(['title' => 'Documents', 'pretitle' => 'Reports', 'actions' => btn('Templates', url('reports/templates'), 'template'), 'menu' => 'documents']);
?>
<style><?= file_get_contents(__DIR__ . '/../documents.css') ?></style>
<div class="card mb-3"><form method="get" action="<?= e(url('reports/documents')) ?>"><div class="card-body">
    <div class="row g-3">
        <div class="col-md-4"><label class="form-label" for="document-show">Show</label><select class="form-select" id="document-show" name="project_id" required><option value="">Choose show</option><?php foreach ($projects as $p): ?><option value="<?= (int) $p['id'] ?>" <?= $projectId === (int) $p['id'] ? 'selected' : '' ?>><?= e($p['name']) ?></option><?php endforeach; ?></select></div>
        <div class="col-md-4"><label class="form-label" for="document-template">Template</label><select class="form-select" id="document-template" name="template">
            <optgroup label="Built-in templates"><?php foreach (document_visible_kinds() as $kind => $label): if (!document_can_view($kind)) continue; ?><option value="builtin:<?= e($kind) ?>" <?= $key === 'builtin:' . $kind ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></optgroup>
            <optgroup label="Custom templates"><?php foreach ($custom as $t): ?><option value="<?= (int) $t['id'] ?>" <?= $key === (string) $t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?></optgroup>
        </select></div>
        <div class="col-md-4"><?php if ($operationKind): ?><label class="form-label" for="document-operation">Recorded operation</label><select class="form-select" id="document-operation" name="operation_id"><option value="0">All <?= e($operationKind) ?> operations (cumulative)</option><?php foreach ($operations as $op): ?><option value="<?= (int) $op['id'] ?>" <?= $operationId === (int) $op['id'] ? 'selected' : '' ?>>#<?= (int) $op['id'] ?> · <?= e($op['created_at']) ?> · <?= (int) $op['quantity'] ?> units</option><?php endforeach; ?></select>
        <?php else: ?><label class="form-label" for="document-revision">Order version</label><select class="form-select" id="document-revision" name="revision_id"><option value="0">Latest created revision / physical allocation fallback</option><?php foreach ($revisions as $r): ?><option value="<?= (int) $r['id'] ?>" <?= $revisionId === (int) $r['id'] ? 'selected' : '' ?>>Revision <?= (int) $r['revision_number'] ?> · <?= e($r['created_at']) ?></option><?php endforeach; ?></select><?php endif; ?></div>
    </div>
    <p class="text-secondary small mt-3">Order documents use the latest explicitly created revision, not unsaved draft edits. Quantities are combined totals; required/spare breakdown is never exported.<?php if (values_enabled() && can('projects.finance')): ?> Cost requires finance permission. Invoice is a rental line summary, not a tax/accounting invoice; rental receipt is not proof of payment.<?php endif; ?></p>
    <button class="btn btn-primary" type="submit">Preview document</button>
</div></form></div>
<?php if ($data): ?>
    <?php if (can('reports.export')): ?><form method="post" class="btn-list mb-3" target="_blank" data-no-loader><?= csrf_field() ?><?php if (document_pdf_available()): ?><button class="btn btn-primary" name="action" value="pdf" type="submit">Download PDF</button><?php endif; ?><button class="btn" name="action" value="print" type="submit">Print / save as PDF (browser)</button><button class="btn" name="action" value="csv" type="submit">Export grouped CSV</button></form><?php if (!document_pdf_available()): ?><p class="text-secondary small">Server PDF downloads require Composer dependencies. Browser print/save-as-PDF is available.</p><?php endif; ?><?php endif; ?>
    <p class="small text-secondary">Scroll sideways through the letter-sized preview pages.</p>
    <div class="document-preview-viewport" role="region" aria-label="Document preview; scroll sideways through pages" tabindex="0"><div class="document-preview-pages"><?= document_render($template['definition'], $data) ?></div></div>
    <script nonce="<?= e(csp_nonce()) ?>"><?= file_get_contents(__DIR__ . '/../preview-pages.js') ?></script>
<?php else: ?><div class="card"><div class="card-body">Choose a show and template to preview an equipment document. Built-in templates are ready to use; custom templates can be edited visually.</div></div><?php endif; ?>
