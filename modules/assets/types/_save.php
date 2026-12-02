<?php
defined('APP_ROOT') || exit;

/** Validate the asset type form. Returns [data, errors]; manufacturer is resolved later. */
function asset_type_form_data(?array $existing = null): array
{
    $fields = [];
    foreach (preg_split('/\R/', text_in('custom_fields', 4000)) ?: [] as $line) {
        $line = mb_substr(trim(preg_replace('/\s+/', ' ', $line) ?? ''), 0, 60);
        if ($line !== '' && !in_array(mb_strtolower($line), array_map('mb_strtolower', $fields), true)) {
            $fields[] = $line;
        }
    }
    $data = [
        'name'         => str_in('name', 190),
        'tracking_mode'=> enum_in('tracking_mode', array_keys(assets_tracking_modes()), 'serial'),
        'category_id'  => id_in('category_id'),
        'description'  => text_in('description', 5000) ?: null,
        'product_link' => url_in('product_link') ?: null,
        'day_rate'     => values_enabled() ? dec_in('day_rate', 0.0) : ($existing['day_rate'] ?? 0.0),
        'week_rate'    => values_enabled() ? dec_in('week_rate', 0.0) : ($existing['week_rate'] ?? 0.0),
        'value'        => values_enabled() ? dec_in('value', 0.0) : ($existing['value'] ?? 0.0),
        'mass_kg'      => dec_in('mass_kg', 0.0),
        'custom_fields'=> $fields ? json_encode(array_slice($fields, 0, 30), JSON_UNESCAPED_UNICODE) : null,
        'barcode_type' => null,
    ];
    $errors = [];
    $barcodeType = input('barcode_type', $existing['barcode_type'] ?? '');
    if (is_string($barcodeType) && $barcodeType !== '' && isset(assets_barcode_types()[$barcodeType])) {
        $data['barcode_type'] = $barcodeType;
    } elseif ($barcodeType !== '' && $barcodeType !== null) {
        $errors['barcode_type'] = 'Choose a valid barcode type.';
    }
    try {
        $data['tag'] = assets_tag_input(input('tag', ''), $data['name'], 'PRODUCT' . (int) ($existing['id'] ?? 0));
    } catch (DomainException $ex) {
        $errors['tag'] = $ex->getMessage();
    }
    if ($data['name'] === '') {
        $errors['name'] = 'Please enter a name.';
    }
    if ($data['category_id'] && !DB::value('SELECT 1 FROM asset_categories WHERE id = ?', [$data['category_id']])) {
        $errors['category_id'] = 'Choose a valid category.';
    }
    if (str_in('product_link') !== '' && !$data['product_link']) {
        $errors['product_link'] = 'That link is not a valid URL.';
    }
    foreach (values_enabled() ? ['day_rate', 'week_rate', 'value', 'mass_kg'] : ['mass_kg'] as $k) {
        if ($data[$k] < 0 || $data[$k] > 9999999999) {
            $errors[$k] = 'Enter a positive amount.';
        }
    }
    if (count($fields) > 30) {
        $errors['custom_fields'] = 'Up to 30 custom fields are allowed.';
    }
    if ($existing && $existing['tracking_mode'] !== $data['tracking_mode']
        && DB::value('SELECT 1 FROM assets WHERE asset_type_id = ? LIMIT 1', [$existing['id']])) {
        $errors['tracking_mode'] = 'Tracking cannot change once stock records exist. Create a new product to preserve stock and show history.';
    }
    return [$data, $errors];
}
