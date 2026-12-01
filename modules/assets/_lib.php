<?php
defined('APP_ROOT') || exit;

/**
 * Shared helpers for the Assets module (non-routable partial).
 */

/** Square avatar showing a category icon in the category colour. */
function assets_cat_avatar(?string $icon, ?string $color, string $size = 'sm'): string
{
    $c = hex_color($color, '#2fb344');
    return '<span class="avatar avatar-' . e($size) . ' rounded" style="background-color:' . $c . '22;color:' . $c . '">' . icon($icon ?: 'box', 'icon') . '</span>';
}

/** Category badge with icon. */
function assets_cat_badge(?string $name, ?string $color, ?string $icon): string
{
    if ($name === null || $name === '') {
        return '<span class="badge bg-secondary-lt">Uncategorised</span>';
    }
    $c = hex_color($color, '#868e96');
    return '<span class="badge" style="background-color:' . $c . '22;color:' . $c . '">' . icon($icon ?: 'box', 'me-1') . e($name) . '</span>';
}

/** Decode the JSON list of custom field labels of an asset type. */
function assets_custom_fields(?string $json): array
{
    $v = json_decode((string) $json, true);
    if (!is_array($v)) {
        return [];
    }
    return array_values(array_filter(array_map(fn ($x) => is_string($x) ? trim($x) : '', $v), fn ($x) => $x !== ''));
}

/** Decode an asset's custom values (label => value). */
function assets_custom_values(?string $json): array
{
    $v = json_decode((string) $json, true);
    return is_array($v) ? array_filter($v, fn ($x, $k) => is_string($k) && is_scalar($x), ARRAY_FILTER_USE_BOTH) : [];
}

/** SQL quoted "now" literal (generated server side, safe to embed). */
function assets_now_sql(): string
{
    return DB::pdo()->quote(date('Y-m-d H:i:s'));
}

/** EXISTS() snippet: the asset ($col, e.g. a.id) is on a live project right now. */
function assets_out_now_sql(string $col = 'a.id'): string
{
    DB::assertIdent(str_replace('.', '_', $col));
    $now = assets_now_sql();
    return "EXISTS (SELECT 1 FROM project_assets opa JOIN projects op ON op.id = opa.project_id
                LEFT JOIN project_statuses ops ON ops.id = op.status_id
                WHERE opa.asset_id = $col AND op.deleted_at IS NULL
                  AND COALESCE(ops.assets_released, 0) = 0 AND COALESCE(ops.is_cancelled, 0) = 0
                  AND op.start_at <= $now AND op.end_at >= $now)";
}

/** Subquery returning 2 = blocked, 1 = flagged, NULL/0 = clear (open maintenance jobs). */
function assets_flag_sql(string $col = 'a.id'): string
{
    DB::assertIdent(str_replace('.', '_', $col));
    return "(SELECT MAX(CASE WHEN fj.block_assets = 1 THEN 2 WHEN fj.flag_assets = 1 THEN 1 ELSE 0 END)
               FROM maintenance_job_assets fja JOIN maintenance_jobs fj ON fj.id = fja.job_id
          LEFT JOIN maintenance_statuses fs ON fs.id = fj.status_id
              WHERE fja.asset_id = $col AND fj.deleted_at IS NULL AND COALESCE(fs.is_closed, 0) = 0)";
}

/** Status badges for an asset row having archived / flag_level / out_now keys. */
function assets_status_badges(array $a): string
{
    $out = [];
    if (!empty($a['deleted_at'])) {
        $out[] = badge('Deleted', '#d63939', false);
    }
    if (!empty($a['archived'])) {
        $out[] = badge('Archived', '#868e96');
    }
    $flag = (int) ($a['flag_level'] ?? 0);
    if ($flag === 2) {
        $out[] = '<span class="badge bg-red-lt">' . icon('ban', 'me-1') . 'Blocked</span>';
    } elseif ($flag === 1) {
        $out[] = '<span class="badge bg-orange-lt">' . icon('flag', 'me-1') . 'Flagged</span>';
    }
    if (!empty($a['out_now'])) {
        $out[] = '<span class="badge bg-blue-lt">' . icon('truck-delivery', 'me-1') . 'Out</span>';
    }
    if (!$out) {
        $out[] = '<span class="badge bg-green-lt">' . icon('check', 'me-1') . 'Available</span>';
    }
    return implode(' ', $out);
}

/** Asset type options for selects (category colour/icon + sub line). */
function assets_type_options(): array
{
    $out = [];
    foreach (DB::all(
        'SELECT t.id, t.name, c.name AS cat, c.color, c.icon, m.name AS man
           FROM asset_types t LEFT JOIN asset_categories c ON c.id = t.category_id
      LEFT JOIN manufacturers m ON m.id = t.manufacturer_id
       ORDER BY t.name'
    ) as $r) {
        $out[$r['id']] = ['label' => $r['name'], 'color' => $r['color'] ?: '#868e96', 'icon' => $r['icon'] ?: 'box', 'sub' => implode(' · ', array_filter([$r['cat'], $r['man']]))];
    }
    return $out;
}

/** Storage location options. */
function assets_location_options(): array
{
    $out = [];
    foreach (DB::all('SELECT l.id, l.name, p.name AS parent FROM locations l LEFT JOIN locations p ON p.id = l.parent_id WHERE l.archived = 0 ORDER BY l.name') as $r) {
        $out[$r['id']] = ['label' => $r['name'], 'icon' => 'map-pin', 'sub' => (string) $r['parent']];
    }
    return $out;
}

function assets_manufacturer_options(): array
{
    return DB::pairs('SELECT id, name FROM manufacturers ORDER BY name');
}

function assets_group_options(): array
{
    $out = [];
    foreach (DB::all('SELECT id, name, color FROM asset_groups ORDER BY name') as $r) {
        $out[$r['id']] = ['label' => $r['name'], 'color' => $r['color'], 'icon' => 'stack-2'];
    }
    return $out;
}

function assets_barcode_types(): array
{
    return [
        'CODE_128' => 'Code 128', 'CODE_39' => 'Code 39', 'QR_CODE' => 'QR code', 'DATA_MATRIX' => 'Data Matrix',
        'EAN_13' => 'EAN-13', 'EAN_8' => 'EAN-8', 'UPC_A' => 'UPC-A', 'UPC_E' => 'UPC-E', 'ITF' => 'ITF',
        'CODABAR' => 'Codabar', 'PDF_417' => 'PDF417', 'AZTEC' => 'Aztec',
    ];
}

function assets_barcode_format(): string
{
    $format = setting('assets.barcode_format', 'CODE_128');
    return array_key_exists($format, assets_barcode_types()) ? $format : 'CODE_128';
}

/** Organisation default read directly, so writers see the committed value inside their transaction. */
function assets_default_barcode_format(): string
{
    $format = (string) DB::value("SELECT `value` FROM settings WHERE `key`='assets.barcode_format'");
    return isset(assets_barcode_types()[$format]) ? $format : 'CODE_128';
}

/** A product's own symbology wins; NULL or an unknown value falls back to the default. */
function assets_effective_barcode_format(?string $productFormat, ?string $default = null): string
{
    if ($productFormat !== null && isset(assets_barcode_types()[$productFormat])) {
        return $productFormat;
    }
    return $default ?? assets_default_barcode_format();
}

function assets_type_barcode_format(int $typeId): string
{
    $format = DB::value('SELECT barcode_type FROM asset_types WHERE id=?', [$typeId]);
    return assets_effective_barcode_format($format === null || $format === false ? null : (string) $format);
}

function assets_asset_barcode_format(int $assetId): string
{
    $format = DB::value('SELECT t.barcode_type FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE a.id=?', [$assetId]);
    return assets_effective_barcode_format($format === null || $format === false ? null : (string) $format);
}

/** Return why a value cannot be printed in a symbology, or null when it can. */
function assets_barcode_value_problem(string $value, string $format): ?string
{
    $label = assets_barcode_types()[$format] ?? null;
    if ($label === null) {
        return 'Unsupported barcode type.';
    }
    if ($value === '' || strlen($value) > 760 || mb_strlen($value) > 190 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
        return 'Value is empty, too long or contains control characters.';
    }
    $length = ['EAN_13' => 13, 'EAN_8' => 8, 'UPC_A' => 12, 'UPC_E' => 8][$format] ?? null;
    if ($length !== null) {
        if (!preg_match('/^[0-9]+$/D', $value) || strlen($value) !== $length) {
            return $label . ' needs exactly ' . $length . ' digits including the check digit.';
        }
        $payload = substr($value, 0, -1);
        if ($format === 'UPC_E') {
            [$s, $a, $b, $c, $d, $e, $f] = str_split($payload);
            if (!in_array($s, ['0', '1'], true) || ($f === '3' && $c < '3') || ($f === '4' && $d === '0') || ($f >= '5' && $e === '0')) {
                return 'UPC-E value is not canonical.';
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
            return $label . ' check digit is invalid.';
        }
    }
    $pattern = [
        'ITF' => '/^(?:[0-9]{2})+$/D',
        'CODE_39' => '/^[0-9A-Z \-.$\/+%]+$/D',
        'CODABAR' => '/^[A-D]?[0-9\-$:\/.+]+[A-D]?$/D',
        'CODE_128' => '/^[\x20-\x7e]+$/D',
    ][$format] ?? null;
    if ($pattern !== null && !preg_match($pattern, $value)) {
        return [
            'ITF' => 'ITF needs an even number of digits.',
            'CODE_39' => 'Code 39 supports only upper-case letters, digits, space and - . $ / + %.',
            'CODABAR' => 'Codabar supports only digits, - $ : / . + and optional A-D start/stop characters.',
            'CODE_128' => 'Code 128 supports only printable ASCII characters.',
        ][$format];
    }
    require_once __DIR__ . '/barcodes/_render.php';
    try {
        assets_barcode_svg($value, $format);
    } catch (DomainException $ex) {
        return 'Value cannot be encoded as ' . $label . '.';
    } catch (RuntimeException $ex) {
        // The renderer is optional here; the explicit rules above already apply.
    }
    return null;
}

/**
 * Change a product's symbology and retype its generated stock barcodes.
 * Caller must hold a transaction. SKU aliases and barcodes registered in other
 * symbologies keep their type. Every value is validated before anything is written.
 */
function assets_apply_product_barcode_type(int $typeId, ?string $newType): array
{
    $newType = $newType === '' ? null : $newType;
    if ($newType !== null && !isset(assets_barcode_types()[$newType])) {
        throw new DomainException('Choose a valid barcode type.');
    }
    assets_lock_identifiers();
    $type = DB::one('SELECT id, barcode_type FROM asset_types WHERE id=? FOR UPDATE', [$typeId]);
    if (!$type) {
        throw new DomainException('Product not found.');
    }
    $default = assets_default_barcode_format();
    $stored = $type['barcode_type'] === null ? null : (string) $type['barcode_type'];
    $from = assets_effective_barcode_format($stored, $default);
    $to = assets_effective_barcode_format($newType, $default);
    $changed = [];
    if ($from !== $to) {
        $rows = DB::all(
            'SELECT b.id, b.asset_id, b.value, b.notes FROM asset_barcodes b JOIN assets a ON a.id=b.asset_id
             WHERE a.asset_type_id=? AND a.deleted_at IS NULL AND b.type=? ORDER BY b.id FOR UPDATE',
            [$typeId, $from]
        );
        $bad = $dupes = [];
        $planned = [];
        foreach ($rows as $row) {
            if (assets_is_sku_barcode($row)) {
                continue;
            }
            $problem = assets_barcode_value_problem((string) $row['value'], $to);
            if ($problem !== null) {
                $bad[$problem][] = $row['value'];
                continue;
            }
            $key = $row['asset_id'] . "\0" . $row['value'];
            if (isset($planned[$key]) || DB::value('SELECT 1 FROM asset_barcodes WHERE asset_id=? AND value=? AND type=? LIMIT 1', [$row['asset_id'], $row['value'], $to])) {
                $dupes[] = $row['value'];
                continue;
            }
            $planned[$key] = true;
            $changed[] = (int) $row['id'];
        }
        $label = assets_barcode_types()[$to];
        if ($bad) {
            $count = array_sum(array_map('count', $bad));
            $problem = array_key_first($bad);
            $sample = array_slice(array_merge(...array_values($bad)), 0, 3);
            throw new DomainException($count . ' existing stock barcode' . ($count === 1 ? ' is' : 's are') . ' not valid ' . $label
                . ' (' . implode(', ', $sample) . ($count > 3 ? ', …' : '') . '): ' . $problem . ' Keep the current type or change those barcodes first.');
        }
        if ($dupes) {
            throw new DomainException('Stock already has a ' . $label . ' barcode with the same value (' . implode(', ', array_slice($dupes, 0, 3)) . '). Remove the duplicate first.');
        }
        foreach ($changed as $id) {
            DB::update('asset_barcodes', ['type' => $to], ['id' => $id]);
        }
    }
    if ($stored !== $newType) {
        DB::update('asset_types', ['barcode_type' => $newType], ['id' => $typeId]);
        audit('asset_type.barcode_type', 'asset_type', $typeId, ['from' => $stored, 'to' => $newType, 'format' => $to, 'barcodes' => count($changed)]);
    }
    return ['from' => $from, 'to' => $to, 'barcodes' => count($changed)];
}

function assets_change_product_barcode_type(int $typeId, ?string $newType): array
{
    return DB::transaction(fn () => assets_apply_product_barcode_type($typeId, $newType));
}

/** All identifier writers must hold this row lock until their transaction commits. */
function assets_lock_identifiers(): void
{
    DB::run("INSERT INTO settings (`key`, `value`) VALUES ('assets.identifier_lock', '1')
             ON DUPLICATE KEY UPDATE `value` = `value`");
}

function assets_barcode_collision(string $value, ?int $assetId, string $format): bool
{
    $owner = $assetId ? DB::one('SELECT a.id, a.asset_type_id, a.tag, t.tracking_mode FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE a.id=?', [$assetId]) : null;
    if ($owner && DB::value("SELECT `value` FROM settings WHERE `key`='assets.structured_tags'") === '1' && $owner['tag'] !== $value) {
        return true;
    }
    if (DB::value('SELECT 1 FROM project_orders WHERE barcode=? LIMIT 1', [$value])) { return true; }
    foreach (DB::all('SELECT a.id, a.asset_type_id, a.tag, a.serial, t.tracking_mode FROM assets a JOIN asset_types t ON t.id=a.asset_type_id WHERE a.tag=? OR a.serial=?', [$value, $value]) as $row) {
        if ($owner && (int) $row['id'] === (int) $owner['id']) { continue; }
        if (!$owner || $owner['tracking_mode'] === 'serial' || $row['tracking_mode'] === 'serial'
            || (int) $owner['asset_type_id'] !== (int) $row['asset_type_id'] || $owner['tag'] !== $value
            || $row['tag'] !== $value || (string) $row['serial'] === $value) { return true; }
    }
    foreach (DB::all('SELECT b.asset_id, b.type, a.asset_type_id, a.tag, t.tracking_mode FROM asset_barcodes b LEFT JOIN assets a ON a.id=b.asset_id LEFT JOIN asset_types t ON t.id=a.asset_type_id WHERE b.value=?', [$value]) as $row) {
        if ($owner && (int) $row['asset_id'] === (int) $owner['id']) {
            if ($row['type'] === $format) { return true; }
            continue;
        }
        if (!$owner || !$row['asset_id'] || $owner['tracking_mode'] === 'serial' || $row['tracking_mode'] === 'serial'
            || (int) $owner['asset_type_id'] !== (int) $row['asset_type_id'] || $owner['tag'] !== $value || $row['tag'] !== $value) { return true; }
    }
    return false;
}

function assets_identifier_collision(string $value, int $assetId = 0): bool
{
    return (bool) DB::value('SELECT 1 FROM assets WHERE (tag = ? OR serial = ?) AND id <> ? LIMIT 1', [$value, $value, $assetId])
        || (bool) DB::value('SELECT 1 FROM asset_barcodes WHERE value = ? AND (asset_id IS NULL OR asset_id <> ?) LIMIT 1', [$value, $assetId])
        || (bool) DB::value('SELECT 1 FROM project_orders WHERE barcode = ? LIMIT 1', [$value]);
}

function assets_next_tag(): string
{
    $tag = next_asset_tag();
    return assets_identifier_collision($tag) ? assets_increment_tag($tag) : $tag;
}

function assets_change_stock_state(int $id, string $action): bool
{
    if (!in_array($action, ['archive', 'unarchive', 'delete'], true)) {
        throw new InvalidArgumentException('Invalid stock action.');
    }
    return DB::transaction(function () use ($id, $action) {
        $asset = DB::one('SELECT id, tag FROM assets WHERE id = ? AND deleted_at IS NULL FOR UPDATE', [$id]);
        if (!$asset) { return false; }
        if ($action !== 'unarchive' && DB::value(
            'SELECT 1 FROM project_assets WHERE asset_id = ? AND (prepared_quantity > returned_quantity OR picked_quantity > returned_quantity) LIMIT 1', [$id]
        )) { return false; }
        DB::update('assets', $action === 'delete' ? ['deleted_at' => date('Y-m-d H:i:s')] : ['archived' => $action === 'archive' ? 1 : 0], ['id' => $id]);
        if ($action === 'delete') {
            DB::delete('asset_group_items', ['asset_id' => $id]);
        }
        audit('asset.' . $action, 'asset', $id, ['tag' => $asset['tag']]);
        return true;
    });
}

/**
 * Permanently delete a product and all of its stock records (including soft-deleted ones).
 * Returns null on success, or a human-readable reason why the product was kept.
 * Products referenced by packages, components or show orders, or whose stock has any
 * show/operation/maintenance history or is linked from other products' stock, are skipped.
 */
function assets_purge_product(int $typeId, bool $onlyDeletedStock = false): ?string
{
    return DB::transaction(function () use ($typeId, $onlyDeletedStock): ?string {
        assets_lock_identifiers();
        $type = DB::one('SELECT id, name FROM asset_types WHERE id = ? FOR UPDATE', [$typeId]);
        if (!$type) {
            return 'Product #' . $typeId . ' no longer exists.';
        }
        $name = (string) $type['name'];
        if ($onlyDeletedStock) {
            $live = (int) DB::value('SELECT COUNT(*) FROM assets WHERE asset_type_id = ? AND deleted_at IS NULL', [$typeId]);
            if ($live > 0) {
                return 'This product still has ' . $live . ' stock record' . ($live === 1 ? '' : 's') . ' (including archived). Delete its stock first.';
            }
        }
        $blockers = [
            'SELECT 1 FROM asset_type_components WHERE component_type_id = ? LIMIT 1' => 'is a component of another product',
            'SELECT 1 FROM asset_group_products WHERE asset_type_id = ? LIMIT 1' => 'is used in a package',
            'SELECT 1 FROM project_order_lines WHERE asset_type_id = ? LIMIT 1' => 'is on a show order',
            'SELECT 1 FROM project_assets pa JOIN assets a ON a.id = pa.asset_id WHERE a.asset_type_id = ? LIMIT 1' => 'has stock with show history',
            'SELECT 1 FROM project_asset_operations po JOIN assets a ON a.id = po.asset_id WHERE a.asset_type_id = ? LIMIT 1' => 'has stock with scan/operation history',
            'SELECT 1 FROM maintenance_job_assets mj JOIN assets a ON a.id = mj.asset_id WHERE a.asset_type_id = ? LIMIT 1' => 'has stock with maintenance history',
        ];
        foreach ($blockers as $sql => $reason) {
            if (DB::value($sql, [$typeId])) {
                return $name . ' ' . $reason . '.';
            }
        }
        if (DB::value('SELECT 1 FROM assets o JOIN assets a ON a.id = o.linked_asset_id WHERE a.asset_type_id = ? AND o.asset_type_id <> ? LIMIT 1', [$typeId, $typeId])) {
            return $name . ' has stock linked from another product’s stock.';
        }
        DB::run('UPDATE assets SET linked_asset_id = NULL WHERE asset_type_id = ?', [$typeId]);
        $stock = DB::run('DELETE FROM assets WHERE asset_type_id = ?', [$typeId])->rowCount();
        DB::delete('asset_types', ['id' => $typeId]);
        audit('asset_type.delete', 'asset_type', $typeId, ['name' => $name, 'stock_deleted' => $stock]);
        return null;
    });
}

/**
 * Delete a single product from its page. Live (non-deleted) stock must be deleted first;
 * stock that was already deleted is purged with the product unless it still has history.
 */
function assets_delete_product(int $typeId): ?string
{
    $reason = assets_purge_product($typeId, true);
    if ($reason === null || str_starts_with($reason, 'This product still has')) {
        return $reason;
    }
    return 'This product cannot be deleted: ' . $reason . ' Remove those references first (deleted stock with show, scan or maintenance history is kept for the record).';
}

function assets_tracking_modes(): array
{
    return ['serial' => 'Serial — individual tagged units', 'bulk' => 'Bulk — quantity stock', 'untracked' => 'Untracked — no availability limit'];
}

function assets_abbreviation(string $name): string
{
    $words = preg_split('/[\s\-_\/]+/u', trim($name), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return mb_substr(mb_strtoupper(count($words) > 1
        ? implode('', array_map(fn ($word) => mb_substr($word, 0, 1), $words))
        : mb_substr($name, 0, 3)), 0, 30);
}

/** Explicit tags are strict; generated tags must also work for non-Latin names. */
function assets_tag_input(mixed $value, string $name, string $fallback = 'TAG'): string
{
    if (!is_string($value)) {
        throw new DomainException('Use 1–30 ASCII letters or digits for the tag, or leave it blank.');
    }
    $tag = strtoupper(trim($value, " \t\r\n"));
    if ($tag === '') {
        return assets_code_tag(null, $name, $fallback);
    }
    if (!preg_match('/^[A-Z0-9]{1,30}$/D', $tag)) {
        throw new DomainException('Use 1–30 ASCII letters or digits for the tag, without hyphens or spaces.');
    }
    return $tag;
}

function assets_code_tag(?string $tag, string $name, string $fallback = 'TAG'): string
{
    $tag = strtoupper(trim((string) $tag));
    if (preg_match('/^[A-Z0-9]{1,30}$/D', $tag)) {
        return $tag;
    }
    $generated = preg_replace('/[^A-Z0-9]/', '', assets_abbreviation($name)) ?: '';
    if ($generated === '') {
        $generated = preg_replace('/[^A-Z0-9]/', '', strtoupper($name)) ?: '';
    }
    return substr($generated ?: $fallback, 0, 30);
}

/** One category query, or pure with supplied rows. Cycles/orphans stop safely. */
function assets_category_path_map(?array $rows = null): array
{
    $categories = array_column($rows ?? DB::all('SELECT id, name, tag, parent_id FROM asset_categories'), null, 'id');
    $paths = [];
    foreach ($categories as $id => $category) {
        $names = $tags = $seen = [];
        $current = (int) $id;
        while ($current && isset($categories[$current]) && !isset($seen[$current])) {
            $seen[$current] = true;
            $row = $categories[$current];
            array_unshift($names, $row['name']);
            array_unshift($tags, assets_code_tag($row['tag'] ?? null, $row['name'], 'CAT' . $current));
            $current = (int) ($row['parent_id'] ?? 0);
        }
        $paths[$id] = ['path' => implode(' / ', $names), 'tags' => $tags, 'names' => $names];
    }
    return $paths;
}

/** No queries: use the path map once per page, never per product. */
function assets_product_code(array $type, array $paths): string
{
    $parts = $paths[(int) ($type['category_id'] ?? 0)]['tags'] ?? [];
    $parts[] = assets_code_tag($type['tag'] ?? null, $type['name'], 'PRODUCT' . (int) $type['id']);
    $parts[] = (string) (int) $type['id'];
    return implode('-', $parts);
}

/** Up to two bulk queries; supply already-loaded types/categories to avoid them. */
function assets_product_code_map(?array $types = null, ?array $categories = null): array
{
    $paths = assets_category_path_map($categories);
    $codes = [];
    foreach ($types ?? DB::all('SELECT id, name, tag, category_id FROM asset_types') as $type) {
        $codes[(int) $type['id']] = assets_product_code($type, $paths);
    }
    return $codes;
}

/** Validate a complete adjacency map, including missing parents and indirect cycles. */
function assets_valid_hierarchy(array $parents): bool
{
    foreach ($parents as $id => $parent) {
        $seen = [(int) $id => true];
        while ($parent !== null && (int) $parent !== 0) {
            $parent = (int) $parent;
            if (isset($seen[$parent]) || !array_key_exists($parent, $parents)) {
                return false;
            }
            $seen[$parent] = true;
            $parent = $parents[$parent];
        }
    }
    return true;
}

/**
 * Bulk-sets colour and/or icon on categories. Blank values leave that field unchanged; values are
 * validated with the same rules as the single edit form (#rrggbb colour, Tabler icon name).
 * Returns the number of categories changed.
 */
function assets_category_bulk_style(array $ids, ?string $color, ?string $icon): int
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn ($id) => $id > 0)));
    $color = trim((string) $color);
    $icon = strtolower(trim((string) $icon));
    $icon = str_starts_with($icon, 'ti-') ? substr($icon, 3) : $icon;
    if (!$ids) {
        throw new InvalidArgumentException('Select at least one category.');
    }
    if (count($ids) > 1000) {
        throw new InvalidArgumentException('Too many categories selected.');
    }
    if ($color === '' && $icon === '') {
        throw new InvalidArgumentException('Choose a colour or an icon to apply.');
    }
    if ($color !== '' && !preg_match('/^#[0-9a-fA-F]{6}$/D', $color)) {
        throw new InvalidArgumentException('Colour must be a hex value like #2fb344.');
    }
    if ($icon !== '' && (strlen($icon) > 60 || !preg_match('/^[a-z0-9-]+$/D', $icon))) {
        throw new InvalidArgumentException('Icon must be a Tabler icon name, e.g. bulb or speaker.');
    }
    $data = array_filter(['color' => $color === '' ? null : strtolower($color), 'icon' => $icon === '' ? null : $icon], fn ($v) => $v !== null);
    return DB::transaction(function () use ($ids, $data) {
        $marks = implode(',', array_fill(0, count($ids), '?'));
        $rows = DB::all("SELECT * FROM asset_categories WHERE id IN ($marks) ORDER BY id FOR UPDATE", $ids);
        if (count($rows) !== count($ids)) {
            throw new InvalidArgumentException('One or more selected categories no longer exist. Reload and try again.');
        }
        $changed = 0;
        foreach ($rows as $row) {
            $diff = assets_changed($data, $row);
            if (!$diff) {
                continue;
            }
            DB::update('asset_categories', $data, ['id' => (int) $row['id']]);
            audit('asset_category.update', 'asset_category', (int) $row['id'], ['changed' => $diff, 'bulk' => true]);
            $changed++;
        }
        return $changed;
    });
}

function assets_category_rows(): array
{
    $rows = DB::all('SELECT * FROM asset_categories ORDER BY sort_order, name, id');
    $out = [];
    $walk = function (?int $parent, string $path) use (&$walk, &$out, $rows) {
        foreach ($rows as $row) {
            if (($row['parent_id'] === null ? null : (int) $row['parent_id']) !== $parent) {
                continue;
            }
            $row['path'] = $path . $row['name'];
            $out[] = $row;
            $walk((int) $row['id'], $row['path'] . ' / ');
        }
    };
    $parents = array_column($rows, 'parent_id', 'id');
    if (!assets_valid_hierarchy($parents)) {
        return array_map(fn ($r) => $r + ['path' => $r['name']], $rows);
    }
    $walk(null, '');
    return $out;
}

function assets_category_options(): array
{
    return array_column(assets_category_rows(), 'path', 'id');
}

function assets_category_descendants(int $id): array
{
    $ids = [$id];
    $rows = assets_category_rows();
    for ($i = 0; $i < count($ids); $i++) {
        foreach ($rows as $row) {
            if ((int) $row['parent_id'] === $ids[$i] && !in_array((int) $row['id'], $ids, true)) {
                $ids[] = (int) $row['id'];
            }
        }
    }
    return $ids;
}

/** Planned demand and physical reservations describe the same show, not additive stock. */
function assets_day_allocations(array $allocations, string $day): array
{
    $out = [];
    foreach ($allocations as $row) {
        $inDates = empty($row['start_at']) || empty($row['end_at'])
            || (substr((string) $row['start_at'], 0, 10) <= $day && substr((string) $row['end_at'], 0, 10) >= $day);
        $held = (int) ($row['held'] ?? 0);
        $quantity = $inDates && ($row['live'] ?? true)
            ? max((int) $row['planned'], (int) $row['allocated'], $held) : $held;
        if ($quantity > 0) {
            $out[] = $row + ['occupied' => $quantity];
        }
    }
    return $out;
}

/** Generate a numeric barcode compatible with the configured symbology. */
function assets_generated_barcode(int $id, string $format): string
{
    $digits = ['EAN_13' => 12, 'EAN_8' => 7, 'UPC_A' => 11, 'UPC_E' => 5][$format] ?? 12;
    if (strlen((string) $id) > $digits) {
        throw new RuntimeException('Identifier exceeds the configured barcode capacity. Choose Code 128 or QR code.');
    }
    $value = str_pad((string) $id, $digits, '0', STR_PAD_LEFT);
    if (in_array($format, ['EAN_13', 'EAN_8', 'UPC_A'], true)) {
        $sum = 0;
        for ($i = strlen($value) - 1, $weight = 3; $i >= 0; $i--, $weight = 4 - $weight) {
            $sum += (int) $value[$i] * $weight;
        }
        $value .= (string) ((10 - $sum % 10) % 10);
    } elseif ($format === 'UPC_E') {
        // Canonical zero-suppressed UPC-E payload; avoid ambiguous legacy encodings.
        $value .= '0';
        [$a, $b, $c, $d, $e, $f] = str_split($value);
        $expanded = match ($f) {
            '0', '1', '2' => '0' . $a . $b . $f . '0000' . $c . $d . $e,
            '3' => '0' . $a . $b . $c . '00000' . $d . $e,
            '4' => '0' . $a . $b . $c . $d . '00000' . $e,
            default => '0' . $a . $b . $c . $d . $e . '0000' . $f,
        };
        $sum = 0;
        for ($i = 10, $weight = 3; $i >= 0; $i--, $weight = 4 - $weight) {
            $sum += (int) $expanded[$i] * $weight;
        }
        $value = '0' . $value . (string) ((10 - $sum % 10) % 10);
    } elseif ($format === 'CODABAR') {
        $value = 'A' . $value . 'B';
    }

    return $value;
}

function assets_valid_components(array $edges): bool
{
    $graph = [];
    foreach ($edges as $edge) {
        $graph[(int) $edge['type_id']][] = (int) $edge['component_type_id'];
    }
    $state = [];
    $visit = function (int $id) use (&$visit, &$state, $graph): bool {
        if (($state[$id] ?? 0) === 1) { return false; }
        if (($state[$id] ?? 0) === 2) { return true; }
        $state[$id] = 1;
        foreach ($graph[$id] ?? [] as $child) {
            if (!$visit($child)) { return false; }
        }
        $state[$id] = 2;
        return true;
    };
    foreach (array_keys($graph) as $id) {
        if (!$visit($id)) { return false; }
    }
    return true;
}

function assets_attach_generated_barcode(int $assetId): void
{
    $format = assets_asset_barcode_format($assetId);
    $barcodeId = DB::insert('asset_barcodes', ['asset_id' => $assetId, 'value' => 'pending-' . bin2hex(random_bytes(16)), 'type' => $format]);
    for ($attempt = 0; $attempt < 100; $attempt++) {
        $value = assets_generated_barcode($barcodeId + $attempt, $format);
        if (!DB::value('SELECT 1 FROM asset_barcodes WHERE value = ?', [$value]) && !assets_identifier_collision($value, $assetId)) {
            try {
                DB::update('asset_barcodes', ['value' => $value], ['id' => $barcodeId]);
                return;
            } catch (PDOException $ex) {
                if ((int) ($ex->errorInfo[1] ?? 0) !== 1062) { throw $ex; }
            }
        }
    }
    throw new RuntimeException('Could not generate a free barcode.');
}

/** Remote Tom Select endpoint for asset lookups (app/pages/search.php). */
function assets_remote_url(): string
{
    return url('search', ['format' => 'json', 'type' => 'assets']);
}

/** "A-0042" -> "A-0043"; tags without a numeric tail get "-2", "-3"… Always returns a free tag. */
function assets_increment_tag(string $tag): string
{
    if (preg_match('/^(.*?)(\d+)$/', $tag, $m)) {
        $tail = str_pad((string) ((int) $m[2] + 1), strlen($m[2]), '0', STR_PAD_LEFT);
        $candidate = mb_substr($m[1], 0, 60 - strlen($tail)) . $tail;
    } else {
        $candidate = mb_substr($tag, 0, 58) . '-2';
    }
    $candidate = mb_substr($candidate, 0, 60);
    return assets_identifier_collision($candidate) ? assets_increment_tag($candidate) : $candidate;
}

/** Resolve a posted manufacturer value: an existing id, or a new name to create. */
function assets_resolve_manufacturer(string $posted): ?int
{
    $posted = trim($posted);
    if ($posted === '') {
        return null;
    }
    if (ctype_digit($posted) && DB::value('SELECT 1 FROM manufacturers WHERE id = ?', [(int) $posted])) {
        return (int) $posted;
    }
    $name = mb_substr($posted, 0, 190);
    $existing = DB::value('SELECT id FROM manufacturers WHERE LOWER(name) = LOWER(?)', [$name]);
    if ($existing) {
        return (int) $existing;
    }
    $id = DB::insert('manufacturers', ['name' => $name]);
    audit('manufacturer.create', 'manufacturer', $id, ['name' => $name]);
    return $id;
}

/* -- Plain modal fields with unique ids (several modals per page) -------- */

function assets_modal_input(string $name, string $label, ?string $value, string $uid, array $o = []): string
{
    $id = 'm_' . field_id($name) . '_' . $uid;
    return '<div class="mb-3"><label class="form-label' . (!empty($o['required']) ? ' required' : '') . '" for="' . e($id) . '">' . e($label) . '</label>'
        . '<input' . attrs(['type' => $o['type'] ?? 'text', 'name' => $name, 'id' => $id, 'value' => (string) $value, 'class' => 'form-control', 'required' => !empty($o['required']), 'maxlength' => $o['maxlength'] ?? 190, 'pattern' => $o['pattern'] ?? null, 'placeholder' => $o['placeholder'] ?? null]) . '></div>';
}

function assets_modal_textarea(string $name, string $label, ?string $value, string $uid): string
{
    $id = 'm_' . field_id($name) . '_' . $uid;
    return '<div class="mb-3"><label class="form-label" for="' . e($id) . '">' . e($label) . '</label>'
        . '<textarea name="' . e($name) . '" id="' . e($id) . '" class="form-control" rows="3" data-bs-toggle="autosize">' . e($value) . '</textarea></div>';
}

function assets_modal_color(string $name, string $label, ?string $value, string $uid): string
{
    $id = 'm_' . field_id($name) . '_' . $uid;
    $v = hex_color($value, '#2fb344');
    return '<div class="mb-3"><label class="form-label" for="' . e($id) . '">' . e($label) . '</label>'
        . '<div class="input-group"><span class="input-group-text p-1"><span class="avatar avatar-xs rounded" data-color-preview style="background:' . $v . '"></span></span>'
        . '<input' . attrs(['type' => 'text', 'name' => $name, 'id' => $id, 'value' => $v, 'class' => 'form-control', 'data-coloris' => true, 'pattern' => '#[0-9a-fA-F]{6}', 'maxlength' => 7]) . '></div></div>';
}

function assets_modal_icon(string $name, string $label, ?string $value, string $uid): string
{
    $id = 'm_' . field_id($name) . '_' . $uid;
    $v = preg_replace('/[^a-z0-9-]/', '', (string) $value) ?: 'box';
    return '<div class="mb-3"><label class="form-label" for="' . e($id) . '">' . e($label) . '</label>'
        . '<div class="input-group"><span class="input-group-text" data-icon-preview>' . icon($v) . '</span>'
        . '<input' . attrs(['type' => 'text', 'name' => $name, 'id' => $id, 'value' => $v, 'class' => 'form-control', 'data-icon-input' => true, 'pattern' => '[a-z0-9\-]+', 'maxlength' => 60]) . '>'
        . '<a class="input-group-text" href="https://tabler.io/icons" target="_blank" rel="noopener" title="Browse icons">' . icon('external-link') . '</a></div>'
        . '<small class="form-hint">Any Tabler Icons name, e.g. bulb, speaker, truck</small></div>';
}

/** Tabler modal wrapping a POST form. */
function assets_modal(string $id, string $title, string $action, string $body, array $hidden = [], string $submit = 'Save'): string
{
    $h = csrf_field();
    foreach ($hidden as $k => $v) {
        $h .= '<input type="hidden" name="' . e($k) . '" value="' . e($v) . '">';
    }
    return '<div class="modal modal-blur fade" id="' . e($id) . '" tabindex="-1" aria-hidden="true"><div class="modal-dialog modal-dialog-centered" role="document">'
        . '<form method="post" action="' . e($action) . '" class="modal-content">' . $h
        . '<div class="modal-header"><h5 class="modal-title">' . e($title) . '</h5><button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button></div>'
        . '<div class="modal-body">' . $body . '</div>'
        . '<div class="modal-footer"><button type="button" class="btn btn-link link-secondary me-auto" data-bs-dismiss="modal">Cancel</button>'
        . '<button type="submit" class="btn btn-primary">' . icon('device-floppy') . ' ' . e($submit) . '</button></div>'
        . '</form></div></div>';
}

/** Keys of $data whose value differs from $row (numeric aware) – for audit details. */
function assets_changed(array $data, array $row): array
{
    $out = [];
    foreach ($data as $k => $v) {
        $old = $row[$k] ?? null;
        $same = is_numeric($v) && is_numeric($old) ? (float) $v === (float) $old : (string) $v === (string) $old;
        if (!$same) {
            $out[] = $k;
        }
    }
    return $out;
}

/** Imported product SKUs remain aliases, never regenerated stock identifiers. */
function assets_is_sku_barcode(array $barcode): bool
{
    return ($barcode['notes'] ?? null) === 'Inventory CSV SKU alias';
}

function assets_can_remove_barcode(array $barcode): bool
{
    if (!$barcode['asset_id'] || assets_is_sku_barcode($barcode)
        || DB::value("SELECT `value` FROM settings WHERE `key`='assets.structured_tags'") !== '1') {
        return true;
    }
    return (int) DB::value(
        "SELECT COUNT(*) FROM asset_barcodes WHERE asset_id=? AND (notes IS NULL OR notes<>?)",
        [$barcode['asset_id'], 'Inventory CSV SKU alias']
    ) > 1;
}
