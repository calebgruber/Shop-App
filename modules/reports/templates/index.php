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
    if (!can('reports.templates') || !in_array(input('action'), ['delete', 'defaults'], true)) {
        abort(403);
    }
    if (input('action') === 'defaults') {
        $chosen = input('defaults');
        if (!is_array($chosen)) {
            abort(422, 'Choose a template for each document type.');
        }
        try {
            DB::transaction(function () use ($chosen) {
                $changed = [];
                foreach (document_visible_kinds() as $kind => $label) {
                    if (!isset($chosen[$kind]) || !is_string($chosen[$kind])) {
                        continue;
                    }
                    $key = mb_substr(trim($chosen[$kind]), 0, 40);
                    if ($key !== document_default_key($kind)) {
                        document_set_default($kind, $key, auth_id());
                        $changed[$kind] = $key;
                    }
                }
                if ($changed) {
                    audit('document.template.defaults', 'document_template', null, $changed);
                }
            });
        } catch (InvalidArgumentException $ex) {
            abort(422, $ex->getMessage());
        }
        flash('success', 'Default templates saved.');
        redirect('reports/templates');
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
        DB::delete('document_template_defaults', ['template_key' => (string) $id]);
        audit('document.template.delete', 'document_template', $id, ['name' => $t['name']]);
    });
    flash('success', 'Template deleted. Built-in templates remain available.');
    redirect('reports/templates');
}
$templates = array_filter(DB::all('SELECT id,name,kind,version,updated_at FROM document_templates ORDER BY name'),
    fn ($t) => isset(document_visible_kinds()[$t['kind']]));
$defaults = document_default_keys();
page(['title' => 'Templates', 'pretitle' => 'Reports', 'menu' => 'templates', 'actions' => btn('Documents', url('reports/documents'), 'files') . (can('reports.templates') ? ' ' . btn('New template', url('reports/templates/edit'), 'plus', 'btn-primary') : '')]);
?>
<div class="alert alert-info">Built-in templates include boxed headings and PDF417 show barcodes. Customize a copy to adjust column widths, spacing, row height and colours with a live preview. Existing saved templates retain their original styling until changed. The editor uses safe text and structured blocks, never executable PHP or HTML.</div>
<div class="card mb-3"><div class="card-header"><h3 class="card-title">Default template per action</h3></div><div class="card-body">
<p class="text-secondary small">Used for receipts and as the initial print choice for standard reports. Only templates of the same type can be chosen; if a chosen template is deleted the built-in is used.</p>
<?php if (can('reports.templates')): ?><form method="post" action="<?= e(url('reports/templates')) ?>"><?= csrf_field() ?><input type="hidden" name="action" value="defaults"><div class="row g-2"><?php endif; ?>
<?php foreach (document_visible_kinds() as $kind => $label): $options = array_filter($templates, fn ($t) => $t['kind'] === $kind); ?>
    <?php if (can('reports.templates')): ?><div class="col-md-6 col-lg-4"><label class="form-label" for="default-<?= e($kind) ?>"><?= e($label) ?></label><select class="form-select" id="default-<?= e($kind) ?>" name="defaults[<?= e($kind) ?>]"><option value="builtin:<?= e($kind) ?>">Built-in · <?= e($label) ?></option><?php foreach ($options as $t): ?><option value="<?= (int) $t['id'] ?>" <?= $defaults[$kind] === (string) $t['id'] ? 'selected' : '' ?>><?= e($t['name']) ?></option><?php endforeach; ?></select></div>
    <?php else: ?><div class="d-flex"><span class="flex-fill"><?= e($label) ?></span><span class="text-secondary"><?php $match = array_values(array_filter($options, fn ($t) => (string) $t['id'] === $defaults[$kind])); ?><?= e($match ? $match[0]['name'] : 'Built-in') ?></span></div><?php endif; ?>
<?php endforeach; ?>
<?php if (can('reports.templates')): ?></div><button class="btn btn-primary mt-3" type="submit">Save defaults</button></form><?php endif; ?>
</div></div>
<div class="card mb-3"><div class="card-header"><h3 class="card-title">Built-in templates</h3></div><div class="list-group list-group-flush">
<?php foreach (document_visible_kinds() as $kind => $label): ?><div class="list-group-item d-flex align-items-center"><span class="flex-fill"><?= e($label) ?></span><?= $kind === 'report' ? btn('Use', url('reports/library'), 'eye', 'btn btn-sm') : btn('Use', url('reports/documents', ['template' => 'builtin:' . $kind]), 'eye', 'btn btn-sm') ?><?php if (can('reports.templates')): ?> <?= btn('Customize copy', url('reports/templates/edit', ['template' => 'builtin:' . $kind]), 'edit', 'btn btn-sm ms-2') ?><?php endif; ?></div><?php endforeach; ?>
</div></div>
<div class="card"><div class="card-header"><h3 class="card-title">Custom templates</h3></div><div class="list-group list-group-flush">
<?php if (!$templates): ?><div class="list-group-item text-secondary">No custom templates yet.</div><?php endif; ?>
<?php foreach ($templates as $t): ?><div class="list-group-item d-flex align-items-center"><div class="flex-fill"><strong><?= e($t['name']) ?></strong><div class="small text-secondary"><?= e(document_kinds()[$t['kind']] ?? $t['kind']) ?> · version <?= (int) $t['version'] ?><?= ($defaults[$t['kind']] ?? '') === (string) $t['id'] ? ' · <span class="badge bg-green-lt">Default</span>' : '' ?></div></div><?= $t['kind'] === 'report' ? btn('Use', url('reports/library'), 'eye', 'btn btn-sm') : btn('Use', url('reports/documents', ['template' => $t['id']]), 'eye', 'btn btn-sm') ?><?php if (can('reports.templates')): ?> <?= btn('Edit', url('reports/templates/edit', ['template' => $t['id']]), 'edit', 'btn btn-sm ms-2') ?> <?= post_button(url('reports/templates'), 'Delete', 'trash', 'btn btn-sm btn-outline-danger ms-2', ['action' => 'delete', 'id' => $t['id'], 'version' => $t['version']], 'Delete this custom template?') ?><?php endif; ?></div><?php endforeach; ?>
</div></div>
