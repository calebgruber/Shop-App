<?php
defined('APP_ROOT') || exit;

/**
 * Validate the asset form. $existing = current asset row when editing.
 * Returns [data, errors].
 */
function asset_form_data(?array $existing = null): array
{
    $errors = [];
    $typeId = id_in('asset_type_id');
    $type = $typeId ? DB::one('SELECT * FROM asset_types WHERE id = ?', [$typeId]) : null;
    if (!$type) {
        $errors['asset_type_id'] = 'Choose an asset type.';
    }

    $custom = [];
    $posted = is_array($_POST['custom'] ?? null) ? $_POST['custom'] : [];
    $keep = $existing ? assets_custom_values($existing['custom_values']) : [];
    // inputs are rendered for the type shown on the form; ignore them if the type was changed
    $fields = $type && id_in('custom_type') === $typeId ? assets_custom_fields($type['custom_fields']) : [];
    foreach ($fields as $i => $label) {
        $v = $posted[$i] ?? '';
        $v = is_string($v) ? mb_substr(trim($v), 0, 255) : '';
        if ($v !== '') {
            $custom[$label] = $v;
        }
        unset($keep[$label]);
    }
    // values for fields no longer on the type are kept so nothing is lost
    $custom += $keep;

    $data = [
        'asset_type_id'       => $typeId,
        'tag'                 => str_in('tag', 60),
        'serial'              => str_in('serial', 120) ?: null,
        'storage_location_id' => id_in('storage_location_id'),
        'day_rate'            => dec_in('day_rate', null),
        'week_rate'           => dec_in('week_rate', null),
        'value'               => dec_in('value', null),
        'mass_kg'             => dec_in('mass_kg', null),
        'custom_values'       => $custom ? json_encode($custom, JSON_UNESCAPED_UNICODE) : null,
        'linked_asset_id'     => id_in('linked_asset_id'),
        'notes'               => text_in('notes', 5000) ?: null,
    ];
    if ($data['tag'] === '') {
        $errors['tag'] = 'Every asset needs a tag.';
    } elseif (DB::value('SELECT 1 FROM assets WHERE tag = ? AND id <> ?', [$data['tag'], (int) ($existing['id'] ?? 0)])) {
        $errors['tag'] = 'That tag is already used by another asset.';
    }
    if ($data['storage_location_id'] && !DB::value('SELECT 1 FROM locations WHERE id = ?', [$data['storage_location_id']])) {
        $errors['storage_location_id'] = 'Choose a valid location.';
    }
    foreach (['day_rate', 'week_rate', 'value', 'mass_kg'] as $k) {
        if ($data[$k] !== null && ($data[$k] < 0 || $data[$k] > 9999999999)) {
            $errors[$k] = 'Enter a positive amount or leave blank to use the type default.';
        }
    }
    if ($data['linked_asset_id']) {
        if ($existing && $data['linked_asset_id'] === (int) $existing['id']) {
            $errors['linked_asset_id'] = 'An asset cannot be linked to itself.';
        } elseif (!DB::value('SELECT 1 FROM assets WHERE id = ? AND deleted_at IS NULL', [$data['linked_asset_id']])) {
            $errors['linked_asset_id'] = 'Choose a valid asset.';
        }
    }
    return [$data, $errors];
}
