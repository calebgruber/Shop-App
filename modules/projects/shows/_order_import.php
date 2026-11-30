<?php
/**
 * Spreadsheet/CSV import into a show's current draft product order.
 * Parsing (CSV/workbook reading, session tokens) is shared with the inventory import
 * in modules/assets/_csv.php; saving goes through projects_order_save_lines().
 */
defined('APP_ROOT') || exit;
require_once APP_ROOT . '/modules/assets/_csv.php';
require_once __DIR__ . '/_order.php';

function projects_order_import_fields(bool $finance): array
{
    $fields = [
        'sku' => 'SKU / barcode / product code',
        'name' => 'Product name',
        'category' => 'Category (optional, disambiguates names)',
        'quantity' => 'Quantity (required)',
        'price' => 'Unit rental price',
        'notes' => 'Notes',
    ];
    if (!$finance) {
        unset($fields['price']);
    }
    return $fields;
}

/** Suggest destinations by header alias; unknown, repeated or disallowed headers default to Ignore. */
function projects_order_import_detect_mapping(array $headers, bool $finance): array
{
    $aliases = [
        'sku' => ['sku', 'product_sku', 'barcode', 'code', 'item_code', 'product_code', 'stock_code', 'tag', 'product_tag'],
        'name' => ['name', 'product', 'product_name', 'item', 'item_name', 'description'],
        'category' => ['category', 'category_path', 'department', 'subcategory'],
        'quantity' => ['quantity', 'qty', 'required', 'required_quantity', 'order_quantity', 'count'],
        'price' => ['price', 'unit_price', 'rental', 'rental_price', 'unit_rental', 'rate'],
        'notes' => ['notes', 'note', 'comment', 'comments'],
    ];
    $allowed = projects_order_import_fields($finance);
    $mapping = [];
    $used = [];
    foreach ($headers as $header) {
        $normalized = preg_replace('/[\s-]+/u', '_', mb_strtolower(trim((string) $header)));
        $target = '';
        foreach ($aliases as $field => $names) {
            if (isset($allowed[$field]) && in_array($normalized, $names, true)) { $target = $field; break; }
        }
        if ($target !== '' && isset($used[$target])) { $target = ''; }
        $mapping[] = $target;
        if ($target !== '') { $used[$target] = true; }
    }
    return $mapping;
}

function projects_order_import_validate_mapping(mixed $mapping, int $columns, bool $finance): array
{
    if (!is_array($mapping) || array_keys($mapping) !== range(0, $columns - 1)) {
        throw new DomainException('Choose one destination for every column.');
    }
    $allowed = projects_order_import_fields($finance);
    $used = [];
    foreach ($mapping as $target) {
        if (!is_string($target) || ($target !== '' && !isset($allowed[$target]))) {
            throw new DomainException('Each column must map to a supported field or Ignore.');
        }
        if ($target === '') { continue; }
        if (isset($used[$target])) { throw new DomainException('Map each field only once.'); }
        $used[$target] = true;
    }
    if (!isset($used['quantity'])) { throw new DomainException('Map one column to quantity.'); }
    if (!isset($used['sku']) && !isset($used['name'])) { throw new DomainException('Map a SKU/barcode column or a product name column so rows can be matched.'); }
    return $mapping;
}

/** Apply a positional mapping and validate each row's values. */
function projects_order_import_map(array $raw, mixed $mapping, bool $finance): array
{
    $mapping = projects_order_import_validate_mapping($mapping, count($raw['headers']), $finance);
    $fields = ['sku', 'name', 'category', 'quantity', 'price', 'notes'];
    $rows = [];
    foreach ($raw['rows'] as $record) {
        $row = array_fill_keys($fields, '');
        $row['row'] = $record['row'];
        $row['errors'] = $record['errors'];
        foreach ($mapping as $i => $target) {
            if ($target !== '') { $row[$target] = trim((string) ($record['cells'][$i] ?? '')); }
        }
        foreach (['sku' => 190, 'name' => 190, 'category' => 400, 'notes' => 5000, 'quantity' => 20, 'price' => 20] as $key => $limit) {
            if (!mb_check_encoding($row[$key], 'UTF-8') || mb_strlen($row[$key]) > $limit
                || preg_match($key === 'notes' ? '/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/' : '/[\x00-\x1F\x7F]/', $row[$key])) {
                $row['errors'][] = "$key must be UTF-8 text, without control characters, at most $limit characters.";
                $row[$key] = '';
            }
        }
        if ($row['sku'] === '' && $row['name'] === '') { $row['errors'][] = 'A SKU/barcode or product name is required.'; }
        if (!preg_match('/^\d{1,6}$/D', $row['quantity']) || (int) $row['quantity'] > 100000) {
            $row['errors'][] = 'Quantity must be a whole number from 0 to 100000.';
        }
        if ($row['price'] !== '' && (!is_numeric($row['price']) || (float) $row['price'] < 0 || (float) $row['price'] > 9999999999.99)) {
            $row['errors'][] = 'Price must be a nonnegative amount.';
        }
        $rows[] = $row;
    }
    return $rows;
}

/** @return array<string, int[]> lowercase barcode / stock tag => product ids */
function projects_order_import_barcode_index(array $codes): array
{
    $codes = array_values(array_unique(array_filter(array_map('strval', $codes), fn ($c) => $c !== '')));
    $index = [];
    foreach (array_chunk($codes, 200) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        $hits = DB::all(
            "SELECT b.value AS code, a.asset_type_id FROM asset_barcodes b JOIN assets a ON a.id=b.asset_id WHERE a.deleted_at IS NULL AND b.value IN ($marks)
             UNION SELECT a.tag AS code, a.asset_type_id FROM assets a WHERE a.deleted_at IS NULL AND a.tag IN ($marks)",
            array_merge($chunk, $chunk)
        );
        foreach ($hits as $hit) {
            $index[mb_strtolower((string) $hit['code'])][(int) $hit['asset_type_id']] = (int) $hit['asset_type_id'];
        }
    }
    return array_map('array_values', $index);
}

/** Does a category cell match a product's full path ("Audio - Speakers") or its leaf? */
function projects_order_import_category_matches(string $wanted, ?string $path): bool
{
    $normalize = fn (string $s) => mb_strtolower(trim(preg_replace('/\s*(?:-|\/|>|›)\s*/u', ' - ', $s)));
    $wanted = $normalize($wanted);
    $path = $normalize((string) $path);
    if ($wanted === $path) { return true; }
    $parts = explode(' - ', $path);
    return $wanted === end($parts);
}

/**
 * Pure matcher. SKU/barcode/product code first (SKU aliases are barcodes), then exact
 * name optionally narrowed by category. Returns rows with status matched/ambiguous/unmatched/invalid.
 */
function projects_order_import_match(array $rows, array $catalog, array $barcodeIndex): array
{
    $byId = [];
    $byCode = [];
    $byName = [];
    foreach ($catalog as $product) {
        $id = (int) $product['id'];
        $byId[$id] = $product;
        foreach (['tag', 'product_code'] as $key) {
            $code = mb_strtolower(trim((string) ($product[$key] ?? '')));
            if ($code !== '') { $byCode[$code][$id] = $id; }
        }
        $byName[mb_strtolower(trim((string) $product['name']))][$id] = $id;
    }
    foreach ($rows as &$row) {
        $row += ['status' => 'invalid', 'asset_type_id' => null, 'product' => '', 'product_category' => '', 'match_by' => '', 'message' => ''];
        if ($row['errors']) { continue; }
        $ids = [];
        $by = '';
        if ($row['sku'] !== '') {
            $key = mb_strtolower($row['sku']);
            foreach ($barcodeIndex[$key] ?? [] as $id) {
                if (isset($byId[$id])) { $ids[$id] = $id; }
            }
            $ids += $byCode[$key] ?? [];
            $by = 'SKU / barcode / code';
        }
        if (!$ids && $row['name'] !== '') {
            $ids = $byName[mb_strtolower($row['name'])] ?? [];
            $by = 'Name';
            if ($ids && $row['category'] !== '') {
                $ids = array_filter($ids, fn ($id) => projects_order_import_category_matches($row['category'], $byId[$id]['category_name'] ?? null));
                $by = 'Name + category';
            }
        } elseif (count($ids) > 1 && $row['category'] !== '') {
            $narrowed = array_filter($ids, fn ($id) => projects_order_import_category_matches($row['category'], $byId[$id]['category_name'] ?? null));
            $ids = $narrowed ?: $ids;
        }
        if (count($ids) === 1) {
            $id = (int) reset($ids);
            $row['status'] = 'matched';
            $row['asset_type_id'] = $id;
            $row['product'] = (string) $byId[$id]['name'];
            $row['product_category'] = (string) ($byId[$id]['category_name'] ?? '');
            $row['match_by'] = $by;
        } elseif ($ids) {
            $row['status'] = 'ambiguous';
            $row['message'] = 'Matches ' . count($ids) . ' products: ' . implode(', ', array_slice(array_map(fn ($id) => $byId[$id]['name'] . ' (' . ($byId[$id]['category_name'] ?? 'Uncategorised') . ')', $ids), 0, 5)) . '. Add a category or use a unique SKU.';
        } else {
            $row['status'] = 'unmatched';
            $row['message'] = 'No product matches this ' . ($row['sku'] !== '' ? 'SKU/barcode' . ($row['name'] !== '' ? ' or name' : '') : 'name') . ($row['category'] !== '' && $row['name'] !== '' ? ' in this category' : '') . '.';
        }
    }
    return $rows;
}

/**
 * Pure merge of matched rows into the current draft lines.
 * replace: imported quantity becomes the required quantity; add: it is added to it.
 * Products not in the file are left unchanged; repeated rows for a product are summed.
 */
function projects_order_import_merge(array $draftLines, array $matchedRows, string $mode, bool $finance): array
{
    if (!in_array($mode, ['replace', 'add'], true)) {
        throw new InvalidArgumentException('Choose whether to replace or add to quantities.');
    }
    $imports = [];
    foreach ($matchedRows as $row) {
        if (($row['status'] ?? '') !== 'matched') { continue; }
        $id = (int) $row['asset_type_id'];
        $imports[$id] ??= ['quantity' => 0, 'price' => null, 'notes' => []];
        $imports[$id]['quantity'] += (int) $row['quantity'];
        if ($finance && $row['price'] !== '') { $imports[$id]['price'] = round((float) $row['price'], 2); }
        if ($row['notes'] !== '' && !in_array($row['notes'], $imports[$id]['notes'], true)) { $imports[$id]['notes'][] = $row['notes']; }
    }
    $lines = [];
    foreach ($draftLines as $line) {
        $id = (int) $line['asset_type_id'];
        $out = ['asset_type_id' => $id, 'required_quantity' => (int) $line['required_quantity'], 'spare_quantity' => (int) $line['spare_quantity'], 'notes' => (string) ($line['notes'] ?? '')];
        if ($finance && isset($line['rental_price'])) { $out['rental_price'] = $line['rental_price']; }
        $lines[$id] = $out;
    }
    foreach ($imports as $id => $import) {
        $line = $lines[$id] ?? ['asset_type_id' => $id, 'required_quantity' => 0, 'spare_quantity' => 0, 'notes' => ''];
        $line['required_quantity'] = $mode === 'add' ? $line['required_quantity'] + $import['quantity'] : $import['quantity'];
        if ($line['required_quantity'] > 100000) {
            throw new InvalidArgumentException('Imported quantities exceed the 100000 limit for a product.');
        }
        if ($import['price'] !== null) { $line['rental_price'] = $import['price']; }
        if ($import['notes']) {
            $notes = implode("\n", $import['notes']);
            $line['notes'] = $mode === 'replace' || $line['notes'] === '' ? $notes
                : (str_contains($line['notes'], $notes) ? $line['notes'] : $line['notes'] . "\n" . $notes);
        }
        $lines[$id] = $line;
    }
    foreach ($lines as &$line) {
        $line['required_quantity'] = (string) $line['required_quantity'];
        $line['spare_quantity'] = (string) $line['spare_quantity'];
    }
    unset($line);
    return array_values($lines);
}
