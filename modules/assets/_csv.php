<?php
defined('APP_ROOT') || exit;
require_once __DIR__ . '/_lib.php';
require_once __DIR__ . '/_tag_rebuild.php';

function assets_csv_fields(): array
{
    return ['category', 'subcategory', 'name', 'sku', 'shop_quantity', 'unit', 'default_note', 'description', 'tag', 'tracking'];
}

/** Import tracking choices; "none" is accepted in spreadsheets as an alias for untracked. */
function assets_csv_tracking_modes(): array
{
    return ['bulk' => 'Bulk quantity', 'serial' => 'Serial units', 'untracked' => 'Untracked'];
}

/** Largest number of individual serial units one row may create. */
function assets_csv_serial_limit(): int
{
    return 1000;
}

function assets_csv_tracking_value(string $value): ?string
{
    $value = mb_strtolower(trim($value));
    if ($value === '') { return 'bulk'; }
    if ($value === 'none') { return 'untracked'; }
    return isset(assets_csv_tracking_modes()[$value]) ? $value : null;
}

/**
 * Apply the confirmed per-row tracking selection to preview rows.
 * Keys must be exactly the preview row indexes and values must be allowlisted.
 */
function assets_csv_apply_tracking(array $rows, $selection): array
{
    if (is_array($selection)) { ksort($selection); }
    if (!is_array($selection) || array_map('strval', array_keys($selection)) !== array_map('strval', array_keys($rows))) {
        throw new DomainException('Choose a tracking mode for every previewed row.');
    }
    foreach ($selection as $i => $mode) {
        if (!is_string($mode) || !isset(assets_csv_tracking_modes()[$mode])) {
            throw new DomainException('Choose bulk, serial or untracked tracking for every row.');
        }
        $rows[$i]['tracking'] = $mode;
    }
    return $rows;
}

/** Suggest destinations without ever using a header as a row key. */
function assets_csv_detect_mapping(array $headers): array
{
    $aliases = [
        'category' => ['category', 'parent_category', 'main_category', 'department'],
        'subcategory' => ['subcategory', 'sub_category', 'child_category'],
        'name' => ['name', 'product', 'product_name', 'item', 'item_name', 'asset_name'],
        'sku' => ['sku', 'product_sku', 'item_code', 'product_code', 'stock_code'],
        'shop_quantity' => ['shop_quantity', 'quantity', 'qty', 'stock', 'stock_quantity', 'stock_qty', 'shop_qty'],
        'unit' => ['unit', 'units', 'uom', 'unit_of_measure'],
        'default_note' => ['default_note', 'default_notes', 'note', 'notes', 'stock_notes'],
        'description' => ['description', 'product_description', 'item_description'],
        'tag' => ['tag', 'stock_tag', 'asset_tag'],
        'tracking' => ['tracking', 'tracking_mode', 'tracking_type', 'stock_tracking'],
    ];
    $mapping = [];
    $used = [];
    // An explicit subcategory takes precedence over a second category header.
    $hasSubcategory = false;
    foreach ($headers as $header) {
        $normalized = preg_replace('/[\s-]+/u', '_', mb_strtolower(trim((string) $header)));
        if (in_array($normalized, $aliases['subcategory'], true)) { $hasSubcategory = true; }
    }
    foreach ($headers as $header) {
        $normalized = preg_replace('/[\s-]+/u', '_', mb_strtolower(trim((string) $header)));
        $target = '';
        foreach ($aliases as $field => $names) {
            if (in_array($normalized, $names, true)) { $target = $field; break; }
        }
        if ($target === 'category' && isset($used['category']) && !$hasSubcategory && !isset($used['subcategory'])) {
            $target = 'subcategory';
        }
        if ($target !== '' && isset($used[$target])) { $target = ''; }
        $mapping[] = $target;
        if ($target !== '') { $used[$target] = true; }
    }
    return $mapping;
}

/** Read the first record as headers, preserving unknown/blank/repeated labels. */
function assets_csv_read($stream, string $delimiter = ','): array
{
    if (!in_array($delimiter, [',', "\t"], true)) {
        throw new DomainException('Unsupported spreadsheet delimiter.');
    }
    $start = ftell($stream);
    if (fread($stream, 3) !== "\xEF\xBB\xBF") { fseek($stream, $start); }
    $start = ftell($stream);
    $headers = fgetcsv($stream, 0, $delimiter, '"', '');
    if (!$headers) { throw new DomainException('The CSV is empty.'); }
    if (!assets_csv_record_valid($stream, $start, $delimiter)) { throw new DomainException('The CSV header has malformed quoting.'); }
    $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
    $headers = array_map(fn ($s) => (string) $s, $headers);
    if (count($headers) > 100) { throw new DomainException('Import at most 100 columns per file.'); }
    $rows = [];
    $record = 1;
    while (true) {
        $start = ftell($stream);
        $cells = fgetcsv($stream, 0, $delimiter, '"', '');
        if ($cells === false) { break; }
        $record++;
        if ($cells === [null]) { continue; }
        if (count($rows) >= 1000) { throw new DomainException('Import at most 1,000 rows per file.'); }
        $row = ['row' => $record, 'cells' => $cells, 'errors' => []];
        if (!assets_csv_record_valid($stream, $start, $delimiter)) { $row['errors'][] = 'Malformed CSV quoting in the spreadsheet; double embedded quotes inside quoted fields.'; }
        if (count($cells) > count($headers)) { $row['errors'][] = 'Column count exceeds the header.'; }
        $rows[] = $row;
    }
    if (!$rows) { throw new DomainException('The CSV contains no product rows.'); }
    return ['headers' => $headers, 'rows' => $rows];
}

function assets_csv_validate_mapping($mapping, int $columns): array
{
    if (!is_array($mapping) || array_keys($mapping) !== range(0, $columns - 1)) {
        throw new DomainException('Choose one destination for every CSV column.');
    }
    $used = [];
    foreach ($mapping as $target) {
        if (!is_string($target) || ($target !== '' && !in_array($target, assets_csv_fields(), true))) {
            throw new DomainException('Each column must map to a supported field or Ignore.');
        }
        if ($target === '') { continue; }
        if (isset($used[$target])) { throw new DomainException('Map each field only once; category and subcategory are separate fields.'); }
        $used[$target] = true;
    }
    if (!isset($used['name'])) { throw new DomainException('Map one column to name. Every product row needs a name.'); }
    return $mapping;
}

function assets_csv_map(array $raw, $mapping): array
{
    $mapping = assets_csv_validate_mapping($mapping, count($raw['headers']));
    $rows = [];
    foreach ($raw['rows'] as $record) {
        $row = array_fill_keys(assets_csv_fields(), '');
        $row['row'] = $record['row'];
        $row['errors'] = $record['errors'];
        foreach ($mapping as $i => $target) {
            if ($target !== '') { $row[$target] = trim((string) ($record['cells'][$i] ?? '')); }
        }
        if ($row['shop_quantity'] === '') { $row['shop_quantity'] = '0'; }
        $tracking = assets_csv_tracking_value($row['tracking']);
        if ($tracking === null) {
            $row['errors'][] = 'tracking must be bulk, serial, untracked or none.';
            $tracking = 'bulk';
        }
        $row['tracking'] = $tracking;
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
    return $rows;
}

/** Read the first sheet from a spreadsheet file without evaluating formulas. */
function assets_csv_read_workbook(string $path, string $extension): array
{
    $types = [
        'xlsx'=>'Xlsx','xlsm'=>'Xlsx','xltx'=>'Xlsx','xltm'=>'Xlsx',
        'xls'=>'Xls','xlt'=>'Xls','ods'=>'Ods','gnumeric'=>'Gnumeric',
        'xml'=>'Xml','slk'=>'Slk','html'=>'Html','htm'=>'Html',
    ];
    if (!isset($types[$extension])) {
        throw new DomainException('Choose a supported spreadsheet: XLSX, XLS, XLSM, ODS, Gnumeric, XML, SYLK, HTML, CSV or TSV.');
    }
    if (assets_csv_is_zip_archive($path)) {
        assets_csv_validate_workbook_archive($path);
    }
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        throw new DomainException('Spreadsheet import is unavailable because Composer dependencies are not installed.');
    }
    require_once $autoload;
    $readerType = 'unknown';
    try {
        $readerTypes = [
            \PhpOffice\PhpSpreadsheet\IOFactory::READER_XLSX,
            \PhpOffice\PhpSpreadsheet\IOFactory::READER_XLS,
            \PhpOffice\PhpSpreadsheet\IOFactory::READER_ODS,
            \PhpOffice\PhpSpreadsheet\IOFactory::READER_GNUMERIC,
            \PhpOffice\PhpSpreadsheet\IOFactory::READER_XML,
            \PhpOffice\PhpSpreadsheet\IOFactory::READER_SLK,
            \PhpOffice\PhpSpreadsheet\IOFactory::READER_HTML,
        ];
        $reader = \PhpOffice\PhpSpreadsheet\IOFactory::createReaderForFile($path, $readerTypes);
        $readerType = (new ReflectionClass($reader))->getShortName();
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $reader->setAllowExternalImages(false);
        $htmlReader = $reader instanceof \PhpOffice\PhpSpreadsheet\Reader\Html;
        if ($htmlReader) {
            $sheetName = null;
        } else {
            $sheets = $reader->listWorksheetInfo($path);
            if (!$sheets || empty($sheets[0]['worksheetName'])) {
                throw new DomainException('The spreadsheet has no readable worksheets.');
            }
            $info = $sheets[0];
            if ((int)($info['totalColumns'] ?? 0) > 100) {
                throw new DomainException('Import at most 100 worksheet columns.');
            }
            if ((int)($info['totalRows'] ?? 0) > 1001) {
                throw new DomainException('Import at most 1,000 product rows plus one header row.');
            }
            $sheetName = $info['worksheetName'];
            $reader->setLoadSheetsOnly($sheetName);
            $reader->setReadFilter(new class implements \PhpOffice\PhpSpreadsheet\Reader\IReadFilter {
                public function readCell(string $columnAddress, int $row, string $worksheetName = ''): bool
                {
                    return $row <= 1001
                        && \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($columnAddress) <= 100;
                }
            });
        }
        $spreadsheet = $reader->load($path);
        try {
            $sheet = $htmlReader ? $spreadsheet->getSheet(0) : $spreadsheet->getSheetByName($sheetName);
            if (!$sheet) {
                throw new DomainException('The spreadsheet has no readable worksheets.');
            }
            $highestRow = $sheet->getHighestDataRow();
            $highestColumn = \PhpOffice\PhpSpreadsheet\Cell\Coordinate::columnIndexFromString($sheet->getHighestDataColumn());
            if ($highestColumn > 100) {
                throw new DomainException('Import at most 100 worksheet columns.');
            }
            if ($highestRow > 1001) {
                throw new DomainException('Import at most 1,000 product rows plus one header row.');
            }
            $lastRow = max(1, $highestRow);
            $lastColumn = max(1, $highestColumn);
            $range = 'A1:' . \PhpOffice\PhpSpreadsheet\Cell\Coordinate::stringFromColumnIndex($lastColumn) . $lastRow;
            $matrix = $sheet->rangeToArray($range, null, false, false, false);
        } finally {
            $spreadsheet->disconnectWorksheets();
        }
    } catch (DomainException $error) {
        throw $error;
    } catch (Throwable $error) {
        error_log('Spreadsheet import failed (' . $extension . ', ' . $readerType . '): ' . $error::class . ': ' . $error->getMessage());
        $message = $readerType === 'unknown'
            ? 'The file could not be read as a supported spreadsheet.'
            : 'The ' . $readerType . ' spreadsheet reader could not read this file.';
        throw new DomainException($message . ' Try saving a fresh copy as XLSX or ODS.');
    }
    if (!$matrix || !isset($matrix[0])) {
        throw new DomainException('The spreadsheet is empty.');
    }
    $toText = static function (mixed $value): string {
        if ($value === null) { return ''; }
        if (is_scalar($value)) { return (string)$value; }
        if (is_object($value) && method_exists($value, '__toString')) { return (string)$value; }
        return '';
    };
    $headers = array_map($toText, array_shift($matrix));
    $rows = [];
    $totalTextBytes = array_sum(array_map(static fn($header)=>strlen($header),$headers));
    foreach ($matrix as $index => $cells) {
        $cells = array_map($toText, $cells);
        foreach ($cells as $cell) {
            $totalTextBytes += strlen($cell);
            if ($totalTextBytes > 5 * 1024 * 1024) {
                throw new DomainException('Imported worksheet text is limited to 5 MB.');
            }
        }
        if (count(array_filter($cells, static fn($value)=>$value !== '')) === 0) { continue; }
        if (count($rows) >= 1000) {
            throw new DomainException('Import at most 1,000 product rows.');
        }
        $rows[] = ['row'=>$index + 2,'cells'=>$cells,'errors'=>[]];
    }
    if (!$rows) {
        throw new DomainException('The spreadsheet contains no product rows.');
    }
    return ['headers'=>$headers,'rows'=>$rows];
}

function assets_csv_is_zip_archive(string $path): bool
{
    $stream = fopen($path, 'rb');
    if (!$stream) { return false; }
    try {
        $signature = fread($stream, 4);
    } finally {
        fclose($stream);
    }
    return in_array($signature, ["PK\x03\x04", "PK\x05\x06", "PK\x07\x08"], true);
}

/** Cap the expanded ZIP size before a workbook reader processes untrusted XML. */
function assets_csv_validate_workbook_archive(string $path): void
{
    if (!class_exists(ZipArchive::class)) {
        throw new DomainException('Enable the PHP zip extension to import XLSX and ODS spreadsheets.');
    }
    $archive = new ZipArchive();
    if ($archive->open($path) !== true) {
        throw new DomainException('The workbook is not a valid XLSX/ODS archive.');
    }
    try {
        if ($archive->numFiles > 1000) {
            throw new DomainException('The workbook contains too many internal files.');
        }
        $expanded = 0;
        for ($i=0; $i<$archive->numFiles; $i++) {
            $stat = $archive->statIndex($i);
            if (!$stat || !isset($stat['size']) || $stat['size'] < 0) {
                throw new DomainException('The workbook contains an invalid internal file.');
            }
            $expanded += (int)$stat['size'];
            if ($expanded > 50 * 1024 * 1024) {
                throw new DomainException('The expanded workbook must be at most 50 MB.');
            }
        }
    } finally {
        $archive->close();
    }
}

/** Existing callers get automatic positional mapping; the UI can override it. */
function assets_csv_parse($stream, ?array $mapping = null, string $delimiter = ','): array
{
    $raw = assets_csv_read($stream, $delimiter);
    return assets_csv_map($raw, $mapping ?? assets_csv_detect_mapping($raw['headers']));
}

function assets_csv_session_valid($saved, $token): bool
{
    return is_array($saved) && isset($saved['token'], $saved['expires'])
        && is_string($saved['token']) && is_string($token)
        && hash_equals($saved['token'], $token) && $saved['expires'] >= time();
}

function assets_csv_record_valid($stream, int $start, string $delimiter = ','): bool
{
    $end = ftell($stream);
    fseek($stream, $start);
    $record = fread($stream, $end - $start);
    fseek($stream, $end);
    $quoted = '"(?:[^"]|"")*"';
    $unquoted = $delimiter === "\t" ? '[^"\t\r\n]*' : '[^",\r\n]*';
    $separator = $delimiter === "\t" ? "\t" : ',';
    return (bool) preg_match('/^(?:' . $quoted . '|' . $unquoted . ')(?:' . preg_quote($separator, '/') . '(?:' . $quoted . '|' . $unquoted . '))*\r?\n?\z/sD', $record);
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
        $mode = $rows[$i]['tracking'] ??= 'bulk';
        if (!isset(assets_csv_tracking_modes()[$mode])) {
            $rows[$i]['errors'][] = 'tracking must be bulk, serial or untracked.';
        } elseif ($mode === 'serial') {
            $units = (int) $row['shop_quantity'];
            if ($units > assets_csv_serial_limit()) {
                $rows[$i]['errors'][] = 'Serial tracking creates one stock unit per item; import at most ' . number_format(assets_csv_serial_limit()) . ' serial units per row.';
            }
            if ($units < 1 && ($row['sku'] !== '' || $row['tag'] !== '')) {
                $rows[$i]['errors'][] = 'Serial rows with a SKU or tag need a shop_quantity of at least 1 to hold the identifier.';
            }
        }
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
            $rows[$i]['errors'][] = "Duplicate SKU/tag identifier \"{$rows[$i][$field]}\" in CSV rows $numbers. Correct each conflicting row, or map SKU to Ignore if SKU aliases are not needed. No products will be merged.";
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

/**
 * Create one product per valid row. Tracking: bulk creates one quantity record;
 * serial creates one unit per shop_quantity; untracked creates no stock unless a
 * SKU or tag needs an informational record to hold it. Returns the product count.
 */
function assets_csv_import(array $rows): int
{
    return DB::transaction(function () use ($rows): int {
        assets_lock_identifiers();
        $rows = assets_csv_preview($rows);
        foreach ($rows as $row) {
            if ($row['errors']) { throw new DomainException('Row ' . $row['row'] . ': ' . implode(' ', $row['errors'])); }
        }
        $structured = DB::value("SELECT `value` FROM settings WHERE `key`='assets.structured_tags'") === '1';
        $ids = $skus = $modes = $previous = [];
        $products = 0;
        // Reserve every supplied identifier before generating any stock tag/barcode.
        foreach ($rows as $row) {
            foreach (['sku', 'tag'] as $field) {
                if ($row[$field] !== '' && assets_identifier_collision($row[$field])) {
                    throw new DomainException('Row ' . $row['row'] . ': ' . $field . ' "' . $row[$field] . '" conflicts with another identifier. No rows were imported.');
                }
            }
            $mode = $row['tracking'] ?? 'bulk';
            $category = $row['category'] === '' ? null : assets_csv_category($row['category'], null);
            if ($row['subcategory'] !== '') { $category = assets_csv_category($row['subcategory'], $category); }
            $typeId = DB::insert('asset_types', [
                'name' => $row['name'], 'category_id' => $category, 'tracking_mode' => $mode,
                'description' => $row['description'] !== '' ? $row['description'] : null, 'custom_fields' => '["Unit","SKU"]',
            ]);
            DB::update('asset_types', ['tag' => (string) $typeId], ['id' => $typeId]);
            $products++;
            audit('asset_type.create', 'asset_type', $typeId, ['name' => $row['name'], 'source' => 'csv', 'tracking_mode' => $mode]);
            $units = match ($mode) {
                'serial' => (int) $row['shop_quantity'],
                'untracked' => $row['sku'] !== '' || $row['tag'] !== '' ? 1 : 0,
                default => 1,
            };
            $last = null;
            for ($unit = 0; $unit < $units; $unit++) {
                $tag = $unit === 0 && $row['tag'] !== '' ? $row['tag'] : '';
                $id = DB::insert('assets', [
                    'asset_type_id' => $typeId, 'quantity' => $mode === 'serial' ? 1 : (int) $row['shop_quantity'],
                    'tag' => $tag !== '' ? $tag : 'pending-' . bin2hex(random_bytes(16)),
                    'notes' => $row['default_note'] !== '' ? $row['default_note'] : null,
                    'custom_values' => json_encode(['Unit' => $row['unit'], 'SKU' => $row['sku']], JSON_UNESCAPED_UNICODE),
                ]);
                if ($unit === 0 && $row['sku'] !== '') {
                    DB::insert('asset_barcodes', ['asset_id' => $id, 'value' => $row['sku'], 'type' => 'QR_CODE', 'notes' => 'Inventory CSV SKU alias']);
                    $skus[$id] = $row['sku'];
                }
                $ids[$id] = $tag;
                $modes[$id] = $mode;
                $previous[$id] = $last;
                $last = $id;
            }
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
                if ($entry['value'] !== ($skus[$id] ?? null) || $entry['format'] !== 'QR_CODE') {
                    DB::insert('asset_barcodes', ['asset_id' => $id, 'value' => $entry['value'], 'type' => $entry['format']]);
                } else {
                    throw new DomainException('Generated tag matches the SKU; correct the SKU or category/product tags before importing.');
                }
            }
        } else {
            $assigned = [];
            foreach ($ids as $id => $tag) {
                if ($tag === '') {
                    $before = $previous[$id] === null ? null : ($assigned[$previous[$id]] ?? null);
                    $tag = $before === null ? assets_next_tag() : assets_increment_tag($before);
                    DB::update('assets', ['tag' => $tag], ['id' => $id]);
                }
                $assigned[$id] = $tag;
                if ($modes[$id] === 'serial') {
                    // Match manual serial creation: the unit serial defaults to its tag.
                    $serial = $tag;
                    while (DB::value('SELECT 1 FROM assets WHERE serial = ? AND id <> ?', [$serial, $id])) {
                        $serial = 'S-' . bin2hex(random_bytes(12));
                    }
                    DB::update('assets', ['serial' => $serial], ['id' => $id]);
                }
                assets_attach_generated_barcode($id);
            }
        }
        foreach (array_keys($ids) as $id) { audit('asset.create', 'asset', $id, ['source' => 'csv']); }
        return $products;
    });
}
