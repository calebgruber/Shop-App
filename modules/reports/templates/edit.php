<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_documents.php';
require_once __DIR__ . '/../_document_sources.php';
if (!can('reports.view') || !can('reports.templates')) {
    abort(403);
}
$key = str_in('template', 80, 'get') ?: 'builtin:pull-sheet';
$t = document_template($key);
if (!isset(document_visible_kinds()[$t['kind']])) {
    abort(403);
}
$id = (int) $t['id'];
$name = $id ? $t['name'] : $t['name'] . ' (custom)';
$kind = $t['kind'];
$definition = $t['definition'];
$reportSource = str_in('preview_report_source', 90, is_post() ? 'post' : 'get');
$reportFiltersJson = is_post() ? input('preview_report_filters', '{}') : query('preview_report_filters', '{}');
$error = '';
if (is_post()) {
    if (!csrf_valid()) {
        abort(419);
    }
    $name = str_in('name', 190);
    $kind = str_in('kind', 40);
    try {
        document_report_preview_filters($reportFiltersJson);
        if ($name === '' || !isset(document_visible_kinds()[$kind])) {
            throw new InvalidArgumentException('Enter a name and supported document type.');
        }
        $raw = input('definition_json');
        if (!is_string($raw) || strlen($raw) > 150000) {
            throw new InvalidArgumentException('Template is too large.');
        }
        $definition = document_definition(json_decode($raw, true));
        $savedId = DB::transaction(function () use ($id, $name, $kind, $definition) {
            $fields = ['name' => $name, 'kind' => $kind, 'definition_json' => json_encode($definition, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR)];
            if ($id) {
                $current = DB::one('SELECT version FROM document_templates WHERE id=? FOR UPDATE', [$id]) ?? abort(404);
                if ((int) $current['version'] !== int_in('version')) {
                    throw new InvalidArgumentException('Someone changed this template. Reload before editing again.');
                }
                DB::update('document_templates', $fields + ['version' => (int) $current['version'] + 1], ['id' => $id]);
                $saved = $id;
            } else {
                $saved = DB::insert('document_templates', $fields + ['created_by' => auth_id()]);
            }
            audit($id ? 'document.template.update' : 'document.template.create', 'document_template', $saved, ['name' => $name, 'kind' => $kind]);
            return $saved;
        });
        flash('success', 'Template saved.');
        redirect('reports/templates/edit', ['template' => $savedId, 'preview_report_source' => $reportSource, 'preview_report_filters' => $reportFiltersJson]);
    } catch (InvalidArgumentException $ex) {
        $error = $ex->getMessage();
    }
}
$definition = document_definition($definition);
try {
    document_report_preview_filters($reportFiltersJson);
} catch (InvalidArgumentException $ex) {
    abort(422, $ex->getMessage());
}
$sample = $kind === 'report' ? document_report_sample_data() : document_sample_data();
$reportSources = document_report_sources();
if ($kind === 'report' && $reportSource !== '') {
    try {
        $sample = document_report_preview_data($reportSource, $reportFiltersJson);
        $reportSources[$reportSource] ??= $sample['show'];
    } catch (HttpException $ex) {
        throw $ex;
    } catch (InvalidArgumentException $ex) {
        abort(422, $ex->getMessage());
    } catch (Throwable $ex) {
        error_log('Document editor report source failed: ' . $ex->getMessage());
        $error = 'This report source could not be run. Demonstration data is shown; choose another source or retry.';
    }
}
$finance = values_enabled() && can('projects.finance');
$shows = document_preview_shows();
$styles = $definition['styles'];
page(['title' => $id ? 'Edit template' : 'New template', 'pretitle' => 'Reports · Templates', 'back' => url('reports/templates'), 'menu' => 'templates']);
$field = static function (string $name, string $label, string $type = 'number', array $attrs = []) {
    $idAttr = 'style-' . $name;
    $extra = '';
    foreach ($attrs as $k => $v) {
        $extra .= ' ' . e($k) . '="' . e((string) $v) . '"';
    }
    if ($type === 'checkbox') {
        return '<label class="form-check form-switch mb-2"><input class="form-check-input" type="checkbox" id="' . e($idAttr) . '" data-style="' . e($name) . '"' . $extra . '><span class="form-check-label">' . e($label) . '</span></label>';
    }
    $class = $type === 'color' ? 'form-control form-control-color w-100' : 'form-control form-control-sm';
    return '<div class="col-6"><label class="form-label small mb-1" for="' . e($idAttr) . '">' . e($label) . '</label><input class="' . $class . '" type="' . e($type) . '" id="' . e($idAttr) . '" data-style="' . e($name) . '"' . $extra . '></div>';
};
$select = static function (string $name, string $label, array $options) {
    $html = '<div class="col-6"><label class="form-label small mb-1" for="style-' . e($name) . '">' . e($label) . '</label><select class="form-select form-select-sm" id="style-' . e($name) . '" data-style="' . e($name) . '">';
    foreach ($options as $value => $text) {
        $html .= '<option value="' . e((string) $value) . '">' . e($text) . '</option>';
    }
    return $html . '</select></div>';
};
$blockIcons = ['heading' => 'layout-navbar', 'text' => 'align-left', 'details' => 'list-details', 'barcode' => 'barcode', 'totals' => 'sum', 'signature' => 'signature', 'logo' => 'photo', 'spacer' => 'separator-horizontal'];
?>
<style><?= file_get_contents(__DIR__ . '/../documents.css') ?></style>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<form method="post" id="document-editor" class="doc-editor" data-preview-url="<?= e(url('reports/templates/preview')) ?>">
<?= csrf_field() ?><input type="hidden" name="version" value="<?= (int) $t['version'] ?>"><input type="hidden" name="definition_json" id="document-definition">
<input type="hidden" name="preview_report_filters" id="document-report-filters" value="<?= e($reportFiltersJson) ?>">
<div class="doc-editor-topbar">
    <div class="doc-editor-topbar-field"><label class="form-label small mb-1" for="template-name">Template name</label><input class="form-control form-control-sm" id="template-name" name="name" value="<?= e($name) ?>" maxlength="190" required></div>
    <div class="doc-editor-topbar-field"><label class="form-label small mb-1" for="template-kind">Document type</label><select class="form-select form-select-sm" id="template-kind" name="kind"><?php foreach (document_visible_kinds() as $k => $label): ?><option value="<?= e($k) ?>" <?= $kind === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <div class="doc-editor-topbar-field"><label class="form-label small mb-1" for="document-sample-show">Preview data</label><select class="form-select form-select-sm" id="document-sample-show" aria-describedby="document-preview-status"><option value="0">Example data (with changes &amp; notes)</option><?php foreach ($shows as $show): ?><option value="<?= (int) $show['id'] ?>"><?= e($show['name'] . ' · #' . $show['id'] . ($show['start_at'] ? ' · ' . fmt_date($show['start_at']) : '')) ?></option><?php endforeach; ?></select></div>
    <div class="doc-editor-topbar-field" id="document-report-source-field"><label class="form-label small mb-1" for="document-report-source">Report source</label><select class="form-select form-select-sm" id="document-report-source" name="preview_report_source" aria-describedby="document-preview-status"><option value="">Example report (demonstration fields)</option><?php foreach ($reportSources as $source => $label): ?><option value="<?= e($source) ?>" <?= $reportSource === $source ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select></div>
    <div class="doc-editor-topbar-actions"><button class="btn btn-primary" type="submit">Save template</button></div>
</div>
<noscript><p class="text-danger">JavaScript is required for this visual editor. Existing templates remain usable from Documents.</p></noscript>
<div class="doc-editor-grid">
    <aside class="doc-editor-palette" aria-label="Add blocks">
        <h3 class="doc-editor-heading">Blocks</h3>
        <p class="small text-secondary mb-2">Drag onto the page, or click to add below the selected block.</p>
        <div id="document-palette" class="doc-palette-list">
        <?php foreach (document_block_types() as $type => $label): ?><?php if ($type === 'items') continue; ?>
            <button type="button" class="doc-palette-item" data-add-block="<?= e($type) ?>" aria-label="Add <?= e($label) ?> block"><?= icon($blockIcons[$type] ?? 'square') ?><span><?= e($label) ?></span></button>
        <?php endforeach; ?>
        </div>
        <h3 class="doc-editor-heading mt-3">Header style</h3>
        <div class="doc-palette-list" role="group" aria-label="Header style presets">
        <?php foreach (document_header_styles() as $value => $label): ?>
            <button type="button" class="doc-preset" data-header-style="<?= e($value) ?>" aria-pressed="false"><span class="doc-preset-swatch doc-preset-<?= e($value) ?>" aria-hidden="true"></span><span><?= e($label) ?></span></button>
        <?php endforeach; ?>
        </div>
        <h3 class="doc-editor-heading mt-3">Layouts</h3>
        <p class="small text-secondary">Ten clean sheet compositions. Click one to apply it immediately: block order, header positions and colours change; your blocks and text are kept. Everything stays editable.</p>
        <div class="doc-palette-list" role="group" aria-label="Sheet layouts">
        <?php foreach (document_appearance_presets() as $key => $preset): ?>
            <button type="button" class="doc-preset doc-layout-choice" data-appearance-preset="<?= e($key) ?>" aria-pressed="false" title="<?= e($preset['description']) ?>">
                <svg class="doc-layout-thumbnail" viewBox="0 0 100 130" aria-hidden="true">
                    <rect x="1" y="1" width="98" height="128" fill="white" stroke="#adb5bd"/>
                    <?php foreach (array_slice($preset['composition']['heading']['elements'], 0, 3) as $element): ?>
                    <rect x="<?= 5 + $element['x'] * .9 ?>" y="<?= 5 + $element['y'] * .4 ?>" width="<?= $element['w'] * .9 ?>" height="<?= $element['key'] === 'title' ? 6 : 3 ?>" fill="<?= $element['key'] === 'title' ? '#1f2937' : '#94a3b8' ?>"/>
                    <?php endforeach; ?>
                    <?php $y = 47; foreach (array_slice($preset['composition']['order'], 1) as $type): ?>
                    <rect x="5" y="<?= $y ?>" width="<?= ($preset['composition']['widths'][$type] ?? 100) * .9 ?>" height="<?= $type === 'items' ? 27 : 4 ?>" fill="<?= $type === 'items' ? '#e2e8f0' : '#94a3b8' ?>"/>
                    <?php $y += $type === 'items' ? 32 : 7; endforeach; ?>
                </svg><span><strong><?= e($preset['name']) ?></strong><small><?= e($preset['description']) ?></small></span>
            </button>
        <?php endforeach; ?>
        </div>
    </aside>
    <section class="doc-editor-stage" aria-label="Live preview">
        <div class="doc-stage-toolbar">
            <div><div class="doc-stage-selection" id="document-selection-label" aria-live="polite">Click a block or a piece of text on the page to edit it.</div><div class="doc-stage-selection">Scroll sideways for more pages.</div></div>
            <div class="btn-group btn-group-sm" role="group" aria-label="Selected block actions">
                <button type="button" class="btn btn-sm" data-block-action="up" aria-label="Move selected block up" title="Move up (Alt+↑)">↑</button>
                <button type="button" class="btn btn-sm" data-block-action="down" aria-label="Move selected block down" title="Move down (Alt+↓)">↓</button>
                <button type="button" class="btn btn-sm" data-block-action="duplicate" aria-label="Duplicate selected block" title="Duplicate">Duplicate</button>
                <button type="button" class="btn btn-sm" data-block-action="layout" aria-label="Toggle free positioning of text in the selected block" title="Drag each piece of text freely">Free text</button>
                <button type="button" class="btn btn-sm btn-outline-danger" data-block-action="delete" aria-label="Delete selected block" title="Delete (Del)">Delete</button>
            </div>
        </div>
        <div class="doc-stage-status small" id="document-preview-status" role="status" aria-live="polite"></div>
        <div class="doc-stage-scroll" id="document-stage">
            <div id="document-live-preview" class="doc-live-preview document-preview-pages" aria-label="Document pages. Scroll sideways through pages; drag blocks to reorder or text to reposition."><?= document_render($definition, $sample, ['editor' => true]) ?></div>
        </div>
    </section>
    <aside class="doc-editor-inspector" aria-label="Template settings">
        <div class="doc-tabs" role="tablist" aria-label="Settings sections">
        <?php foreach (['page' => 'Page', 'header' => 'Header', 'table' => 'Table', 'changes' => 'Changes & notes', 'selected' => 'Selected'] as $tab => $label): ?>
            <button type="button" role="tab" class="doc-tab" id="doc-tab-<?= $tab ?>" data-tab="<?= $tab ?>" aria-controls="doc-panel-<?= $tab ?>" aria-selected="<?= $tab === 'page' ? 'true' : 'false' ?>"><?= e($label) ?></button>
        <?php endforeach; ?>
        </div>
        <div class="doc-panels">
        <section class="doc-panel" id="doc-panel-page" role="tabpanel" aria-labelledby="doc-tab-page">
            <div class="row g-2 mb-2">
                <?= $select('font', 'Font', ['sans-serif' => 'Sans serif', 'serif' => 'Serif', 'monospace' => 'Monospace']) ?>
                <?= $field('size', 'Text size (pt)', 'number', ['min' => 9, 'max' => 20]) ?>
                <?= $field('accent', 'Accent colour', 'color') ?>
                <?= $select('align', 'Text alignment', ['left' => 'Left', 'center' => 'Center', 'right' => 'Right']) ?>
                <?= $select('layout', 'Table layout', ['reference' => 'Compact (numbered lines)', 'legacy' => 'Classic (stacked)']) ?>
                <?= $field('cell_padding', 'Cell padding (px)', 'number', ['min' => 0, 'max' => 24]) ?>
                <?= $field('cell_spacing', 'Cell spacing (px)', 'number', ['min' => 0, 'max' => 16]) ?>
                <?= $field('row_height', 'Fallback row height (px)', 'number', ['min' => 0, 'max' => 100]) ?>
            </div>
            <?= $field('alternate_rows', 'Alternate row backgrounds', 'checkbox') ?>
            <div class="row g-2"><?= $field('row_background', 'Row background', 'color') ?><?= $field('alternate_background', 'Alternate row', 'color') ?></div>
            <p class="small text-secondary mt-2 mb-0">Text tokens: {{show}}, {{contact}}, {{contact_label}}, {{business}}, {{dates}}, {{reference}} ({{client}} is an alias for contact). HTML is shown as text. Height maximums are preferred fits; content is never clipped.</p>
        </section>
        <section class="doc-panel" id="doc-panel-header" role="tabpanel" aria-labelledby="doc-tab-header" hidden>
            <div class="row g-2 mb-2">
                <?= $select('header_style', 'Header style', document_header_styles()) ?>
                <?= $field('header_color', 'Header text', 'color') ?>
                <?= $field('header_background', 'Box background', 'color') ?>
            </div>
            <?= $field('header_box', 'Boxed header (classic, minimal, split, centered)', 'checkbox') ?>
            <h4 class="mt-3">Logo</h4>
            <?= $field('show_logo', 'Show business logo at the top of the header', 'checkbox') ?>
            <div class="row g-2 mb-2">
                <?= $select('logo_position', 'Logo position', ['left' => 'Left', 'center' => 'Center', 'right' => 'Right']) ?>
                <?= $field('logo_height', 'Logo height (px)', 'number', ['min' => 16, 'max' => 160]) ?>
            </div>
            <p class="small text-secondary">The logo is uploaded in <a href="<?= e(url('admin/settings')) ?>">Admin › Settings</a>. With free text positioning the logo can be dragged like any other item. You can also drag a separate Logo block anywhere.</p>
            <div class="row g-2"><?= $field('heading_min_height', 'Classic header min (px)', 'number', ['min' => 0, 'max' => 600]) ?><?= $field('heading_max_height', 'Classic header max (px)', 'number', ['min' => 0, 'max' => 600]) ?></div>
        </section>
        <section class="doc-panel" id="doc-panel-table" role="tabpanel" aria-labelledby="doc-tab-table" hidden>
            <div class="row g-2 mb-2">
                <?= $select('table_header_mode', 'Column headers', ['auto' => 'Automatic (layout default)', 'repeat' => 'Repeat under each category', 'top' => 'Once at the top', 'hidden' => 'Hidden']) ?>
            </div>
            <?= $field('show_categories', 'Show category rows', 'checkbox') ?>
            <div data-equipment-only>
            <?= $field('show_required', 'Used / Required column (planned units excluding spare)', 'checkbox') ?>
            <?= $field('show_spare', 'Spare quantity column', 'checkbox') ?>
            <?= $field('show_quantity', 'Total quantity column (required + spare)', 'checkbox') ?>
            <?= $field('notes_column', 'Separate Notes column', 'checkbox') ?>
            <p class="small text-secondary">Used / Required means planned required units, not scanned usage. Unknown breakdowns display —. Revision +/− appears only on Total. Notes use 20%, Required and Spare 12% each; other visible columns share the remaining width. Enable Include line notes to show note content.</p>
            </div>
            <h4>Column order</h4>
            <p class="small text-secondary">Drag visible headers left/right on the page, or drag this list / use its arrow buttons (also works with hidden headers). Report columns use the actual result fields.</p>
            <div id="document-column-order" aria-label="Column order"></div>
            <div data-equipment-only>
            <h4 class="mt-3" id="doc-columns-reference">Compact columns</h4>
            <div class="row g-2 mb-2">
            <?php foreach (['Line', 'Item', 'Description', 'Quantity', 'Cost'] as $i => $label): ?><?php if (!$finance && $i > 3) continue; ?>
                <div class="col-7"><label class="form-label small mb-1" for="style-reference_labels-<?= $i ?>"><?= e($label) ?> heading</label><input class="form-control form-control-sm" id="style-reference_labels-<?= $i ?>" data-style-array="reference_labels" data-index="<?= $i ?>" maxlength="40"></div>
                <div class="col-5"><label class="form-label small mb-1" for="style-reference_widths-<?= $i ?>">Width %</label><input class="form-control form-control-sm" type="number" min="5" max="85" id="style-reference_widths-<?= $i ?>" data-style-array="reference_widths" data-index="<?= $i ?>"></div>
            <?php endforeach; ?>
            </div>
            <h4 id="doc-columns-legacy">Classic columns</h4>
            <div class="row g-2 mb-2">
            <?php foreach (['Equipment', 'Quantity', 'Unit cost', 'Line total'] as $i => $label): ?><?php if (!$finance && $i > 1) continue; ?>
                <div class="col-7"><label class="form-label small mb-1" for="style-column_labels-<?= $i ?>"><?= e($label) ?> heading</label><input class="form-control form-control-sm" id="style-column_labels-<?= $i ?>" data-style-array="column_labels" data-index="<?= $i ?>" maxlength="40"></div>
                <div class="col-5"><label class="form-label small mb-1" for="style-column_widths-<?= $i ?>">Width %</label><input class="form-control form-control-sm" type="number" min="5" max="85" id="style-column_widths-<?= $i ?>" data-style-array="column_widths" data-index="<?= $i ?>"></div>
            <?php endforeach; ?>
            </div>
            <p class="small text-secondary">Widths in each set always total 100%: changing one width rebalances the others proportionally (5–85% each).</p>
            </div>
            <div class="row g-2 mb-2">
                <?= $field('category_background', 'Category background', 'color') ?><?= $field('category_color', 'Category text', 'color') ?>
                <?= $field('table_header_background', 'Header row background', 'color') ?><?= $field('table_header_color', 'Header row text', 'color') ?>
            </div>
            <h4>Row heights (px, 0 = automatic)</h4>
            <div class="row g-2">
            <?php foreach (['item' => 'Equipment row', 'table_header' => 'Header row', 'category' => 'Category row'] as $part => $label): ?>
                <?= $field($part . '_min_height', $label . ' min', 'number', ['min' => 0, 'max' => 600]) ?><?= $field($part . '_max_height', $label . ' max', 'number', ['min' => 0, 'max' => 600]) ?>
            <?php endforeach; ?>
            </div>
        </section>
        <section class="doc-panel" id="doc-panel-changes" role="tabpanel" aria-labelledby="doc-tab-changes" hidden>
            <p class="small text-secondary">Matches the show order page: revision changes appear as (+N)/(−N) on the quantity only; rows are tinted when quantities go up or down; rows with notes use the note colour, and any change then shows as a coloured left edge.</p>
            <?= $field('show_deltas', 'Show + / − quantity changes', 'checkbox') ?>
            <?= $field('highlight_changes', 'Highlight changed rows', 'checkbox') ?>
            <div class="row g-2 mb-3"><?= $field('increase_color', 'Increase colour', 'color') ?><?= $field('decrease_color', 'Decrease / removed colour', 'color') ?></div>
            <?= $field('show_notes', 'Include line notes (under the item or in the Notes column)', 'checkbox') ?>
            <?= $field('highlight_notes', 'Highlight rows with notes', 'checkbox') ?>
            <div class="row g-2"><?= $field('note_color', 'Note colour', 'color') ?></div>
        </section>
        <section class="doc-panel" id="doc-panel-selected" role="tabpanel" aria-labelledby="doc-tab-selected" hidden>
            <div id="document-selected-panel"><p class="small text-secondary">Select a block or text item on the page.</p></div>
        </section>
        </div>
        <p class="small text-secondary mt-3 mb-0">Keyboard: focus a block and press Alt+↑/↓ to move it or Delete to remove it. Focus a text item and use arrow keys to nudge it (Shift = 5%) or Alt+←/→ to change its width.</p>
    </aside>
</div>
</form>
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="document-editor-data"><?= json_encode(['definition' => $definition, 'finance' => $finance, 'presets' => document_appearance_presets(), 'blockTypes' => document_block_types(), 'elementKeys' => document_element_keys(), 'elementDefaults' => array_filter(array_combine(array_keys(document_element_keys()), array_map('document_element_defaults', array_keys(document_element_keys())))), 'blockDefaults' => document_block_defaults()], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
<script nonce="<?= e(csp_nonce()) ?>"><?= file_get_contents(__DIR__ . '/../preview-pages.js') ?></script>
<script nonce="<?= e(csp_nonce()) ?>"><?= file_get_contents(__DIR__ . '/../editor.js') ?></script>
