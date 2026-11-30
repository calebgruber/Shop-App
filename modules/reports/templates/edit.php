<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/../_documents.php';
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
$error = '';
if (is_post()) {
    if (!csrf_valid()) {
        abort(419);
    }
    $name = str_in('name', 190);
    $kind = str_in('kind', 40);
    try {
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
        redirect('reports/templates/edit', ['template' => $savedId]);
    } catch (InvalidArgumentException $ex) {
        $error = $ex->getMessage();
    }
}
$definition = document_definition($definition);
$sample = ['show' => 'Example show', 'contact' => 'Alex Example', 'client' => 'Alex Example', 'contact_label' => ProductionContact::label(), 'business' => setting('business.name', 'RMS'), 'business_address' => setting('business.address', ''), 'dates' => 'Show start – show end', 'reference' => 'Preview · sample data', 'barcode' => 'SHOW-EXAMPLE', 'finance' => true, 'currency' => setting('business.currency_symbol', '£'),
    'rows' => [['category' => 'Lighting', 'name' => 'Example wash light', 'category_code' => 'LX - FIX - LED', 'quantity' => 6, 'unit_cost' => 25, 'details' => ['Includes 2 × Power cable']], ['category' => 'Lighting', 'name' => 'Example spot light', 'category_code' => 'LX - SPOT', 'quantity' => 3, 'unit_cost' => 30], ['category' => 'Sound', 'name' => 'Example speaker', 'category_code' => 'SND - SPK', 'quantity' => 2, 'unit_cost' => 40]]];
$sample['finance'] = values_enabled() && can('projects.finance');
if (!$sample['finance']) {
    unset($sample['currency']);
    foreach ($sample['rows'] as &$row) {
        unset($row['unit_cost']);
    }
    unset($row);
}
page(['title' => $id ? 'Edit template' : 'New template', 'pretitle' => 'Reports · Templates', 'back' => url('reports/templates'), 'menu' => 'templates']);
?>
<style><?= file_get_contents(__DIR__ . '/../documents.css') ?></style>
<?php if ($error): ?><div class="alert alert-danger"><?= e($error) ?></div><?php endif; ?>
<form method="post" id="document-editor">
<?= csrf_field() ?><input type="hidden" name="version" value="<?= (int) $t['version'] ?>"><input type="hidden" name="definition_json" id="document-definition">
<div class="row g-3"><div class="col-lg-5"><div class="card"><div class="card-body">
    <label class="form-label" for="template-name">Template name</label><input class="form-control mb-3" id="template-name" name="name" value="<?= e($name) ?>" maxlength="190" required>
    <label class="form-label" for="template-kind">Document type</label><select class="form-select mb-3" id="template-kind" name="kind"><?php foreach (document_visible_kinds() as $k => $label): ?><option value="<?= e($k) ?>" <?= $kind === $k ? 'selected' : '' ?>><?= e($label) ?></option><?php endforeach; ?></select>
    <div class="row g-2 mb-3"><div class="col-6"><label class="form-label" for="style-font">Font</label><select class="form-select" id="style-font"><option value="sans-serif">Sans serif</option><option value="serif">Serif</option><option value="monospace">Monospace</option></select></div><div class="col-6"><label class="form-label" for="style-size">Size (pt)</label><input class="form-control" id="style-size" type="number" min="9" max="20"></div><div class="col-6"><label class="form-label" for="style-accent">Accent</label><input class="form-control form-control-color" id="style-accent" type="color"></div><div class="col-6"><label class="form-label" for="style-align">Alignment</label><select class="form-select" id="style-align"><option value="left">Left</option><option value="center">Center</option><option value="right">Right</option></select></div></div>
    <fieldset class="mb-3"><legend class="h3">Equipment table layout</legend>
        <label class="form-label" for="style-layout">Document layout</label><select class="form-select mb-3" id="style-layout"><option value="reference">Compact paperwork · three-part header</option><option value="legacy">Legacy · stacked header</option></select>
        <p class="small text-secondary">Missing layout fields preserve saved legacy layouts. Each layout keeps its own widths; keep the displayed width total unchanged. When fields are omitted, remaining widths are proportionally expanded. Dimensions use pixels in preview, print and PDF. Maximum 0 means automatic.</p>
        <p class="small text-secondary">Content-safe height limits cap requested row whitespace, padding and barcode image height. Text and equipment tables always expand beyond a maximum when needed: no data is clipped, overlapped or silently truncated. Maximum is a preferred fit, not a hard content limit. Space after is outside the height limit.</p>
        <div class="row g-2">
        <?php foreach (['Equipment', 'Total quantity', 'Unit cost', 'Line total'] as $i => $label): ?>
            <?php if (!$sample['finance'] && $i > 1) continue; ?>
            <div class="col-6"><label class="form-label" for="style-column-<?= $i ?>"><?= e($label) ?> width (%)</label><input class="form-control" id="style-column-<?= $i ?>" type="number" min="5" max="85" step="1" required></div>
        <?php endforeach; ?>
        <?php foreach (['Line', 'ITEM', 'Description', 'Qty.', 'Item Cost'] as $i => $label): ?>
            <?php if (!$sample['finance'] && $i > 3) continue; ?>
            <div class="col-6"><label class="form-label" for="style-reference-column-<?= $i ?>"><?= e($label) ?> reference width (%)</label><input class="form-control" id="style-reference-column-<?= $i ?>" type="number" min="5" max="85" step="1" required></div>
        <?php endforeach; ?>
        <?php foreach (['cell_padding' => ['Cell padding (px)', 24], 'cell_spacing' => ['Cell spacing (px)', 16], 'row_height' => ['Legacy fallback row height (px)', 100]] as $field => [$label, $max]): ?>
            <div class="col-6"><label class="form-label" for="style-<?= e($field) ?>"><?= e($label) ?></label><input class="form-control" id="style-<?= e($field) ?>" type="number" min="0" max="<?= $max ?>" step="1" required></div>
        <?php endforeach; ?>
        <?php foreach (['item' => 'Equipment row', 'table_header' => 'Table header row', 'category' => 'Category row', 'heading' => 'Document heading'] as $part => $label): ?>
            <?php foreach (['min' => 'Minimum', 'max' => 'Maximum'] as $bound => $caption): ?>
            <div class="col-6"><label class="form-label" for="style-<?= e($part . '_' . $bound . '_height') ?>"><?= e($label . ' ' . $caption) ?> (px)</label><input class="form-control" id="style-<?= e($part . '_' . $bound . '_height') ?>" type="number" min="0" max="600" step="1" required></div>
            <?php endforeach; ?>
        <?php endforeach; ?>
        </div><p id="document-column-warning" class="small text-danger mt-2" role="status"></p><p id="document-reference-column-warning" class="small text-danger" role="status"></p>
    </fieldset>
    <fieldset class="mb-3"><legend class="h3">Rows and header colours</legend>
        <label class="form-check mb-2"><input class="form-check-input" id="style-alternate_rows" type="checkbox"><span class="form-check-label">Alternate equipment row backgrounds</span></label>
        <label class="form-check mb-3"><input class="form-check-input" id="style-header_box" type="checkbox"><span class="form-check-label">Boxed document heading</span></label>
        <div class="row g-2">
        <?php foreach (['row_background' => 'Row background', 'alternate_background' => 'Alternate row background', 'category_background' => 'Category background', 'category_color' => 'Category text', 'table_header_background' => 'Table header background', 'table_header_color' => 'Table header text', 'header_background' => 'Document heading background', 'header_color' => 'Document heading text'] as $field => $label): ?>
            <div class="col-6"><label class="form-label" for="style-<?= e($field) ?>"><?= e($label) ?></label><input class="form-control form-control-color" id="style-<?= e($field) ?>" type="color"></div>
        <?php endforeach; ?>
        </div>
    </fieldset>
    <h3>Blocks</h3><p class="small text-secondary">Drag block handles to reorder, or use move buttons. Turn on <em>Position individual elements</em> to drag each part of a block (business name, address, show, dates, totals…) on a 1% grid; focus an element and use arrow keys to nudge it (Shift moves 5%) or Alt+←/→ to change its width. Keep one equipment block. Text tokens: {{show}}, {{contact}}, {{contact_label}}, {{business}}, {{dates}}, {{reference}}. Legacy {{client}} remains an alias for the contact value. HTML is displayed as text.</p>
    <div id="document-blocks"></div><div class="d-flex gap-2 mb-3"><select class="form-select" id="add-block-type" aria-label="New block type"><option value="text">Text</option><option value="heading">Heading</option><option value="details">Show details</option><option value="barcode">Show barcode</option><option value="totals">Totals</option><option value="signature">Signature</option></select><button class="btn" type="button" id="add-block">Add block</button></div>
    <button class="btn btn-primary" type="submit">Save template</button><noscript><p class="text-danger">JavaScript is required for this visual editor. Existing templates remain usable from Documents.</p></noscript>
</div></div></div><div class="col-lg-7"><div class="document-preview-sticky"><div class="document-preview-label">Live preview · example data · final documents use selected show</div><div id="document-live-preview" aria-live="polite"><?= document_render($definition, $sample) ?></div></div></div></div>
</form>
<template id="document-example-barcode"><?php if ($barcodeUri = document_barcode_uri('SHOW-EXAMPLE')): ?><img src="<?= e($barcodeUri) ?>" alt="Example PDF417 show barcode" style="max-width:100%;height:100px"><?php endif; ?></template>
<script nonce="<?= e(csp_nonce()) ?>" type="application/json" id="document-editor-data"><?= json_encode(['definition' => $definition, 'data' => $sample, 'elementKeys' => document_element_keys(), 'elementDefaults' => array_filter(array_combine(array_keys(document_element_keys()), array_map('document_element_defaults', array_keys(document_element_keys()))))], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR) ?></script>
<script nonce="<?= e(csp_nonce()) ?>"><?= file_get_contents(__DIR__ . '/../editor.js') ?></script>
