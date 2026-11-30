<?php
defined('APP_ROOT') || exit;

/** Build the literal numeric path, without deriving missing tags from names. */
function assets_numeric_product_base(array $type, array $categories): string
{
    $parts = [];
    $id = (int) ($type['category_id'] ?? 0);
    if (!$id) {
        throw new DomainException('Product ' . $type['id'] . ' needs a category before regeneration.');
    }
    $seen = [];
    while ($id) {
        if (isset($seen[$id]) || !isset($categories[$id])) {
            throw new DomainException('Product ' . $type['id'] . ' has an invalid category hierarchy.');
        }
        $seen[$id] = true;
        $category = $categories[$id];
        if (!preg_match('/^[0-9]{1,30}$/D', (string) ($category['tag'] ?? ''))) {
            throw new DomainException('Category ' . $category['id'] . ' needs a numeric tag before regeneration.');
        }
        array_unshift($parts, $category['tag']);
        $id = (int) ($category['parent_id'] ?? 0);
    }
    if (!preg_match('/^[0-9]{1,30}$/D', (string) ($type['tag'] ?? ''))) {
        throw new DomainException('Product ' . $type['id'] . ' needs a numeric tag before regeneration.');
    }
    $parts[] = $type['tag'];
    return implode('', $parts);
}

/** Ensure the actual payload, not a modified or padded substitute, is printable. */
function assets_validate_structured_barcode(string $value, string $format): void
{
    if (strlen($value) > 60 || !preg_match('/^[0-9]+$/D', $value)) {
        throw new DomainException('Generated identifiers must be numeric and at most 60 digits.');
    }
    $length = ['EAN_13' => 13, 'EAN_8' => 8, 'UPC_A' => 12, 'UPC_E' => 8][$format] ?? null;
    if ($length !== null && strlen($value) !== $length) {
        throw new DomainException($format . ' requires exactly ' . $length . ' digits including its check digit; choose another barcode format or change the tags.');
    }
    if ($format === 'ITF' && strlen($value) % 2 !== 0) {
        throw new DomainException('ITF requires an even number of digits; choose another barcode format or change the tags.');
    }
    if ($format === 'CODABAR') {
        throw new DomainException('Codabar requires start and stop characters, which would change the generated identifier. Choose another barcode format.');
    }
    if ($length !== null) {
        $payload = substr($value, 0, -1);
        if ($format === 'UPC_E') {
            [$s, $a, $b, $c, $d, $e, $f] = str_split($payload);
            if (!in_array($s, ['0', '1'], true) || ($f === '3' && $c < '3')
                || ($f === '4' && $d === '0') || ($f >= '5' && $e === '0')) {
                throw new DomainException('Generated UPC-E identifier is not canonical.');
            }
            $payload = match ($f) {
                '0', '1', '2' => $s . $a . $b . $f . '0000' . $c . $d . $e,
                '3' => $s . $a . $b . $c . '00000' . $d . $e,
                '4' => $s . $a . $b . $c . $d . '00000' . $e,
                default => $s . $a . $b . $c . $d . $e . '0000' . $f,
            };
        }
        $sum = 0;
        for ($i = strlen($payload) - 1, $weight = 3; $i >= 0; $i--, $weight = 4 - $weight) {
            $sum += (int) $payload[$i] * $weight;
        }
        if ((string) ((10 - $sum % 10) % 10) !== substr($value, -1)) {
            throw new DomainException($format . ' requires a valid check digit; choose another barcode format or change the tags.');
        }
    }
    require_once __DIR__ . '/barcodes/_render.php';
    try {
        assets_barcode_svg($value, $format);
    } catch (RuntimeException $ex) {
        throw new DomainException('Barcode rendering is unavailable; install the existing Composer dependencies before regeneration.', 0, $ex);
    }
}

/**
 * $format is the organisation default; products with their own barcode_type use it instead.
 * Lock the complete identifier namespace and validate the entire plan before writing.
 * The caller must be in a transaction. Deleted stock is included so old identifiers
 * cannot be silently reassigned, and sequence numbers remain stable after deletion.
 */
function assets_structured_plan(string $format): array
{
    $categories = array_column(DB::all('SELECT id, parent_id, tag FROM asset_categories ORDER BY id FOR UPDATE'), null, 'id');
    $types = array_column(DB::all('SELECT id, category_id, tag, tracking_mode, barcode_type FROM asset_types ORDER BY id FOR UPDATE'), null, 'id');
    $stock = DB::all('SELECT id, asset_type_id, tag, serial FROM assets ORDER BY id FOR UPDATE');
    $barcodes = DB::all('SELECT id, asset_id, location_id, value, type, notes FROM asset_barcodes ORDER BY id FOR UPDATE');
    // Namespace writers hold the mutex; a consistent read avoids taking order
    // locks after stock locks, which would invert the show workflow lock order.
    $orders = DB::all('SELECT project_id, barcode FROM project_orders ORDER BY project_id');

    $stockBarcodes = [];
    foreach ($barcodes as $barcode) {
        if ($barcode['asset_id'] !== null) {
            if ($barcode['location_id'] !== null) { throw new DomainException('A barcode is attached to both stock and a location; correct it before regeneration.'); }
            if (!assets_is_sku_barcode($barcode)) {
                $stockBarcodes[(int) $barcode['asset_id']][] = $barcode;
            }
        }
    }
    $plan = $used = $sequences = $bases = [];
    foreach ($stock as $row) {
        $typeId = (int) $row['asset_type_id'];
        $type = $types[$typeId] ?? null;
        if (!$type) { throw new DomainException('A stock record has no product.'); }
        $base = $bases[$typeId] ??= assets_numeric_product_base($type, $categories);
        $value = $base;
        if ($type['tracking_mode'] === 'serial') {
            $sequences[$typeId] = ($sequences[$typeId] ?? 0) + 1;
            $value .= (string) $sequences[$typeId];
        }
        $key = 'v' . $value;
        if (isset($used[$key]) && ($used[$key]['type'] !== $typeId || $type['tracking_mode'] === 'serial')) {
            throw new DomainException('Generated identifier ' . $value . ' collides with another product or serial unit.');
        }
        $used[$key] = ['type' => $typeId, 'mode' => $type['tracking_mode']];
        $entries = $stockBarcodes[(int) $row['id']] ?? [];
        $productFormat = assets_effective_barcode_format($type['barcode_type'] ?? null, $format);
        if (!$entries) { assets_validate_structured_barcode($value, $productFormat); }
        $formats = [];
        foreach ($entries as $barcode) {
            if (isset($formats[$barcode['type']])) {
                throw new DomainException('Stock ' . $row['id'] . ' has multiple ' . $barcode['type'] . ' barcodes; resolve them before regeneration.');
            }
            if (!isset(assets_barcode_types()[$barcode['type']])) { throw new DomainException('Stock ' . $row['id'] . ' has an unsupported barcode format.'); }
            $formats[$barcode['type']] = true;
            assets_validate_structured_barcode($value, $barcode['type']);
        }
        $plan[(int) $row['id']] = ['value' => $value, 'type' => $typeId, 'mode' => $type['tracking_mode'], 'barcodes' => $entries, 'format' => $productFormat];
    }
    foreach ($stock as $row) {
        $oldTag = (string) $row['tag'];
        if (isset($used['v' . $oldTag])) {
            $target = $plan[(int) $row['id']];
            $owner = $used['v' . $oldTag];
            if ($target['value'] !== $oldTag && ($owner['type'] !== $target['type'] || $owner['mode'] === 'serial')) {
                throw new DomainException('Generated identifier ' . $oldTag . ' is an existing tag for different stock.');
            }
        }
        $serial = (string) ($row['serial'] ?? '');
        if ($serial !== '' && isset($used['v' . $serial])) {
            $target = $plan[(int) $row['id']];
            if ($target['value'] !== $serial || $target['mode'] !== 'serial') {
                throw new DomainException('Generated identifier ' . $serial . ' conflicts with an existing serial / identifier.');
            }
        }
    }
    foreach ($barcodes as $barcode) {
        $assetId = (int) ($barcode['asset_id'] ?? 0);
        if (isset($used['v' . $barcode['value']])) {
            if ($assetId && isset($plan[$assetId]) && $plan[$assetId]['value'] === $barcode['value']) { continue; }
            throw new DomainException('Generated identifier ' . $barcode['value'] . ' conflicts with an existing barcode or location.');
        }
    }
    foreach ($orders as $order) {
        if ($order['barcode'] !== null && isset($used['v' . $order['barcode']])) {
            throw new DomainException('Generated identifier ' . $order['barcode'] . ' conflicts with a show barcode.');
        }
    }
    return $plan;
}

function assets_rebuild_tags(): int
{
    return DB::transaction(function (): int {
        assets_lock_identifiers();
        // Lock the format setting before any data used by the plan.
        $format = DB::value("SELECT `value` FROM settings WHERE `key` = 'assets.barcode_format' FOR UPDATE") ?: 'CODE_128';
        if (!isset(assets_barcode_types()[$format])) { throw new DomainException('Choose a valid barcode format first.'); }
        $plan = assets_structured_plan($format);
        foreach ($plan as $id => $entry) {
            DB::update('assets', ['tag' => $entry['value']], ['id' => $id]);
            if ($entry['barcodes']) {
                foreach ($entry['barcodes'] as $barcode) {
                    DB::update('asset_barcodes', ['value' => $entry['value']], ['id' => $barcode['id']]);
                }
            } else {
                DB::insert('asset_barcodes', ['asset_id' => $id, 'value' => $entry['value'], 'type' => $entry['format']]);
            }
        }
        setting_set('assets.structured_tags', '1');
        audit('assets.tags_rebuild', 'asset', null, ['count' => count($plan), 'format' => $format]);
        return count($plan);
    });
}
