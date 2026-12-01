<?php
defined('APP_ROOT') || exit;
require_once APP_ROOT . '/app/lib/ProductionContact.php';
require_once APP_ROOT . '/modules/projects/shows/_order_revision.php';

function document_kinds(): array
{
    return [
        'pull-sheet' => 'Pull sheet', 'shop-order' => 'Shop order',
        'prep-receipt' => 'Prep receipt', 'pick-receipt' => 'Pick receipt',
        'dispatch-receipt' => 'Dispatch receipt', 'return-receipt' => 'Return receipt',
        'qc-receipt' => 'QC receipt', 'invoice' => 'Invoice',
        'rental-receipt' => 'Rental receipt',
    ];
}

function document_visible_kinds(): array
{
    return array_filter(document_kinds(), fn ($label, $kind) => !in_array($kind, ['invoice', 'rental-receipt'], true)
        || (values_enabled() && can('projects.finance')), ARRAY_FILTER_USE_BOTH);
}

/** Built-ins are always available, even before any custom templates are saved. */
function document_defaults(string $kind): array
{
    $title = document_kinds()[$kind] ?? 'Document';
    $note = match ($kind) {
        'invoice' => 'Rental line summary only; taxes, payment terms and invoice numbering are not calculated.',
        'rental-receipt' => 'Rental equipment receipt. This is not proof of payment.',
        'prep-receipt', 'pick-receipt', 'dispatch-receipt', 'return-receipt', 'qc-receipt' => 'Recorded equipment operation receipt.',
        default => 'Equipment quantities include all planned units.',
    };
    return ['styles' => ['font' => 'sans-serif', 'size' => 9, 'accent' => '#066fd1', 'align' => 'left'] + document_style_defaults(true),
        'blocks' => [
            ['type' => 'heading', 'text' => $title, 'sizing' => document_block_defaults()],
            ['type' => 'details', 'text' => ''],
            ['type' => 'barcode', 'text' => 'Show barcode'],
            ['type' => 'items', 'text' => 'Equipment'],
            ['type' => 'totals', 'text' => ''],
            ['type' => 'text', 'text' => $note],
            ['type' => 'signature', 'text' => 'Received by / signature'],
        ]];
}

/** Missing fields retain the original saved-template appearance. */
function document_style_defaults(bool $modern = false): array
{
    return [
        'layout' => $modern ? 'reference' : 'legacy',
        'reference_widths' => [6, 27, 39, 10, 18],
        'item_min_height' => 0, 'item_max_height' => 0,
        'table_header_min_height' => 0, 'table_header_max_height' => 0,
        'category_min_height' => 0, 'category_max_height' => 0,
        'heading_min_height' => 0, 'heading_max_height' => 0,
        'column_widths' => [50, 14, 18, 18], 'cell_padding' => $modern ? 3 : 8, 'cell_spacing' => 0,
        'row_height' => 0, 'alternate_rows' => $modern, 'row_background' => '#ffffff',
        'alternate_background' => $modern ? '#eeeeee' : '#f3f6fa', 'category_background' => $modern ? '#066fd1' : '#f0f2f5',
        'category_color' => $modern ? '#ffffff' : '#066fd1', 'table_header_background' => '#ffffff',
        'table_header_color' => '#182433',
        'header_box' => false, 'header_background' => $modern ? '#ffffff' : '#edf4fc', 'header_color' => $modern ? '#182433' : '#066fd1',
    ];
}

function document_block_defaults(): array
{
    return ['width' => 100, 'min_height' => 0, 'max_height' => 0, 'padding' => 0, 'text_size' => 0, 'spacing' => 0];
}

function document_number(mixed $value, int $min, int $max): int
{
    if ((!is_int($value) && !is_float($value) && !is_string($value)) || !is_numeric($value)
        || (float) $value != (int) $value || (float) $value < $min || (float) $value > $max) {
        throw new InvalidArgumentException('Dimensions must be whole numbers within the displayed limits.');
    }
    return (int) $value;
}

function document_bounds(array $values, string $min, string $max): void
{
    if ($values[$max] && $values[$max] < $values[$min]) {
        throw new InvalidArgumentException('Maximum height must be zero (automatic) or at least the minimum height.');
    }
}

function document_definition(mixed $data): array
{
    if (!is_array($data) || !is_array($data['blocks'] ?? null) || !is_array($data['styles'] ?? null)) {
        throw new InvalidArgumentException('Invalid template structure.');
    }
    $s = $data['styles'];
    if (!in_array($s['font'] ?? '', ['sans-serif', 'serif', 'monospace'], true)
        || !in_array($s['align'] ?? '', ['left', 'center', 'right'], true)
        || !is_numeric($s['size'] ?? null) || (int) $s['size'] < 9 || (int) $s['size'] > 20
        || !is_string($s['accent'] ?? null) || !preg_match('/^#[0-9a-fA-F]{6}$/', $s['accent'])) {
        throw new InvalidArgumentException('Choose supported font, alignment, size and colour values.');
    }
    if (count($data['blocks']) < 1 || count($data['blocks']) > 30) {
        throw new InvalidArgumentException('Templates need between 1 and 30 blocks.');
    }
    $extra = array_intersect_key($s, document_style_defaults()) + document_style_defaults();
    if (!in_array($extra['layout'], ['legacy', 'reference'], true)) {
        throw new InvalidArgumentException('Choose a supported document layout.');
    }
    foreach (['item', 'table_header', 'category', 'heading'] as $part) {
        foreach (['min', 'max'] as $bound) {
            $field = $part . '_' . $bound . '_height';
            $extra[$field] = document_number($extra[$field], 0, 600);
        }
        document_bounds($extra, $part . '_min_height', $part . '_max_height');
    }
    foreach (['cell_padding' => 24, 'cell_spacing' => 16, 'row_height' => 100] as $field => $max) {
        if (!is_numeric($extra[$field]) || (float) $extra[$field] != (int) $extra[$field] || (int) $extra[$field] < 0 || (int) $extra[$field] > $max) {
            throw new InvalidArgumentException('Cell padding, spacing and row height must be whole numbers within the displayed limits.');
        }
        $extra[$field] = (int) $extra[$field];
    }
    foreach (['alternate_rows', 'header_box'] as $field) {
        if (!is_bool($extra[$field])) {
            throw new InvalidArgumentException('Row striping and header box must be on or off.');
        }
    }
    foreach (['row_background', 'alternate_background', 'category_background', 'category_color', 'table_header_background', 'table_header_color', 'header_background', 'header_color'] as $field) {
        if (!is_string($extra[$field]) || !preg_match('/^#[0-9a-fA-F]{6}$/D', $extra[$field])) {
            throw new InvalidArgumentException('Choose supported six-digit colours.');
        }
        $extra[$field] = strtolower($extra[$field]);
    }
    foreach (['column_widths' => 4, 'reference_widths' => 5] as $field => $count) {
        $widths = $extra[$field];
        if (!is_array($widths) || !array_is_list($widths) || count($widths) !== $count) {
            throw new InvalidArgumentException('Provide every column width for the selected layout.');
        }
        $extra[$field] = array_map(fn ($width) => document_number($width, 5, 85), $widths);
        if (array_sum($extra[$field]) !== 100) {
            throw new InvalidArgumentException('Column widths must total 100%.');
        }
    }
    if (!array_key_exists('category_color', $s)) {
        $extra['category_color'] = strtolower($s['accent']);
    }
    if (!array_key_exists('header_color', $s)) {
        $extra['header_color'] = strtolower($s['accent']);
    }
    $blocks = [];
    $items = 0;
    foreach ($data['blocks'] as $block) {
        if (!is_array($block) || !in_array($block['type'] ?? '', ['heading', 'text', 'details', 'barcode', 'items', 'totals', 'signature'], true)
            || !is_string($block['text'] ?? null) || mb_strlen($block['text']) > 4000) {
            throw new InvalidArgumentException('Invalid block; text is limited to 4,000 characters.');
        }
        $items += $block['type'] === 'items' ? 1 : 0;
        $clean = ['type' => $block['type'], 'text' => $block['text']];
        if (array_key_exists('sizing', $block)) {
            if (!is_array($block['sizing'])) {
                throw new InvalidArgumentException('Invalid block sizing.');
            }
            $sizing = array_intersect_key($block['sizing'], document_block_defaults()) + document_block_defaults();
            foreach (['width' => [5, 100], 'min_height' => [0, 2400], 'max_height' => [0, 2400], 'padding' => [0, 100], 'text_size' => [0, 48], 'spacing' => [0, 200]] as $field => [$min, $max]) {
                $sizing[$field] = document_number($sizing[$field], $min, $max);
            }
            if ($sizing['text_size'] > 0 && $sizing['text_size'] < 6) {
                throw new InvalidArgumentException('Block text size must be automatic (0) or 6–48 pt.');
            }
            document_bounds($sizing, 'min_height', 'max_height');
            $clean['sizing'] = $sizing;
        }
        if (array_key_exists('layout', $block)) {
            $clean['layout'] = document_element_layout($block['type'], $block['layout']);
        }
        $blocks[] = $clean;
    }
    if ($items !== 1) {
        throw new InvalidArgumentException('Keep exactly one equipment block so every document includes grouped quantities.');
    }
    return ['styles' => ['font' => $s['font'], 'size' => (int) $s['size'], 'accent' => strtolower($s['accent']), 'align' => $s['align']] + $extra, 'blocks' => $blocks];
}

function document_template(string $key): array
{
    $key = document_resolve_key($key);
    if (str_starts_with($key, 'builtin:')) {
        $kind = substr($key, 8);
        if (!isset(document_kinds()[$kind])) {
            abort(404);
        }
        return ['id' => 0, 'name' => document_kinds()[$kind], 'kind' => $kind, 'version' => 1, 'definition' => document_defaults($kind)];
    }
    if (!ctype_digit($key) || (int) $key < 1) {
        abort(404);
    }
    $row = DB::one('SELECT * FROM document_templates WHERE id = ?', [(int) $key]) ?? abort(404);
    if (!isset(document_kinds()[$row['kind']])) {
        abort(404);
    }
    $row['definition'] = document_definition(json_decode($row['definition_json'], true));
    return $row;
}

/** Configured default template key for a kind; stale or mismatched settings fall back to the built-in. */
function document_default_key(string $kind): string
{
    $builtin = 'builtin:' . $kind;
    if (!isset(document_kinds()[$kind])) {
        return $builtin;
    }
    try {
        $key = DB::value('SELECT template_key FROM document_template_defaults WHERE kind=?', [$kind]);
    } catch (PDOException) {
        return $builtin;
    }
    if (!is_string($key) || !ctype_digit($key) || (int) $key < 1) {
        return $builtin;
    }
    $row = DB::one('SELECT id,kind FROM document_templates WHERE id=?', [(int) $key]);
    return $row && $row['kind'] === $kind ? (string) (int) $row['id'] : $builtin;
}

/** @return array<string,string> kind => configured template key (built-in when unset). */
function document_default_keys(): array
{
    $out = [];
    foreach (array_keys(document_kinds()) as $kind) {
        $out[$kind] = document_default_key($kind);
    }
    return $out;
}

/** Maps "default:<kind>" to the configured template; other keys are returned unchanged. */
function document_resolve_key(string $key): string
{
    if (str_starts_with($key, 'default:')) {
        $kind = substr($key, 8);
        if (!isset(document_kinds()[$kind])) {
            abort(404);
        }
        return document_default_key($kind);
    }
    return $key;
}

function document_set_default(string $kind, string $key, ?int $userId = null): void
{
    if (!isset(document_kinds()[$kind])) {
        throw new InvalidArgumentException('Unsupported document type.');
    }
    if ($key !== 'builtin:' . $kind) {
        if (!ctype_digit($key) || (int) $key < 1) {
            throw new InvalidArgumentException('Choose a built-in or saved template.');
        }
        $row = DB::one('SELECT id,kind FROM document_templates WHERE id=?', [(int) $key]);
        if (!$row || $row['kind'] !== $kind) {
            throw new InvalidArgumentException('The default template must be the same document type.');
        }
        $key = (string) (int) $row['id'];
    }
    DB::delete('document_template_defaults', ['kind' => $kind]);
    if ($key !== 'builtin:' . $kind) {
        DB::insert('document_template_defaults', ['kind' => $kind, 'template_key' => $key, 'updated_by' => $userId]);
    }
}

/** Category short name; blank short names use the same automatic abbreviation shown in category settings. */
function document_category_short_name(array $category): string
{
    $short = trim((string) ($category['short_name'] ?? ''));
    if ($short !== '') {
        return $short;
    }
    $name = trim((string) ($category['name'] ?? ''));
    $words = preg_split('/[\s\-_\/]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    return mb_substr(mb_strtoupper(count($words) > 1
        ? implode('', array_map(fn ($word) => mb_substr($word, 0, 1), $words))
        : mb_substr($name, 0, 3)), 0, 30);
}

/** Short-name path from main category down, e.g. CON - DIG - LF. */
function document_category_code(array $categories, int $id): string
{
    $codes = [];
    $seen = [];
    while ($id > 0 && isset($categories[$id]) && !isset($seen[$id])) {
        $seen[$id] = true;
        $short = document_category_short_name($categories[$id]);
        if ($short !== '') {
            array_unshift($codes, $short);
        }
        $id = (int) ($categories[$id]['parent_id'] ?? 0);
    }
    return implode(' - ', $codes);
}

/** Description lines: category code first (when known), then included/linked equipment. */
function document_row_details(array $row): array
{
    $code = (string) ($row['category_code'] ?? '');
    return array_merge($code !== '' ? [$code] : [], array_map('strval', $row['details'] ?? []));
}

function document_element_keys(): array
{
    return [
        'heading' => ['business' => 'Business name', 'address' => 'Business address', 'show' => 'Show name', 'title' => 'Document title',
            'contact' => 'Contact', 'dates' => 'Dates', 'reference' => 'Reference', 'total_quantity' => 'Total quantity', 'line_total' => 'Line total'],
        'details' => ['business' => 'Business name', 'show' => 'Show name', 'contact' => 'Contact', 'dates' => 'Dates', 'reference' => 'Reference'],
        'totals' => ['total_quantity' => 'Total quantity', 'line_total' => 'Line total'],
        'text' => ['text' => 'Text'],
        'signature' => ['text' => 'Signature line'],
        'barcode' => ['label' => 'Label', 'image' => 'Barcode image', 'value' => 'Barcode value'],
    ];
}

/** Starting positions offered when a block switches to individually positioned elements. */
function document_element_defaults(string $type): ?array
{
    $el = static fn (string $key, int $x, int $y, int $w, string $align = 'left', int $size = 0, bool $bold = false, bool $hidden = false)
        => ['key' => $key, 'x' => $x, 'y' => $y, 'w' => $w, 'align' => $align, 'size' => $size, 'bold' => $bold, 'hidden' => $hidden];
    return match ($type) {
        'heading' => ['height' => 100, 'elements' => [
            $el('business', 0, 0, 33, 'left', 0, true), $el('address', 0, 18, 33), $el('show', 34, 0, 32, 'center', 0, true),
            $el('contact', 34, 25, 32, 'center'), $el('dates', 34, 45, 32, 'center'), $el('title', 67, 0, 33, 'right', 16, true),
            $el('total_quantity', 67, 30, 33, 'right'), $el('line_total', 67, 48, 33, 'right'), $el('reference', 0, 75, 66, 'left', 0, false, true)]],
        'details' => ['height' => 60, 'elements' => [
            $el('business', 0, 0, 50, 'left', 0, true), $el('show', 50, 0, 50), $el('contact', 0, 35, 50), $el('dates', 50, 35, 50), $el('reference', 0, 70, 100)]],
        'totals' => ['height' => 30, 'elements' => [$el('total_quantity', 0, 0, 50, 'left', 0, true), $el('line_total', 50, 0, 50, 'left', 0, true)]],
        'text' => ['height' => 40, 'elements' => [$el('text', 0, 0, 100)]],
        'signature' => ['height' => 40, 'elements' => [$el('text', 0, 0, 100)]],
        'barcode' => ['height' => 150, 'elements' => [$el('label', 0, 0, 50, 'left', 0, true), $el('image', 0, 15, 50), $el('value', 0, 85, 50)]],
        default => null,
    };
}

/** Strict allowlist validation: only known keys, enumerated alignments and bounded integers survive. */
function document_element_layout(string $type, mixed $layout): array
{
    $keys = document_element_keys()[$type] ?? null;
    if ($keys === null || !is_array($layout) || !is_array($layout['elements'] ?? null) || !array_is_list($layout['elements'])) {
        throw new InvalidArgumentException('This block does not support element positioning.');
    }
    $height = document_number($layout['height'] ?? null, 20, 1200);
    if (count($layout['elements']) > count($keys)) {
        throw new InvalidArgumentException('Too many positioned elements.');
    }
    $elements = [];
    foreach ($layout['elements'] as $element) {
        if (!is_array($element) || !is_string($element['key'] ?? null) || !isset($keys[$element['key']]) || isset($elements[$element['key']])) {
            throw new InvalidArgumentException('Unsupported or repeated positioned element.');
        }
        $x = document_number($element['x'] ?? null, 0, 99);
        $y = document_number($element['y'] ?? null, 0, 99);
        $w = document_number($element['w'] ?? null, 1, 100);
        $size = document_number($element['size'] ?? 0, 0, 48);
        $align = $element['align'] ?? 'left';
        $bold = $element['bold'] ?? false;
        $hidden = $element['hidden'] ?? false;
        if ($x + $w > 100 || ($size > 0 && $size < 6) || !in_array($align, ['left', 'center', 'right'], true) || !is_bool($bold) || !is_bool($hidden)) {
            throw new InvalidArgumentException('Element positions must stay on the page; size is 0 or 6–48 pt.');
        }
        $elements[$element['key']] = ['key' => $element['key'], 'x' => $x, 'y' => $y, 'w' => $w, 'align' => $align, 'size' => $size, 'bold' => $bold, 'hidden' => $hidden];
    }
    return ['height' => $height, 'elements' => array_values($elements)];
}

/** Escaped HTML for each positioned element. Empty strings are omitted. */
function document_element_values(array $b, array $data, array $s, int $quantity, float $total, float $font): array
{
    $text = e(document_text($b['text'], $data));
    $contact = '<strong>' . e($data['contact_label'] ?? ProductionContact::label()) . ':</strong> ' . e($data['contact'] ?? $data['client'] ?? '');
    $values = match ($b['type']) {
        'heading', 'details' => ['business' => e($data['business'] ?? ''), 'address' => nl2br(e($data['business_address'] ?? '')), 'show' => e($data['show'] ?? ''),
            'title' => $text, 'contact' => $contact, 'dates' => e($data['dates'] ?? ''), 'reference' => e($data['reference'] ?? '')],
        'text' => ['text' => nl2br($text)],
        'signature' => ['text' => $text . ' __________________________________'],
        'barcode' => (function () use ($data, $text, $s, $b, $font): array {
            $value = (string) ($data['barcode'] ?? '');
            $uri = document_barcode_uri($value);
            $height = $s['layout'] === 'reference' ? 45 : 100;
            $height = max(1, min($height, ($b['layout']['height'] ?? 150) - $font * 4 / 3 * 2.4));
            return ['label' => $text, 'image' => $uri !== '' ? '<img src="' . e($uri) . '" alt="' . e('PDF417 show barcode ' . $value) . '" style="max-width:100%;height:' . $height . 'px">'
                : ($value === '' ? 'Show barcode is not assigned.' : 'PDF417 is unavailable. Install the locked Composer dependencies.'), 'value' => e($value)];
        })(),
        default => [],
    };
    if (in_array($b['type'], ['heading', 'totals'], true)) {
        $values['total_quantity'] = 'Total quantity: ' . $quantity;
        $values['line_total'] = !empty($data['finance']) ? 'Line total: ' . e(money($total)) : '';
    }
    return $values;
}

function document_element_render(array $b, array $data, array $s, int $quantity, float $total, float $font): string
{
    $layout = $b['layout'];
    $values = document_element_values($b, $data, $s, $quantity, $total, $font);
    $box = '';
    if ($b['type'] === 'heading') {
        $box = 'color:' . $s['header_color'] . ';' . ($s['header_box'] ? 'background:' . $s['header_background'] . ';border:1px solid ' . $s['accent'] . ';' : '');
    }
    $html = '<div class="document-element-layout" style="position:relative;height:' . $layout['height'] . 'px;' . $box . '">';
    foreach ($layout['elements'] as $el) {
        if ($el['hidden'] || ($values[$el['key']] ?? '') === '') {
            continue;
        }
        $top = round($el['y'] * $layout['height'] / 100, 2);
        $html .= '<div class="document-element document-element-' . $el['key'] . '" style="position:absolute;left:' . $el['x'] . '%;top:' . $top . 'px;width:' . $el['w']
            . '%;text-align:' . $el['align'] . ';line-height:1.2;' . ($el['size'] ? 'font-size:' . $el['size'] . 'pt;' : '') . ($el['bold'] ? 'font-weight:bold;' : '') . '">'
            . $values[$el['key']] . '</div>';
    }
    return $html . '</div>';
}

function document_categories(array $categories, int $id): string
{
    $names = [];
    $seen = [];
    while ($id > 0 && isset($categories[$id]) && !isset($seen[$id])) {
        $seen[$id] = true;
        array_unshift($names, (string) $categories[$id]['name']);
        $id = (int) ($categories[$id]['parent_id'] ?? 0);
    }
    return $names ? implode(' - ', $names) : 'Uncategorised';
}

function document_main_category(array $categories, int $id): string
{
    $main = '';
    $seen = [];
    while ($id > 0 && isset($categories[$id]) && !isset($seen[$id])) {
        $seen[$id] = true;
        $main = (string) $categories[$id]['name'];
        $id = (int) ($categories[$id]['parent_id'] ?? 0);
    }
    return $main !== '' ? $main : 'Uncategorised';
}

function document_rows(array $rows, array $categories, bool $finance): array
{
    $grouped = [];
    foreach ($rows as $r) {
        $quantity = max(0, (int) ($r['quantity'] ?? 0));
        if (!$quantity && empty($r['removed'])) {
            continue;
        }
        $category = array_key_exists('category_name', $r)
            ? (explode(' - ', (string) $r['category_name'], 2)[0] ?: 'Uncategorised')
            : document_main_category($categories, (int) ($r['category_id'] ?? 0));
        $code = document_category_code($categories, (int) ($r['category_id'] ?? 0));
        $cost = $finance && empty($r['removed']) ? max(0, (float) ($r['unit_cost'] ?? 0)) : null;
        $key = json_encode([$category, (int) $r['asset_type_id'], $cost]);
        if (!isset($grouped[$key])) {
            $grouped[$key] = ['category' => $category, 'name' => (string) $r['name'], 'quantity' => 0, 'details' => []]
                + ($code !== '' ? ['category_code' => $code] : [])
                + ($finance ? ['unit_cost' => $cost] : []);
        }
        $grouped[$key]['quantity'] += $quantity;
        if (isset($r['quantity_delta'])) {
            $grouped[$key]['quantity_label'] = projects_order_quantity_label($quantity, $r['quantity_delta']);
            $grouped[$key]['details'][] = 'Required: ' . projects_order_quantity_label($r['required_quantity'], $r['required_delta'])
                . '; Spare: ' . projects_order_quantity_label($r['spare_quantity'], $r['spare_delta']);
        }
        if (!empty($r['removed'])) {
            $grouped[$key]['removed'] = true;
            $grouped[$key]['details'][] = 'Removed from order';
        }
        foreach ($r['components'] ?? [] as $component) {
            $grouped[$key]['details'][] = 'Includes ' . (int) ($component['quantity'] ?? 1) . ' × ' . (string) ($component['name'] ?? 'Component');
        }
        foreach ($r['linked_accessories'] ?? [] as $accessory) {
            $grouped[$key]['details'][] = 'Linked accessory: ' . (string) ($accessory['name'] ?? 'Accessory') . ' [' . (string) ($accessory['tag'] ?? '') . ']';
        }
        $grouped[$key]['details'] = array_values(array_unique($grouped[$key]['details']));
    }
    $out = array_values($grouped);
    usort($out, fn ($a, $b) => strnatcasecmp($a['category'], $b['category']) ?: strnatcasecmp($a['name'], $b['name']));
    return $out;
}

function document_operation_kind(string $kind): ?string
{
    return match ($kind) {
        'prep-receipt' => 'prep', 'pick-receipt' => 'pick', 'dispatch-receipt' => 'dispatch',
        'return-receipt' => 'return', 'qc-receipt' => 'qc', default => null,
    };
}

function document_can_view(string $kind): bool
{
    if (!can('reports.view') || !isset(document_visible_kinds()[$kind])) {
        return false;
    }
    if (document_operation_kind($kind)) {
        return can('operations.view') || can('operations.manage');
    }
    return can('projects.view')
        && can(in_array($kind, ['invoice', 'rental-receipt'], true) ? 'projects.finance' : 'projects.assets');
}

function document_data(int $projectId, string $kind, int $revisionId = 0, int $operationId = 0): array
{
    if (!document_can_view($kind)) {
        abort(403);
    }
    $project = DB::one('SELECT p.*,p.contact_name AS client_name FROM projects p WHERE p.id=? AND p.deleted_at IS NULL', [$projectId]) ?? abort(404);
    $order = DB::one('SELECT * FROM project_orders WHERE project_id=?', [$projectId]);
    $categories = [];
    foreach (DB::all('SELECT * FROM asset_categories') as $c) {
        $categories[(int) $c['id']] = $c;
    }
    $finance = values_enabled() && can('projects.finance');
    $reference = 'Show #' . $projectId . ' · current order';
    $rows = [];
    $operation = document_operation_kind($kind);
    if (!$operation && $order && array_key_exists('created_at', $order)) {
        if (!$order['created_at'] || !$order['initial_revision_id']) {
            abort(422, 'Create the shop order before publishing an order document.');
        }
        if (!$revisionId) {
            $revisionId = (int) ($order['latest_revision_id'] ?? $order['initial_revision_id']);
        }
    }
    if ($operation) {
        $params = [$projectId, $operation];
        $where = '';
        if ($operationId) {
            $where = ' AND o.id=?';
            $params[] = $operationId;
        }
        $rows = DB::all("SELECT t.id AS asset_type_id,t.name,t.category_id,COALESCE(a.day_rate,t.day_rate) AS day_rate,COALESCE(a.week_rate,t.week_rate) AS week_rate,o.quantity,o.receipt_json,o.created_at,
            pa.custom_price,pa.discount_pct,l.rental_price
            FROM project_asset_operations o JOIN assets a ON a.id=o.asset_id JOIN asset_types t ON t.id=a.asset_type_id
            LEFT JOIN project_assets pa ON pa.project_id=o.project_id AND pa.asset_id=o.asset_id
            LEFT JOIN project_order_lines l ON l.project_id=o.project_id AND l.asset_type_id=t.id
            WHERE o.project_id=? AND o.operation=?$where ORDER BY o.id", $params);
        $operationRows = [];
        foreach ($rows as $row) {
            $receipt = json_decode($row['receipt_json'], true);
            $row['unit_cost'] = $receipt['unit_cost'] ?? $row['rental_price'] ?? hire_price((float) $row['day_rate'], (float) $row['week_rate'],
                hire_days($project['start_at'], $project['end_at']), $row['custom_price'] === null ? null : (float) $row['custom_price'], (float) ($row['discount_pct'] ?? 0));
            $row['name'] = $receipt['product'] ?? $row['name'];
            $row['components'] = $receipt['components'] ?? [];
            $row['linked_accessories'] = $receipt['linked_accessories'] ?? [];
            if (is_array($receipt) && array_key_exists('category_name', $receipt)) {
                $row['category_name'] = $receipt['category_name'];
            }
            if (is_array($receipt) && array_key_exists('category_code', $receipt)) {
                $row['category_code'] = $receipt['category_code'];
            }
            if ($operationId && isset($receipt['show_name'])) {
                $project['name'] = $receipt['show_name'];
            }
            if ($operationId && is_array($receipt)) {
                if (array_key_exists('contact_name', $receipt)) {
                    $project['contact_name'] = $receipt['contact_name'];
                } elseif (array_key_exists('client_name', $receipt)) {
                    $project['contact_name'] = $receipt['client_name'];
                }
            }
            if (is_array($receipt['allocations'] ?? null)) {
                foreach ($receipt['allocations'] as $allocation) {
                    $allocationRow = $row;
                    $allocationRow['quantity'] = $allocation['quantity'];
                    $allocationRow['unit_cost'] = $allocation['unit_cost'];
                    $operationRows[] = $allocationRow;
                }
            } else {
                $operationRows[] = $row;
            }
        }
        if ($operationId && !$rows) {
            abort(404, 'Operation not found for this show and receipt type.');
        }
        $reference = $operationId ? 'Operation #' . $operationId . ' · ' . fmt_date($rows[0]['created_at'] ?? null, true) : ucfirst($operation) . ' operations · cumulative';
        $rows = $operationRows;
    } elseif ($revisionId) {
        $revision = DB::one('SELECT * FROM project_order_revisions WHERE id=? AND project_id=?', [$revisionId, $projectId]) ?? abort(404);
        $snapshot = json_decode($revision['snapshot_json'], true);
        $lines = is_array($snapshot) ? ($snapshot['lines'] ?? []) : [];
        $quantityChanges = [];
        if (in_array($kind, ['shop-order', 'pull-sheet'], true)) {
            $comparison = projects_order_revision_comparison($projectId, (int) $revision['revision_number']);
            $quantityChanges = projects_order_quantity_changes($lines, $comparison);
            $byType = array_column($lines, null, 'asset_type_id');
            $lines = array_map(fn ($row) => $byType[$row['asset_type_id']] ?? $row, $quantityChanges);
            $quantityChanges = array_column($quantityChanges, null, 'asset_type_id');
        }
        foreach ($lines as $line) {
            $type = DB::one('SELECT id AS asset_type_id,name,category_id FROM asset_types WHERE id=?', [(int) ($line['asset_type_id'] ?? 0)]);
            $type ??= ['asset_type_id' => (int) ($line['asset_type_id'] ?? 0), 'name' => $line['name'] ?? 'Removed product', 'category_id' => 0];
            $type['name'] = $line['name'] ?? $type['name'];
            if (array_key_exists('category_name', $line)) {
                $type['category_name'] = $line['category_name'];
            }
            if (array_key_exists('category_code', $line)) {
                $type['category_code'] = $line['category_code'];
            }
            $rows[] = $type + ($quantityChanges[$line['asset_type_id']] ?? []) + ['quantity' => (int) ($line['required_quantity'] ?? 0) + (int) ($line['spare_quantity'] ?? 0), 'unit_cost' => $line['rental_price'] ?? 0,
                'components' => $line['components'] ?? [], 'linked_accessories' => $line['linked_accessories'] ?? []];
        }
        if (is_array($snapshot['project'] ?? null)) {
            foreach (['name', 'start_at', 'end_at'] as $field) {
                if (array_key_exists($field, $snapshot['project'])) {
                    $project[$field] = $snapshot['project'][$field];
                }
            }
            if (array_key_exists('contact_name', $snapshot['project'])) {
                $project['contact_name'] = $snapshot['project']['contact_name'];
            } elseif (array_key_exists('client_name', $snapshot['project'])) {
                $project['contact_name'] = $snapshot['project']['client_name'];
            }
        }
        $reference = 'Order revision #' . $revision['revision_number'];
        if (isset($comparison) && $comparison !== null) {
            $reference .= ' · quantities compared with revision #' . $comparison['revision_number'];
        }
    } else {
        $rows = DB::all('SELECT t.id AS asset_type_id,t.name,t.category_id,(l.required_quantity+l.spare_quantity) AS quantity,l.rental_price AS unit_cost
            FROM project_order_lines l JOIN asset_types t ON t.id=l.asset_type_id WHERE l.project_id=?', [$projectId]);
        $orderVersion = (int) ($order['version'] ?? 0);
        if (!$rows && $orderVersion === 0) {
            $rows = DB::all('SELECT t.id AS asset_type_id,t.name,t.category_id,pa.quantity,COALESCE(a.day_rate,t.day_rate) AS day_rate,COALESCE(a.week_rate,t.week_rate) AS week_rate,pa.custom_price,pa.discount_pct
                FROM project_assets pa JOIN assets a ON a.id=pa.asset_id JOIN asset_types t ON t.id=a.asset_type_id WHERE pa.project_id=?', [$projectId]);
            foreach ($rows as &$row) {
                $row['unit_cost'] = hire_price((float) $row['day_rate'], (float) $row['week_rate'], hire_days($project['start_at'], $project['end_at']),
                    $row['custom_price'] === null ? null : (float) $row['custom_price'], (float) $row['discount_pct']);
            }
            unset($row);
            $reference = 'Show #' . $projectId . ' · physical allocations';
        }
        $components = [];
        foreach (DB::all('SELECT c.type_id,c.quantity,t.name FROM asset_type_components c JOIN asset_types t ON t.id=c.component_type_id') as $component) {
            $components[(int) $component['type_id']][] = $component;
        }
        $accessories = [];
        foreach (DB::all('SELECT a.asset_type_id,child.tag,t.name FROM project_assets pa JOIN assets a ON a.id=pa.asset_id
            JOIN assets child ON child.linked_asset_id=a.id OR a.linked_asset_id=child.id
            JOIN asset_types t ON t.id=child.asset_type_id WHERE pa.project_id=?', [$projectId]) as $accessory) {
            $accessories[(int) $accessory['asset_type_id']][] = $accessory;
        }
        foreach ($rows as &$row) {
            $row['components'] = $components[(int) $row['asset_type_id']] ?? [];
            $row['linked_accessories'] = $accessories[(int) $row['asset_type_id']] ?? [];
        }
        unset($row);
    }
    $contact = (string) ($project['contact_name'] ?? '');
    return ['show' => $project['name'], 'contact' => $contact, 'client' => $contact,
        'contact_label' => ProductionContact::label(), 'business' => setting('business.name', 'RMS'), 'business_address' => setting('business.address', ''),
        'dates' => fmt_date($project['start_at'], true) . ' – ' . fmt_date($project['end_at'], true),
        'reference' => $reference, 'barcode' => $order['barcode'] ?? '', 'finance' => $finance, 'rows' => document_rows($rows, $categories, $finance)]
        + ($finance ? ['currency' => setting('business.currency_symbol', '£')] : []);
}

function document_text(string $text, array $data): string
{
    $replace = [];
    foreach (['show', 'contact', 'contact_label', 'client', 'business', 'dates', 'reference'] as $field) {
        $replace['{{' . $field . '}}'] = (string) ($data[$field] ?? '');
    }

    return strtr($text, $replace);
}

function document_barcode_uri(string $value): string
{
    if ($value === '') {
        return '';
    }
    require_once APP_ROOT . '/app/lib/ShowBarcode.php';
    $svg = ShowBarcode::svg($value);
    return $svg === '' ? '' : 'data:image/svg+xml;base64,' . base64_encode($svg);
}

/** Height limits cap whitespace, never discard or overlap receipt content. */
function document_cell_style(array $s, string $part, float $fontPt): string
{
    $min = $s[$part . '_min_height'];
    $max = $s[$part . '_max_height'];
    $height = $min ?: (($part === 'item' || $s['layout'] === 'legacy') ? $s['row_height'] : 0);
    if ($max) {
        $height = min($height, $max);
    }
    $padding = $s['cell_padding'];
    $lineHeight = $s['layout'] === 'legacy' && $part !== 'heading' ? 1.45 : 1.2;
    $vertical = $max ? min($padding, max(0, ($max - $fontPt * 4 / 3 * $lineHeight) / 2)) : $padding;
    if ($min || $max) {
        $border = $part === 'heading' ? 0 : ($part === 'table_header' && $s['layout'] === 'reference' ? 0 : 1);
        $height = max(0, $height - 2 * $vertical - $border);
    }
    return 'padding:' . $vertical . 'px ' . $padding . 'px;height:' . $height . 'px;line-height:' . $lineHeight . ';';
}

function document_block_style(array $b, array $s): string
{
    if (!isset($b['sizing'])) {
        return '';
    }
    $v = $b['sizing'];
    $font = $v['text_size'] ?: $s['size'];
    $padding = $v['max_height'] ? min($v['padding'], max(0, ($v['max_height'] - $font * 4 / 3 * 1.2) / 2)) : $v['padding'];
    return 'width:' . $v['width'] . '%;min-height:' . $v['min_height'] . 'px;padding:' . $padding
        . 'px;box-sizing:border-box;margin:0 0 ' . $v['spacing'] . 'px;font-size:' . $font . 'pt;';
}

/** Dompdf cannot split a table cell across pages; use modest continuation rows. */
function document_item_fragments(array $row, array $s, array $block): array
{
    $reference = $s['layout'] === 'reference';
    $widths = $reference ? $s['reference_widths'] : $s['column_widths'];
    $font = ($block['sizing']['text_size'] ?? 0) ?: $s['size'];
    $width = ($block['sizing']['width'] ?? 100) / 100;
    $split = static function (string $text, int $column) use ($font, $width, $widths, $s): array {
        $pixels = $font * 4 / 3 * .9;
        $characters = max(1, (int) floor((680 * $width * $widths[$column] / 100 - 2 * $s['cell_padding']) / ($pixels * .8)));
        $lines = max(1, (int) floor(100 / ($pixels * ($s['layout'] === 'legacy' ? 1.45 : 1.2))));
        $limit = min(600, $characters * $lines);
        if (mb_strlen($text) <= $limit && substr_count($text, "\n") < $lines) {
            return [$text];
        }
        $parts = [];
        // Newlines also consume a line, even in otherwise short descriptions.
        foreach (explode("\n", $text) as $line) {
            do {
                $parts[] = mb_substr($line, 0, $limit);
                $line = mb_substr($line, $limit);
            } while ($line !== '');
        }
        return $parts ?: [''];
    };
    $details = implode("\n", document_row_details($row));
    $names = $split($reference ? (string) $row['name'] : $row['name'] . ($details !== '' ? "\n" . $details : ''), $reference ? 1 : 0);
    $descriptions = $reference ? $split($details, 2) : [''];
    $out = [];
    for ($i = 0; $i < max(count($names), count($descriptions)); $i++) {
        $out[] = ['name' => $names[$i] ?? '', 'description' => $descriptions[$i] ?? '', 'continuation' => $i > 0];
    }
    return $out;
}

/** Per-column alignment classes, shared by header and data cells so they always line up. */
function document_item_column_classes(bool $reference): array
{
    return $reference ? ['document-center', 'document-text-col', 'document-text-col', 'document-num', 'document-num']
        : ['document-text-col', 'document-num', 'document-num', 'document-num'];
}

function document_render(array $definition, array $data): string
{
    $definition = document_definition($definition);
    if (($data['mode'] ?? '') === 'report') {
        return document_report_render($definition, $data);
    }
    $data['finance'] = !empty($data['finance']) && values_enabled() && can('projects.finance');
    $s = $definition['styles'];
    $reference = $s['layout'] === 'reference';
    $html = '<article class="document-paper document-' . $s['layout'] . '" style="font-family:' . $s['font'] . ';font-size:' . $s['size'] . 'pt;--doc-accent:' . $s['accent'] . ';text-align:' . $s['align'] . '">';
    $total = 0;
    $quantity = 0;
    foreach ($data['rows'] as $r) {
        $quantity += $r['quantity'];
        $total += $r['quantity'] * ($r['unit_cost'] ?? 0);
    }
    foreach ($definition['blocks'] as $b) {
        $text = e(document_text($b['text'], $data));
        $html .= '<div class="document-content-block document-block-' . $b['type'] . '" style="' . document_block_style($b, $s) . '">';
        $font = $b['sizing']['text_size'] ?? 0;
        $font = $font ?: $s['size'];
        if (isset($b['layout'])) {
            $html .= document_element_render($b, $data, $s, $quantity, (float) $total, $font) . '</div>';
            continue;
        }
        switch ($b['type']) {
            case 'heading':
                if ($reference) {
                    $html .= '<table class="document-business-header" style="color:' . $s['header_color'] . ';' . ($s['header_box'] ? 'background:' . $s['header_background'] . ';border:1px solid ' . $s['accent'] . ';' : '') . '"><tr><td style="' . document_cell_style($s, 'heading', $font) . '"><strong>' . e($data['business']) . '</strong>'
                        . (empty($data['business_address']) ? '' : '<br>' . nl2br(e($data['business_address']))) . '</td><td style="text-align:center;' . document_cell_style($s, 'heading', $font)
                        . '"><strong>' . e($data['show']) . '</strong></td><td style="text-align:right;' . document_cell_style($s, 'heading', $font) . '"><h1>' . $text
                        . '</h1>Total quantity: ' . $quantity . ($data['finance'] ? '<br>Line total: ' . e(money($total)) : '') . '</td></tr></table>';
                    break;
                }
                $headingSize = $s['heading_min_height'] || $s['heading_max_height'] ? document_cell_style($s, 'heading', $font * 2) : '';
                $html .= '<h1 style="color:' . $s['header_color'] . ';'
                    . ($s['header_box'] ? 'background:' . $s['header_background'] . ';border:1px solid ' . $s['accent'] . ';border-radius:8px;padding:16px 20px;' : '')
                    . $headingSize . '">' . $text . '</h1>';
                break;
            case 'text': $html .= '<p class="document-text">' . nl2br($text) . '</p>'; break;
            case 'details':
                $html .= '<p>' . ($reference ? '' : '<strong>' . e($data['business']) . '</strong><br>' . e($data['show']) . '<br>')
                    . '<strong>' . e($data['contact_label'] ?? ProductionContact::label()) . ':</strong> '
                    . e($data['contact'] ?? $data['client'] ?? '') . ($reference ? ' · ' : '<br>') . e($data['dates']) . ($reference ? ' · ' : '<br>') . e($data['reference']) . '</p>';
                break;
            case 'barcode':
                $value = (string) ($data['barcode'] ?? '');
                $uri = document_barcode_uri($value);
                $imageHeight = $reference ? 45 : 100;
                if (!empty($b['sizing']['max_height'])) {
                    $imageHeight = max(1, min($imageHeight, $b['sizing']['max_height'] - 2 * $b['sizing']['padding'] - $font * 4 / 3 * 2.4));
                }
                $html .= '<div class="document-barcode"><strong>' . $text . '</strong><br>'
                    . ($uri !== '' ? '<img src="' . e($uri) . '" alt="' . e('PDF417 show barcode ' . $value) . '" style="max-width:100%;height:' . $imageHeight . 'px"><br><span>' . e($value) . '</span>' : ($value === '' ? 'Show barcode is not assigned.' : 'PDF417 is unavailable. Install the locked Composer dependencies.'))
                    . '</div>';
                break;
            case 'items':
                $cell = document_cell_style($s, 'item', $font * .9);
                $count = $data['finance'] ? ($reference ? 5 : 4) : ($reference ? 4 : 2);
                $html .= '<h2>' . $text . '</h2><table style="table-layout:fixed;border-collapse:' . ($s['cell_spacing'] ? 'separate' : 'collapse') . ';border-spacing:' . $s['cell_spacing'] . 'px"><colgroup>';
                $widths = array_slice($reference ? $s['reference_widths'] : $s['column_widths'], 0, $count);
                $percent = array_map(fn ($width) => round($width / array_sum($widths) * 100, 4), $widths);
                $align = array_slice(document_item_column_classes($reference), 0, $count);
                foreach ($percent as $width) {
                    $html .= '<col style="width:' . $width . '%">';
                }
                $header = '<tr class="document-column-header">';
                foreach (array_slice($reference ? ['Line', 'ITEM', 'Description', 'Qty.', 'Item Cost'] : ['Equipment', 'Total qty', 'Unit cost', 'Line total'], 0, $count) as $i => $label) {
                    $header .= '<th class="' . $align[$i] . '" style="width:' . $percent[$i] . '%;' . document_cell_style($s, 'table_header', $font * .9) . 'background:' . $s['table_header_background'] . ';color:' . $s['table_header_color'] . '">' . $label . '</th>';
                }
                $header .= '</tr>';
                $html .= '</colgroup>' . ($reference ? '<tbody>' : '<thead>' . $header . '</thead><tbody>');
                $category = null;
                $rowIndex = 0;
                foreach ($data['rows'] as $r) {
                    if ($category !== $r['category']) {
                        $category = $r['category'];
                        $html .= '<tr class="document-category"><th colspan="' . $count . '" style="' . document_cell_style($s, 'category', $font * .9) . 'background:' . $s['category_background'] . ';color:' . $s['category_color'] . '">' . e($category) . '</th></tr>' . ($reference ? $header : '');
                    }
                    $background = $s['alternate_rows'] && $rowIndex % 2 ? $s['alternate_background'] : $s['row_background'];
                    $rowIndex++;
                    $restricted = !$data['finance'] || ($r['unit_cost'] ?? null) === null;
                    $fragments = document_item_fragments($r, $s, $b);
                    foreach ($fragments as $fragment) {
                    $continuation = $fragment['continuation'];
                    $html .= '<tr class="document-item' . ($continuation ? ' document-continuation' : '') . '">';
                    $quantityText = e($r['quantity_label'] ?? (string) $r['quantity']);
                    $unitText = !empty($r['removed']) ? '—' : ($restricted ? 'Restricted' : e(money($r['unit_cost'])));
                    $lineText = !empty($r['removed']) ? '—' : ($restricted ? 'Restricted' : e(money($r['unit_cost'] * $r['quantity'])));
                    $values = $reference ? [$continuation ? '' : (string) $rowIndex, nl2br(e($fragment['name'])), nl2br(e($fragment['description'])), $continuation ? '' : $quantityText, $continuation ? '' : $unitText]
                        : [nl2br(e($fragment['name'])), $continuation ? '' : $quantityText, $continuation ? '' : $unitText, $continuation ? '' : $lineText];
                    $values = array_slice($values, 0, $count);
                    if (!$reference && count($fragments) === 1) {
                        $lines = document_row_details($r);
                        $values[0] = e($r['name']) . (!$lines ? '' : '<br><small>' . implode('<br>', array_map('e', $lines)) . '</small>');
                    }
                    foreach ($values as $i => $value) {
                        $html .= '<td class="' . $align[$i] . '" style="' . $cell . 'background:' . $background . '">' . $value . '</td>';
                    }
                    $html .= '</tr>';
                    }
                }
                if (!$data['rows']) {
                    $html .= '<tr><td colspan="' . $count . '" style="' . $cell . 'background:' . $s['row_background'] . '">No equipment recorded.</td></tr>';
                }
                $html .= '</tbody></table>';
                break;
            case 'totals':
                $html .= '<p><strong>Total quantity: ' . $quantity . ($data['finance'] ? ' · Line total: ' . e(money($total)) : '') . '</strong></p>';
                break;
            case 'signature': $html .= '<p class="document-signature">' . $text . ' __________________________________</p>'; break;
        }
        $html .= '</div>';
    }
    return $html . '</article>';
}

/**
 * Generic report contract: columns are trusted whitelist metadata; rows contain
 * only selected fields. Equipment-specific blocks never manufacture show data.
 */
function document_report_render(array $definition, array $data): string
{
    $s = $definition['styles'];
    $columns = array_filter($data['columns'], fn ($c) => ($c['type'] ?? 'text') !== 'money'
        || (values_enabled() && can('projects.finance')));
    $tokens = $data + ['contact' => '', 'client' => '', 'contact_label' => '', 'dates' => ''];
    $html = '<article class="document-paper document-' . $s['layout'] . '" style="font-family:' . $s['font'] . ';font-size:' . $s['size'] . 'pt;--doc-accent:' . $s['accent'] . ';text-align:' . $s['align'] . '">';
    foreach ($definition['blocks'] as $block) {
        if ($block['type'] === 'barcode') {
            continue;
        }
        $text = e(document_text($block['text'], $tokens));
        $html .= '<div class="document-content-block document-block-' . $block['type'] . '" style="' . document_block_style($block, $s) . '">';
        $font = ($block['sizing']['text_size'] ?? 0) ?: $s['size'];
        switch ($block['type']) {
            case 'heading':
                $html .= ($s['layout'] === 'reference' ? '<p><strong>' . e($data['business']) . '</strong> · ' . e($data['show']) . '</p>' : '')
                    . '<h1 style="color:' . $s['header_color'] . ';' . ($s['header_box'] ? 'background:' . $s['header_background'] . ';border:1px solid ' . $s['accent'] . ';padding:16px;' : '')
                    . document_cell_style($s, 'heading', $font * 2) . '">' . $text . '</h1>';
                break;
            case 'details':
                $html .= '<p>' . e($data['business']) . ' · ' . e($data['show']) . '<br>' . e($data['reference']) . '</p>';
                break;
            case 'items':
                $widths = $s['layout'] === 'reference' ? $s['reference_widths'] : $s['column_widths'];
                $widths = count($columns) <= count($widths) ? array_slice($widths, 0, count($columns)) : array_fill(0, count($columns), 1);
                $html .= '<h2>' . $text . '</h2><table style="table-layout:fixed;border-collapse:' . ($s['cell_spacing'] ? 'separate' : 'collapse') . ';border-spacing:' . $s['cell_spacing'] . 'px"><colgroup>';
                $percent = array_map(fn ($width) => round($width / array_sum($widths) * 100, 4), $widths);
                foreach ($percent as $width) {
                    $html .= '<col style="width:' . $width . '%">';
                }
                $html .= '</colgroup><thead><tr>';
                foreach (array_values($columns) as $i => $column) {
                    $html .= '<th class="' . (($column['type'] ?? 'text') === 'money' ? 'document-num' : 'document-text-col') . '" style="width:' . $percent[$i] . '%;' . document_cell_style($s, 'table_header', $font) . 'background:' . $s['table_header_background'] . ';color:' . $s['table_header_color'] . '">' . e($column['label']) . '</th>';
                }
                $html .= '</tr></thead><tbody>';
                foreach ($data['rows'] as $i => $row) {
                    $html .= '<tr>';
                    foreach ($columns as $key => $column) {
                        $value = $row[$key] ?? '';
                        $value = $column['type'] === 'money' && $value !== '' && $value !== null ? money($value) : (string) $value;
                        $html .= '<td class="' . (($column['type'] ?? 'text') === 'money' ? 'document-num' : 'document-text-col') . '" style="' . document_cell_style($s, 'item', $font) . 'background:' . ($s['alternate_rows'] && $i % 2 ? $s['alternate_background'] : $s['row_background']) . '">' . nl2br(e($value)) . '</td>';
                    }
                    $html .= '</tr>';
                }
                if (!$data['rows']) {
                    $html .= '<tr><td colspan="' . max(1, count($columns)) . '">No matching records.</td></tr>';
                }
                $html .= '</tbody></table>';
                break;
            case 'totals': $html .= '<p><strong>Rows: ' . count($data['rows']) . '</strong></p>'; break;
            case 'signature': $html .= '<p>' . $text . ' __________________________________</p>'; break;
            case 'text': $html .= '<p>' . nl2br($text) . '</p>'; break;
        }
        $html .= '</div>';
    }
    return $html . (empty($data['note']) ? '' : '<p>' . e($data['note']) . '</p>') . '</article>';
}

function document_csv(array $data, string $name): never
{
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9_-]/', '-', $name) . '.csv"');
    header('Cache-Control: private, no-store');
    $out = fopen('php://output', 'w');
    $safe = static fn ($v) => preg_match('/^[\s]*[=+@-]/u', (string) $v) ? "'" . $v : $v;
    $finance = !empty($data['finance']) && values_enabled() && can('projects.finance');
    fputcsv($out, array_merge(['Category', 'Equipment', 'Total quantity'], $finance ? ['Unit cost', 'Line total'] : []));
    foreach ($data['rows'] as $r) {
        $lines = document_row_details($r);
        $name = $r['name'] . (!$lines ? '' : ' · ' . implode('; ', $lines));
        fputcsv($out, array_merge([$safe($r['category']), $safe($name), $r['quantity_label'] ?? $r['quantity']],
            $finance ? [$r['unit_cost'] ?? '', ($r['unit_cost'] ?? null) === null ? '' : round($r['quantity'] * $r['unit_cost'], 2)] : []));
    }
    fclose($out);
    exit;
}

function document_pdf_available(): bool
{
    $autoload = APP_ROOT . '/vendor/autoload.php';
    if (!is_file($autoload)) {
        return false;
    }
    require_once $autoload;
    return class_exists(\Dompdf\Dompdf::class);
}

function document_pdf_bytes(array $definition, array $data): string
{
    if (!document_pdf_available()) {
        throw new RuntimeException('PDF dependencies are not installed. Run composer install or use browser print.');
    }
    if (count($data['rows']) > 2000) {
        throw new InvalidArgumentException('PDF is limited to 2,000 grouped rows. Use CSV for larger documents.');
    }
    $definition = document_definition($definition);
    $directory = APP_ROOT . '/storage/documents';
    if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
        throw new RuntimeException('PDF cache directory could not be created.');
    }
    if (!is_writable($directory)) {
        throw new RuntimeException('PDF cache directory is not writable.');
    }
    $options = new \Dompdf\Options();
    $options->setIsPhpEnabled(false);
    $options->setIsJavascriptEnabled(false);
    $options->setIsRemoteEnabled(false);
    $options->setAllowedProtocols(['data://']);
    $options->setChroot(__DIR__);
    $options->setTempDir($directory);
    $options->setFontDir($directory);
    $options->setFontCache($directory);
    $options->setDefaultFont('DejaVu Sans');
    $pdf = new \Dompdf\Dompdf($options);
    $font = match ($definition['styles']['font']) {
        'serif' => 'DejaVu Serif', 'monospace' => 'DejaVu Sans Mono', default => 'DejaVu Sans',
    };
    $css = file_get_contents(__DIR__ . '/documents.css')
        . '@page{margin:8mm}body{margin:0}.document-paper{font-family:"' . $font . '"!important;border:0;padding:0!important;margin:0;width:100%;max-width:none}'
        . '.document-paper h2{color:' . $definition['styles']['accent'] . '}'
        . '.document-paper tr{page-break-inside:avoid}.document-paper thead{display:table-header-group}';
    $html = '<!doctype html><html><head><meta charset="UTF-8"><style>' . $css . '</style></head><body>'
        . document_render($definition, $data) . '</body></html>';
    $pdf->loadHtml($html, 'UTF-8');
    $pdf->setPaper('A4');
    $pdf->render();
    return $pdf->output();
}

function document_pdf(array $definition, array $data, string $name): never
{
    try {
        $bytes = document_pdf_bytes($definition, $data);
    } catch (InvalidArgumentException $ex) {
        abort(422, $ex->getMessage());
    } catch (Throwable $ex) {
        error_log('Document PDF failed: ' . $ex->getMessage());
        abort(503, 'PDF could not be generated. Check Composer installation and storage permissions, or use browser print.');
    }
    while (ob_get_level()) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: attachment; filename="' . preg_replace('/[^a-zA-Z0-9_-]/', '-', $name) . '.pdf"');
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    echo $bytes;
    exit;
}
