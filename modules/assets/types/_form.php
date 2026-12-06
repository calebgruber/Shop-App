<?php
defined('APP_ROOT') || exit;
/** @var array $type */
$manOptions = assets_manufacturer_options();
?>
<form method="post" class="card">
    <?= csrf_field() ?>
    <div class="card-header"><h3 class="card-title"><?= icon('category', 'me-2') ?>Product / model details</h3></div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6"><?= form_input('name', 'Name', $type['name'] ?? '', ['required' => true, 'icon' => 'tag', 'maxlength' => 190, 'placeholder' => 'e.g. ETC Source Four 750W']) ?></div>
            <div class="col-md-6"><?= form_input('tag', 'Product tag', $type['tag'] ?? '', ['maxlength' => 30, 'attrs' => ['pattern' => '[A-Za-z0-9]{1,30}'], 'hint' => 'ASCII letters and digits; blank generates an abbreviation. Regeneration requires numeric tags and changes stock labels only when explicitly run.']) ?></div>
            <div class="col-md-3"><?= form_select('category_id', 'Category', assets_category_options(), $type['category_id'] ?? null, ['empty' => '— Uncategorised —']) ?></div>
            <div class="col-md-3"><?= form_select('manufacturer_id', 'Manufacturer', $manOptions, $type['manufacturer_id'] ?? null, ['empty' => '— None —', 'create' => true, 'placeholder' => 'Pick or type a new name', 'hint' => 'Type a new name to add a manufacturer.']) ?></div>
            <div class="col-md-8"><?= form_textarea('description', 'Description', $type['description'] ?? '', ['rows' => 4]) ?></div>
            <div class="col-md-4"><?= form_input('product_link', 'Product link', $type['product_link'] ?? '', ['type' => 'url', 'icon' => 'link', 'placeholder' => 'https://']) ?></div>
            <div class="col-md-6"><?= form_select('barcode_type', 'Barcode type', assets_barcode_types(), $type['barcode_type'] ?? null, ['empty' => 'Organisation default (' . assets_barcode_types()[assets_barcode_format()] . ')', 'hint' => 'Symbology for this product\'s generated stock barcodes. Changing it retypes existing generated barcodes after checking every value can be encoded; SKU aliases are unchanged.']) ?></div>
            <div class="col-md-6"><?= form_select('tracking_mode', 'Stock tracking', assets_tracking_modes(), $type['tracking_mode'] ?? 'serial', ['hint' => 'Serial creates individual units; bulk creates a quantity-bearing stock row; untracked products have no availability limit. Tracking is fixed once stock exists.']) ?></div>
        </div>
        <?php if (values_enabled()): ?><h4 class="mt-2"><?= icon('cash', 'me-1') ?>Default rates &amp; value</h4><?php endif; ?>
        <div class="row">
            <?php if (values_enabled()): ?>
            <div class="col-sm-6 col-lg-3"><?= form_money('day_rate', 'Day rate', $type['day_rate'] ?? '0.00') ?></div>
            <div class="col-sm-6 col-lg-3"><?= form_money('week_rate', 'Week rate', $type['week_rate'] ?? '0.00') ?></div>
            <div class="col-sm-6 col-lg-3"><?= form_money('value', 'Replacement value', $type['value'] ?? '0.00') ?></div>
            <?php endif; ?>
            <div class="col-sm-6 col-lg-3"><?= form_input('mass_kg', 'Mass', $type['mass_kg'] ?? '0', ['type' => 'number', 'step' => '0.001', 'min' => '0', 'suffix' => 'kg']) ?></div>
        </div>
        <?= form_textarea('custom_fields', 'Custom fields', implode("\n", assets_custom_fields($type['custom_fields'] ?? null)), ['rows' => 3, 'placeholder' => "Lamp hours\nFirmware version", 'hint' => 'One field name per line. Each stock record for this product gets these fields.']) ?>
    </div>
    <div class="card-footer text-end">
        <a href="<?= e(url(!empty($type['id']) ? 'assets/types/' . $type['id'] : 'assets/types')) ?>" class="btn btn-link">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
    </div>
</form>
