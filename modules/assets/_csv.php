<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_tag_rebuild.php';

/** Parse by column position: repeated category headers describe a hierarchy. */
function assets_csv_parse($stream): array
{
    $start = ftell($stream);
    if (fread($stream, 3) !== "\xEF\xBB\xBF") { fseek($stream, $start); }
    $start = ftell($stream);
    $headers = fgetcsv($stream, 0, ',', '"', '');
    if (!$headers) { throw new DomainException('The CSV is empty.'); }
    if (!assets_csv_record_valid($stream, $start)) { throw new DomainException('The CSV header has malformed quoting.'); }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
    $headers = array_map(fn ($s) => strtolower(trim((string) $s)), $headers);
    $allowed = ['category', 'subcategory', 'name', 'sku', 'shop_quantity', 'unit', 'default_note', 'description', 'tag'];
    foreach (array_count_values($headers) as $header => $count) {
        if (!in_array($header, $allowed, true) || $count > ($header === 'category' ? 2 : 1)) {
            throw new DomainException('Unknown or repeated column: ' . $header . '.');
        }
    }
    if (!in_array('name', $headers, true) || !in_array('shop_quantity', $headers, true)) {
        throw new DomainException('Required columns: name and shop_quantity.');
    }
    if (count(array_keys($headers, 'category', true)) === 2 && in_array('subcategory', $headers, true)) {
        throw new DomainException('Use two category columns or category/subcategory, not both.');
    }
    $rows = [];
    $record = 1;
    while (true) {
        $start = ftell($stream);
        $cells = fgetcsv($stream, 0, ',', '"', '');
        if ($cells === false) { break; }
        $record++;
        if ($cells === [null]) { continue; }
        if (count($rows) >= 1000) { throw new DomainException('Import at most 1,000 rows per file.'); }
        $row = array_fill_keys($allowed, '');
        $row['row'] = $record;
        $row['errors'] = [];
        if (!assets_csv_record_valid($stream, $start)) { $row['errors'][] = 'Malformed CSV quoting; double embedded quotes inside quoted fields.'; }
        if (count($cells) !== count($headers)) { $row['errors'][] = 'Column count does not match the header.'; }
        $categorySeen = false;
        foreach ($headers as $i => $header) {
            if ($header === 'category') {
                $header = $categorySeen ? 'subcategory' : 'category';
                $categorySeen = true;
            }
            $row[$header] = trim((string) ($cells[$i] ?? ''));
        }
        foreach (['category' => 120, 'subcategory' => 120, 'name' => 190, 'sku' => 190, 'unit' => 255, 'default_note' => 5000, 'description' => 5000, 'tag' => 60] as $key => $limit) {
            if (!mb_check_encoding($row[$key], 'UTF-8') || mb_strlen($row[$key]) > $limit
                || preg_match(in_array($key, ['sku', 'tag'], true) ? '/[\x00-\x1F\x7F]/' : '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $row[$key])) {
                $row['errors'][] = "$key must be UTF-8 text, without control characters, at most $limit characters.";
            }
        }
        if ($row['name'] === '') { $row['errors'][] = 'Product name is required.'; }
        if ($row['subcategory'] !== '' && $row['category'] === '') { $row['errors'][] = 'Subcategory needs a parent category.'; }
        if (!preg_match('/^[0-9]{1,7}$/D', $row['shop_quantity']) || (int) $row['shop_quantity'] > 1000000) {
            $row['errors'][] = 'shop_quantity must be a whole number from 0 to 1,000,000.';
        }
        $rows[] = $row;
    }
    if (!$rows) { throw new DomainException('The CSV contains no product rows.'); }
    return $rows;
}

function assets_csv_record_valid($stream, int $start): bool
{
    $end = ftell($stream);
    fseek($stream, $start);
    $record = fread($stream, $end - $start);
    fseek($stream, $end);
    return (bool) preg_match('/^(?:"(?:[^"]|"")*"|[^",\r\n]*)(?:,(?:"(?:[^"]|"")*"|[^",\r\n]*))*\r?\n?\z/sD', $record);
}

/** Create-only import: neither a duplicate SKU nor a matching name updates stock. */
function assets_csv_preview(array $rows): array
{
    $identifiers = $products = [];
    $structured = DB::value("SELECT `value` FROM settings WHERE `key`='assets.structured_tags'") === '1';
    $paths = assets_category_path_map();
    $existing = [];
    foreach (DB::all('SELECT id, name, category_id FROM asset_types') as $type) {
        $names = $paths[(int) $type['category_id']]['names'] ?? [];
        $existing[assets_csv_product_key($names, $type['name'])] = (int) $type['id'];
    }
    foreach ($rows as $i => $row) {
        $names = array_values(array_filter([$row['category'], $row['subcategory']], fn ($s) => $s !== ''));
        $key = assets_csv_product_key($names, $row['name']);
        $products[$key][] = $i;
        if (isset($existing[$key])) { $rows[$i]['errors'][] = 'Product already exists (ID ' . $existing[$key] . '); imports never overwrite existing products.'; }
        if ($structured && (!$names || $row['tag'] !== '')) {
            $rows[$i]['errors'][] = 'Structured tagging requires a category and generates the stock tag; leave tag blank.';
        }
        foreach (['sku', 'tag'] as $field) {
            if ($row[$field] === '') { continue; }
            $identifiers['v' . mb_strtolower($row[$field])][] = [$i, $field];
            if (assets_identifier_collision($row[$field])) {
                $rows[$i]['errors'][] = "$field \"{$row[$field]}\" is already a stock tag, serial, barcode, location code or show identifier.";
            }
        }
    }
    foreach ($products as $indices) {
        if (count($indices) < 2) { continue; }
        foreach ($indices as $i) { $rows[$i]['errors'][] = 'Duplicate product name/category in CSV rows ' . implode(', ', array_map(fn ($n) => $rows[$n]['row'], $indices)) . '.'; }
    }
    foreach ($identifiers as $entries) {
        if (count($entries) < 2) { continue; }
        $numbers = implode(', ', array_map(fn ($entry) => $rows[$entry[0]]['row'], $entries));
        foreach ($entries as [$i, $field]) {
            $rows[$i]['errors'][] = "Duplicate SKU/tag identifier \"{$rows[$i][$field]}\" in CSV rows $numbers. Correct each conflicting row; no products will be merged.";
        }
    }
    return $rows;
}

function assets_csv_product_key(array $categories, string $name): string
{
    return mb_strtolower(json_encode([...$categories, $name], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE));
}

/** Caller holds the identifier mutex. Existing categories are matched by parent. */
function assets_csv_category(string $name, ?int $parent): int
{
    $matches = DB::all('SELECT id FROM asset_categories WHERE LOWER(name)=LOWER(?) AND ' . ($parent === null ? 'parent_id IS NULL' : 'parent_id=?'), $parent === null ? [$name] : [$name, $parent]);
    if (count($matches) > 1) { throw new DomainException('Category "' . $name . '" is ambiguous. Correct the catalogue before importing.'); }
    if ($matches) { return (int) $matches[0]['id']; }
    $id = DB::insert('asset_categories', ['name' => $name, 'parent_id' => $parent]);
    DB::update('asset_categories', ['tag' => (string) $id], ['id' => $id]);
    audit('asset_category.create', 'asset_category', $id, ['name' => $name, 'source' => 'csv']);
    return $id;
}

function assets_csv_import(array $rows): int
{
    return DB::transaction(function () use ($rows): int {
        assets_lock_identifiers();
        $rows = assets_csv_preview($rows);
        foreach ($rows as $row) {
            if ($row['errors']) { throw new DomainException('Row ' . $row['row'] . ': ' . implode(' ', $row['errors'])); }
        }
        $structured = DB::value("SELECT `value` FROM settings WHERE `key`='assets.structured_tags'") === '1';
        $ids = $skus = [];
        // Reserve every supplied identifier before generating any stock tag/barcode.
        foreach ($rows as $row) {
            foreach (['sku', 'tag'] as $field) {
                if ($row[$field] !== '' && assets_identifier_collision($row[$field])) {
                    throw new DomainException('Row ' . $row['row'] . ': ' . $field . ' "' . $row[$field] . '" conflicts with another identifier. No rows were imported.');
                }
            }
            $category = $row['category'] === '' ? null : assets_csv_category($row['category'], null);
            if ($row['subcategory'] !== '') { $category = assets_csv_category($row['subcategory'], $category); }
            $typeId = DB::insert('asset_types', [
                'name' => $row['name'], 'category_id' => $category, 'tracking_mode' => 'bulk',
                'description' => $row['description'] ?: null, 'custom_fields' => '["Unit","SKU"]',
            ]);
            DB::update('asset_types', ['tag' => (string) $typeId], ['id' => $typeId]);
            $id = DB::insert('assets', [
                'asset_type_id' => $typeId, 'quantity' => (int) $row['shop_quantity'],
                'tag' => $row['tag'] ?: 'pending-' . bin2hex(random_bytes(16)),
                'notes' => $row['default_note'] ?: null,
                'custom_values' => json_encode(['Unit' => $row['unit'], 'SKU' => $row['sku']], JSON_UNESCAPED_UNICODE),
            ]);
            if ($row['sku'] !== '') {
                DB::insert('asset_barcodes', ['asset_id' => $id, 'value' => $row['sku'], 'type' => 'QR_CODE', 'notes' => 'Inventory CSV SKU alias']);
            }
            $ids[$id] = $row['tag'];
            $skus[$id] = $row['sku'];
            audit('asset_type.create', 'asset_type', $typeId, ['name' => $row['name'], 'source' => 'csv']);
        }
        if ($structured) {
            $format = DB::value("SELECT `value` FROM settings WHERE `key`='assets.barcode_format'") ?: 'CODE_128';
            $plan = assets_structured_plan($format);
            foreach ($plan as $id => $entry) {
                if (!isset($ids[$id])) {
                    if (DB::value('SELECT tag FROM assets WHERE id=?', [$id]) !== $entry['value'] || !$entry['barcodes']) {
                        throw new DomainException('Existing structured labels need regeneration before importing.');
                    }
                    foreach ($entry['barcodes'] as $barcode) {
                        if ($barcode['value'] !== $entry['value']) { throw new DomainException('Existing structured barcodes need regeneration before importing.'); }
                    }
                    continue;
                }
                DB::update('assets', ['tag' => $entry['value']], ['id' => $id]);
                if ($entry['value'] !== $skus[$id] || $format !== 'QR_CODE') {
                    DB::insert('asset_barcodes', ['asset_id' => $id, 'value' => $entry['value'], 'type' => $format]);
                } else {
                    throw new DomainException('Generated tag matches the SKU; correct the SKU or category/product tags before importing.');
                }
            }
        } else {
            foreach ($ids as $id => $tag) {
                if ($tag === '') { DB::update('assets', ['tag' => assets_next_tag()], ['id' => $id]); }
                assets_attach_generated_barcode($id);
            }
        }
        foreach (array_keys($ids) as $id) { audit('asset.create', 'asset', $id, ['source' => 'csv']); }
        return count($ids);
    });
}
