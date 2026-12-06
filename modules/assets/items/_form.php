<?php
defined('APP_ROOT') || exit;
/** @var array $asset  @var array|null $type */
$isNew = empty($asset['id']);
$fields = $type ? assets_custom_fields($type['custom_fields']) : [];
$values = assets_custom_values($asset['custom_values'] ?? null);
$oldCustom = old('custom');
$linked = [];
if (!empty($asset['linked_asset_id'])) {
    $l = DB::one('SELECT a.id, a.tag, t.name FROM assets a JOIN asset_types t ON t.id = a.asset_type_id WHERE a.id = ?', [$asset['linked_asset_id']]);
    if ($l) {
        $linked[$l['id']] = $l['tag'] . ' – ' . $l['name'];
    }
}
$def = fn (string $k, string $unit = 'money') => $type ? 'Product default: ' . ($unit === 'money' ? money($type[$k]) : rtrim(rtrim(number_format((float) $type[$k], 3), '0'), '.') . ' kg') : 'Blank = product default';
?>
<form method="post" class="card">
    <?= csrf_field() ?>
    <input type="hidden" name="custom_type" value="<?= (int) ($type['id'] ?? 0) ?>">
    <div class="card-header"><h3 class="card-title"><?= icon('box', 'me-2') ?>Asset details</h3></div>
    <div class="card-body">
        <div class="row">
            <div class="col-md-6"><?= form_select('asset_type_id', 'Product / model', assets_type_options(), $asset['asset_type_id'] ?? ($type['id'] ?? null), ['required' => true, 'empty' => '— Choose product —']) ?></div>
            <div class="col-md-3"><?= form_input('tag', 'Asset tag', $asset['tag'] ?? '', ['required' => !$isNew, 'icon' => 'tag', 'maxlength' => 60, 'placeholder' => setting('assets.structured_tags', '0') === '1' ? 'Generated from category and product' : next_asset_tag(), 'hint' => setting('assets.structured_tags', '0') === '1' ? 'Generated from numeric category and product tags; rebuild to change.' : ($isNew ? 'Blank = automatically generated unique tags.' : '')]) ?></div>
            <div class="col-md-3"><?= form_input('serial', 'Manufacturer serial / internal identifier', $asset['serial'] ?? '', ['icon' => 'hash', 'maxlength' => 120, 'hint' => $isNew ? (setting('assets.structured_tags', '0') === '1' ? 'Optional; supplied serial is preserved on the first unit.' : 'Blank = generated from the tag. A supplied first serial is preserved.') : '']) ?></div>
            <div class="col-md-6"><?= form_select('storage_location_id', 'Storage location', assets_location_options(), $asset['storage_location_id'] ?? null, ['empty' => '— None —']) ?></div>
            <div class="col-md-6"><?= form_select('linked_asset_id', 'Linked asset', $linked, $asset['linked_asset_id'] ?? null, ['empty' => '— None —', 'remote' => assets_remote_url(), 'placeholder' => 'Search by tag or type…', 'hint' => 'e.g. a lamp linked to its fixture, a case linked to its contents.']) ?></div>
        </div>

        <?php if (values_enabled()): ?><h4 class="mt-2"><?= icon('cash', 'me-1') ?>Per-unit overrides <span class="text-secondary fw-normal small">– leave blank to use the product default</span></h4><?php endif; ?>
        <div class="row">
            <?php if (values_enabled()): ?>
            <div class="col-sm-6 col-lg-3"><?= form_money('day_rate', 'Day rate', $asset['day_rate'] ?? '', ['hint' => $def('day_rate')]) ?></div>
            <div class="col-sm-6 col-lg-3"><?= form_money('week_rate', 'Week rate', $asset['week_rate'] ?? '', ['hint' => $def('week_rate')]) ?></div>
            <div class="col-sm-6 col-lg-3"><?= form_money('value', 'Value', $asset['value'] ?? '', ['hint' => $def('value')]) ?></div>
            <?php endif; ?>
            <div class="col-sm-6 col-lg-3"><?= form_input('mass_kg', 'Mass', $asset['mass_kg'] ?? '', ['type' => 'number', 'step' => '0.001', 'min' => '0', 'suffix' => 'kg', 'hint' => $def('mass_kg', 'kg')]) ?></div>
        </div>

        <?php if ($fields): ?>
            <h4 class="mt-2"><?= icon('forms', 'me-1') ?>Custom fields</h4>
            <div class="row">
                <?php foreach ($fields as $i => $label): ?>
                    <div class="col-md-6 col-lg-4">
                        <div class="mb-3">
                            <label class="form-label" for="f_custom_<?= (int) $i ?>"><?= e($label) ?></label>
                            <input type="text" class="form-control" id="f_custom_<?= (int) $i ?>" name="custom[<?= (int) $i ?>]" maxlength="255"
                                   value="<?= e(is_array($oldCustom) ? ($oldCustom[$i] ?? '') : ($values[$label] ?? '')) ?>">
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        <?php endif; ?>

        <?= form_textarea('notes', 'Notes', $asset['notes'] ?? '', ['rows' => 3]) ?>

        <?php if ($isNew || ($type['tracking_mode'] ?? 'serial') !== 'serial'): ?>
            <div class="row">
                <div class="col-sm-6 col-lg-4"><?= form_input('quantity', 'Quantity', $asset['quantity'] ?? '1', ['type' => 'number', 'min' => !empty($asset['id']) && ($type['tracking_mode'] ?? 'serial') === 'bulk' ? '0' : '1', 'max' => (string) asset_creation_quantity_limit($type['tracking_mode'] ?? 'serial'), 'icon' => 'copy', 'hint' => ($type['tracking_mode'] ?? 'serial') === 'serial' ? 'Creates individual units with unique tags, identifiers and barcodes (up to 300 per batch).' : 'One tagged stock row holds this quantity. Untracked stock is informational, not availability-limited.']) ?></div>
            </div>
        <?php endif; ?>
    </div>
    <div class="card-footer text-end">
        <a href="<?= e(!$isNew ? url('assets/items/' . $asset['id']) : (!empty($type['id']) ? url('assets/types/' . (int) $type['id'], ['tab' => 'assets']) : url('assets/types'))) ?>" class="btn btn-link">Cancel</a>
        <button type="submit" class="btn btn-primary"><?= icon('device-floppy') ?> Save</button>
    </div>
</form>
