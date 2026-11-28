<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_documents.php';
if (!can('reports.view')) {
    abort(403);
}
if (is_post()) {
    if (!csrf_valid()) {
        abort(419);
    }
    if (!can('reports.templates') || input('action') !== 'delete') {
        abort(403);
    }
    $id = int_in('id');
    DB::transaction(function () use ($id) {
        $t = DB::one('SELECT id,name,kind,version FROM document_templates WHERE id=? FOR UPDATE', [$id]) ?? abort(404);
        if (!isset(document_visible_kinds()[$t['kind']])) {
            abort(403);
        }
        if ((int) $t['version'] !== int_in('version')) {
            abort(409, 'This template changed. Reload the list before deleting it.');
        }
        DB::delete('document_templates', ['id' => $id]);
        audit('document.template.delete', 'document_template', $id, ['name' => $t['name']]);
    });
    flash('success', 'Template deleted. Built-in templates remain available.');
    redirect('reports/templates');
}
$templates = array_filter(DB::all('SELECT id,name,kind,version,updated_at FROM document_templates ORDER BY name'),
    fn ($t) => isset(document_visible_kinds()[$t['kind']]));
page(['title' => 'Templates', 'pretitle' => 'Reports', 'menu' => 'templates', 'actions' => btn('Documents', url('reports/documents'), 'files') . (can('reports.templates') ? ' ' . btn('New template', url('reports/templates/edit'), 'plus', 'btn-primary') : '')]);
?>
<div class="alert alert-info">Built-in templates include boxed headings and PDF417 show barcodes. Customize a copy to adjust column widths, spacing, row height and colours with a live preview. Existing saved templates retain their original styling until changed. The editor uses safe text and structured blocks, never executable PHP or HTML.</div>
<div class="card mb-3"><div class="card-header"><h3 class="card-title">Built-in templates</h3></div><div class="list-group list-group-flush">
<?php foreach (document_visible_kinds() as $kind => $label): ?><div class="list-group-item d-flex align-items-center"><span class="flex-fill"><?= e($label) ?></span><?= btn('Use', url('reports/documents', ['template' => 'builtin:' . $kind]), 'eye', 'btn btn-sm') ?><?php if (can('reports.templates')): ?> <?= btn('Customize copy', url('reports/templates/edit', ['template' => 'builtin:' . $kind]), 'edit', 'btn btn-sm ms-2') ?><?php endif; ?></div><?php endforeach; ?>
</div></div>
<div class="card"><div class="card-header"><h3 class="card-title">Custom templates</h3></div><div class="list-group list-group-flush">
<?php if (!$templates): ?><div class="list-group-item text-secondary">No custom templates yet.</div><?php endif; ?>
<?php foreach ($templates as $t): ?><div class="list-group-item d-flex align-items-center"><div class="flex-fill"><strong><?= e($t['name']) ?></strong><div class="small text-secondary"><?= e(document_kinds()[$t['kind']] ?? $t['kind']) ?> · version <?= (int) $t['version'] ?></div></div><?= btn('Use', url('reports/documents', ['template' => $t['id']]), 'eye', 'btn btn-sm') ?><?php if (can('reports.templates')): ?> <?= btn('Edit', url('reports/templates/edit', ['template' => $t['id']]), 'edit', 'btn btn-sm ms-2') ?> <?= post_button(url('reports/templates'), 'Delete', 'trash', 'btn btn-sm btn-outline-danger ms-2', ['action' => 'delete', 'id' => $t['id'], 'version' => $t['version']], 'Delete this custom template?') ?><?php endif; ?></div><?php endforeach; ?>
</div></div>
