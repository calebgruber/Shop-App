<?php
defined('APP_ROOT') || exit;

function asset_creation_quantity_limit(string $mode): int
{
    return $mode === 'serial' ? 300 : 1000000;
}

function asset_creation_quantity_valid(?int $quantity, string $mode): bool
{
    return $quantity !== null && $quantity >= 1 && $quantity <= asset_creation_quantity_limit($mode);
}

function asset_batch_serial(?string $serial, int $index): ?string
{
    return $index === 0 ? $serial : null;
}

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
        $errors['asset_type_id'] = 'Choose a product / model.';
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
        'day_rate'            => values_enabled() ? dec_in('day_rate', null) : ($existing['day_rate'] ?? null),
        'week_rate'           => values_enabled() ? dec_in('week_rate', null) : ($existing['week_rate'] ?? null),
        'value'               => values_enabled() ? dec_in('value', null) : ($existing['value'] ?? null),
        'mass_kg'             => dec_in('mass_kg', null),
        'custom_values'       => $custom ? json_encode($custom, JSON_UNESCAPED_UNICODE) : null,
        'linked_asset_id'     => id_in('linked_asset_id'),
        'notes'               => text_in('notes', 5000) ?: null,
        'quantity'            => ($type['tracking_mode'] ?? 'serial') === 'serial' ? 1 : (isset($_POST['quantity']) ? int_in('quantity') : 1),
    ];
    $structured = DB::value("SELECT `value` FROM settings WHERE `key`='assets.structured_tags'") === '1';
    if (!$existing && !$structured && $data['tag'] === '') {
        $data['tag'] = assets_next_tag();
    }
    $minimumQuantity = $existing && ($type['tracking_mode'] ?? 'serial') === 'bulk' ? 0 : 1;
    if ($data['quantity'] === null || $data['quantity'] < $minimumQuantity || $data['quantity'] > 1000000) {
        $errors['quantity'] = 'Enter a quantity between ' . $minimumQuantity . ' and 1,000,000.';
    }
    if ($existing && $typeId !== (int) $existing['asset_type_id']) {
        $errors['asset_type_id'] = 'Stock records cannot move between products. Create new stock to keep allocation history accurate.';
    }
    if ($existing && ($type['tracking_mode'] ?? 'serial') !== 'untracked' && $data['quantity'] < (int) $existing['quantity']) {
        $reserved = (int) DB::value(
            'SELECT COALESCE(SUM(GREATEST(
                    GREATEST(pa.prepared_quantity, pa.picked_quantity) - LEAST(pa.returned_quantity, GREATEST(pa.prepared_quantity, pa.picked_quantity)),
                    CASE WHEN p.deleted_at IS NULL AND COALESCE(ps.assets_released, 0) = 0 AND COALESCE(ps.is_cancelled, 0) = 0
                              AND (p.end_at >= ? OR p.end_at IS NULL OR p.start_at IS NULL)
                         THEN GREATEST(pa.quantity - pa.returned_quantity, 0) ELSE 0 END
                )), 0)
               FROM project_assets pa JOIN projects p ON p.id = pa.project_id LEFT JOIN project_statuses ps ON ps.id = p.status_id
              WHERE pa.asset_id = ?',
            [date('Y-m-d H:i:s'), $existing['id']]
        );
        if ($data['quantity'] < $reserved) {
            $errors['quantity'] = 'Quantity cannot fall below outstanding show reservations (' . $reserved . '). Return or remove allocations first.';
        }
    }
    if ($structured && !$existing) {
        $data['tag'] = '';
    } elseif ($structured && $existing && $data['tag'] !== ($existing['tag'] ?? null)) {
        $errors['tag'] = 'Structured tags cannot be edited individually. Change the category or product tag and regenerate all stock labels.';
    } elseif ($existing && isset($existing['tag']) && $data['tag'] === $existing['tag']) {
        // Existing shared bulk tags are valid and need not be revalidated as a new identifier.
    } elseif ($data['tag'] === '') {
        $errors['tag'] = 'Every asset needs a tag.';
    } elseif (DB::value('SELECT 1 FROM assets WHERE tag = ? AND id <> ?', [$data['tag'], (int) ($existing['id'] ?? 0)])) {
        $errors['tag'] = 'That tag is already used by another asset.';
    } elseif (assets_identifier_collision($data['tag'], (int) ($existing['id'] ?? 0))) {
        $errors['tag'] = 'That tag is already a barcode or identifier for other stock / a show.';
    }
    if ($data['serial'] !== null && (!$existing || $data['serial'] !== ($existing['serial'] ?? null))
        && assets_identifier_collision($data['serial'], (int) ($existing['id'] ?? 0))) {
        $errors['serial'] = 'That serial conflicts with another stock identifier, barcode or show.';
    }
    if ($data['storage_location_id'] && !DB::value('SELECT 1 FROM locations WHERE id = ?', [$data['storage_location_id']])) {
        $errors['storage_location_id'] = 'Choose a valid location.';
    }
    foreach (values_enabled() ? ['day_rate', 'week_rate', 'value', 'mass_kg'] : ['mass_kg'] as $k) {
        if ($data[$k] !== null && ($data[$k] < 0 || $data[$k] > 9999999999)) {
            $errors[$k] = 'Enter a positive amount or leave blank to use the product default.';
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
